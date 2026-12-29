<?php
/**
 * Deliver queued audit notices by email and Telegram.
 * The bot token is read only in this process and is never printed.
 */
declare(strict_types=1);

function notify_fail(string $message): void
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

function notify_db(): PDO
{
    $raw = @file_get_contents('/etc/fusionpbx/config.conf');
    if (!is_string($raw)) {
        notify_fail('database unavailable');
    }
    $settings = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }
        $settings[trim($parts[0])] = trim($parts[1]);
    }
    $host = $settings['database.0.host'] ?? '';
    $port = $settings['database.0.port'] ?? '';
    $name = $settings['database.0.name'] ?? '';
    $user = $settings['database.0.username'] ?? '';
    $password = $settings['database.0.password'] ?? '';
    $sslmode = $settings['database.0.sslmode'] ?? 'prefer';
    if (!in_array($sslmode, ['disable', 'allow', 'prefer', 'require'], true)) {
        $sslmode = 'prefer';
    }
    if (preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) !== 1
        || preg_match('/^[0-9]{1,5}$/', $port) !== 1
        || preg_match('/^[A-Za-z0-9_-]{1,63}$/', $name) !== 1
        || preg_match('/^[A-Za-z0-9_-]{1,63}$/', $user) !== 1
        || $password === ''
        || strlen($password) > 200) {
        notify_fail('database unavailable');
    }
    try {
        return new PDO(
            'pgsql:host='.$host.';port='.$port.';dbname='.$name.';sslmode='.$sslmode,
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
        );
    } catch (PDOException $exception) {
        notify_fail('database unavailable');
    }
}

function notify_emails(string $value): array
{
    $parts = preg_split('/\s*,\s*/', trim($value));
    if (!is_array($parts) || count($parts) < 1 || count($parts) > 5) {
        return [];
    }
    $out = [];
    foreach ($parts as $part) {
        if (preg_match('/^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,253}$/', $part) !== 1) {
            return [];
        }
        if (strlen($part) > 254) {
            return [];
        }
        $out[] = $part;
    }
    return $out;
}

function notify_from(PDO $db): string
{
    $address = $db->query(
        "select default_setting_value from v_default_settings ".
        "where default_setting_category = 'email' and default_setting_subcategory = 'smtp_from' ".
        "and default_setting_enabled is true limit 1"
    );
    $from = $address ? $address->fetchColumn() : false;
    if (!is_string($from) || preg_match('/^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,253}$/', $from) !== 1) {
        return '';
    }
    $name = $db->query(
        "select default_setting_value from v_default_settings ".
        "where default_setting_category = 'email' and default_setting_subcategory = 'smtp_from_name' ".
        "and default_setting_enabled is true limit 1"
    );
    $label = $name ? $name->fetchColumn() : false;
    if (is_string($label) && preg_match('/^[A-Za-z0-9 ._-]{1,60}$/', $label) === 1) {
        return $label.' <'.$from.'>';
    }
    return $from;
}

function notify_email(PDO $db, string $from, array $recipients, string $subject, string $body): bool
{
    $hostname = gethostname();
    if (!is_string($hostname) || preg_match('/^[A-Za-z0-9.-]{1,253}$/', $hostname) !== 1) {
        $hostname = 'fusionpbx';
    }
    $statement = $db->prepare(
        "insert into v_email_queue (email_queue_uuid, hostname, email_date, email_from, email_to, ".
        "email_subject, email_body, email_status, email_retry_count) ".
        "values (:id, :hostname, now(), :email_from, :email_to, :email_subject, :email_body, 'waiting', 0)"
    );
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    try {
        $statement->execute([
            ':id' => $id,
            ':hostname' => $hostname,
            ':email_from' => $from,
            ':email_to' => implode(',', $recipients),
            ':email_subject' => $subject,
            ':email_body' => $body,
        ]);
    } catch (PDOException $exception) {
        return false;
    }
    return true;
}

