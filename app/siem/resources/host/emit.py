"""Validate, append, and optionally syslog one FusionPBX audit event.

Callers that can append /var/log/fusionpbx-audit/access.jsonl may use this
module. It does not accept a destination from the caller. Syslog targets
come from v_siem_logs.
"""

import fcntl
import ipaddress
import json
import os
import re
import subprocess
from datetime import datetime, timezone
from pathlib import Path

LOG_PATH = Path("/var/log/fusionpbx-audit/access.jsonl")
MANIFEST_DIR = Path("/etc/fusionpbx-audit/sources.d")
PSQL = "/usr/bin/psql"
LOGGER = "/usr/bin/logger"
MAX_LOGS = 10
SYSLOG_TIMEOUT_SECONDS = 2

NAME_RE = re.compile(r"^[a-z0-9._-]{1,32}$")
HOST_RE = re.compile(r"^[A-Za-z0-9.-]{1,253}$")
APP_RE = re.compile(r"^[a-z0-9_]{1,64}$")
USER_RE = re.compile(r"^[A-Za-z0-9._@+-]{1,128}$")

FAILURE_ACTIONS = {
    "login_failure",
    "remember_invalid",
    "password_age_overdue",
    "download_threshold",
    "view_threshold",
    "export_threshold",
    "call_volume",
    "call_count",
}
ALERT_ACTIONS = {"download_threshold", "view_threshold", "export_threshold", "call_volume", "call_count"}
RAW_ACCESS_ACTIONS = {"download", "play", "view", "export"}


class EmitError(Exception):
    """The event was rejected or the local append failed."""


class Unwanted(EmitError):
    """No enabled log includes this event. Nothing was written."""


def utc_now():
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def valid_host(value):
    if not isinstance(value, str) or not HOST_RE.match(value):
        return False
    if value.startswith(".") or value.endswith(".") or ".." in value:
        return False
    if value.startswith("-") or value.endswith("-"):
        return False
    try:
        ipaddress.ip_address(value)
        return True
    except ValueError:
        return "." in value or value == "localhost"


def valid_port(value):
    try:
        port = int(value)
    except (TypeError, ValueError):
        return False
    return 1 <= port <= 65535


def load_manifest(source):
    if not isinstance(source, str) or not NAME_RE.match(source):
        raise EmitError("bad source")
    path = MANIFEST_DIR / f"{source}.json"
    if path.parent != MANIFEST_DIR or not path.is_file():
        raise EmitError("unknown source")
    try:
        manifest = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise EmitError("bad manifest") from exc
    if not isinstance(manifest, dict) or manifest.get("source") != source:
        raise EmitError("bad manifest")
    events = manifest.get("events")
    keys = manifest.get("keys")
    if not isinstance(events, list) or not isinstance(keys, dict):
        raise EmitError("bad manifest")
    return manifest


def _clean_value(spec, value):
    kind = spec.get("kind", "text")
    if kind == "ip":
        if not isinstance(value, str):
            return None
        try:
            return str(ipaddress.ip_address(value))
        except ValueError:
            return None
    if kind == "int":
        if isinstance(value, bool) or not isinstance(value, int):
            if isinstance(value, str) and value.isdigit():
                value = int(value)
            else:
                return None
        minimum = int(spec.get("min", 0))
        maximum = int(spec.get("max", 1000000))
        if value < minimum or value > maximum:
            return None
        return value
    if not isinstance(value, str):
        return None
    limit = int(spec.get("max", 80))
    if len(value) > limit:
        return None
    pattern = spec.get("regex")
    if not isinstance(pattern, str):
        return None
    if re.search(r"[\r\n]", value):
        return None
    if not re.fullmatch(pattern, value):
        return None
    return value


def clean_event(event):
    """Return a manifest-clean event. Unknown keys are dropped."""
    if not isinstance(event, dict):
        raise EmitError("event must be an object")
    source = event.get("source")
    manifest = load_manifest(source)
    events = manifest["events"]
    kind = event.get("event")
    if kind not in events:
        raise EmitError("unknown event")
    cleaned = {}
    for key, spec in manifest["keys"].items():
        if key not in event or event[key] is None:
            continue
        if not isinstance(spec, dict):
            continue
        value = _clean_value(spec, event[key])
        if value is None:
            raise EmitError(f"bad field {key}")
        cleaned[key] = value
    for required in ("occurred_at", "event", "source"):
        if required not in cleaned:
            raise EmitError(f"missing {required}")
    if cleaned["source"] != source or cleaned["event"] != kind:
        raise EmitError("event mismatch")
    return cleaned


