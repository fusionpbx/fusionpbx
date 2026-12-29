"""Count access events and call volume, then queue a notice.

The bot token and mail recipients are not read here.
"""

import json
import re
import time
import uuid
from pathlib import Path

from fusionpbx_audit.emit import USER_RE, EmitError, emit, psql_exec, psql_json, utc_now

STATE_PATH = Path("/var/lib/fusionpbx-audit/access-threshold.json")
CALL_PATH = Path("/var/lib/fusionpbx-audit/call-rate.json")
SUBJECT_RE = re.compile(r"^[A-Za-z0-9._@+:-]{1,128}$")
BODY_RE = re.compile(r"^[A-Za-z0-9 ._-]{1,200}$")
ALERT_NAME_RE = re.compile(
    r"^(download_threshold|view_threshold|export_threshold|call_volume|call_count|test)$"
)
MAX_SAMPLES = 4000
MAX_NOTICES = 100

RULES = (
    ("download", "download_threshold", "download"),
    ("view", "view_threshold", "view"),
    ("export", "export_threshold", "export"),
)


def load_settings():
    payload = psql_json(
        """
        SELECT coalesce(row_to_json(s), '{}'::json)::text
        FROM (
            SELECT download_enabled, download_count, download_window, download_quiet,
                   view_enabled, view_count, view_window, view_quiet,
                   export_enabled, export_count, export_window, export_quiet,
                   call_enabled, call_rate, call_window, call_quiet,
                   call_count_enabled, call_count, call_count_minutes, call_count_quiet
            FROM v_siem_status
            LIMIT 1
        ) s
        """
    )
    if not isinstance(payload, dict):
        return None
    settings = {}
    for prefix, _alert, _match in RULES:
        try:
            count = int(payload.get(prefix + "_count"))
            window = int(payload.get(prefix + "_window"))
            quiet = int(payload.get(prefix + "_quiet"))
        except (TypeError, ValueError):
            return None
        if not (1 <= count <= 1000 and 60 <= window <= 3600 and 0 <= quiet <= 86400):
            return None
        settings[prefix] = {
            "enabled": bool(payload.get(prefix + "_enabled")),
            "count": count,
            "window": window,
            "quiet": quiet,
        }
    try:
        rate = int(payload.get("call_rate"))
        window = int(payload.get("call_window"))
        quiet = int(payload.get("call_quiet"))
    except (TypeError, ValueError):
        return None
    if not (1 <= rate <= 500 and 1 <= window <= 60 and 0 <= quiet <= 86400):
        return None
    settings["call"] = {
        "enabled": bool(payload.get("call_enabled")),
        "rate": rate,
        "window": window,
        "quiet": quiet,
    }
    try:
        call_count = int(payload.get("call_count"))
        minutes = int(payload.get("call_count_minutes"))
        count_quiet = int(payload.get("call_count_quiet"))
    except (TypeError, ValueError):
        return None
    if not (1 <= call_count <= 100000 and 1 <= minutes <= 60 and 0 <= count_quiet <= 86400):
        return None
    settings["call_count"] = {
        "enabled": bool(payload.get("call_count_enabled")),
        "count": call_count,
        "minutes": minutes,
        "quiet": count_quiet,
    }
    return settings


