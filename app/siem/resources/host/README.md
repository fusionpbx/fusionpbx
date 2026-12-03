# SIEM host programs

Upgrade the SIEM app in FusionPBX before these commands. That creates the
columns in app_config.php. These commands add the notice table, the one
status row, the fpbxaudit role, and the programs that write the audit log.

Run them as root from this directory. PostgreSQL local connections on the
host must be peer authentication, so the operating-system user and the
database role share the name fpbxaudit. Do not copy config.conf or
event_socket.conf.xml into this directory.

## Account and directories

```
adduser --system --group --no-create-home --home /nonexistent --shell /usr/sbin/nologin fpbxaudit
sudo -u postgres psql -d fusionpbx -c "CREATE ROLE fpbxaudit LOGIN"
```

```
install -d -o fpbxaudit -g fpbxaudit -m 0750 /var/log/fusionpbx-audit
install -o fpbxaudit -g fpbxaudit -m 0640 /dev/null /var/log/fusionpbx-audit/access.jsonl
install -d -o fpbxaudit -g fpbxaudit -m 0700 /var/lib/fusionpbx-audit
install -d -o www-data -g www-data -m 0700 /var/lib/fusionpbx-access
install -d -o root -g root -m 0755 /etc/fusionpbx-audit/sources.d
install -d -o root -g root -m 0755 /usr/local/lib/fusionpbx_audit
```

## Programs

```
install -o root -g root -m 0644 __init__.py emit.py thresholds.py fusionpbx-access-audit.php /usr/local/lib/fusionpbx_audit/
install -o root -g fpbxaudit -m 0750 fusionpbx-audit-emit fusionpbx-audit-export.py fusionpbx-call-rate /usr/local/sbin/
install -o root -g www-data -m 0750 fusionpbx-audit-notify.php /usr/local/sbin/
install -o root -g root -m 0750 fusionpbx-audit-logrotate-sync /usr/local/sbin/
install -o root -g root -m 0644 fusionpbx.json /etc/fusionpbx-audit/sources.d/fusionpbx.json
install -o root -g root -m 0644 fusionpbx-audit-export.service fusionpbx-audit-export.timer fusionpbx-audit-notify.service fusionpbx-audit-notify.timer fusionpbx-audit-logrotate-sync.service fusionpbx-audit-logrotate-sync.timer fusionpbx-call-rate.service /etc/systemd/system/
```

## Database

```
sudo -u postgres psql -d fusionpbx -v ON_ERROR_STOP=1 <<'SQL'
CREATE TABLE IF NOT EXISTS v_siem_notify (
    siem_notify_uuid uuid PRIMARY KEY,
    alert_name text NOT NULL,
    subject text NOT NULL,
    body text NOT NULL,
    tries integer NOT NULL DEFAULT 0,
    email_done boolean NOT NULL DEFAULT false,
    telegram_done boolean NOT NULL DEFAULT false,
    insert_date timestamptz NOT NULL DEFAULT now()
);
ALTER TABLE v_siem_notify ADD CONSTRAINT v_siem_notify_name CHECK (alert_name IN ('download_threshold', 'view_threshold', 'export_threshold', 'call_volume', 'call_count', 'test')) NOT VALID;
ALTER TABLE v_siem_notify VALIDATE CONSTRAINT v_siem_notify_name;
ALTER TABLE v_siem_notify ADD CONSTRAINT v_siem_notify_subject CHECK (subject ~ '^[A-Za-z0-9._@+:-]{1,128}$') NOT VALID;
ALTER TABLE v_siem_notify VALIDATE CONSTRAINT v_siem_notify_subject;
ALTER TABLE v_siem_notify ADD CONSTRAINT v_siem_notify_body CHECK (body ~ '^[A-Za-z0-9 ._-]{1,200}$') NOT VALID;
ALTER TABLE v_siem_notify VALIDATE CONSTRAINT v_siem_notify_body;
ALTER TABLE v_siem_notify ADD CONSTRAINT v_siem_notify_tries CHECK (tries >= 0 AND tries <= 3) NOT VALID;
ALTER TABLE v_siem_notify VALIDATE CONSTRAINT v_siem_notify_tries;

INSERT INTO v_siem_status (
    siem_status_uuid, rotate_period, rotate_count, rotate_compress,
    download_enabled, download_count, download_window, download_quiet,
    view_enabled, view_count, view_window, view_quiet,
    export_enabled, export_count, export_window, export_quiet,
    call_enabled, call_rate, call_window, call_quiet,
    call_count_enabled, call_count, call_count_minutes, call_count_quiet,
    email_enabled, telegram_enabled, notify_failure_count
)
SELECT gen_random_uuid(), 'weekly', 8, true,
    true, 50, 600, 600,
    true, 25, 600, 600,
    true, 1, 600, 0,
    false, 5, 10, 600,
    false, 100, 10, 600,
    false, false, 0
WHERE NOT EXISTS (SELECT 1 FROM v_siem_status);

REVOKE ALL ON v_siem_notify FROM PUBLIC;
GRANT SELECT ON v_siem_logs TO fpbxaudit;
GRANT UPDATE (syslog_last_success, syslog_failure_count) ON v_siem_logs TO fpbxaudit;
GRANT SELECT, DELETE ON v_siem_queue TO fpbxaudit;
GRANT SELECT, INSERT, DELETE ON v_siem_notify TO fpbxaudit;
REVOKE SELECT ON v_siem_status FROM fpbxaudit;
GRANT SELECT (
    siem_status_uuid, last_run_at, last_event_at, rotate_period, rotate_count, rotate_compress,
    log_bytes, log_archives,
    download_enabled, download_count, download_window, download_quiet,
    view_enabled, view_count, view_window, view_quiet,
    export_enabled, export_count, export_window, export_quiet,
    call_enabled, call_rate, call_window, call_quiet,
    call_count_enabled, call_count, call_count_minutes, call_count_quiet
) ON v_siem_status TO fpbxaudit;
GRANT UPDATE (last_run_at, last_event_at, log_bytes, log_archives) ON v_siem_status TO fpbxaudit;
GRANT SELECT (user_log_uuid, username, type, result, detail, remote_address, timestamp) ON v_user_logs TO fpbxaudit;
GRANT SELECT (database_transaction_uuid, user_uuid, app_name, transaction_type, transaction_address, transaction_date) ON v_database_transactions TO fpbxaudit;
GRANT SELECT (user_uuid, username, user_enabled, insert_date, update_date) ON v_users TO fpbxaudit;
SQL
```

fpbxaudit can read the threshold columns and cannot read telegram_token or email_to. The notify program runs as www-data and uses the existing FusionPBX database login. Mail is inserted into v_email_queue. Telegram is sent only to https://api.telegram.org.

## Services and the web hook

```
systemctl daemon-reload
systemctl enable --now fusionpbx-audit-export.timer fusionpbx-audit-notify.timer fusionpbx-audit-logrotate-sync.timer fusionpbx-call-rate.service
```

On the PHP-FPM pool that serves FusionPBX, set:

```
php_admin_value[auto_prepend_file] = /usr/local/lib/fusionpbx_audit/fusionpbx-access-audit.php
```

Then reload that PHP-FPM service. The prepend queues a fax, recording, or call-detail open. It does not write the audit log. The log directory stays mode 0750 and the log file stays mode 0640, both owned by fpbxaudit.
