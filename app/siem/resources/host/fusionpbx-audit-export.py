#!/usr/bin/env python3
"""Export new FusionPBX auth and setting-change rows to access.jsonl.

Reads only allowlisted columns as the fpbxaudit database role.
Which events are written, and where they are sysloged, comes from v_siem_logs.
The first run records a watermark and does not backfill.
"""

import json
import os
import re
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, "/usr/local/lib")

from fusionpbx_audit.emit import (
    APP_RE,
    USER_RE,
    EmitError,
    Unwanted,
    emit,
    load_logs,
    psql_exec,
    psql_json,
    record_run,
    utc_now,
)
from fusionpbx_audit.thresholds import (
    check_call_volume,
    load_settings,
    load_state,
    note_access,
    save_state,
)

STATE_PATH = Path("/var/lib/fusionpbx-audit/state.json")
PSQL = "/usr/bin/psql"
UUID_RE = re.compile(
    r"^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$"
)
TS_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9:.+-]+Z?$")
AUTH_ACTIONS = {
    "login_success",
    "login_failure",
    "remember_invalid",
    "session_rotate",
    "password_changed",
    "password_reset",
}
CHANGE_ACTIONS = {"add", "update", "delete"}

AUTH_SQL = r"""
SELECT user_log_uuid::text, timestamp::text, json_strip_nulls(json_build_object(
  'occurred_at', to_char(timezone('UTC', timestamp), 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"'),
  'username', CASE WHEN username ~ '^[A-Za-z0-9._@+-]{1,128}$' THEN username ELSE NULL END,
  'event', 'auth',
  'result', CASE WHEN result IN ('success', 'failure') THEN result ELSE NULL END,
  'audit_action', CASE
      WHEN type = 'session_rotate' THEN 'session_rotate'
      WHEN lower(type) = 'password changed' THEN 'password_changed'
      WHEN lower(type) = 'password reset' THEN 'password_reset'
      WHEN type = 'login' AND result = 'failure' AND detail = 'Invalid remember me token' THEN 'remember_invalid'
      WHEN type = 'login' AND result = 'failure' THEN 'login_failure'
      WHEN type = 'login' AND result = 'success' THEN 'login_success'
      ELSE NULL
  END,
  'source_ip', remote_address,
  'detail', CASE
      WHEN result = 'failure' AND detail ~ '^[A-Za-z0-9 ._-]{1,80}$' THEN detail
      ELSE NULL
  END
))::text
FROM v_user_logs
WHERE (timestamp, user_log_uuid) > (:'ts'::timestamptz, :'id'::uuid)
ORDER BY timestamp, user_log_uuid
LIMIT 500
"""

MAX_AUTH_SQL = """
SELECT user_log_uuid::text, timestamp::text
FROM v_user_logs
ORDER BY timestamp DESC, user_log_uuid DESC
LIMIT 1
"""

MAX_CHANGE_SQL = """
SELECT database_transaction_uuid::text, transaction_date::text
FROM v_database_transactions
ORDER BY transaction_date DESC, database_transaction_uuid DESC
LIMIT 1
"""

PASSWORD_AGE_SQL = r"""
SELECT
  to_char(timezone('UTC', basis), 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"'),
  EXTRACT(EPOCH FROM (now() - basis))::bigint::text,
  floor(EXTRACT(EPOCH FROM (now() - basis)) / 86400)::int::text
FROM (
  SELECT COALESCE(
    (
      SELECT max(l.timestamp)
      FROM v_user_logs l
      WHERE l.username = :'uname'
        AND lower(l.type) IN ('password changed', 'password reset')
    ),
    u.insert_date,
    u.update_date
  ) AS basis
  FROM v_users u
  WHERE u.username = :'uname'
    AND u.user_enabled IS TRUE
  LIMIT 1
) s
WHERE basis IS NOT NULL
"""


def psql(sql, variables=None):
    cmd = [PSQL, "-d", "fusionpbx", "-v", "ON_ERROR_STOP=1", "-At", "-F", "\t"]
    for key, value in (variables or {}).items():
        cmd.extend(["-v", f"{key}={value}"])
    proc = subprocess.run(
        cmd,
        input=sql,
        text=True,
        capture_output=True,
        timeout=30,
        check=False,
    )
    if proc.returncode != 0:
        sys.stderr.write("database query failed\n")
        raise SystemExit(1)
    return [line for line in proc.stdout.splitlines() if line]


