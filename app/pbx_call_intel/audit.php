<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_audit_view')) { echo "access denied"; exit; }

	$database = database::new();
	$rows = $database->select("select insert_date, actor, action, object, detail from v_pbx_ci_audit where domain_uuid = :d order by insert_date desc limit 300", ['d' => $_SESSION['domain_uuid']], 'all');
	if (!is_array($rows)) $rows = [];

	$document['title'] = 'Call Intelligence - audit';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('audit.php', 'Audit', 'Audit log (read-only), newest 300 entries'); ?>
<div class="ci-grid"><section class="ci-card ci-c12 ci-flat"><div class="ci-card-h"><h2>Entries</h2></div><div class="ci-card-b"><div class="ci-tablewrap">
<table class="ci-table">
<thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Object</th><th>Detail</th></tr></thead><tbody>
<?php foreach ($rows as $r) { ?>
<tr><td class="ci-nw"><?php echo pci_h($r['insert_date']); ?></td><td><?php echo pci_h($r['actor']); ?></td><td><?php echo pci_h($r['action']); ?></td>
<td><?php echo pci_h($r['object']); ?></td><td><pre class="ci-pre"><?php echo pci_h($r['detail']); ?></pre></td></tr>
<?php } if (!$rows) echo '<tr><td colspan="5" class="ci-empty">No entries.</td></tr>'; ?>
</tbody></table></div></div></section></div>
<?php echo pci_page_close(); ?>
<?php require_once "resources/footer.php"; ?>
