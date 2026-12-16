<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_voice_profile_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_delete = permission_exists('pbx_call_intel_voice_profile_delete');
	$can_build = permission_exists('pbx_call_intel_voice_profile_build');

	if (!empty($_POST['delete_uuid']) || !empty($_POST['build_ext'])) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: voice_profiles.php'); exit; }
		if (!empty($_POST['delete_uuid']) && $can_delete && pci_is_uuid($_POST['delete_uuid'])) {
			//our own tables only; confirmation is the JS confirm() on the button
			$ext = $database->select("select extension from v_pbx_ci_voice_profiles where uuid = :u and domain_uuid = :d", ['u' => $_POST['delete_uuid'], 'd' => $domain_uuid], 'column');
			$database->execute("delete from v_pbx_ci_voice_profiles where uuid = :u and domain_uuid = :d", ['u' => $_POST['delete_uuid'], 'd' => $domain_uuid]);
			if ($ext !== false && $ext !== null && $ext !== '') $database->execute("delete from v_pbx_ci_voice_checks where domain_uuid = :d and extension = :e", ['d' => $domain_uuid, 'e' => $ext]);
			pci_audit($database, $domain_uuid, 'voice_profile_delete', $_POST['delete_uuid'], ['extension' => $ext]);
			message::add('Deleted');
		} elseif (!empty($_POST['build_ext']) && $can_build && preg_match('/^[0-9A-Za-z_*#-]{1,20}$/', $_POST['build_ext'])) {
			//the worker (root, can read the originals) builds it within a minute
			$ext = $_POST['build_ext'];
			$known = $database->select("select 1 from v_pbx_ci_calls where domain_uuid = :d and agent_extension = :e limit 1", ['d' => $domain_uuid, 'e' => $ext], 'column');
			if ($known) {
				$database->execute("insert into v_pbx_ci_voice_profiles (uuid, domain_uuid, extension, samples, status) values (:u, :d, :e, 0, 'requested')
					on conflict (domain_uuid, extension) do update set status = 'requested', update_date = now()", ['u' => pci_uuid(), 'd' => $domain_uuid, 'e' => $ext]);
				pci_audit($database, $domain_uuid, 'voice_profile_build', $ext, ['extension' => $ext, 'requested' => true]);
				message::add('Build requested; the worker picks it up within a minute');
			}
		}
		header('Location: voice_profiles.php'); exit;
	}

	$s = pci_settings($database, $domain_uuid);
	$on = ($s['voice_profiles_enabled'] === true || $s['voice_profiles_enabled'] === 't');
	$rows = $database->select("
		select a.extension, e.name, p.uuid, p.samples, p.status, p.detail, p.update_date, (p.embedding is not null) as has_embedding,
			(select count(*) from v_pbx_ci_voice_checks k where k.domain_uuid = a.domain_uuid and k.extension = a.extension) checks,
			(select count(*) from v_pbx_ci_voice_checks k where k.domain_uuid = a.domain_uuid and k.extension = a.extension and k.matched) matches
		from (select distinct domain_uuid, agent_extension as extension from v_pbx_ci_calls where domain_uuid = :d and agent_extension is not null
			union select domain_uuid, extension from v_pbx_ci_voice_profiles where domain_uuid = :d) a
		left join v_pbx_ci_voice_profiles p on p.domain_uuid = a.domain_uuid and p.extension = a.extension
		left join lateral (select effective_caller_id_name as name from v_extensions where domain_uuid = a.domain_uuid and extension = a.extension limit 1) e on true
		order by (p.uuid is null), a.extension", ['d' => $domain_uuid], 'all');
	if (!is_array($rows)) $rows = [];
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$tok = '<input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '">';

	$document['title'] = 'Call Intelligence - voice profiles';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('voice_profiles.php', 'Voice profiles', 'Local voiceprints of agents (extensions) built from their own stereo recordings; no audio leaves this server.'); ?>
<?php if (!$on) { ?>
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-b"><p class="ci-muted" style="margin:0">Voice profiles are <b>disabled</b>: finished calls are not checked. You can still build profiles. Enable the feature in <a href="settings.php">Settings</a>.</p></div></section></div>
<?php } ?>
<div class="ci-grid"><section class="ci-card ci-c12 ci-flat"><div class="ci-card-h"><h2>Agents</h2></div><div class="ci-card-b"><div class="ci-tablewrap">
<table class="ci-table">
<thead><tr><th>Extension</th><th>Name</th><th>Samples</th><th>Status</th><th>Updated</th><th>Match rate</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r) {
	$st = empty($r['uuid']) ? 'not enrolled' : (string)$r['status'];
	$cls = $st === 'ready' ? 'ci-tag-cat' : (in_array($st, ['error', 'insufficient'], true) ? 'ci-tag-alert' : '');
	$rate = ((int)$r['checks'] > 0) ? round(100 * (int)$r['matches'] / (int)$r['checks']) . '% (' . (int)$r['matches'] . '/' . (int)$r['checks'] . ')' : '-';
?>
<tr>
	<td><?php echo pci_h($r['extension']); ?></td><td><?php echo pci_h($r['name'] ?? ''); ?></td><td><?php echo pci_h($r['samples'] ?? ''); ?></td>
	<td><?php echo pci_tag($st, $cls, (string)($r['detail'] ?? '')); ?></td>
	<td><?php echo pci_h(substr((string)($r['update_date'] ?? ''), 0, 19)); ?></td><td><?php echo pci_h($rate); ?></td>
	<td style="white-space:nowrap">
	<?php if ($can_build && $st !== 'requested') { ?>
		<form method="post" style="display:inline;"><input type="hidden" name="build_ext" value="<?php echo pci_h($r['extension']); ?>"><?php echo $tok; ?>
			<input type="submit" class="ci-btn ci-btn-sm" value="<?php echo empty($r['uuid']) ? 'Build' : 'Rebuild'; ?>"></form>
	<?php } if ($can_delete && !empty($r['uuid'])) { ?>
		<form method="post" onsubmit="return confirm('Delete this voice profile and its checks?');" style="display:inline;">
			<input type="hidden" name="delete_uuid" value="<?php echo pci_h($r['uuid']); ?>"><?php echo $tok; ?>
			<input type="submit" class="ci-btn ci-btn-sm ci-btn-danger" value="Delete"></form>
	<?php } ?></td>
</tr>
<?php } if (!$rows) echo '<tr><td colspan="7" class="ci-empty">No agents yet.</td></tr>'; ?>
</tbody></table></div></div></section></div>
<?php echo pci_page_close(); ?>
<?php require_once "resources/footer.php"; ?>