function notify_telegram(string $token, string $chat, string $text): bool
{
    if (preg_match('/^[0-9]{6,16}:[A-Za-z0-9_-]{30,64}$/', $token) !== 1) {
        return false;
    }
    if (preg_match('/^-?[0-9]{1,20}$/', $chat) !== 1) {
        return false;
    }
    $handle = curl_init('https://api.telegram.org/bot'.$token.'/sendMessage');
    if ($handle === false) {
        return false;
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['chat_id' => $chat, 'text' => $text]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if (!is_string($response) || $status !== 200) {
        return false;
    }
    $decoded = json_decode($response, true);
    return is_array($decoded) && ($decoded['ok'] ?? false) === true;
}

$db = notify_db();
$status = $db->query(
    "select email_enabled, email_to, telegram_enabled, telegram_token, telegram_chat ".
    "from v_siem_status limit 1"
)->fetch(PDO::FETCH_ASSOC);
if (!is_array($status)) {
    notify_fail('status unavailable');
}

$email_on = $status['email_enabled'] === true || $status['email_enabled'] === 't';
$telegram_on = $status['telegram_enabled'] === true || $status['telegram_enabled'] === 't';
$recipients = is_string($status['email_to'] ?? null) ? notify_emails($status['email_to']) : [];
$from = $email_on ? notify_from($db) : '';
$token = is_string($status['telegram_token'] ?? null) ? $status['telegram_token'] : '';
$chat = is_string($status['telegram_chat'] ?? null) ? $status['telegram_chat'] : '';

$rows = $db->query(
    "select siem_notify_uuid, alert_name, subject, body, tries, email_done, telegram_done ".
    "from v_siem_notify order by insert_date limit 20"
)->fetchAll(PDO::FETCH_ASSOC);

$failed = false;
foreach ($rows as $row) {
    if (!is_array($row)) {
        continue;
    }
    $id = $row['siem_notify_uuid'] ?? '';
    $name = $row['alert_name'] ?? '';
    $subject_who = $row['subject'] ?? '';
    $body = $row['body'] ?? '';
    if (preg_match('/^[0-9a-fA-F-]{36}$/', (string) $id) !== 1
        || preg_match('/^(download_threshold|view_threshold|export_threshold|call_volume|call_count|test)$/', (string) $name) !== 1
        || preg_match('/^[A-Za-z0-9._@+:-]{1,128}$/', (string) $subject_who) !== 1
        || preg_match('/^[A-Za-z0-9 ._-]{1,200}$/', (string) $body) !== 1) {
        $db->prepare('delete from v_siem_notify where siem_notify_uuid = :id')->execute([':id' => $id]);
        continue;
    }
    $email_done = $row['email_done'] === true || $row['email_done'] === 't' || !$email_on;
    $telegram_done = $row['telegram_done'] === true || $row['telegram_done'] === 't' || !$telegram_on;
    $text = "FusionPBX audit alert\n".$name."\n".$subject_who."\n".$body;
    $mail_subject = 'FusionPBX '.$name;
    if (!$email_done) {
        if ($from !== '' && $recipients !== [] && notify_email($db, $from, $recipients, $mail_subject, $text)) {
            $email_done = true;
        }
    }
    if (!$telegram_done) {
        if (notify_telegram($token, $chat, $text)) {
            $telegram_done = true;
        }
    }
    if ($email_done && $telegram_done) {
        $db->prepare('delete from v_siem_notify where siem_notify_uuid = :id')->execute([':id' => $id]);
        continue;
    }
    $tries = (int) ($row['tries'] ?? 0) + 1;
    if ($tries >= 3) {
        $db->prepare('delete from v_siem_notify where siem_notify_uuid = :id')->execute([':id' => $id]);
        $db->exec('update v_siem_status set notify_failure_count = notify_failure_count + 1');
        $failed = true;
        continue;
    }
    $update = $db->prepare(
        'update v_siem_notify set tries = :tries, email_done = :email_done, telegram_done = :telegram_done '.
        'where siem_notify_uuid = :id'
    );
    $update->execute([
        ':tries' => $tries,
        ':email_done' => $email_done ? 'true' : 'false',
        ':telegram_done' => $telegram_done ? 'true' : 'false',
        ':id' => $id,
    ]);
    $failed = true;
}

exit($failed ? 0 : 0);
