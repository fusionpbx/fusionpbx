<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_audio_play')) { http_response_code(403); echo "access denied"; exit; }

	$id = $_GET['id'] ?? '';
	if (!pci_is_uuid($id)) { http_response_code(400); exit; }
	$database = database::new();
	$path = $database->select("select local_path from v_pbx_ci_calls where uuid = :id and domain_uuid = :d", ['id' => $id, 'd' => $_SESSION['domain_uuid']], 'column');
	if (empty($path)) { http_response_code(404); exit; }

	//only OUR copy, never anything outside the data root
	$real = realpath($path);
	if ($real === false || strpos($real, PCI_DATA_ROOT . '/') !== 0 || !is_file($real) || !is_readable($real)) { http_response_code(404); exit; }

	session_write_close();
	$size = filesize($real);
	$start = 0; $end = $size - 1; $status = 200;
	if (isset($_SERVER['HTTP_RANGE'])) {
		if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1] === '' && $m[2] === '')) {
			http_response_code(416); header("Content-Range: bytes */$size"); exit;
		}
		if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
		else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
		if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
		$status = 206;
	}
	http_response_code($status);
	header('Content-Type: audio/mpeg');
	header('Accept-Ranges: bytes');
	header('Cache-Control: private, no-store');
	header('X-Content-Type-Options: nosniff');
	if ($status === 206) header("Content-Range: bytes $start-$end/$size");
	header('Content-Length: ' . ($end - $start + 1));
	$fp = fopen($real, 'rb'); fseek($fp, $start);
	$left = $end - $start + 1;
	while ($left > 0 && !feof($fp)) { $chunk = fread($fp, min(65536, $left)); if ($chunk === false) break; echo $chunk; $left -= strlen($chunk); flush(); }
	fclose($fp);