def valid_mark(mark):
    return bool(UUID_RE.match(mark.get("id", "")) and TS_RE.match(mark.get("ts", "")))


def change_sql(skip_apps):
    clause = ""
    if skip_apps:
        quoted = ", ".join("'" + name + "'" for name in skip_apps)
        clause = f" AND (t.app_name IS NULL OR t.app_name NOT IN ({quoted}))"
    return f"""
SELECT t.database_transaction_uuid::text, t.transaction_date::text,
  json_strip_nulls(json_build_object(
    'occurred_at', to_char(timezone('UTC', t.transaction_date), 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"'),
    'username', CASE WHEN u.username ~ '^[A-Za-z0-9._@+-]{{1,128}}$' THEN u.username ELSE NULL END,
    'event', 'change',
    'app', CASE WHEN t.app_name ~ '^[a-z0-9_]{{1,64}}$' THEN t.app_name ELSE NULL END,
    'audit_action', CASE WHEN t.transaction_type IN ('add', 'update', 'delete') THEN t.transaction_type ELSE NULL END,
    'source_ip', t.transaction_address
  ))::text
FROM v_database_transactions t
LEFT JOIN v_users u ON u.user_uuid = t.user_uuid
WHERE (t.transaction_date, t.database_transaction_uuid) > (:'ts'::timestamptz, :'id'::uuid)
  {clause}
ORDER BY t.transaction_date, t.database_transaction_uuid
LIMIT 500
"""


def common_skip_apps(logs):
    change_logs = [log for log in logs if log["enabled"] and log["include_change"]]
    if not change_logs:
        return []
    common = set(change_logs[0]["skip_apps"])
    for log in change_logs[1:]:
        common &= set(log["skip_apps"])
    return sorted(name for name in common if APP_RE.match(name))


def clean_ip(value):
    try:
        import ipaddress

        return str(ipaddress.ip_address(value))
    except ValueError:
        return None


def clean_row(raw, kind):
    try:
        event = json.loads(raw)
    except json.JSONDecodeError:
        return None
    if not isinstance(event, dict):
        return None
    action = event.get("audit_action")
    allowed = AUTH_ACTIONS if kind == "auth" else CHANGE_ACTIONS
    if action not in allowed:
        return None
    ip = clean_ip(event.get("source_ip"))
    if not isinstance(ip, str):
        return None
    occurred = event.get("occurred_at")
    if not isinstance(occurred, str) or not TS_RE.match(occurred):
        return None
    out = {
        "occurred_at": occurred,
        "source": "fusionpbx",
        "event": kind,
        "audit_action": action,
        "source_ip": ip,
    }
    username = event.get("username")
    if isinstance(username, str) and USER_RE.match(username):
        out["username"] = username
    if kind == "auth":
        result = event.get("result")
        if result in ("success", "failure"):
            out["result"] = result
        detail = event.get("detail")
        if action == "login_failure" and isinstance(detail, str) and re.fullmatch(r"[A-Za-z0-9 ._-]{1,80}", detail):
            out["detail"] = detail
    else:
        app = event.get("app")
        if isinstance(app, str) and APP_RE.match(app):
            out["app"] = app
    return out


def export_kind(state, logs, kind, sql, max_sql):
    wrote = False
    mark = state.get(kind)
    if not isinstance(mark, dict) or not valid_mark(mark):
        rows = psql(max_sql)
        if not rows:
            state[kind] = {"ts": "1970-01-01 00:00:00+00", "id": "00000000-0000-0000-0000-000000000000"}
            return False
        row_id, row_ts = rows[0].split("\t", 1)
        if not (UUID_RE.match(row_id) and TS_RE.match(row_ts)):
            raise SystemExit(1)
        state[kind] = {"ts": row_ts, "id": row_id}
        return False
    rows = psql(sql, {"ts": mark["ts"], "id": mark["id"]})
    for row in rows:
        parts = row.split("\t", 2)
        if len(parts) != 3:
            continue
        row_id, row_ts, payload = parts
        if not (UUID_RE.match(row_id) and TS_RE.match(row_ts)):
            continue
        event = clean_row(payload, kind)
        if event is not None:
            try:
                emit(event, logs=logs, forward_syslog=True)
                wrote = True
            except Unwanted:
                pass
            except EmitError:
                raise SystemExit(1)
        state[kind] = {"ts": row_ts, "id": row_id}
    return wrote