def append_line(event):
    line = json.dumps(event, separators=(",", ":"), ensure_ascii=True, sort_keys=True)
    if "\n" in line or "\r" in line:
        raise EmitError("line break")
    encoded = (line + "\n").encode("ascii")
    if len(encoded) > 2048:
        raise EmitError("event too long")
    try:
        fd = os.open(LOG_PATH, os.O_WRONLY | os.O_APPEND | os.O_NOFOLLOW)
    except OSError as exc:
        raise EmitError("log unavailable") from exc
    try:
        fcntl.flock(fd, fcntl.LOCK_EX)
        os.write(fd, encoded)
    finally:
        os.close(fd)
    return line


def psql_json(sql, variables=None):
    cmd = [PSQL, "-d", "fusionpbx", "-v", "ON_ERROR_STOP=1", "-At"]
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
        raise EmitError("database read failed")
    text = proc.stdout.strip()
    if not text:
        return None
    return json.loads(text)


def load_logs():
    payload = psql_json(
        """
        SELECT coalesce(json_agg(row_to_json(s) ORDER BY s.name), '[]'::json)::text
        FROM (
            SELECT siem_log_uuid::text AS id,
                   siem_log_name AS name,
                   siem_log_enabled AS enabled,
                   include_auth, include_change, include_password_age,
                   include_access_alerts, result_filter, skip_apps,
                   password_age_username, password_age_days, password_age_repeat_days,
                   syslog_enabled, syslog_host, syslog_port
            FROM v_siem_logs
            ORDER BY siem_log_name
            LIMIT 10
        ) s
        """
    )
    if not isinstance(payload, list):
        return []
    logs = []
    for row in payload:
        parsed = parse_log(row)
        if parsed is not None:
            logs.append(parsed)
    return logs


def parse_log(row):
    if not isinstance(row, dict):
        return None
    name = row.get("name")
    log_id = row.get("id")
    if not isinstance(name, str) or not NAME_RE.match(name):
        return None
    if not isinstance(log_id, str) or not re.fullmatch(
        r"[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}",
        log_id,
    ):
        return None
    skip = []
    raw_skip = row.get("skip_apps") or ""
    if isinstance(raw_skip, str):
        for part in raw_skip.split(","):
            part = part.strip()
            if part and APP_RE.match(part) and part not in skip and len(skip) < 400:
                skip.append(part)
    usernames = []
    raw_users = row.get("password_age_username") or ""
    if isinstance(raw_users, str):
        for part in raw_users.split(","):
            part = part.strip()
            if USER_RE.match(part) and part not in usernames and len(usernames) < 500:
                usernames.append(part)
    host = row.get("syslog_host") if isinstance(row.get("syslog_host"), str) else ""
    port = row.get("syslog_port")
    syslog_on = bool(row.get("syslog_enabled")) and valid_host(host) and valid_port(port)
    result_filter = row.get("result_filter")
    if result_filter not in ("all", "failures"):
        result_filter = "all"
    try:
        days = int(row.get("password_age_days") or 180)
        repeat_days = int(row.get("password_age_repeat_days") or 7)
    except (TypeError, ValueError):
        days, repeat_days = 180, 7
    days = min(max(days, 1), 3650)
    repeat_days = min(max(repeat_days, 1), 365)
    return {
        "id": log_id,
        "name": name,
        "enabled": bool(row.get("enabled")),
        "include_auth": bool(row.get("include_auth")),
        "include_change": bool(row.get("include_change")),
        "include_password_age": bool(row.get("include_password_age")),
        "include_access_alerts": bool(row.get("include_access_alerts")),
        "result_filter": result_filter,
        "skip_apps": skip,
        "password_age_usernames": usernames,
        "password_age_days": days,
        "password_age_repeat_days": repeat_days,
        "syslog_enabled": syslog_on,
        "syslog_host": host if syslog_on else "",
        "syslog_port": int(port) if syslog_on else 0,
    }


def is_failure(event):
    if event.get("result") == "failure":
        return True
    return event.get("audit_action") in FAILURE_ACTIONS


