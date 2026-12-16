<?php
// Runs on the FusionPBX upgrade (which this module's install never requires). Idempotent: only seeds our own table.
if ($domains_processed == 1) {
	require_once __DIR__ . '/resources/functions.php';
	$tbl = $database->select("select to_regclass('v_pbx_ci_questionnaires')", null, 'column');
	if (!empty($tbl)) {
		$domains = $database->select("select domain_uuid from v_pbx_ci_settings", null, 'all');
		if (is_array($domains)) foreach ($domains as $d) pci_seed_questionnaire($database, $d['domain_uuid']);
	}
	unset($tbl, $domains);
}
?>
