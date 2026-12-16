<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_settings_edit')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$msg = '';

	//Model choices: edit here. value => label. The currently saved value is always kept even if not listed.
	$transcribe_models = [
		'nvidia/nemotron-3.5-transcribe' => 'nvidia/nemotron-3.5-transcribe',
		'deepgram/nova-3' => 'deepgram/nova-3',
		'microsoft/mai-transcribe-2.5' => 'microsoft/mai-transcribe-2.5',
		'elevenlabs/scribe-v2' => 'elevenlabs/scribe-v2',
		'x-ai/grok-stt-2.0' => 'x-ai/grok-stt-2.0 (untested)',
		'mistralai/voxtral-mini-transcribe-3-0' => 'mistralai/voxtral-mini-transcribe-3-0 (untested)',
	];
	$score_models = [
		'anthropic/claude-haiku-5.5' => 'anthropic/claude-haiku-5.5',
		'google/gemini-2.5-flash-lite' => 'google/gemini-2.5-flash-lite',
		'deepseek/deepseek-v4.1-flash-1017' => 'deepseek/deepseek-v4.1-flash-1017 (not recommended: ignores JSON schema)',
	];
	$model_select = function ($name, $list, $current) {
		if ($current !== '' && $current !== null && !isset($list[$current])) $list = [$current => $current . ' (current, not in list)'] + $list;
		$o = '<option value=""' . (($current === '' || $current === null) ? ' selected' : '') . '>-- none --</option>';
		foreach ($list as $v => $l) $o .= '<option value="' . pci_h($v) . '"' . ($v === $current ? ' selected' : '') . '>' . pci_h($l) . '</option>';
		return '<select class="ci-select" name="' . $name . '">' . $o . '</select>';
	};
	//run the root helper; $key goes on stdin only. Returns its (masked) status line.
	$run_setkey = function ($key) {
		if (!permission_exists('pbx_call_intel_api_key_edit')) return null;
		$p = proc_open(['/usr/bin/sudo', '-n', '/usr/local/sbin/pbx-ci-setkey'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($p)) return null;
		fwrite($pipes[0], (string)$key); fclose($pipes[0]);
		$out = trim(stream_get_contents($pipes[1])); stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		return proc_close($p) === 0 ? $out : null;
	};

	if (!empty($_POST)) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: settings.php'); exit; }
		$old = pci_settings($database, $domain_uuid);
		$model = function ($k) { return preg_match('/^[A-Za-z0-9._\/:-]{0,120}$/', $_POST[$k] ?? '') ? ($_POST[$k] ?? '') : ''; };
		$enabled = !empty($_POST['enabled']);
		$p = [
			'd' => $domain_uuid,
			'en' => $enabled ? 'true' : 'false',
			'min' => max(1, min(3600, (int)($_POST['min_duration_s'] ?? 60))),
			'ret' => max(1, min(3650, (int)($_POST['retention_days'] ?? 90))),
			'tp' => $model('transcribe_model_primary'), 'ts' => $model('transcribe_model_secondary'),
			'sp' => $model('score_model_primary'), 'ss' => $model('score_model_secondary'),
			'cap' => max(0, (float)($_POST['monthly_cost_cap_usd'] ?? 0)),
			'vp' => !empty($_POST['voice_profiles_enabled']) ? 'true' : 'false',
			'vt' => max(0.0, min(1.0, (float)($_POST['voice_match_threshold'] ?? 0.80))),
			'vm' => max(1, min(10, (int)($_POST['voice_min_samples'] ?? 3))),
			'ch' => in_array((int)($_POST['agent_channel'] ?? -1), [-1, 0, 1], true) ? (int)($_POST['agent_channel'] ?? -1) : -1,   // -1 = AI Analysis (default), 0 / 1 = manual override
			'inum' => implode(',', array_values(array_unique(array_filter(array_map(function ($n) { return substr(preg_replace('/\D+/', '', $n), 0, 20); },
				preg_split('/[,;\r\n]+/', (string)($_POST['internal_numbers'] ?? ''))), function ($n) { return $n !== ''; })))),
		];
		$sql = "update v_pbx_ci_settings set enabled = cast(:en as boolean), min_duration_s = :min, retention_days = :ret,
			transcribe_model_primary = :tp, transcribe_model_secondary = :ts, score_model_primary = :sp, score_model_secondary = :ss,
			monthly_cost_cap_usd = :cap, agent_channel = :ch, voice_profiles_enabled = cast(:vp as boolean), voice_match_threshold = :vt, voice_min_samples = :vm, internal_numbers = :inum, update_date = now()";
		//when enabling for the first time, start the discovery watermark at now() so history is not back-filled
		if ($enabled && empty($old['watermark'])) $sql .= ", watermark = now()";
		$sql .= " where domain_uuid = :d";
		$database->execute($sql, $p);
		$chg = [];
		foreach (['enabled' => 'en', 'min_duration_s' => 'min', 'retention_days' => 'ret', 'agent_channel' => 'ch', 'voice_profiles_enabled' => 'vp', 'voice_match_threshold' => 'vt', 'voice_min_samples' => 'vm', 'internal_numbers' => 'inum'] as $col => $k) $chg[$col] = $p[$k];
		pci_audit($database, $domain_uuid, 'settings_update', 'v_pbx_ci_settings', $chg);
		//API key: value goes only to the root helper (stdin), never to the DB or a log
		$newkey = trim((string)($_POST['openrouter_api_key'] ?? ''));
		unset($_POST['openrouter_api_key']);
		if ($newkey !== '' && !permission_exists('pbx_call_intel_api_key_edit')) {
			$newkey = '';
			message::add('Not allowed to change the API key', 'negative');
		}
		if ($newkey !== '') {
			$r = $run_setkey($newkey); $newkey = '';
			message::add($r === null ? 'API key NOT saved (helper failed or key format invalid)' : 'API key saved, worker restarted', $r === null ? 'negative' : 'positive');
		}
		message::add('Updated');
		header('Location: settings.php'); exit;
	}

	$s = pci_settings($database, $domain_uuid);
	$ws = $database->select("select state, heartbeat, (now() - heartbeat) < interval '180 seconds' as alive from v_pbx_ci_worker_state where name = 'worker'", null, 'row');
	$state = (!empty($ws['state'])) ? json_decode($ws['state'], true) : [];
	$can_key = permission_exists('pbx_call_intel_api_key_edit');
	$key_status = '';
	if ($can_key) { $key_status = $run_setkey(''); if ($key_status === null) $key_status = 'unknown'; }
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);

	$document['title'] = 'Call Intelligence - settings';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('settings.php', 'Settings', 'Call Intelligence settings for this domain'); ?>