def parse_epoch(value):
    if not isinstance(value, str) or not value.isdigit():
        return None
    try:
        return int(value)
    except ValueError:
        return None


def migrate_password_state(state):
    raw = state.get("password_age")
    if not isinstance(raw, dict):
        return {}
    if "username" in raw and isinstance(raw.get("username"), str):
        return {
            raw["username"]: {
                "basis_ts": raw.get("basis_ts"),
                "last_alert_at": raw.get("last_alert_at"),
            }
        }
    return raw


def due(last_alert_at, basis_ts, previous_basis, repeat_seconds, now):
    if last_alert_at is None or previous_basis != basis_ts:
        return True
    try:
        last_dt = datetime.strptime(last_alert_at, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=timezone.utc)
    except ValueError:
        return True
    return (now - last_dt).total_seconds() >= repeat_seconds


def check_password_age(state, logs):
    wrote = False
    grouped = {}
    for log in logs:
        if not log["enabled"] or not log["include_password_age"]:
            continue
        for username in log.get("password_age_usernames") or []:
            grouped.setdefault(username, []).append(log)
    age_state = migrate_password_state(state)
    now = datetime.now(timezone.utc)
    for username, user_logs in grouped.items():
        if not USER_RE.match(username):
            continue
        rows = psql(PASSWORD_AGE_SQL, {"uname": username})
        previous = age_state.get(username)
        if not isinstance(previous, dict):
            previous = {}
        if not rows:
            age_state[username] = {
                "basis_ts": None,
                "last_alert_at": previous.get("last_alert_at"),
            }
            continue
        parts = rows[0].split("\t")
        if len(parts) != 3:
            continue
        basis_ts, age_seconds_s, days_since_s = parts
        if not TS_RE.match(basis_ts):
            continue
        age_seconds = parse_epoch(age_seconds_s)
        days_since = parse_epoch(days_since_s)
        if age_seconds is None or days_since is None:
            continue
        overdue = [
            log
            for log in user_logs
            if age_seconds >= log["password_age_days"] * 86400
        ]
        if not overdue:
            age_state[username] = {"basis_ts": basis_ts, "last_alert_at": None}
            continue
        repeat_seconds = min(log["password_age_repeat_days"] for log in overdue) * 86400
        if not due(
            previous.get("last_alert_at"),
            basis_ts,
            previous.get("basis_ts"),
            repeat_seconds,
            now,
        ):
            age_state[username] = {
                "basis_ts": basis_ts,
                "last_alert_at": previous.get("last_alert_at"),
            }
            continue
        try:
            emit(
                {
                    "occurred_at": utc_now(),
                    "source": "fusionpbx",
                    "event": "auth",
                    "audit_action": "password_age_overdue",
                    "username": username,
                    "days_since": days_since,
                },
                logs=logs,
                forward_syslog=True,
            )
            wrote = True
            age_state[username] = {"basis_ts": basis_ts, "last_alert_at": utc_now()}
        except Unwanted:
            age_state[username] = {
                "basis_ts": basis_ts,
                "last_alert_at": previous.get("last_alert_at"),
            }
        except EmitError:
            raise SystemExit(1)
    state["password_age"] = age_state
    return wrote


def queue_sql(kind_filter, limit):
    return f"""
SELECT coalesce(json_agg(row_to_json(s) ORDER BY s.insert_date), '[]'::json)::text
FROM (
    SELECT siem_queue_uuid::text AS id,
           kind,
           siem_log_name AS name,
           username,
           source_ip,
           detail,
           insert_date
    FROM v_siem_queue
    WHERE {kind_filter}
    ORDER BY insert_date
    LIMIT {int(limit)}
) s
"""


def delete_queue(queue_id):
    if not UUID_RE.match(queue_id):
        return
    psql_exec(
        "DELETE FROM v_siem_queue WHERE siem_queue_uuid = :'id'::uuid\n",
        {"id": queue_id},
    )


ACCESS_DETAIL_RE = re.compile(
    r"^(download|play|view|export) (fax|xml_cdr|voicemails)"
    r"(?: ([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}))?$"
)


