<?php

	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/siem_common.php";

	if (!siem_can_view()) {
		siem_deny();
	}

	$language = new text;
	$text = $language->get();

	$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
	if ($action !== '') {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'] ?? 'Invalid token', 'negative');
			header('Location: siem.php');
			exit;
		}
		if (!siem_can_edit()) {
			message::add($text['message-denied'], 'negative');
			header('Location: siem.php');
			exit;
		}
		if ($action === 'retention') {
			$period = is_string($_POST['rotate_period'] ?? null) ? $_POST['rotate_period'] : '';
			$count = siem_range($_POST['rotate_count'] ?? '', 1, 52, 0);
			$compress = siem_bool($_POST['rotate_compress'] ?? '');
			if (!in_array($period, ['daily', 'weekly', 'monthly'], true) || $count < 1) {
				message::add($text['message-invalid'], 'negative');
				header('Location: siem.php');
				exit;
			}
			$saved = $database->execute(
				"update v_siem_status set rotate_period = :rotate_period, rotate_count = :rotate_count, rotate_compress = :rotate_compress::boolean",
				[
					'rotate_period' => $period,
					'rotate_count' => $count,
					'rotate_compress' => $compress ? 'true' : 'false',
				]
			);
			if ($saved === false) {
				message::add($text['message-invalid'], 'negative');
				header('Location: siem.php');
				exit;
			}
			$audit = siem_audit('update', 'retention '.$period.' '.$count.($compress ? ' compress' : ' plain'));
			message::add($text['message-retention']);
			if ($audit === 'fail') {
				message::add($text['message-audit-failed'], 'negative');
			}
			header('Location: siem.php');
			exit;
		}
		if ($action === 'alerts' || $action === 'alert_test') {
			$download = [
				'enabled' => siem_bool($_POST['download_enabled'] ?? ''),
				'count' => siem_alert_number($_POST['download_count'] ?? '', 1, 1000),
				'window' => siem_alert_number($_POST['download_window'] ?? '', 60, 3600),
				'quiet' => siem_alert_number($_POST['download_quiet'] ?? '', 0, 86400),
			];
			$view = [
				'enabled' => siem_bool($_POST['view_enabled'] ?? ''),
				'count' => siem_alert_number($_POST['view_count'] ?? '', 1, 1000),
				'window' => siem_alert_number($_POST['view_window'] ?? '', 60, 3600),
				'quiet' => siem_alert_number($_POST['view_quiet'] ?? '', 0, 86400),
			];
			$export = [
				'enabled' => siem_bool($_POST['export_enabled'] ?? ''),
				'count' => siem_alert_number($_POST['export_count'] ?? '', 1, 1000),
				'window' => siem_alert_number($_POST['export_window'] ?? '', 60, 3600),
				'quiet' => siem_alert_number($_POST['export_quiet'] ?? '', 0, 86400),
			];
			$call = [
				'enabled' => siem_bool($_POST['call_enabled'] ?? ''),
				'rate' => siem_alert_number($_POST['call_rate'] ?? '', 1, 500),
				'window' => siem_alert_number($_POST['call_window'] ?? '', 1, 60),
				'quiet' => siem_alert_number($_POST['call_quiet'] ?? '', 0, 86400),
			];
			$call_count = [
				'enabled' => siem_bool($_POST['call_count_enabled'] ?? ''),
				'count' => siem_alert_number($_POST['call_count'] ?? '', 1, 100000),
				'minutes' => siem_alert_number($_POST['call_count_minutes'] ?? '', 1, 60),
				'quiet' => siem_alert_number($_POST['call_count_quiet'] ?? '', 0, 86400),
			];
			$email_on = siem_bool($_POST['email_enabled'] ?? '');
			$telegram_on = siem_bool($_POST['telegram_enabled'] ?? '');
			$email_to = siem_email_list(is_string($_POST['email_to'] ?? null) ? $_POST['email_to'] : '');
			$chat = is_string($_POST['telegram_chat'] ?? null) ? trim($_POST['telegram_chat']) : '';
			$token_posted = is_string($_POST['telegram_token'] ?? null) ? trim($_POST['telegram_token']) : '';
			$stored = $database->select(
				"select (telegram_token is not null and telegram_token <> '') as telegram_token_set from v_siem_status limit 1",
				null,
				'row'
			);
			$token_set = siem_is_true($stored['telegram_token_set'] ?? false);
			$valid = $download['count'] !== null && $download['window'] !== null && $download['quiet'] !== null
				&& $view['count'] !== null && $view['window'] !== null && $view['quiet'] !== null
				&& $export['count'] !== null && $export['window'] !== null && $export['quiet'] !== null
				&& $call['rate'] !== null && $call['window'] !== null && $call['quiet'] !== null
				&& $call_count['count'] !== null && $call_count['minutes'] !== null && $call_count['quiet'] !== null
				&& $email_to !== null
				&& (!$email_on || $email_to !== '')
				&& ($chat === '' || preg_match('/^-?[0-9]{1,20}$/', $chat) === 1)
				&& (!$telegram_on || ($chat !== '' && ($token_posted !== '' || $token_set)))
				&& ($token_posted === '' || preg_match('/^[0-9]{6,16}:[A-Za-z0-9_-]{30,64}$/', $token_posted) === 1);
			if (!$valid) {
				message::add($text['message-invalid'], 'negative');
				header('Location: siem.php');
				exit;
			}
			if ($action === 'alert_test') {
				if (!$email_on && !$telegram_on) {
					message::add($text['message-invalid'], 'negative');
					header('Location: siem.php');
					exit;
				}
				$queued = $database->execute(
					"insert into v_siem_notify (siem_notify_uuid, alert_name, subject, body) ".
					"values (:siem_notify_uuid, 'test', 'test', 'test message')",
					['siem_notify_uuid' => uuid()]
				);
				if ($queued === false) {
					message::add($text['message-invalid'], 'negative');
				} else {
					message::add($text['message-alert-test']);
				}
				$audit = siem_audit('update', 'alerts test');
				if ($audit === 'fail') {
					message::add($text['message-audit-failed'], 'negative');
				}
				header('Location: siem.php');
				exit;
			}
			$parameters = [
				'download_enabled' => $download['enabled'] ? 'true' : 'false',
				'download_count' => $download['count'],
				'download_window' => $download['window'],
				'download_quiet' => $download['quiet'],
				'view_enabled' => $view['enabled'] ? 'true' : 'false',
				'view_count' => $view['count'],
				'view_window' => $view['window'],
				'view_quiet' => $view['quiet'],
				'export_enabled' => $export['enabled'] ? 'true' : 'false',
				'export_count' => $export['count'],
				'export_window' => $export['window'],
				'export_quiet' => $export['quiet'],
				'call_enabled' => $call['enabled'] ? 'true' : 'false',
				'call_rate' => $call['rate'],
				'call_window' => $call['window'],
				'call_quiet' => $call['quiet'],
				'call_count_enabled' => $call_count['enabled'] ? 'true' : 'false',
				'call_count' => $call_count['count'],
				'call_count_minutes' => $call_count['minutes'],
				'call_count_quiet' => $call_count['quiet'],
				'email_enabled' => $email_on ? 'true' : 'false',
				'email_to' => $email_to === '' ? null : $email_to,
				'telegram_enabled' => $telegram_on ? 'true' : 'false',
				'telegram_chat' => $chat === '' ? null : $chat,
			];
			$sql = "update v_siem_status set download_enabled = :download_enabled::boolean, download_count = :download_count, ";
			$sql .= "download_window = :download_window, download_quiet = :download_quiet, ";
			$sql .= "view_enabled = :view_enabled::boolean, view_count = :view_count, view_window = :view_window, view_quiet = :view_quiet, ";
			$sql .= "export_enabled = :export_enabled::boolean, export_count = :export_count, export_window = :export_window, export_quiet = :export_quiet, ";
			$sql .= "call_enabled = :call_enabled::boolean, call_rate = :call_rate, call_window = :call_window, call_quiet = :call_quiet, ";
			$sql .= "call_count_enabled = :call_count_enabled::boolean, call_count = :call_count, call_count_minutes = :call_count_minutes, call_count_quiet = :call_count_quiet, ";
			$sql .= "email_enabled = :email_enabled::boolean, email_to = :email_to, telegram_enabled = :telegram_enabled::boolean, telegram_chat = :telegram_chat";
			if ($token_posted !== '') {
				$sql .= ", telegram_token = :telegram_token";
				$parameters['telegram_token'] = $token_posted;
			}
			$saved = $database->execute($sql, $parameters);
			if ($saved === false) {
				message::add($text['message-invalid'], 'negative');
				header('Location: siem.php');
				exit;
			}
			$flags = ($download['enabled'] ? '1' : '0').($view['enabled'] ? '1' : '0').($export['enabled'] ? '1' : '0').($call['enabled'] ? '1' : '0').($call_count['enabled'] ? '1' : '0');
			$detail = siem_alert_audit_detail($flags, $download, $view, $export, $call, $call_count, $email_on, $telegram_on);
			$audit = siem_queue('config', null, $detail, $_SESSION['username'] ?? 'unknown', $_SERVER['REMOTE_ADDR'] ?? null);
			message::add($text['message-alerts']);
			if ($audit === 'fail') {
				message::add($text['message-audit-failed'], 'negative');
			}
			header('Location: siem.php');
			exit;
		}
		$log_uuid = is_string($_POST['siem_log_uuid'] ?? null) ? $_POST['siem_log_uuid'] : '';
		if (!is_uuid($log_uuid)) {
			message::add($text['message-invalid'], 'negative');
			header('Location: siem.php');
			exit;
		}
		$sql = "select siem_log_uuid, siem_log_name, siem_log_enabled, syslog_host, syslog_port ";
		$sql .= "from v_siem_logs where siem_log_uuid = :siem_log_uuid";
		$row = $database->select($sql, ['siem_log_uuid' => $log_uuid], 'row');
		if (empty($row['siem_log_uuid']) || !siem_valid_name($row['siem_log_name'])) {
			message::add($text['message-invalid'], 'negative');
			header('Location: siem.php');
			exit;
		}
		if ($action === 'test') {
			$status = siem_queue('test', $row['siem_log_name'], 'test');
			if ($status === 'fail') {
				message::add($text['message-invalid'], 'negative');
			} else {
				message::add($text['message-test-ok']);
			}
		} else {
			message::add($text['message-invalid'], 'negative');
		}
		header('Location: siem.php');
		exit;
	}

	$logs = $database->select("select * from v_siem_logs order by siem_log_name", null, 'all');
	if (!is_array($logs)) {
		$logs = [];
	}
	$status = $database->select(
		"select last_run_at, last_event_at, rotate_period, rotate_count, rotate_compress, log_bytes, log_archives, ".
		"download_enabled, download_count, download_window, download_quiet, ".
		"view_enabled, view_count, view_window, view_quiet, ".
		"export_enabled, export_count, export_window, export_quiet, ".
		"call_enabled, call_rate, call_window, call_quiet, ".
		"call_count_enabled, call_count, call_count_minutes, call_count_quiet, ".
		"email_enabled, email_to, telegram_enabled, telegram_chat, notify_failure_count, ".
		"(telegram_token is not null and telegram_token <> '') as telegram_token_set ".
		"from v_siem_status limit 1",
		null,
		'row'
	);
	if (!is_array($status)) {
		$status = [];
	}

	require_once "resources/header.php";
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

	echo "<style>\n";
	echo ".siem-num { width: 7em; max-width: 7em; }\n";
	echo ".siem-wide { width: 100%; max-width: 36em; box-sizing: border-box; }\n";
	echo ".siem-token { width: 22em; max-width: 100%; box-sizing: border-box; }\n";
	echo ".siem-field { display: inline-block; margin: 4px 18px 4px 0; white-space: nowrap; }\n";
	echo ".siem-desc { display: block; margin-top: 6px; }\n";
	echo ".siem-section { margin: 18px 0 8px 0; }\n";
	echo ".siem-actions { margin: 12px 0 4px 0; }\n";
	echo ".siem-actions form { display: inline-block; margin-right: 8px; }\n";
	echo "</style>\n";
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".escape($text['title-siem'])."</b></div>\n";
	echo "	<div class='actions'>\n";
	if (siem_can_edit()) {
		echo "		<a class='btn' href='siem_edit.php'>".escape($text['button-add'])."</a>\n";
	}
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo "<p>".escape($text['description-utc'])."</p>\n";
	echo "<table class='list' width='100%'>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape('Last exporter run')."</td><td class='vtable no-link'>".escape($status['last_run_at'] ?? 'none')." UTC</td></tr>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape('Newest local event')."</td><td class='vtable no-link'>".escape($status['last_event_at'] ?? 'none')." UTC</td></tr>\n";
	$log_bytes = (int) ($status['log_bytes'] ?? 0);
	if ($log_bytes >= 1048576) {
		$log_size = round($log_bytes / 1048576, 1).' MB';
	} elseif ($log_bytes >= 1024) {
		$log_size = round($log_bytes / 1024, 1).' KB';
	} else {
		$log_size = $log_bytes.' B';
	}
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-current-size'])."</td><td class='vtable no-link'>".escape($log_size)."</td></tr>\n";
	$archives = json_decode((string) ($status['log_archives'] ?? ''), true);
	if (is_array($archives)) {
		foreach ($archives as $archive) {
			if (!is_array($archive)) {
				continue;
			}
			$archive_name = $archive['name'] ?? '';
			$archive_bytes = $archive['bytes'] ?? null;
			if (!is_string($archive_name) || preg_match('/^access\\.jsonl\\.[0-9]+(\\.gz)?$/', $archive_name) !== 1) {
				continue;
			}
			if (!is_int($archive_bytes) && !(is_string($archive_bytes) && preg_match('/^[0-9]+$/', $archive_bytes) === 1)) {
				continue;
			}
			echo "<tr><td class='vncell no-link' width='30%'>".escape($archive_name)."</td><td class='vtable no-link'>".escape((string) $archive_bytes)." bytes</td></tr>\n";
		}
	}
	echo "</table>\n";
	echo "<br />\n";
	$rotate_period = in_array(($status['rotate_period'] ?? ''), ['daily', 'weekly', 'monthly'], true) ? $status['rotate_period'] : 'weekly';
	$rotate_count = (int) ($status['rotate_count'] ?? 8);
	if ($rotate_count < 1 || $rotate_count > 52) {
		$rotate_count = 8;
	}
	$rotate_compress = siem_is_true($status['rotate_compress'] ?? true);
	echo "<form method='post'>\n";
	echo "<table class='list' width='100%'>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-rotate-period'])."</td><td class='vtable no-link'>\n";
	if (siem_can_edit()) {
		echo "	<select class='formfld' name='rotate_period'>\n";
		foreach (['daily', 'weekly', 'monthly'] as $period) {
			$selected = $rotate_period === $period ? " selected='selected'" : '';
			echo "		<option value='".escape($period)."'".$selected.">".escape($text['option-'.$period])."</option>\n";
		}
		echo "	</select>\n";
	} else {
		echo "	".escape($text['option-'.$rotate_period])."\n";
	}
	echo "	<br />".escape($text['description-rotate-period'])."\n";
	echo "</td></tr>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-rotate-count'])."</td><td class='vtable no-link'>\n";
	if (siem_can_edit()) {
		echo "	<input class='formfld' type='text' name='rotate_count' maxlength='2' value='".escape((string) $rotate_count)."'>\n";
	} else {
		echo "	".escape((string) $rotate_count)."\n";
	}
	echo "	<br />".escape($text['description-rotate-count'])."\n";
	echo "</td></tr>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-rotate-compress'])."</td><td class='vtable no-link'>\n";
	if (siem_can_edit()) {
		$checked = $rotate_compress ? "checked='checked'" : '';
		echo "	<input type='checkbox' name='rotate_compress' value='true' ".$checked.">\n";
	} else {
		echo "	".escape($rotate_compress ? 'true' : 'false')."\n";
	}
	echo "	<br />".escape($text['description-rotate-compress'])."\n";
	echo "</td></tr>\n";
	echo "</table>\n";
	echo "<p>".escape($text['description-copytruncate'])."</p>\n";
	if (siem_can_edit()) {
		echo "<input type='hidden' name='action' value='retention'>\n";
		echo "<input type='hidden' name='".escape($token['name'])."' value='".escape($token['hash'])."'>\n";
		echo "<input type='submit' class='btn' value='".escape($text['button-save'])."'>\n";
	}
	echo "</form>\n";
	echo "<br />\n";

	echo "<table class='list'>\n";
	echo "<tr class='list-header'>\n";
	echo "	<th>".escape($text['label-name'])."</th>\n";
	echo "	<th>".escape($text['label-events'])."</th>\n";
	echo "	<th>".escape($text['label-filter'])."</th>\n";
	echo "	<th>".escape($text['label-syslog'])."</th>\n";
	echo "	<th>".escape('Last delivery')."</th>\n";
	echo "	<th>".escape('Failures')."</th>\n";
	echo "	<th>".escape($text['label-enabled'])."</th>\n";
	echo "	<th class='action-button'>&nbsp;</th>\n";
	echo "</tr>\n";

	foreach ($logs as $row) {
		if (!siem_valid_name($row['siem_log_name'] ?? '')) {
			continue;
		}
		$events = [];
		if (siem_is_true($row['include_auth'] ?? false)) { $events[] = 'auth'; }
		if (siem_is_true($row['include_change'] ?? false)) { $events[] = 'changes'; }
		if (siem_is_true($row['include_password_age'] ?? false)) { $events[] = 'password age'; }
		if (siem_is_true($row['include_access_alerts'] ?? false)) { $events[] = 'access alerts'; }
		$syslog = 'off';
		if (siem_is_true($row['syslog_enabled'] ?? false) && siem_valid_host((string) ($row['syslog_host'] ?? ''))) {
			$syslog = $row['syslog_host'].':'.$row['syslog_port'].' ('.siem_host_label($row['syslog_host']).')';
		}
		$enabled = siem_is_true($row['siem_log_enabled'] ?? false);
		echo "<tr class='list-row'>\n";
		echo "	<td><a href='siem_edit.php?id=".urlencode($row['siem_log_uuid'])."'>".escape($row['siem_log_name'])."</a></td>\n";
		echo "	<td>".escape(implode(', ', $events))."</td>\n";
		echo "	<td>".escape($row['result_filter'] === 'failures' ? $text['option-failures'] : $text['option-all'])."</td>\n";
		echo "	<td>".escape($syslog)."</td>\n";
		echo "	<td>".escape($row['syslog_last_success'] ?? 'none')."</td>\n";
		echo "	<td>".escape((string) ($row['syslog_failure_count'] ?? '0'))."</td>\n";
		echo "	<td>".escape($enabled ? 'true' : 'false')."</td>\n";
		echo "	<td class='action-button'>\n";
		if (siem_can_edit()) {
			echo "		<form method='post' style='display:inline'>\n";
			echo "			<input type='hidden' name='action' value='test'>\n";
			echo "			<input type='hidden' name='siem_log_uuid' value='".escape($row['siem_log_uuid'])."'>\n";
			echo "			<input type='hidden' name='".escape($token['name'])."' value='".escape($token['hash'])."'>\n";
			echo "			<input type='submit' class='btn' value='".escape($text['button-test'])."'>\n";
			echo "		</form>\n";
		}
		echo "	</td>\n";
		echo "</tr>\n";
	}
	echo "</table>\n";
	echo "<br />\n";
	echo "<div class='siem-section'><b>".escape($text['title-alerts'])."</b></div>\n";
	echo "<p>".escape($text['description-alerts'])."</p>\n";
	echo "<form method='post'>\n";
	echo "<table class='list' width='100%'>\n";
	$alert_rows = [
		['download', $text['label-downloads'], $text['description-downloads'], 'count', 1, 1000, 60, 3600],
		['view', $text['label-views'], $text['description-views'], 'count', 1, 1000, 60, 3600],
		['export', $text['label-exports'], $text['description-exports'], 'count', 1, 1000, 60, 3600],
		['call', $text['label-call-volume'], $text['description-call-volume'], 'rate', 1, 500, 1, 60],
	];
	foreach ($alert_rows as $alert_row) {
		[$prefix, $label, $description, $amount_key, $amount_min, $amount_max, $window_min, $window_max] = $alert_row;
		$enabled = siem_is_true($status[$prefix.'_enabled'] ?? false);
		$amount = (int) ($status[$prefix.'_'.$amount_key] ?? 0);
		$window = (int) ($status[$prefix.'_window'] ?? 0);
		$quiet = (int) ($status[$prefix.'_quiet'] ?? 0);
		echo "<tr><td class='vncell no-link' width='30%'>".escape($label)."</td><td class='vtable no-link'>\n";
		if (siem_can_edit()) {
			echo "	<label><input type='checkbox' name='".$prefix."_enabled' value='true'".($enabled ? " checked='checked'" : '')."> ".escape($text['label-enabled'])."</label><br />\n";
			echo "	<span class='siem-field'>".escape($amount_key === 'rate' ? $text['label-rate'] : $text['label-count'])." ";
			echo "<input class='formfld siem-num' type='text' name='".$prefix."_".$amount_key."' maxlength='4' value='".escape((string) $amount)."'></span>\n";
			echo "	<span class='siem-field'>".escape($text['label-window'])." ";
			echo "<input class='formfld siem-num' type='text' name='".$prefix."_window' maxlength='5' value='".escape((string) $window)."'></span>\n";
			echo "	<span class='siem-field'>".escape($text['label-quiet'])." ";
			echo "<input class='formfld siem-num' type='text' name='".$prefix."_quiet' maxlength='5' value='".escape((string) $quiet)."'></span>\n";
		} else {
			echo "	".escape($enabled ? 'true' : 'false')." ".escape((string) $amount)." / ".escape((string) $window)." / ".escape((string) $quiet)."<br />\n";
		}
		echo "	<span class='siem-desc'>".escape($description)."</span>\n";
		echo "</td></tr>\n";
	}
	$count_enabled = siem_is_true($status['call_count_enabled'] ?? false);
	$count_amount = (int) ($status['call_count'] ?? 100);
	$count_minutes = (int) ($status['call_count_minutes'] ?? 10);
	$count_quiet = (int) ($status['call_count_quiet'] ?? 600);
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-call-count'])."</td><td class='vtable no-link'>\n";
	if (siem_can_edit()) {
		echo "	<label><input type='checkbox' name='call_count_enabled' value='true'".($count_enabled ? " checked='checked'" : '')."> ".escape($text['label-enabled'])."</label><br />\n";
		echo "	<span class='siem-field'>".escape($text['label-count'])." ";
		echo "<input class='formfld siem-num' type='text' name='call_count' maxlength='6' value='".escape((string) $count_amount)."'></span>\n";
		echo "	<span class='siem-field'>".escape($text['label-minutes'])." ";
		echo "<input class='formfld siem-num' type='text' name='call_count_minutes' maxlength='2' value='".escape((string) $count_minutes)."'></span>\n";
		echo "	<span class='siem-field'>".escape($text['label-quiet'])." ";
		echo "<input class='formfld siem-num' type='text' name='call_count_quiet' maxlength='5' value='".escape((string) $count_quiet)."'></span>\n";
	} else {
		echo "	".escape($count_enabled ? 'true' : 'false')." ".escape((string) $count_amount)." / ".escape((string) $count_minutes)." / ".escape((string) $count_quiet)."<br />\n";
	}
	echo "	<span class='siem-desc'>".escape($text['description-call-count'])."</span>\n";
	echo "</td></tr>\n";
	$email_on = siem_is_true($status['email_enabled'] ?? false);
	$telegram_on = siem_is_true($status['telegram_enabled'] ?? false);
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-email'])."</td><td class='vtable no-link'>\n";
	if (siem_can_edit()) {
		echo "	<label><input type='checkbox' name='email_enabled' value='true'".($email_on ? " checked='checked'" : '')."> ".escape($text['label-enabled'])."</label><br />\n";
		echo "	<input class='formfld siem-wide' type='text' name='email_to' maxlength='1300' value=\"".escape((string) ($status['email_to'] ?? ''))."\"><br />\n";
	} else {
		echo "	".escape($email_on ? 'true' : 'false')." ".escape((string) ($status['email_to'] ?? ''))."<br />\n";
	}
	echo "	<span class='siem-desc'>".escape($text['description-email'])."</span>\n";
	echo "</td></tr>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-telegram'])."</td><td class='vtable no-link'>\n";
	if (siem_can_edit()) {
		echo "	<label><input type='checkbox' name='telegram_enabled' value='true'".($telegram_on ? " checked='checked'" : '')."> ".escape($text['label-enabled'])."</label><br />\n";
		echo "	<span class='siem-field'>".escape($text['label-chat'])." <input class='formfld siem-num' type='text' name='telegram_chat' maxlength='21' value=\"".escape((string) ($status['telegram_chat'] ?? ''))."\"></span>\n";
		echo "	<span class='siem-field'>".escape($text['label-token'])." <input class='formfld siem-token' type='password' name='telegram_token' maxlength='81' value='' autocomplete='new-password'></span><br />\n";
		if (siem_is_true($status['telegram_token_set'] ?? false)) {
			echo "	".escape($text['label-token-set'])."<br />\n";
		}
	} else {
		echo "	".escape($telegram_on ? 'true' : 'false')." ".escape((string) ($status['telegram_chat'] ?? ''))."<br />\n";
	}
	echo "	<span class='siem-desc'>".escape($text['description-telegram'])."</span>\n";
	echo "</td></tr>\n";
	echo "<tr><td class='vncell no-link' width='30%'>".escape($text['label-notify-failures'])."</td><td class='vtable no-link'>".escape((string) ($status['notify_failure_count'] ?? '0'))."</td></tr>\n";
	echo "</table>\n";
	echo "<div class='siem-actions'>\n";
	if (siem_can_edit()) {
		echo "<input type='hidden' name='action' value='alerts'>\n";
		echo "<input type='hidden' name='".escape($token['name'])."' value='".escape($token['hash'])."'>\n";
		echo "<input type='submit' class='btn' value='".escape($text['button-save'])."'>\n";
		echo "</form>\n";
		echo "<form method='post' style='display:inline'>\n";
		echo "<input type='hidden' name='action' value='alert_test'>\n";
		echo "<input type='hidden' name='".escape($token['name'])."' value='".escape($token['hash'])."'>\n";
		foreach (['download', 'view', 'export', 'call'] as $prefix) {
			$amount_key = $prefix === 'call' ? 'rate' : 'count';
			echo "<input type='hidden' name='".$prefix."_enabled' value='".(siem_is_true($status[$prefix.'_enabled'] ?? false) ? 'true' : '')."'>\n";
			echo "<input type='hidden' name='".$prefix."_".$amount_key."' value='".escape((string) ($status[$prefix.'_'.$amount_key] ?? ''))."'>\n";
			echo "<input type='hidden' name='".$prefix."_window' value='".escape((string) ($status[$prefix.'_window'] ?? ''))."'>\n";
			echo "<input type='hidden' name='".$prefix."_quiet' value='".escape((string) ($status[$prefix.'_quiet'] ?? ''))."'>\n";
		}
		echo "<input type='hidden' name='call_count_enabled' value='".(siem_is_true($status['call_count_enabled'] ?? false) ? 'true' : '')."'>\n";
		echo "<input type='hidden' name='call_count' value='".escape((string) ($status['call_count'] ?? ''))."'>\n";
		echo "<input type='hidden' name='call_count_minutes' value='".escape((string) ($status['call_count_minutes'] ?? ''))."'>\n";
		echo "<input type='hidden' name='call_count_quiet' value='".escape((string) ($status['call_count_quiet'] ?? ''))."'>\n";
		echo "<input type='hidden' name='email_enabled' value='".($email_on ? 'true' : '')."'>\n";
		echo "<input type='hidden' name='email_to' value=\"".escape((string) ($status['email_to'] ?? ''))."\">\n";
		echo "<input type='hidden' name='telegram_enabled' value='".($telegram_on ? 'true' : '')."'>\n";
		echo "<input type='hidden' name='telegram_chat' value=\"".escape((string) ($status['telegram_chat'] ?? ''))."\">\n";
		echo "<input type='submit' class='btn' value='".escape($text['button-alert-test'])."'>\n";
	}
	echo "</form>\n";
	echo "</div>\n";
	echo "<br />\n";
	echo "<p>".escape($text['description-fields-sent'])."</p>\n";
	echo "<p>".escape($text['description-fields-never'])."</p>\n";
	echo "<p>".escape($text['description-failures'])."</p>\n";

	require_once "resources/footer.php";

?>
