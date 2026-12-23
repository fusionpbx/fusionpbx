<?php
/**
 * FusionPBX access audit. Loaded as php-fpm auto_prepend_file.
 * The common path returns before any file, session, or database use.
 * A watched script registers a shutdown function so a later exit() still logs.
 * Queues one allowlisted row. The exporter is the only writer of the audit file.
 */
declare(strict_types=1);

function fpbx_access_script_kind(string $script): ?string
{
    if (str_ends_with($script, '/app/xml_cdr/download.php')) {
        return 'cdr_media';
    }
    if (str_ends_with($script, '/app/xml_cdr/xml_cdr_details.php')) {
        return 'cdr_view';
    }
    if (str_ends_with($script, '/app/xml_cdr/xml_cdr_export.php')
        || str_ends_with($script, '/app/xml_cdr/xml_cdr_statistics_csv.php')) {
        return 'cdr_export';
    }
    if (str_ends_with($script, '/app/voicemails/voicemail_messages.php')) {
        return 'voicemail';
    }
    if (str_ends_with($script, '/app/fax/fax_files.php')) {
        return 'fax_file';
    }
    if (str_ends_with($script, '/app/fax/fax_send.php')) {
        return 'fax_preview';
    }
    if (str_ends_with($script, '/app/fax/fax_files_remote.php')) {
        return 'fax_remote';
    }
    return null;
}

function fpbx_access_audit_run(): void
{
    if (PHP_SAPI === 'cli' && !defined('FPBX_ACCESS_AUDIT_FORCE')) {
        return;
    }

    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if (!is_string($script) || $script === '') {
        return;
    }
    $kind = fpbx_access_script_kind($script);
    if ($kind === null) {
        return;
    }

    $action = null;
    $app = null;
    $object = null;

    if ($kind === 'voicemail') {
        $reqAction = fpbx_access_param('action');
        if ($reqAction !== 'download') {
            return;
        }
        $app = 'voicemails';
        $t = fpbx_access_param('t');
        $action = ($t === 'bin') ? 'download' : 'play';
        $object = fpbx_access_uuid(fpbx_access_param('uuid'));
    } elseif ($kind === 'cdr_media') {
        $app = 'xml_cdr';
        $t = fpbx_access_param('t');
        $action = ($t === 'bin') ? 'download' : 'play';
        $object = fpbx_access_uuid(fpbx_access_param('id'));
    } elseif ($kind === 'cdr_view') {
        $app = 'xml_cdr';
        $action = 'view';
        $object = fpbx_access_uuid(fpbx_access_param('id'));
    } elseif ($kind === 'cdr_export') {
        $app = 'xml_cdr';
        $action = 'export';
    } elseif ($kind === 'fax_file') {
        $a = fpbx_access_param('a');
        if ($a !== 'download' && $a !== 'download_link') {
            return;
        }
        $app = 'fax';
        $action = 'download';
        $object = fpbx_access_uuid(fpbx_access_param('fax_file_uuid'));
    } elseif ($kind === 'fax_preview') {
        if (fpbx_access_param('submit') !== 'preview') {
            return;
        }
        $app = 'fax';
        $action = 'download';
        $object = fpbx_access_uuid(fpbx_access_param('fax_instance_uuid'));
    } else {
        if (fpbx_access_param('download') === null) {
            return;
        }
        $app = 'fax';
        $action = 'download';
    }

    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return;
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return;
    }

    $username = null;
    if (isset($_SESSION['user']['username']) && is_string($_SESSION['user']['username'])) {
        if (preg_match('/^[A-Za-z0-9._@+-]{1,128}$/', $_SESSION['user']['username']) === 1) {
            $username = $_SESSION['user']['username'];
        }
    }

    $detail = $action.' '.$app;
    if ($object !== null) {
        $detail .= ' '.$object;
    }
    if (preg_match('/^(download|play|view|export) (fax|xml_cdr|voicemails)( [0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})?$/', $detail) !== 1) {
        return;
    }

    $dedupKey = hash('sha256', ($username ?? '').'|'.$ip.'|'.($object ?? '').'|'.$action.'|'.$app);
    if (fpbx_access_recent($dedupKey)) {
        return;
    }

    fpbx_access_queue($username, $ip, $detail);
}

function fpbx_access_param(string $name): ?string
{
    foreach (['_GET', '_POST'] as $source) {
        if (!isset($GLOBALS[$source][$name]) || !is_string($GLOBALS[$source][$name])) {
            continue;
        }
        return $GLOBALS[$source][$name];
    }
    return null;
}

function fpbx_access_uuid($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) !== 1) {
        return null;
    }
    return strtolower($value);
}

function fpbx_access_recent(string $key): bool
{
    $path = '/var/lib/fusionpbx-access/access-dedup.json';
    $fh = fopen($path, 'c+');
    if ($fh === false) {
        return false;
    }
    @chmod($path, 0600);
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return false;
    }
    $raw = stream_get_contents($fh);
    $data = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($data)) {
        $data = [];
    }
    $now = time();
    foreach ($data as $k => $ts) {
        if (!is_int($ts) || ($now - $ts) > 60) {
            unset($data[$k]);
        }
    }
    if (isset($data[$key])) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return true;
    }
    $data[$key] = $now;
    if (count($data) > 500) {
        $data = array_slice($data, -500, null, true);
    }
    $encoded = json_encode($data);
    if (is_string($encoded)) {
        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, $encoded);
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return false;
}

function fpbx_access_db(): ?PDO
{
    $raw = @file_get_contents('/etc/fusionpbx/config.conf');
    if (!is_string($raw)) {
        return null;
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
        return null;
    }
    try {
        return new PDO(
            'pgsql:host='.$host.';port='.$port.';dbname='.$name.';sslmode='.$sslmode,
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]
        );
    } catch (PDOException $exception) {
        return null;
    }
}

function fpbx_access_queue(?string $username, string $ip, string $detail): void
{
    $db = fpbx_access_db();
    if ($db === null) {
        return;
    }
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    try {
        $statement = $db->prepare(
            "insert into v_siem_queue (siem_queue_uuid, kind, username, source_ip, detail) ".
            "select :id, 'access', :username, :source_ip, :detail ".
            "where (select count(*) from v_siem_queue where kind = 'access') < 200"
        );
        $statement->bindValue(':id', $id);
        if ($username === null) {
            $statement->bindValue(':username', null, PDO::PARAM_NULL);
        } else {
            $statement->bindValue(':username', $username);
        }
        $statement->bindValue(':source_ip', $ip);
        $statement->bindValue(':detail', $detail);
        $statement->execute();
    } catch (PDOException $exception) {
        return;
    }
}

$fpbx_access_script = $_SERVER['SCRIPT_FILENAME'] ?? '';
if (!is_string($fpbx_access_script) || fpbx_access_script_kind($fpbx_access_script) === null) {
    return;
}
register_shutdown_function('fpbx_access_audit_run');