def catalog_match(log, event):
    """True when an enabled log wants this event in the local file."""
    if not log["enabled"]:
        return False
    action = event.get("audit_action")
    kind = event.get("event")
    if action == "password_age_overdue":
        return (
            log["include_password_age"]
            and event.get("username") in log.get("password_age_usernames", [])
        )
    if action == "siem_config_changed" or kind == "test":
        return True
    if action in ALERT_ACTIONS:
        return log["include_access_alerts"]
    if kind == "access":
        return False
    if kind == "auth":
        return log["include_auth"]
    if kind == "change":
        app = event.get("app")
        if isinstance(app, str) and app in log["skip_apps"]:
            return False
        return log["include_change"]
    return False


def syslog_match(log, event, only_log=None):
    if not log["enabled"] or not log["syslog_enabled"]:
        return False
    if only_log is not None:
        return log["name"] == only_log and event.get("event") == "test"
    if event.get("audit_action") == "siem_config_changed":
        return log["enabled"]
    if event.get("event") == "test":
        return False
    if event.get("event") == "access" and event.get("audit_action") in RAW_ACCESS_ACTIONS:
        return False
    if not catalog_match(log, event):
        return False
    if log["result_filter"] == "failures" and not is_failure(event):
        return False
    return True


def send_syslog(line, host, port):
    if not valid_host(host) or not valid_port(port):
        return False
    try:
        proc = subprocess.run(
            [
                LOGGER,
                "-n",
                host,
                "-P",
                str(int(port)),
                "-T",
                "-p",
                "local0.info",
                "-t",
                "fusionpbx-audit",
                "--size",
                "2048",
                line,
            ],
            timeout=SYSLOG_TIMEOUT_SECONDS,
            capture_output=True,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired):
        return False
    return proc.returncode == 0


def psql_exec(sql, variables=None):
    cmd = [PSQL, "-d", "fusionpbx", "-v", "ON_ERROR_STOP=1"]
    for key, value in (variables or {}).items():
        cmd.extend(["-v", f"{key}={value}"])
    proc = subprocess.run(
        cmd,
        input=sql,
        text=True,
        capture_output=True,
        timeout=15,
        check=False,
    )
    return proc.returncode == 0


def record_delivery(log_id, ok):
    if ok:
        sql = """
        UPDATE v_siem_logs
        SET syslog_last_success = now()
        WHERE siem_log_uuid = :'id'::uuid
        """
    else:
        sql = """
        UPDATE v_siem_logs
        SET syslog_failure_count = syslog_failure_count + 1
        WHERE siem_log_uuid = :'id'::uuid
        """
    psql_exec(sql, {"id": log_id})


def touch_event():
    cmd = [
        PSQL,
        "-d",
        "fusionpbx",
        "-v",
        "ON_ERROR_STOP=1",
        "-c",
        "UPDATE v_siem_status SET last_event_at = now()",
    ]
    subprocess.run(cmd, capture_output=True, timeout=15, check=False)


def record_run(wrote_event):
    sql = """
    UPDATE v_siem_status
    SET last_run_at = now(),
        last_event_at = CASE WHEN :'wrote' = 'yes' THEN now() ELSE last_event_at END
    """
    psql_exec(sql, {"wrote": "yes" if wrote_event else "no"})


def forward(line, event, logs, only_log=None):
    """Send the line to matching logs. Returns 'ok', 'fail', or 'skipped'."""
    targets = [log for log in logs if syslog_match(log, event, only_log)]
    if not targets:
        return "skipped"
    failed = False
    for log in targets:
        ok = send_syslog(line, log["syslog_host"], log["syslog_port"])
        record_delivery(log["id"], ok)
        if not ok:
            failed = True
    return "fail" if failed else "ok"


def emit(event, logs=None, only_log=None, forward_syslog=True):
    cleaned = clean_event(event)
    if logs is None:
        logs = load_logs()
    action = cleaned.get("audit_action")
    raw_access = cleaned.get("event") == "access" and action in RAW_ACCESS_ACTIONS
    alert = action in ALERT_ACTIONS
    special = cleaned.get("event") == "test" or action == "siem_config_changed" or raw_access or alert
    if not special and not any(catalog_match(log, cleaned) for log in logs):
        raise Unwanted("no log wants this event")
    if raw_access:
        forward_syslog = False
    line = append_line(cleaned)
    touch_event()
    status = "skipped"
    if forward_syslog:
        status = forward(line, cleaned, logs, only_log=only_log)
    return {"line": line, "syslog": status}