<form method="post">
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-h"><h2>Analysis settings</h2></div><div class="ci-card-b">
<div class="ci-form">
	<label class="ci-label" for="f-enabled">Enabled</label><div><input type="checkbox" id="f-enabled" name="enabled" value="1" <?php echo ($s['enabled'] === true || $s['enabled'] === 't') ? 'checked' : ''; ?>></div>
	<label class="ci-label" for="f-min">Minimum duration (s)</label><div><input class="ci-input" id="f-min" type="number" name="min_duration_s" value="<?php echo pci_h($s['min_duration_s']); ?>"></div>
	<label class="ci-label" for="f-ret">Retention (days)</label><div><input class="ci-input" id="f-ret" type="number" name="retention_days" value="<?php echo pci_h($s['retention_days']); ?>"></div>
	<span class="ci-label">Transcription model (primary)</span><div><?php echo $model_select('transcribe_model_primary', $transcribe_models, $s['transcribe_model_primary']); ?></div>
	<span class="ci-label">Transcription model (secondary)</span><div><?php echo $model_select('transcribe_model_secondary', $transcribe_models, $s['transcribe_model_secondary']); ?></div>
	<span class="ci-label">Scoring model (primary)</span><div><?php echo $model_select('score_model_primary', $score_models, $s['score_model_primary']); ?></div>
	<span class="ci-label">Scoring model (secondary)</span><div><?php echo $model_select('score_model_secondary', $score_models, $s['score_model_secondary']); ?></div>