def access_event(row):
    detail = row.get("detail")
    if not isinstance(detail, str):
        return None
    match = ACCESS_DETAIL_RE.fullmatch(detail)
    if match is None:
        return None
    ip = clean_ip(row.get("source_ip"))
    if not isinstance(ip, str):
        return None
    event = {
        "occurred_at": utc_now(),
        "source": "fusionpbx",
        "event": "access",
        "audit_action": match.group(1),
        "app": match.group(2),
        "source_ip": ip,
    }
    username = row.get("username")
    if isinstance(username, str) and USER_RE.match(username):
        event["username"] = username
    if match.group(3):
        event["object_uuid"] = match.group(3)
    return event


def queue_event(row, logs):
    kind = row.get("kind")
    if kind == "access":
        return access_event(row), None
    if kind == "test":
        name = row.get("name")
        if not isinstance(name, str) or not any(log["name"] == name for log in logs):
            return None, None
        return {
            "occurred_at": utc_now(),
            "source": "fusionpbx",
            "event": "test",
            "audit_action": "test",
            "detail": "test",
        }, name
    if kind != "config":
        return None, None
    username = row.get("username")
    detail = row.get("detail")
    if not isinstance(username, str) or not USER_RE.match(username):
        return None, None
    if not isinstance(detail, str) or not re.fullmatch(r"[A-Za-z0-9 ._-]{1,80}", detail):
        return None, None
    event = {
        "occurred_at": utc_now(),
        "source": "fusionpbx",
        "event": "auth",
        "audit_action": "siem_config_changed",
        "username": username,
        "detail": detail,
    }
    ip = clean_ip(row.get("source_ip"))
    if ip is not None:
        event["source_ip"] = ip
    return event, None


def drain_rows(payload, logs, settings, state):
    if not isinstance(payload, list):
        return False
    wrote = False
    for row in payload:
        if not isinstance(row, dict):
            continue
        queue_id = row.get("id")
        if not isinstance(queue_id, str) or not UUID_RE.match(queue_id):
            continue
        event, only_log = queue_event(row, logs)
        if event is None:
            delete_queue(queue_id)
            continue
        try:
            emit(event, logs=logs, only_log=only_log, forward_syslog=True)
            if event.get("event") == "access":
                note_access(event, logs, settings, state)
        except Unwanted:
            delete_queue(queue_id)
            continue
        except EmitError:
            raise SystemExit(1)
        delete_queue(queue_id)
        wrote = True
    return wrote


def drain_queue(logs, settings, state):
    wrote = drain_rows(psql_json(queue_sql("kind = 'access'", 200)), logs, settings, state)
    wrote = drain_rows(psql_json(queue_sql("kind <> 'access'", 20)), logs, settings, state) or wrote
    return wrote


ARCHIVE_RE = re.compile(r"^access\.jsonl(?:\.[0-9]+(?:\.gz)?)?$")


def record_log_stats():
    current = 0
    archives = []
    try:
        for entry in Path("/var/log/fusionpbx-audit").iterdir():
            if not ARCHIVE_RE.match(entry.name) or not entry.is_file():
                continue
            size = entry.stat().st_size
            if entry.name == "access.jsonl":
                current = size
            else:
                archives.append({"name": entry.name, "bytes": size})
    except OSError:
        return
    archives.sort(key=lambda item: item["name"])
    payload = json.dumps(archives, separators=(",", ":"))
    if len(payload) > 4000:
        payload = "[]"
    psql_exec(
        "UPDATE v_siem_status SET log_bytes = :'bytes'::bigint, log_archives = :'archives'\n",
        {"bytes": str(current), "archives": payload},
    )


def main():
    logs = load_logs()
    if STATE_PATH.exists():
        state = json.loads(STATE_PATH.read_text(encoding="utf-8"))
        if not isinstance(state, dict):
            state = {}
    else:
        state = {}
    wrote = export_kind(state, logs, "auth", AUTH_SQL, MAX_AUTH_SQL)
    wrote = export_kind(state, logs, "change", change_sql(common_skip_apps(logs)), MAX_CHANGE_SQL) or wrote
    wrote = check_password_age(state, logs) or wrote
    settings = load_settings()
    threshold_state = load_state()
    wrote = drain_queue(logs, settings, threshold_state) or wrote
    try:
        wrote = check_call_volume(logs, settings, threshold_state) or wrote
    finally:
        save_state(threshold_state)
    tmp = STATE_PATH.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(state, indent=2) + "\n", encoding="utf-8")
    os.chmod(tmp, 0o600)
    os.replace(tmp, STATE_PATH)
    record_run(wrote)
    record_log_stats()


if __name__ == "__main__":
    main()