def load_state():
    try:
        payload = json.loads(STATE_PATH.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        payload = {}
    if not isinstance(payload, dict):
        payload = {}
    samples = payload.get("samples")
    quiet = payload.get("quiet")
    if not isinstance(samples, list):
        samples = []
    if not isinstance(quiet, dict):
        quiet = {}
    return {"samples": samples[-MAX_SAMPLES:], "quiet": quiet}


def save_state(state):
    samples = state.get("samples")
    if isinstance(samples, list) and len(samples) > MAX_SAMPLES:
        state["samples"] = samples[-MAX_SAMPLES:]
    tmp = STATE_PATH.with_suffix(".json.tmp")
    tmp.write_text(json.dumps(state, separators=(",", ":")) + "\n", encoding="utf-8")
    tmp.chmod(0o600)
    tmp.replace(STATE_PATH)


def subject_of(event):
    username = event.get("username")
    if isinstance(username, str) and USER_RE.match(username):
        return username
    source_ip = event.get("source_ip")
    if isinstance(source_ip, str) and SUBJECT_RE.match(source_ip):
        return source_ip
    return None


def queue_notice(alert_name, subject, count, window):
    if not ALERT_NAME_RE.match(alert_name) or not SUBJECT_RE.match(subject):
        return False
    body = f"{alert_name} count {int(count)} window {int(window)}"
    if not BODY_RE.match(body):
        return False
    try:
        pending = psql_json("SELECT count(*)::text FROM v_siem_notify")
        if int(pending) >= MAX_NOTICES:
            return False
    except (EmitError, TypeError, ValueError):
        return False
    return psql_exec(
        """
        INSERT INTO v_siem_notify (siem_notify_uuid, alert_name, subject, body)
        VALUES (:'id'::uuid, :'name', :'subject', :'body')
        """,
        {
            "id": str(uuid.uuid4()),
            "name": alert_name,
            "subject": subject,
            "body": body,
        },
    )


def raise_alert(logs, state, alert_name, subject, count, window, now, quiet_for, event_base):
    quiet_key = alert_name + "|" + subject
    last = state["quiet"].get(quiet_key, 0)
    try:
        last = int(last)
    except (TypeError, ValueError):
        last = 0
    if quiet_for > 0 and (now - last) < quiet_for:
        return False
    event = {
        "occurred_at": utc_now(),
        "source": "fusionpbx",
        "event": "access",
        "audit_action": alert_name,
        "count": int(count),
        "window_seconds": int(window),
    }
    event.update(event_base)
    emit(event, logs=logs, forward_syslog=True)
    queue_notice(alert_name, subject, count, window)
    state["quiet"][quiet_key] = now
    return True


def note_access(event, logs, settings, state):
    action = event.get("audit_action")
    rule = None
    for prefix, alert_name, match in RULES:
        if action == match:
            rule = (prefix, alert_name)
            break
    if rule is None or settings is None:
        return False
    prefix, alert_name = rule
    spec = settings[prefix]
    subject = subject_of(event)
    if subject is None:
        return False
    now = int(time.time())
    state["samples"] = [
        sample
        for sample in state["samples"]
        if isinstance(sample, dict)
        and isinstance(sample.get("t"), int)
        and 0 <= (now - sample["t"]) <= 3600
    ]
    state["samples"].append({"t": now, "k": subject, "a": action})
    if not spec["enabled"]:
        return False
    window = spec["window"]
    count = 0
    for sample in state["samples"]:
        if (
            isinstance(sample, dict)
            and sample.get("a") == action
            and sample.get("k") == subject
            and isinstance(sample.get("t"), int)
            and (now - sample["t"]) <= window
            and (now - sample["t"]) >= 0
        ):
            count += 1
    if count < spec["count"]:
        return False
    identity = {}
    if event.get("username") == subject:
        identity["username"] = subject
    else:
        identity["source_ip"] = subject
    return raise_alert(
        logs,
        state,
        alert_name,
        subject,
        count,
        window,
        now,
        spec["quiet"],
        identity,
    )


def call_buckets():
    try:
        if (time.time() - CALL_PATH.stat().st_mtime) > 120:
            return None
        payload = json.loads(CALL_PATH.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return None
    seconds = payload.get("seconds")
    if not isinstance(seconds, dict):
        return None
    return seconds


def calls_in_window(seconds, now, window):
    total = 0
    for key, value in seconds.items():
        try:
            second = int(key)
            count = int(value)
        except (TypeError, ValueError):
            continue
        if count < 0 or count > 100000:
            continue
        age = now - second
        if 0 <= age < window:
            total += count
    return total


def check_call_volume(logs, settings, state):
    if settings is None:
        return False
    if not settings["call"]["enabled"] and not settings["call_count"]["enabled"]:
        return False
    seconds = call_buckets()
    if seconds is None:
        return False
    now = int(time.time())
    wrote = False
    if settings["call"]["enabled"]:
        window = settings["call"]["window"]
        total = calls_in_window(seconds, now, window)
        if window > 0 and (total / window) >= settings["call"]["rate"]:
            wrote = raise_alert(
                logs,
                state,
                "call_volume",
                "calls",
                total,
                window,
                now,
                settings["call"]["quiet"],
                {},
            )
    if settings["call_count"]["enabled"]:
        window = settings["call_count"]["minutes"] * 60
        total = calls_in_window(seconds, now, window)
        if total >= settings["call_count"]["count"]:
            wrote = raise_alert(
                logs,
                state,
                "call_count",
                "calls",
                total,
                window,
                now,
                settings["call_count"]["quiet"],
                {},
            ) or wrote
    return wrote