<?php if ($can_key) { ?>
	<label class="ci-label" for="f-key">OpenRouter API key</label><div><input class="ci-input" id="f-key" type="password" name="openrouter_api_key" autocomplete="new-password" placeholder="leave blank to keep the current key">
		<div class="ci-hint">Current: <b><?php echo pci_h($key_status); ?></b></div></div>
<?php } ?>
	<label class="ci-label" for="f-cap">Monthly cost cap (USD, 0 = none)</label><div><input class="ci-input" id="f-cap" type="text" name="monthly_cost_cap_usd" value="<?php echo pci_h($s['monthly_cost_cap_usd']); ?>"></div>
	<label class="ci-label" for="f-ch">Agent stereo channel</label><div><select class="ci-select" id="f-ch" name="agent_channel"><?php $ach = in_array((int)$s['agent_channel'], [0, 1], true) ? (int)$s['agent_channel'] : -1; ?>
		<option value="-1"<?php echo $ach === -1 ? ' selected' : ''; ?>>AI Analysis (recommended &mdash; AI decides per call which channel is the agent)</option>
		<option value="0"<?php echo $ach === 0 ? ' selected' : ''; ?>>Left channel (manual override)</option>
		<option value="1"<?php echo $ach === 1 ? ' selected' : ''; ?>>Right channel (manual override)</option></select>
		<div class="ci-hint">The agent is not on the same side in every recording. <b>AI Analysis is the default and recommended</b>: the scoring model decides for each call which stereo channel is the agent, checked against what the agent says about themselves. Left or Right forces that channel for <i>every</i> call, so use it only as a fallback if AI Analysis misjudges, for example while testing. A channel set by hand on a single call always wins.</div></div>
	<label class="ci-label" for="f-vp">Agent voice profiles</label><div><label><input type="checkbox" id="f-vp" name="voice_profiles_enabled" value="1" <?php echo ($s['voice_profiles_enabled'] === true || $s['voice_profiles_enabled'] === 't') ? 'checked' : ''; ?>> Enable agent voice profiles (off by default)</label>
		<div class="ci-hint">Local only, agents (extensions) only. When on, each finished call's agent channel is compared with the agent's profile (see Voice profiles).</div></div>
	<label class="ci-label" for="f-vt">Voice match threshold (0-1)</label><div><input class="ci-input" id="f-vt" type="text" name="voice_match_threshold" value="<?php echo pci_h($s['voice_match_threshold'] ?? '0.80'); ?>"></div>
	<label class="ci-label" for="f-vm">Voice profile minimum samples</label><div><input class="ci-input" id="f-vm" type="number" min="1" max="10" name="voice_min_samples" value="<?php echo pci_h($s['voice_min_samples'] ?? 3); ?>"></div>
	<label class="ci-label" for="f-inum">Internal numbers</label><div><input class="ci-input" id="f-inum" type="text" name="internal_numbers" value="<?php echo pci_h($s['internal_numbers'] ?? ''); ?>" placeholder="17173147552">
		<div class="ci-hint">Staff phone numbers treated as internal: calls to or from them are marked Internal and not scored. Comma separated; digits only. Numbers are matched on their last 10 digits, so one entry per phone is enough (17173147552 also matches 7173147552). Calls between two extensions are always internal.</div></div>
</div>
<input type="hidden" name="<?php echo pci_h($token['name']); ?>" value="<?php echo pci_h($token['hash']); ?>">
<p style="margin:20px 0 0"><input type="submit" class="ci-btn ci-btn-primary" value="Save"></p>
</div></section></div>
</form>
<p class="ci-muted ci-small">Worker heartbeat: <?php echo pci_h($ws['heartbeat'] ?? 'never'); ?></p>
<?php echo pci_page_close(); ?>
<?php require_once "resources/footer.php"; ?>
