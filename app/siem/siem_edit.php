<?php

	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/siem_common.php";

	if (!siem_can_view()) {
		siem_deny();
	}

	$language = new text;
	$text = $language->get();

	$log_uuid = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
	if (!empty($_POST['siem_log_uuid']) && is_string($_POST['siem_log_uuid'])) {
		$log_uuid = $_POST['siem_log_uuid'];
	}
	$is_add = !is_uuid($log_uuid);
	$row = [
		'siem_log_name' => '',
		'siem_log_enabled' => true,
		'include_auth' => true,
		'include_change' => true,
		'include_password_age' => false,
		'include_access_alerts' => false,
		'result_filter' => 'all',
		'skip_apps' => 'email_queue,fax_queue',
		'password_age_username' => '',
		'password_age_days' => 180,
		'password_age_repeat_days' => 7,
		'syslog_enabled' => false,
		'syslog_host' => '',
		'syslog_port' => 514,
	];

	if (!$is_add) {
		$existing = $database->select(
			"select * from v_siem_logs where siem_log_uuid = :siem_log_uuid",
			['siem_log_uuid' => $log_uuid],
			'row'
		);
		if (empty($existing['siem_log_uuid'])) {
			message::add($text['message-invalid'], 'negative');
			header('Location: siem.php');
			exit;
		}
		$row = $existing;
	}

	if (!empty($_POST['action'])) {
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

		$name = is_string($_POST['siem_log_name'] ?? null) ? $_POST['siem_log_name'] : '';
		$include_auth = siem_bool($_POST['include_auth'] ?? '');
		$include_change = siem_bool($_POST['include_change'] ?? '');
		$include_password_age = siem_bool($_POST['include_password_age'] ?? '');
		$include_access_alerts = siem_bool($_POST['include_access_alerts'] ?? '');
		$result_filter = ($_POST['result_filter'] ?? '') === 'failures' ? 'failures' : 'all';
		$groups = siem_app_groups();
		$skip_apps = siem_skip_from_checks(
			$_POST['include_apps'] ?? [],
			$groups['apps'],
			$groups['provisioning'],
			siem_bool($_POST['include_provisioning'] ?? '')
		);
		$accounts = siem_accounts_from_checks($_POST['watch_accounts'] ?? [], siem_account_catalog($row['password_age_username'] ?? ''));
		$days = siem_range($_POST['password_age_days'] ?? '', 1, 3650, 0);
		$repeat = siem_range($_POST['password_age_repeat_days'] ?? '', 1, 365, 0);
		$enabled = siem_bool($_POST['siem_log_enabled'] ?? '');
		$syslog_enabled = siem_bool($_POST['syslog_enabled'] ?? '');
		$host = is_string($_POST['syslog_host'] ?? null) ? trim($_POST['syslog_host']) : '';
		$port = is_string($_POST['syslog_port'] ?? null) ? $_POST['syslog_port'] : '';

		$valid = siem_valid_name($name)
			&& ($include_auth || $include_change || $include_password_age || $include_access_alerts)
			&& $skip_apps !== null
			&& $days > 0
			&& $repeat > 0;
		if ($accounts === null || ($include_password_age && $accounts === '')) {
			$valid = false;
		}
		if ($syslog_enabled && (!siem_valid_host($host) || !siem_valid_port($port))) {
			$valid = false;
		}
		if (!$syslog_enabled && $host !== '' && !siem_valid_host($host)) {
			$valid = false;
		}
		if (!$syslog_enabled && $port !== '' && !siem_valid_port($port)) {
			$valid = false;
		}
		if (!$valid) {
			message::add($text['message-invalid'], 'negative');
			header('Location: siem.php');
			exit;
		}

		$parameters = [
			'siem_log_name' => $name,
			'siem_log_enabled' => $enabled ? 'true' : 'false',
			'include_auth' => $include_auth ? 'true' : 'false',
			'include_change' => $include_change ? 'true' : 'false',
			'include_password_age' => $include_password_age ? 'true' : 'false',
			'include_access_alerts' => $include_access_alerts ? 'true' : 'false',
			'result_filter' => $result_filter,
			'skip_apps' => $skip_apps,
			'password_age_username' => $accounts === '' ? null : $accounts,
			'password_age_days' => $days,
			'password_age_repeat_days' => $repeat,
			'syslog_enabled' => $syslog_enabled ? 'true' : 'false',
			'syslog_host' => $host === '' ? null : $host,
			'syslog_port' => ($port === '' ? null : (int) $port),
		];

		if ($is_add) {
			$count = $database->select("select count(*) as total from v_siem_logs", null, 'row');
			if ((int) ($count['total'] ?? 0) >= 10) {
				message::add($text['message-limit'], 'negative');
				header('Location: siem.php');
				exit;
			}
			$log_uuid = uuid();
			$parameters['siem_log_uuid'] = $log_uuid;
			$sql = "insert into v_siem_logs (siem_log_uuid, siem_log_name, siem_log_enabled, include_auth, include_change, ";
			$sql .= "include_password_age, include_access_alerts, result_filter, skip_apps, password_age_username, password_age_days, ";
			$sql .= "password_age_repeat_days, syslog_enabled, syslog_host, syslog_port, syslog_failure_count, insert_date) ";
			$sql .= "values (:siem_log_uuid, :siem_log_name, :siem_log_enabled::boolean, :include_auth::boolean, :include_change::boolean, ";
			$sql .= ":include_password_age::boolean, :include_access_alerts::boolean, :result_filter, :skip_apps, :password_age_username, :password_age_days, ";
			$sql .= ":password_age_repeat_days, :syslog_enabled::boolean, :syslog_host, :syslog_port, 0, now())";
			$audit_action = 'create';
		} else {
			$parameters['siem_log_uuid'] = $log_uuid;
			$sql = "update v_siem_logs set siem_log_name = :siem_log_name, siem_log_enabled = :siem_log_enabled::boolean, ";
			$sql .= "include_auth = :include_auth::boolean, include_change = :include_change::boolean, include_password_age = :include_password_age::boolean, ";
			$sql .= "include_access_alerts = :include_access_alerts::boolean, ";
			$sql .= "result_filter = :result_filter, skip_apps = :skip_apps, password_age_username = :password_age_username, ";
			$sql .= "password_age_days = :password_age_days, password_age_repeat_days = :password_age_repeat_days, ";
			$sql .= "syslog_enabled = :syslog_enabled::boolean, syslog_host = :syslog_host, syslog_port = :syslog_port, update_date = now() ";
			$sql .= "where siem_log_uuid = :siem_log_uuid";
			$audit_action = 'update';
		}
		$saved = $database->execute($sql, $parameters);
		if ($saved === false) {
			message::add($text['message-invalid'], 'negative');
			header('Location: siem.php');
			exit;
		}
		$audit = siem_audit($audit_action, $name, $syslog_enabled ? $host : '', $syslog_enabled ? (string) (int) $port : '');
		message::add($text['message-saved']);
		if ($audit === 'fail') {
			message::add($text['message-audit-failed'], 'negative');
		}
		header('Location: siem.php');
		exit;
	}

	$checked = function ($value) {
		return ($value === true || $value === 't' || $value === 'true' || $value === 1 || $value === '1') ? "checked='checked'" : '';
	};

	require_once "resources/header.php";
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

	echo "<form method='post' name='frm' id='frm'>\n";
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".escape($text['title-siem_log'])."</b></div>\n";
	echo "	<div class='actions'>\n";
	echo "		<a class='btn' href='siem.php'>".escape($text['button-back'])."</a>\n";
	if (siem_can_edit()) {
		echo "		<input type='submit' class='btn' value='".escape($text['button-save'])."'>\n";
	}
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
	echo "<tr>\n";
	echo "	<td width='30%' class='vncellreq'>".escape($text['label-name'])."</td>\n";
	echo "	<td class='vtable'><input class='formfld' type='text' name='siem_log_name' maxlength='32' value=\"".escape($row['siem_log_name'])."\"></td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-enabled'])."</td>\n";
	echo "	<td class='vtable'><input type='checkbox' name='siem_log_enabled' value='true' ".$checked($row['siem_log_enabled'])."></td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-events'])."</td>\n";
	echo "	<td class='vtable'>\n";
	echo "		<label><input type='checkbox' name='include_auth' value='true' ".$checked($row['include_auth'])."> ".escape($text['label-event-auth'])."</label><br />\n";
	echo "		".escape($text['description-event-auth'])."<br /><br />\n";
	echo "		<label><input type='checkbox' name='include_change' value='true' ".$checked($row['include_change'])."> ".escape($text['label-event-change'])."</label><br />\n";
	echo "		".escape($text['description-event-change'])."<br /><br />\n";
	echo "		<label><input type='checkbox' name='include_password_age' value='true' ".$checked($row['include_password_age'])."> ".escape($text['label-event-password'])."</label><br />\n";
	echo "		".escape($text['description-event-password'])."<br /><br />\n";
	echo "		<label><input type='checkbox' name='include_access_alerts' value='true' ".$checked($row['include_access_alerts'] ?? false)."> ".escape($text['label-event-access'])."</label><br />\n";
	echo "		".escape($text['description-event-access'])."\n";
	echo "	</td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-filter'])."</td>\n";
	echo "	<td class='vtable'>\n";
	echo "		<select class='formfld' name='result_filter'>\n";
	echo "			<option value='all'".($row['result_filter'] === 'failures' ? '' : " selected='selected'").">".escape($text['option-all'])."</option>\n";
	echo "			<option value='failures'".($row['result_filter'] === 'failures' ? " selected='selected'" : '').">".escape($text['option-failures'])."</option>\n";
	echo "		</select><br />\n";
	echo "		".escape($text['description-failures'])."\n";
	echo "	</td>\n";
	echo "</tr>\n";
	$groups = siem_app_groups();
	$catalog = $groups['apps'];
	$provisioning = $groups['provisioning'];
	$skipped = [];
	foreach (explode(',', (string) ($row['skip_apps'] ?? '')) as $part) {
		$part = trim($part);
		if ($part !== '') {
			$skipped[$part] = true;
		}
	}
	$provisioning_on = true;
	foreach ($provisioning as $app_name) {
		if (isset($skipped[$app_name])) {
			$provisioning_on = false;
			break;
		}
	}
	echo "<tr>\n";
	echo "	<td class='vncell' valign='top'>".escape($text['label-apps'])."</td>\n";
	echo "	<td class='vtable'>\n";
	echo "		".escape($text['description-apps'])."<br /><br />\n";
	echo "		<label><input type='checkbox' id='apps_master' onchange='siem_master(this, \"siem-app\");'> ".escape($text['label-all'])."</label><br /><br />\n";
	if (count($provisioning) > 0) {
		$on = $provisioning_on ? "checked='checked'" : '';
		echo "		<label><input class='siem-app' type='checkbox' name='include_provisioning' value='true' ".$on." onchange='siem_sync_master(\"apps_master\", \"siem-app\");'> ".escape($text['label-provisioning'])."</label><br />\n";
		echo "		".escape($text['description-provisioning'])."<br /><br />\n";
	}
	echo "		<div style='column-count: 3;'>\n";
	$noisy_queues = ['email_queue' => true, 'fax_queue' => true];
	foreach ($catalog as $app_name) {
		$on = isset($skipped[$app_name]) ? '' : "checked='checked'";
		$warning = isset($noisy_queues[$app_name]) ? " <strong>".escape($text['warning-queue'])."</strong>" : '';
		echo "			<label style='display: block;'><input class='siem-app' type='checkbox' name='include_apps[]' value='".escape($app_name)."' ".$on." onchange='siem_sync_master(\"apps_master\", \"siem-app\");'> ".escape($app_name).$warning."</label>\n";
	}
	echo "		</div>\n";
	echo "	</td>\n";
	echo "</tr>\n";
	$account_catalog = siem_account_catalog($row['password_age_username'] ?? '');
	$watched = [];
	foreach (explode(',', (string) ($row['password_age_username'] ?? '')) as $part) {
		$part = trim($part);
		if ($part !== '') {
			$watched[$part] = true;
		}
	}
	echo "<tr>\n";
	echo "	<td class='vncell' valign='top'>".escape($text['label-username'])."</td>\n";
	echo "	<td class='vtable'>\n";
	echo "		".escape($text['description-username'])."<br /><br />\n";
	echo "		<label><input type='checkbox' id='accounts_master' onchange='siem_master(this, \"siem-account\");'> ".escape($text['label-all'])."</label><br /><br />\n";
	echo "		<div style='column-count: 3;'>\n";
	foreach ($account_catalog as $account_name) {
		$on = isset($watched[$account_name]) ? "checked='checked'" : '';
		echo "			<label style='display: block;'><input class='siem-account' type='checkbox' name='watch_accounts[]' value='".escape($account_name)."' ".$on." onchange='siem_sync_master(\"accounts_master\", \"siem-account\");'> ".escape($account_name)."</label>\n";
	}
	echo "		</div>\n";
	echo "	</td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-days'])."</td>\n";
	echo "	<td class='vtable'>\n";
	echo "		<input class='formfld' type='text' name='password_age_days' maxlength='5' value=\"".escape($row['password_age_days'])."\"><br />\n";
	echo "		".escape($text['description-days'])."\n";
	echo "	</td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-repeat'])."</td>\n";
	echo "	<td class='vtable'>\n";
	echo "		<input class='formfld' type='text' name='password_age_repeat_days' maxlength='3' value=\"".escape($row['password_age_repeat_days'])."\"><br />\n";
	echo "		".escape($text['description-repeat'])."\n";
	echo "	</td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-syslog'])."</td>\n";
	echo "	<td class='vtable'><input type='checkbox' name='syslog_enabled' value='true' ".$checked($row['syslog_enabled'])."> TCP</td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-host'])."</td>\n";
	echo "	<td class='vtable'><input class='formfld' type='text' name='syslog_host' maxlength='253' value=\"".escape($row['syslog_host'])."\"></td>\n";
	echo "</tr>\n";
	echo "<tr>\n";
	echo "	<td class='vncell'>".escape($text['label-port'])."</td>\n";
	echo "	<td class='vtable'><input class='formfld' type='text' name='syslog_port' maxlength='5' value=\"".escape($row['syslog_port'])."\"></td>\n";
	echo "</tr>\n";
	echo "</table>\n";
	if (!$is_add) {
		echo "<input type='hidden' name='siem_log_uuid' value='".escape($log_uuid)."'>\n";
	}
	echo "<input type='hidden' name='action' value='save'>\n";
	echo "<input type='hidden' name='".escape($token['name'])."' value='".escape($token['hash'])."'>\n";
	echo "</form>\n";
	echo "<script>\n";
	echo "function siem_master(master, boxClass) {\n";
	echo "	var boxes = master.form.getElementsByClassName(boxClass);\n";
	echo "	for (var i = 0; i < boxes.length; i++) { boxes[i].checked = master.checked; }\n";
	echo "	master.indeterminate = false;\n";
	echo "}\n";
	echo "function siem_sync_master(masterId, boxClass) {\n";
	echo "	var master = document.getElementById(masterId);\n";
	echo "	if (!master || !master.form) { return; }\n";
	echo "	var boxes = master.form.getElementsByClassName(boxClass);\n";
	echo "	var on = 0;\n";
	echo "	for (var i = 0; i < boxes.length; i++) { if (boxes[i].checked) { on++; } }\n";
	echo "	master.checked = boxes.length > 0 && on === boxes.length;\n";
	echo "	master.indeterminate = on > 0 && on < boxes.length;\n";
	echo "}\n";
	echo "siem_sync_master('apps_master', 'siem-app');\n";
	echo "siem_sync_master('accounts_master', 'siem-account');\n";
	echo "</script>\n";

	require_once "resources/footer.php";

?>
