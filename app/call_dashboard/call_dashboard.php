<?php

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";

//check permissions
	require_once "resources/check_auth.php";
	if (permission_exists('call_dashboard_view') || permission_exists('xml_cdr_view')) {
		//access granted
	}
	else {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get($settings->get('domain', 'language', 'en-us'));

//set timezone
	$time_zone = $_SESSION['domain']['time_zone']['name'] ?? 'UTC';

//get date range from request or default to current month
	$start_date = $_GET['start_date'] ?? date('Y-m-01');
	$end_date = $_GET['end_date'] ?? date('Y-m-d');
	$start_stamp = $start_date . ' 00:00:00';
	$end_stamp = $end_date . ' 23:59:59';
	$report_day_span = max(1, (new DateTime($start_date))->diff(new DateTime($end_date))->days + 1);

// ============================================================
// DEPARTMENT MAPPING - customize this for your extensions
// Maps extension numbers to department names
// ============================================================
	$extension_departments = [
		'102' => 'Sales',
		'103' => 'Sales',
		'104' => 'Sales',
		'105' => 'Sales',
		'106' => 'Sales',
		'107' => 'Sales',
		'108' => 'Sales',
		'109' => 'Sales',
		'110' => 'Sales',
		'111' => 'Billing',
		'112' => 'Billing',
		'113' => 'Billing',
		'114' => 'Billing',
		'115' => 'Support',
		'116' => 'Support',
		'117' => 'Support',
		'118' => 'Support',
		'119' => 'Support',
		'120' => 'Sales',
		'121' => 'Sales',
		'122' => 'Sales',
		'123' => 'Sales',
		'124' => 'Sales',
		'125' => 'Sales',
	];

// Leadership KPI targets (edit to match your SLA)
	$kpi_targets = [
		'answer_rate_pct' => 80,
		'unanswered_max_pct' => 35,
		'calls_per_agent_per_day' => 60,
	];

// ============================================================
// QUERY 1: Overall call stats for the period
// ============================================================
	$sql = "SELECT ";
	$sql .= "COUNT(*) AS total_calls, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'inbound') AS incoming, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'outbound') AS outgoing, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'local') AS internal, ";
	$sql .= "COUNT(*) FILTER(WHERE answer_stamp IS NOT NULL AND bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(*) FILTER(WHERE missed_call = true) AS missed, ";
	$sql .= "COUNT(*) FILTER(WHERE status = 'no_answer' OR hangup_cause = 'NO_ANSWER') AS no_answer, ";
	$sql .= "COUNT(*) FILTER(WHERE status = 'busy' OR hangup_cause = 'USER_BUSY') AS busy, ";
	$sql .= "COUNT(*) FILTER(WHERE status = 'voicemail' OR voicemail_message = true) AS voicemail, ";
	$sql .= "COUNT(*) FILTER(WHERE status = 'cancelled' OR hangup_cause = 'ORIGINATOR_CANCEL') AS cancelled, ";
	$sql .= "COUNT(*) FILTER(WHERE status = 'failed' OR hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE')) AS failed ";
	$sql .= "FROM v_xml_cdr ";
	$sql .= "WHERE domain_uuid = :domain_uuid ";
	$sql .= "AND start_stamp >= :start_stamp::timestamptz ";
	$sql .= "AND start_stamp <= :end_stamp::timestamptz ";
	$sql .= "AND (leg = 'a' OR leg IS NULL) ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp'] = $start_stamp;
	$parameters['end_stamp'] = $end_stamp;
	$stats = $database->select($sql, $parameters, 'row');
	unset($sql, $parameters);

	$total_calls = $stats['total_calls'] ?? 0;
	$incoming = $stats['incoming'] ?? 0;
	$outgoing = $stats['outgoing'] ?? 0;
	$internal = $stats['internal'] ?? 0;
	$answered = $stats['answered'] ?? 0;
	$missed = $stats['missed'] ?? 0;
	$no_answer = $stats['no_answer'] ?? 0;
	$busy = $stats['busy'] ?? 0;
	$voicemail = $stats['voicemail'] ?? 0;
	$cancelled = $stats['cancelled'] ?? 0;
	$failed = $stats['failed'] ?? 0;
	$answer_rate = ($total_calls > 0) ? round(($answered / $total_calls) * 100, 1) : 0;

// ============================================================
// QUERY 2: Daily call data for line chart
// ============================================================
	$sql = "SELECT ";
	$sql .= "CAST(start_stamp AS date) AS call_date, ";
	$sql .= "COUNT(*) AS total_calls, ";
	$sql .= "COUNT(*) FILTER(WHERE answer_stamp IS NOT NULL AND bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'inbound') AS incoming, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'outbound') AS outgoing, ";
	$sql .= "COUNT(*) FILTER(WHERE missed_call = true) AS missed, ";
	$sql .= "COUNT(*) FILTER(WHERE status = 'failed' OR hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE')) AS failed ";
	$sql .= "FROM v_xml_cdr ";
	$sql .= "WHERE domain_uuid = :domain_uuid ";
	$sql .= "AND start_stamp >= :start_stamp::timestamptz ";
	$sql .= "AND start_stamp <= :end_stamp::timestamptz ";
	$sql .= "AND (leg = 'a' OR leg IS NULL) ";
	$sql .= "GROUP BY CAST(start_stamp AS date) ";
	$sql .= "ORDER BY call_date ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp'] = $start_stamp;
	$parameters['end_stamp'] = $end_stamp;
	$daily_data = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

	$daily_labels = [];
	$daily_total = [];
	$daily_answered = [];
	$daily_incoming = [];
	$daily_outgoing = [];
	$daily_missed = [];
	$daily_failed = [];
	if (is_array($daily_data)) {
		foreach ($daily_data as $day) {
			$daily_labels[] = date('M d', strtotime($day['call_date']));
			$daily_total[] = $day['total_calls'];
			$daily_answered[] = $day['answered'];
			$daily_incoming[] = $day['incoming'];
			$daily_outgoing[] = $day['outgoing'];
			$daily_missed[] = $day['missed'];
			$daily_failed[] = $day['failed'];
		}
	}

// ============================================================
// QUERY 3: Per-extension stats for agent table
// Start from v_extensions so ALL extensions appear (even 0 calls)
// ============================================================
	$sql = "SELECT ";
	$sql .= "e.extension AS ext, ";
	$sql .= "COALESCE(e.effective_caller_id_name, e.description) AS agent_name, ";
	$sql .= "COUNT(c.xml_cdr_uuid) AS total_calls, ";
	// Answered: call was connected
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL) AS answered, ";
	// Incoming / Outgoing (direction)
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.direction = 'inbound') AS incoming, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.direction = 'outbound') AS outgoing, ";
	// Failed: NOT answered AND hard failure
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE (c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AND (c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE'))) AS failed, ";
	// Missed: NOT answered AND NOT failed AND missed_call
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE (c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AND c.missed_call = true AND NOT (c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE'))) AS missed, ";
	// No Answer: all remaining unanswered (NOT answered, NOT failed, NOT missed)
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE (c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AND NOT (c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE')) AND (c.missed_call IS DISTINCT FROM true)) AS no_answer, ";
	// Unique numbers: count distinct phone numbers (caller for inbound, destination for outbound)
	$sql .= "COUNT(DISTINCT CASE WHEN c.direction = 'inbound' THEN c.caller_id_number ELSE c.destination_number END) AS unique_numbers ";
	$sql .= "FROM v_extensions e ";
	$sql .= "LEFT JOIN v_xml_cdr c ON c.extension_uuid = e.extension_uuid ";
	$sql .= "AND c.domain_uuid = :domain_uuid2 ";
	$sql .= "AND c.start_stamp >= :start_stamp2::timestamptz ";
	$sql .= "AND c.start_stamp <= :end_stamp2::timestamptz ";
	$sql .= "AND (c.leg = 'a' OR c.leg IS NULL) ";
	$sql .= "WHERE e.domain_uuid = :domain_uuid ";
	$sql .= "AND e.enabled = 'true' ";
	$sql .= "GROUP BY e.extension, agent_name ";
	$sql .= "ORDER BY total_calls DESC, e.extension ASC ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['domain_uuid2'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp2'] = $start_stamp;
	$parameters['end_stamp2'] = $end_stamp;
	$agent_data_raw = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

	// filter to only our mapped extensions, use description from DB as name
	$agent_data = [];
	if (is_array($agent_data_raw)) {
		foreach ($agent_data_raw as $row) {
			$ext = $row['ext'];
			// only include extensions in our department mapping
			if (!isset($extension_departments[$ext])) {
				continue;
			}
			// use agent_name from DB (description), fallback to extension number
			$row['agent_name'] = $row['agent_name'] ?? $ext;
			$agent_data[] = $row;
		}
	}

	// sort: extensions with most calls first, then by ext number
	usort($agent_data, function($a, $b) {
		if ($b['total_calls'] != $a['total_calls']) {
			return $b['total_calls'] - $a['total_calls'];
		}
		return strcmp($a['ext'], $b['ext']);
	});

// ============================================================
// QUERY 4: Per-agent individual number call count
// ============================================================
	$sql = "SELECT ";
	$sql .= "e.extension AS ext, ";
	$sql .= "COALESCE(e.effective_caller_id_name, e.description) AS agent_name, ";
	$sql .= "CASE WHEN c.direction = 'inbound' THEN c.caller_id_number ELSE c.destination_number END AS phone_number, ";
	$sql .= "c.direction, ";
	$sql .= "COUNT(*) AS call_count, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AS unanswered, ";
	$sql .= "MAX(c.start_stamp) AS last_call ";
	$sql .= "FROM v_extensions e ";
	$sql .= "INNER JOIN v_xml_cdr c ON c.extension_uuid = e.extension_uuid ";
	$sql .= "AND c.domain_uuid = :domain_uuid2 ";
	$sql .= "AND c.start_stamp >= :start_stamp2::timestamptz ";
	$sql .= "AND c.start_stamp <= :end_stamp2::timestamptz ";
	$sql .= "AND (c.leg = 'a' OR c.leg IS NULL) ";
	$sql .= "WHERE e.domain_uuid = :domain_uuid ";
	$sql .= "AND e.enabled = 'true' ";
	$sql .= "GROUP BY e.extension, agent_name, phone_number, c.direction ";
	$sql .= "ORDER BY e.extension ASC, call_count DESC ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['domain_uuid2'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp2'] = $start_stamp;
	$parameters['end_stamp2'] = $end_stamp;
	$number_data_raw = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

	// filter to mapped extensions and group by agent
	$number_by_agent = [];
	if (is_array($number_data_raw)) {
		foreach ($number_data_raw as $row) {
			if (!isset($extension_departments[$row['ext']])) continue;
			$number_by_agent[$row['ext']][] = $row;
		}
	}

	// build department aggregation
	$departments = [];
	foreach ($agent_data as &$agent) {
		$ext = $agent['ext'];
		$dept = $extension_departments[$ext] ?? 'Other';
		$agent['department'] = $dept;

		if (!isset($departments[$dept])) {
			$departments[$dept] = [
				'agents' => 0,
				'total_calls' => 0,
				'answered' => 0,
				'unanswered' => 0,
				'failed' => 0,
			];
		}
		$departments[$dept]['agents']++;
		$departments[$dept]['total_calls'] += $agent['total_calls'];
		$departments[$dept]['answered'] += $agent['answered'];
		$departments[$dept]['unanswered'] += ($agent['total_calls'] - $agent['answered']);
		$departments[$dept]['failed'] += $agent['failed'];
	}
	unset($agent);

	// build top-card totals from agent_data so they match department totals
	$card_total = 0;
	$card_answered = 0;
	$card_incoming = 0;
	$card_outgoing = 0;
	foreach ($agent_data as $agent) {
		$card_total += $agent['total_calls'];
		$card_answered += $agent['answered'];
		$card_incoming += $agent['incoming'];
		$card_outgoing += $agent['outgoing'];
	}
	$card_unanswered = $card_total - $card_answered;
	$card_answer_rate = ($card_total > 0) ? round(($card_answered / $card_total) * 100, 1) : 0;
	$card_unanswered_pct = ($card_total > 0) ? round(($card_unanswered / $card_total) * 100, 1) : 0;
	$kpi_answer_gap = round($card_answer_rate - $kpi_targets['answer_rate_pct'], 1);
	$kpi_unanswered_gap = round($kpi_targets['unanswered_max_pct'] - $card_unanswered_pct, 1);
	$kpi_answer_ok = ($card_answer_rate >= $kpi_targets['answer_rate_pct']);
	$kpi_unanswered_ok = ($card_unanswered_pct <= $kpi_targets['unanswered_max_pct']);
	$mapped_agent_count = count($agent_data);
	$team_avg_daily = ($mapped_agent_count > 0 && $report_day_span > 0)
		? round($card_total / $mapped_agent_count / $report_day_span, 1)
		: 0;
	$kpi_daily_gap = round($team_avg_daily - $kpi_targets['calls_per_agent_per_day'], 1);
	$kpi_daily_ok = ($mapped_agent_count === 0)
		? true
		: ($team_avg_daily >= $kpi_targets['calls_per_agent_per_day']);
	$org_volume_target = $mapped_agent_count * $report_day_span * $kpi_targets['calls_per_agent_per_day'];
	$domain_report_name = $_SESSION['domain_name'] ?? 'Organization';

// ============================================================
// PAGE OUTPUT
// ============================================================

//include header
	$document['title'] = 'Call Dashboard';
	require_once "resources/header.php";

?>

<style>
	.cd-container {
		width: 100%;
		padding: 10px;
		box-sizing: border-box;
	}
	.cd-header {
		display: flex;
		justify-content: space-between;
		align-items: center;
		flex-wrap: wrap;
		gap: 10px;
		margin-bottom: 20px;
	}
	.cd-header h2 {
		margin: 0;
		font-size: 22px;
		color: #333;
	}
	.cd-date-filter {
		display: flex;
		gap: 8px;
		align-items: center;
	}
	.cd-date-filter input[type="date"] {
		padding: 6px 10px;
		border: 1px solid #ccc;
		border-radius: 4px;
		font-size: 13px;
	}
	.cd-date-filter button {
		padding: 6px 16px;
		background: #2a9df4;
		color: #fff;
		border: none;
		border-radius: 4px;
		cursor: pointer;
		font-size: 13px;
	}
	.cd-date-filter button:hover {
		background: #1a8de4;
	}
	.cd-download-btn {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		padding: 6px 16px;
		background: #03c04a;
		color: #fff;
		border: none;
		border-radius: 4px;
		cursor: pointer;
		font-size: 13px;
		text-decoration: none;
		font-weight: 500;
	}
	.cd-download-btn:hover {
		background: #029a3b;
		color: #fff;
	}
	.cd-export-bar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 10px;
		padding: 12px 16px;
		background: linear-gradient(135deg, #f8fafc 0%, #eef2ff 100%);
		border: 1px solid #e2e8f0;
		border-radius: 10px;
		margin-bottom: 20px;
		box-shadow: 0 1px 3px rgba(15, 23, 42, 0.06);
	}
	.cd-export-bar .cd-export-title {
		font-size: 12px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.06em;
		color: #475569;
		margin-right: 6px;
	}
	.cd-export-bar select {
		padding: 8px 12px;
		border-radius: 8px;
		border: 1px solid #cbd5e1;
		font-size: 13px;
		background: #fff;
		min-width: 160px;
	}
	.cd-executive {
		background: linear-gradient(145deg, #0f172a 0%, #1e3a5f 50%, #1e40af 100%);
		color: #f1f5f9;
		border-radius: 12px;
		padding: 22px 24px;
		margin-bottom: 22px;
		box-shadow: 0 10px 40px rgba(15, 23, 42, 0.25);
	}
	.cd-executive-top {
		display: flex;
		flex-wrap: wrap;
		justify-content: space-between;
		align-items: flex-start;
		gap: 16px;
		margin-bottom: 18px;
		padding-bottom: 16px;
		border-bottom: 1px solid rgba(148, 163, 184, 0.35);
	}
	.cd-executive-top h3 {
		margin: 0 0 6px 0;
		font-size: 18px;
		font-weight: 600;
		letter-spacing: -0.02em;
	}
	.cd-executive-top .cd-ex-sub {
		font-size: 13px;
		color: #94a3b8;
		max-width: 520px;
		line-height: 1.45;
	}
	.cd-executive-badge {
		display: inline-flex;
		align-items: center;
		gap: 8px;
		padding: 8px 14px;
		border-radius: 999px;
		font-size: 12px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.04em;
	}
	.cd-executive-badge.ok {
		background: rgba(16, 185, 129, 0.2);
		color: #6ee7b7;
		border: 1px solid rgba(52, 211, 153, 0.45);
	}
	.cd-executive-badge.warn {
		background: rgba(251, 191, 36, 0.15);
		color: #fcd34d;
		border: 1px solid rgba(251, 191, 36, 0.4);
	}
	.cd-executive-badge.bad {
		background: rgba(248, 113, 113, 0.15);
		color: #fca5a5;
		border: 1px solid rgba(248, 113, 113, 0.4);
	}
	.cd-kpi-grid {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
		gap: 14px;
	}
	.cd-kpi-card {
		background: rgba(255, 255, 255, 0.06);
		border: 1px solid rgba(255, 255, 255, 0.12);
		border-radius: 10px;
		padding: 14px 16px;
	}
	.cd-kpi-card .cd-kpi-label {
		font-size: 11px;
		text-transform: uppercase;
		letter-spacing: 0.08em;
		color: #94a3b8;
		margin-bottom: 8px;
	}
	.cd-kpi-card .cd-kpi-row {
		display: flex;
		justify-content: space-between;
		align-items: baseline;
		gap: 10px;
		font-size: 14px;
		margin: 4px 0;
	}
	.cd-kpi-card .cd-kpi-row span:first-child { color: #cbd5e1; }
	.cd-kpi-card .cd-kpi-row strong { font-size: 20px; font-weight: 700; }
	.cd-kpi-card .cd-kpi-gap {
		margin-top: 10px;
		font-size: 12px;
		padding-top: 8px;
		border-top: 1px solid rgba(255,255,255,0.1);
	}
	.cd-kpi-card .cd-kpi-gap.positive { color: #6ee7b7; }
	.cd-kpi-card .cd-kpi-gap.negative { color: #fca5a5; }
	.cd-kpi-card .cd-kpi-gap.neutral { color: #cbd5e1; }

	/* Summary Cards */
	.cd-cards {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
		gap: 15px;
		margin-bottom: 25px;
	}
	.cd-card {
		background: #fff;
		border-radius: 8px;
		padding: 20px;
		text-align: center;
		box-shadow: 0 2px 8px rgba(0,0,0,0.08);
		transition: transform 0.2s;
	}
	.cd-card:hover {
		transform: translateY(-2px);
		box-shadow: 0 4px 12px rgba(0,0,0,0.12);
	}
	.cd-card-value {
		font-size: 32px;
		font-weight: 700;
		margin-bottom: 5px;
	}
	.cd-card-label {
		font-size: 13px;
		color: #888;
		text-transform: uppercase;
		letter-spacing: 0.5px;
	}
	.cd-card.total .cd-card-value { color: #2a9df4; }
	.cd-card.incoming .cd-card-value { color: #03c04a; }
	.cd-card.outgoing .cd-card-value { color: #f59e0b; }
	.cd-card.failed .cd-card-value { color: #ef4444; }
	.cd-card.rate .cd-card-value { color: #8b5cf6; }

	/* Chart Row */
	.cd-chart-row {
		display: grid;
		grid-template-columns: 1fr 2fr;
		gap: 20px;
		margin-bottom: 25px;
	}
	@media (max-width: 900px) {
		.cd-chart-row {
			grid-template-columns: 1fr;
		}
	}
	.cd-panel {
		background: #fff;
		border-radius: 8px;
		padding: 20px;
		box-shadow: 0 2px 8px rgba(0,0,0,0.08);
	}
	.cd-panel-title {
		font-size: 16px;
		font-weight: 600;
		color: #333;
		margin-bottom: 15px;
		padding-bottom: 8px;
		border-bottom: 2px solid #f0f0f0;
	}
	.cd-chart-container {
		position: relative;
		width: 100%;
	}
	.cd-doughnut-container {
		max-width: 300px;
		margin: 0 auto;
	}

	/* Tables */
	.cd-table {
		width: 100%;
		border-collapse: collapse;
		font-size: 13px;
	}
	.cd-table th {
		background: #f8f9fa;
		padding: 10px 12px;
		text-align: left;
		font-weight: 600;
		color: #555;
		border-bottom: 2px solid #e9ecef;
		white-space: nowrap;
	}
	.cd-table td {
		padding: 8px 12px;
		border-bottom: 1px solid #f0f0f0;
	}
	.cd-table tr:hover td {
		background: #f8f9fa;
	}
	.cd-table .num {
		text-align: center;
	}
	.cd-table .total-row td {
		font-weight: 700;
		background: #f0f4ff;
		border-top: 2px solid #d0d7e6;
	}
	.cd-badge {
		display: inline-block;
		padding: 2px 8px;
		border-radius: 12px;
		font-size: 11px;
		font-weight: 600;
		color: #fff;
	}
	.cd-badge-sales { background: #2a9df4; }
	.cd-badge-billing { background: #f59e0b; }
	.cd-badge-support { background: #03c04a; }
	.cd-badge-retention { background: #8b5cf6; }
	.cd-badge-other { background: #6b7280; }

	/* Tooltip on Total cell */
	.cd-total-tip {
		position: relative;
		cursor: pointer;
		text-decoration: underline dotted #aaa;
		text-underline-offset: 3px;
	}
	.cd-total-tip:hover {
		background: #eef4ff;
	}
	.cd-tip-box {
		display: none;
		position: absolute;
		z-index: 999;
		left: 0;
		top: calc(100% + 4px);
		background: #1e293b;
		color: #f1f5f9;
		border-radius: 8px;
		padding: 14px 16px;
		font-size: 13px;
		box-shadow: 0 4px 16px rgba(0,0,0,0.3);
		width: 210px;
	}
	.cd-total-tip:hover .cd-tip-box {
		display: block;
	}
	.cd-tip-head {
		color: #60a5fa;
		font-weight: 700;
		font-size: 12px;
		margin-bottom: 4px;
	}
	.cd-tip-row {
		display: flex;
		justify-content: space-between;
		padding: 3px 0;
	}
	.cd-tip-row span:first-child { color: #94a3b8; }
	.cd-tip-row span:last-child { color: #fff; font-weight: 600; }
	.cd-tip-row.cd-tip-total-row span:last-child { color: #60a5fa; font-weight: 700; }
	.cd-tip-hr { border: none; border-top: 1px solid #334155; margin: 6px 0; }

	.cd-dept-chart-row {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: 20px;
		margin-bottom: 25px;
	}
	@media (max-width: 900px) {
		.cd-dept-chart-row {
			grid-template-columns: 1fr;
		}
	}

	/* Agent Performance Table */
	.cd-agent-table {
		width: 100%;
		border-collapse: collapse;
		font-size: 13px;
		border: 1px solid #e2e8f0;
		border-radius: 8px;
	}
	.cd-agent-table .num { text-align: center; }
	/* Group header row */
	.cd-group-header th {
		padding: 8px 12px;
		font-size: 11px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.8px;
		text-align: center;
		border-bottom: 1px solid #e2e8f0;
	}
	.cd-grp-agent { background: #f0f4ff; color: #3b5998; border-right: 2px solid #d0d7e6; }
	.cd-grp-calls { background: #f0fdf4; color: #166534; border-right: 2px solid #bbf7d0; }
	.cd-grp-status { background: #fef2f2; color: #991b1b; border-right: 2px solid #fecaca; }
	.cd-grp-rate { background: #f5f3ff; color: #5b21b6; }
	/* Column header row */
	.cd-col-header th {
		padding: 10px 12px;
		font-weight: 600;
		font-size: 12px;
		color: #555;
		background: #fafbfc;
		border-bottom: 2px solid #e2e8f0;
		white-space: nowrap;
	}
	.cd-col-agent { border-right: none; }
	.cd-col-header .cd-col-agent:last-of-type,
	.cd-agent-table td.cd-col-agent:nth-child(3) { border-right: 2px solid #d0d7e6; }
	.cd-col-header .cd-col-calls:last-of-type,
	.cd-agent-table td.cd-col-calls:nth-child(10) { border-right: 2px solid #bbf7d0; }
	.cd-col-header .cd-col-status:last-of-type,
	.cd-agent-table td.cd-col-status:nth-child(13) { border-right: 2px solid #fecaca; }
	/* Data rows */
	.cd-agent-table tbody td {
		padding: 10px 12px;
		border-bottom: 1px solid #f0f0f0;
	}
	.cd-agent-table tbody tr:hover td {
		background: #f8faff !important;
	}
	.cd-agent-table tbody tr:nth-child(even) td {
		background: #fafbfc;
	}
	.cd-agent-name { font-weight: 500; }
	.cd-answered { color: #166534; font-weight: 600; }
	.cd-unanswered { color: #991b1b; }
	/* Total row */
	.cd-agent-total td {
		font-weight: 700;
		background: #f0f4ff !important;
		border-top: 2px solid #d0d7e6;
		padding: 12px;
	}

	/* Number Calls Section */
	.cd-number-section {
		margin-bottom: 25px;
	}
	.cd-number-filter {
		display: flex;
		gap: 10px;
		align-items: center;
		margin-bottom: 15px;
		flex-wrap: wrap;
	}
	.cd-number-filter input[type="text"] {
		padding: 6px 12px;
		border: 1px solid #ccc;
		border-radius: 4px;
		font-size: 13px;
		width: 200px;
	}
	.cd-number-filter select {
		padding: 6px 10px;
		border: 1px solid #ccc;
		border-radius: 4px;
		font-size: 13px;
	}
	.cd-agent-group {
		margin-bottom: 20px;
	}
	.cd-agent-group-header {
		display: flex;
		align-items: center;
		gap: 10px;
		padding: 10px 14px;
		background: linear-gradient(135deg, #1B4F72, #2a9df4);
		color: #fff;
		border-radius: 8px 8px 0 0;
		cursor: pointer;
		user-select: none;
	}
	.cd-agent-group-header:hover {
		opacity: 0.95;
	}
	.cd-agent-group-header .cd-agent-ext {
		background: rgba(255,255,255,0.2);
		padding: 2px 10px;
		border-radius: 12px;
		font-size: 12px;
		font-weight: 600;
	}
	.cd-agent-group-header .cd-agent-label {
		font-weight: 600;
		font-size: 14px;
	}
	.cd-agent-group-header .cd-agent-count {
		margin-left: auto;
		font-size: 12px;
		opacity: 0.85;
	}
	.cd-agent-group-header .cd-toggle-icon {
		transition: transform 0.2s;
		font-size: 12px;
	}
	.cd-agent-group-header.collapsed .cd-toggle-icon {
		transform: rotate(-90deg);
	}
	.cd-number-table-wrap {
		border: 1px solid #e2e8f0;
		border-top: none;
		border-radius: 0 0 8px 8px;
		overflow: hidden;
	}
	.cd-number-table {
		width: 100%;
		border-collapse: collapse;
		font-size: 13px;
	}
	.cd-number-table th {
		background: #f8f9fa;
		padding: 8px 12px;
		text-align: left;
		font-weight: 600;
		color: #555;
		border-bottom: 2px solid #e9ecef;
		font-size: 11px;
		text-transform: uppercase;
		letter-spacing: 0.5px;
	}
	.cd-number-table td {
		padding: 7px 12px;
		border-bottom: 1px solid #f0f0f0;
	}
	.cd-number-table tr:hover td {
		background: #f0f7ff;
	}
	.cd-number-table tr:nth-child(even) td {
		background: #fafbfc;
	}
	.cd-number-table tr:nth-child(even):hover td {
		background: #f0f7ff;
	}
	.cd-dir-in {
		display: inline-block;
		padding: 1px 8px;
		border-radius: 10px;
		font-size: 11px;
		font-weight: 600;
		background: #d5f5e3;
		color: #166534;
	}
	.cd-dir-out {
		display: inline-block;
		padding: 1px 8px;
		border-radius: 10px;
		font-size: 11px;
		font-weight: 600;
		background: #fef3c7;
		color: #92400e;
	}
	.cd-dir-local {
		display: inline-block;
		padding: 1px 8px;
		border-radius: 10px;
		font-size: 11px;
		font-weight: 600;
		background: #e8daef;
		color: #5b21b6;
	}
	.cd-call-bar {
		display: inline-block;
		height: 8px;
		border-radius: 4px;
		background: #2a9df4;
		min-width: 4px;
		vertical-align: middle;
		margin-right: 6px;
	}

	/* Progress bar for answer rate */
	.cd-progress {
		width: 100%;
		background: #e9ecef;
		border-radius: 4px;
		height: 6px;
		overflow: hidden;
	}
	.cd-progress-bar {
		height: 100%;
		border-radius: 4px;
		transition: width 0.3s;
	}
</style>

<div class="cd-container">

	<!-- Header with Date Filter -->
	<div class="cd-header">
		<div>
			<h2><span class="fas fa-chart-line" style="margin-right: 8px; color: #2a9df4;"></span>Executive Call Dashboard</h2>
			<div style="font-size:13px;color:#64748b;margin-top:4px;"><?php echo htmlspecialchars($domain_report_name); ?> · Leadership-ready metrics and agent detail</div>
		</div>
		<form class="cd-date-filter" method="get" id="cd-filter-form">
			<label>From:</label>
			<input type="date" name="start_date" id="cd-start-date" value="<?php echo htmlspecialchars($start_date); ?>">
			<label>To:</label>
			<input type="date" name="end_date" id="cd-end-date" value="<?php echo htmlspecialchars($end_date); ?>">
			<button type="submit"><span class="fas fa-filter"></span> Filter</button>
		</form>
	</div>

	<div class="cd-export-bar">
		<span class="cd-export-title"><span class="fas fa-file-excel" style="color:#217346;"></span> Board report</span>
		<label for="cd-export-dept" style="font-size:13px;color:#64748b;">Scope</label>
		<select id="cd-export-dept" aria-label="Export department scope">
			<option value="All">All departments</option>
			<option value="Sales">Sales</option>
			<option value="Billing">Billing</option>
			<option value="Support">Support</option>
		</select>
		<a href="#" id="cd-export-link" class="cd-download-btn" title="Download formatted Excel workbook">
			<span class="fas fa-download"></span> Download Excel
		</a>
	</div>

	<!-- Executive: target vs actual (mapped agents / departments only) -->
	<div class="cd-executive">
		<div class="cd-executive-top">
			<div>
				<h3><span class="fas fa-bullseye" style="margin-right:8px;opacity:0.9;"></span>What we need vs what we have</h3>
				<p class="cd-ex-sub">Targets below apply to mapped extensions only (same scope as department and agent tables). Your administrator can align the percentages with your formal SLA.</p>
			</div>
			<?php
			$all_three_ok = $kpi_answer_ok && $kpi_unanswered_ok && $kpi_daily_ok;
			$any_bad = !$kpi_answer_ok || !$kpi_unanswered_ok || !$kpi_daily_ok;
			$overall_badge_class = $all_three_ok ? 'ok' : (($any_bad && ($kpi_answer_ok || $kpi_unanswered_ok || $kpi_daily_ok)) ? 'warn' : 'bad');
			$overall_badge_text = $all_three_ok ? 'On target' : (($any_bad && ($kpi_answer_ok || $kpi_unanswered_ok || $kpi_daily_ok)) ? 'Mixed' : 'Needs attention');
			?>
			<span class="cd-executive-badge <?php echo $overall_badge_class; ?>"><span class="fas fa-flag-checkered"></span> <?php echo $overall_badge_text; ?></span>
		</div>
		<div class="cd-kpi-grid">
			<div class="cd-kpi-card">
				<div class="cd-kpi-label">Answer rate</div>
				<div class="cd-kpi-row"><span>Target</span><strong><?php echo (int)$kpi_targets['answer_rate_pct']; ?>%</strong></div>
				<div class="cd-kpi-row"><span>Actual</span><strong style="color:<?php echo $kpi_answer_ok ? '#6ee7b7' : '#fca5a5'; ?>;"><?php echo $card_answer_rate; ?>%</strong></div>
				<div class="cd-kpi-gap <?php echo $kpi_answer_gap >= 0 ? 'positive' : 'negative'; ?>">Gap: <?php echo ($kpi_answer_gap >= 0 ? '+' : '') . $kpi_answer_gap; ?> pts vs target</div>
			</div>
			<div class="cd-kpi-card">
				<div class="cd-kpi-label">Unanswered share (max)</div>
				<div class="cd-kpi-row"><span>Allowed up to</span><strong><?php echo (int)$kpi_targets['unanswered_max_pct']; ?>%</strong></div>
				<div class="cd-kpi-row"><span>Actual</span><strong style="color:<?php echo $kpi_unanswered_ok ? '#6ee7b7' : '#fca5a5'; ?>;"><?php echo $card_unanswered_pct; ?>%</strong></div>
				<div class="cd-kpi-gap <?php echo $kpi_unanswered_ok ? 'positive' : 'negative'; ?>"><?php echo $kpi_unanswered_ok ? 'Headroom: ' . $kpi_unanswered_gap . ' pts' : 'Over limit by ' . abs($kpi_unanswered_gap) . ' pts'; ?></div>
			</div>
			<div class="cd-kpi-card">
				<div class="cd-kpi-label">Daily volume (team avg)</div>
				<div class="cd-kpi-row"><span>Target / person / day</span><strong><?php echo (int)$kpi_targets['calls_per_agent_per_day']; ?></strong></div>
				<div class="cd-kpi-row"><span>Team average</span><strong style="color:<?php echo $kpi_daily_ok ? '#6ee7b7' : '#fca5a5'; ?>;"><?php echo $mapped_agent_count ? $team_avg_daily : '—'; ?></strong></div>
				<div class="cd-kpi-gap <?php echo $kpi_daily_ok ? 'positive' : 'negative'; ?>"><?php echo $report_day_span; ?> calendar day(s) · <?php echo $mapped_agent_count; ?> mapped agents · Org target <?php echo number_format($org_volume_target); ?> calls</div>
			</div>
			<div class="cd-kpi-card">
				<div class="cd-kpi-label">Volume (mapped agents)</div>
				<div class="cd-kpi-row"><span>Total calls</span><strong><?php echo number_format($card_total); ?></strong></div>
				<div class="cd-kpi-row"><span>Answered</span><strong style="color:#6ee7b7;"><?php echo number_format($card_answered); ?></strong></div>
				<div class="cd-kpi-gap neutral">Unanswered: <?php echo number_format($card_unanswered); ?> · In <?php echo number_format($card_incoming); ?> in / <?php echo number_format($card_outgoing); ?> out</div>
			</div>
		</div>
	</div>

	<!-- Summary Cards -->
	<div class="cd-cards">
		<div class="cd-card total">
			<div class="cd-card-value"><?php echo number_format($card_total); ?></div>
			<div class="cd-card-label">Total Calls</div>
		</div>
		<div class="cd-card incoming">
			<div class="cd-card-value"><?php echo number_format($card_incoming); ?></div>
			<div class="cd-card-label">Incoming</div>
		</div>
		<div class="cd-card outgoing">
			<div class="cd-card-value"><?php echo number_format($card_outgoing); ?></div>
			<div class="cd-card-label">Outgoing</div>
		</div>
		<div class="cd-card failed">
			<div class="cd-card-value"><?php echo number_format($card_unanswered); ?></div>
			<div class="cd-card-label">Unanswered</div>
		</div>
		<div class="cd-card rate">
			<div class="cd-card-value"><?php echo $card_answer_rate; ?>%</div>
			<div class="cd-card-label">Answer Rate</div>
		</div>
	</div>

	<!-- Charts Row: Doughnut + Line -->
	<div class="cd-chart-row">

		<!-- Call Status Breakdown Doughnut -->
		<div class="cd-panel">
			<div class="cd-panel-title">Call Status Breakdown</div>
			<div class="cd-chart-container cd-doughnut-container">
				<canvas id="statusDoughnutChart"></canvas>
			</div>
			<table class="cd-table" style="margin-top: 15px;">
				<tr><th>Status</th><th class="num">Count</th><th class="num">%</th></tr>
				<?php
				$status_data = [
					'Answered' => $answered,
					'No Answer' => $no_answer,
					'Busy' => $busy,
					'Missed' => $missed,
					'Voicemail' => $voicemail,
					'Cancelled' => $cancelled,
					'Failed' => $failed,
				];
				foreach ($status_data as $label => $count) {
					$pct = ($total_calls > 0) ? round(($count / $total_calls) * 100, 1) : 0;
					echo "<tr><td>{$label}</td><td class='num'>{$count}</td><td class='num'>{$pct}%</td></tr>\n";
				}
				?>
				<tr class="total-row"><td>TOTAL</td><td class="num"><?php echo $total_calls; ?></td><td class="num">100%</td></tr>
			</table>
		</div>

		<!-- Daily Call Trend Line Chart -->
		<div class="cd-panel">
			<div class="cd-panel-title">Daily Call Trend (<?php echo date('F Y', strtotime($start_date)); ?>)</div>
			<div class="cd-chart-container" style="height: 350px;">
				<canvas id="dailyTrendChart"></canvas>
			</div>
		</div>
	</div>

	<!-- Department Performance -->
	<div class="cd-dept-chart-row">
		<div class="cd-panel">
			<div class="cd-panel-title">Department Performance</div>
			<div class="cd-chart-container" style="height: 300px;">
				<canvas id="deptBarChart"></canvas>
			</div>
		</div>
		<div class="cd-panel">
			<div class="cd-panel-title">Department Summary</div>
			<table class="cd-table">
				<tr>
					<th>Department</th>
					<th class="num">Agents</th>
					<th class="num">Total</th>
					<th class="num">Answered</th>
					<th class="num">Unanswered</th>
					<th class="num">Vol target<?php echo '<br><span style="font-weight:400;font-size:10px;">(' . (int)$kpi_targets['calls_per_agent_per_day'] . '/agent/day)</span>'; ?></th>
					<th class="num">% of vol tgt</th>
					<th class="num">Target</th>
					<th class="num">vs Target</th>
					<th class="num">Answer Rate</th>
				</tr>
				<?php
				$dept_order = ['Sales', 'Billing', 'Support'];
				$dept_total_agents = 0;
				$dept_total_calls = 0;
				$dept_total_answered = 0;
				$dept_total_unanswered = 0;
				$dept_total_vol_target = 0;
				foreach ($dept_order as $dept_name) {
					$d = $departments[$dept_name] ?? ['agents' => 0, 'total_calls' => 0, 'answered' => 0, 'unanswered' => 0, 'failed' => 0];
					$dept_rate = ($d['total_calls'] > 0) ? round(($d['answered'] / $d['total_calls']) * 100, 1) : 0;
					$tgt = (int)$kpi_targets['answer_rate_pct'];
					$dept_gap = round($dept_rate - $tgt, 1);
					$gap_html = ($dept_gap >= 0 ? '+' : '') . $dept_gap . ' pts';
					$gap_color = ($dept_gap >= 0) ? '#166534' : '#b91c1c';
					$badge_class = 'cd-badge-' . strtolower($dept_name);
					$dept_vol_target = $d['agents'] * $report_day_span * $kpi_targets['calls_per_agent_per_day'];
					$dept_vol_pct = ($dept_vol_target > 0) ? round(($d['total_calls'] / $dept_vol_target) * 100, 1) : 0;
					$vol_pct_color = ($dept_vol_pct >= 100) ? '#166534' : (($dept_vol_pct >= 80) ? '#b45309' : '#b91c1c');
					$dept_total_agents += $d['agents'];
					$dept_total_calls += $d['total_calls'];
					$dept_total_answered += $d['answered'];
					$dept_total_unanswered += $d['unanswered'];
					$dept_total_vol_target += $dept_vol_target;
					echo "<tr>";
					echo "<td><span class='cd-badge {$badge_class}'>{$dept_name}</span></td>";
					echo "<td class='num'>{$d['agents']}</td>";
					echo "<td class='num'>".number_format($d['total_calls'])."</td>";
					echo "<td class='num'>".number_format($d['answered'])."</td>";
					echo "<td class='num'>".number_format($d['unanswered'])."</td>";
					echo "<td class='num'>".number_format($dept_vol_target)."</td>";
					echo "<td class='num' style='font-weight:600;color:{$vol_pct_color};'>{$dept_vol_pct}%</td>";
					echo "<td class='num'>{$tgt}%</td>";
					echo "<td class='num' style='font-weight:600;color:{$gap_color};'>{$gap_html}</td>";
					echo "<td class='num'>";
					echo "<div style='display:flex;align-items:center;justify-content:center;gap:8px;'>";
					echo "<span>{$dept_rate}%</span>";
					$bar_color = ($dept_rate >= 80) ? '#03c04a' : (($dept_rate >= 60) ? '#f59e0b' : '#ef4444');
					echo "<div class='cd-progress' style='width:60px;'><div class='cd-progress-bar' style='width:{$dept_rate}%;background:{$bar_color};'></div></div>";
					echo "</div></td>";
					echo "</tr>\n";
				}
				$overall_rate = ($dept_total_calls > 0) ? round(($dept_total_answered / $dept_total_calls) * 100, 1) : 0;
				$overall_gap = round($overall_rate - (int)$kpi_targets['answer_rate_pct'], 1);
				$overall_gap_color = ($overall_gap >= 0) ? '#166534' : '#b91c1c';
				$overall_vol_pct = ($dept_total_vol_target > 0) ? round(($dept_total_calls / $dept_total_vol_target) * 100, 1) : 0;
				$overall_vol_color = ($overall_vol_pct >= 100) ? '#166534' : (($overall_vol_pct >= 80) ? '#b45309' : '#b91c1c');
				echo "<tr class='total-row'>";
				echo "<td>TOTAL</td>";
				echo "<td class='num'>{$dept_total_agents}</td>";
				echo "<td class='num'>".number_format($dept_total_calls)."</td>";
				echo "<td class='num'>".number_format($dept_total_answered)."</td>";
				echo "<td class='num'>".number_format($dept_total_unanswered)."</td>";
				echo "<td class='num'>".number_format($dept_total_vol_target)."</td>";
				echo "<td class='num' style='color:{$overall_vol_color};'>{$overall_vol_pct}%</td>";
				echo "<td class='num'>".(int)$kpi_targets['answer_rate_pct']."%</td>";
				echo "<td class='num' style='color:{$overall_gap_color};'>".($overall_gap >= 0 ? '+' : '') . $overall_gap . " pts</td>";
				echo "<td class='num'>{$overall_rate}%</td>";
				echo "</tr>";
				?>
			</table>
		</div>
	</div>

	<!-- Agent Performance Table -->
	<div class="cd-panel" style="margin-bottom: 25px;">
		<div class="cd-panel-title">Agent Performance</div>
		<div style="overflow-x: auto;">
			<table class="cd-agent-table">
				<thead>
					<tr class="cd-group-header">
						<th colspan="3" class="cd-grp cd-grp-agent">Agent Info</th>
						<th colspan="7" class="cd-grp cd-grp-calls">Call Volume &amp; <?php echo (int)$kpi_targets['calls_per_agent_per_day']; ?>/day target</th>
						<th colspan="3" class="cd-grp cd-grp-status">Unanswered Breakdown</th>
						<th class="cd-grp cd-grp-rate">Result</th>
					</tr>
					<tr class="cd-col-header">
						<th class="cd-col-agent" style="width:55px;">Ext</th>
						<th class="cd-col-agent">Name</th>
						<th class="cd-col-agent" style="width:90px;">Dept</th>
						<th class="cd-col-calls num" style="width:70px;">Total</th>
						<th class="cd-col-calls num" style="width:82px;" title="Period = <?php echo (int)$report_day_span; ?> day(s)">Period tgt</th>
						<th class="cd-col-calls num" style="width:72px;">Daily ø</th>
						<th class="cd-col-calls num" style="width:78px;">vs <?php echo (int)$kpi_targets['calls_per_agent_per_day']; ?>/d</th>
						<th class="cd-col-calls num" style="width:95px;">Unique Num</th>
						<th class="cd-col-calls num" style="width:80px;">Answered</th>
						<th class="cd-col-calls num" style="width:80px;">Unanswered</th>
						<th class="cd-col-status num" style="width:65px;">Failed</th>
						<th class="cd-col-status num" style="width:65px;">Missed</th>
						<th class="cd-col-status num" style="width:80px;">No Answer</th>
						<th class="cd-col-rate num" style="min-width:120px;">Answer Rate</th>
					</tr>
				</thead>
				<tbody>
				<?php
				$grand_total = 0;
				$grand_answered = 0;
				$grand_unanswered = 0;
				$grand_failed = 0;
				$grand_missed = 0;
				$grand_no_answer = 0;
				$grand_unique = 0;
				if (is_array($agent_data)) {
					foreach ($agent_data as $agent) {
						$ext = htmlspecialchars($agent['ext']);
						$name = htmlspecialchars($agent['agent_name'] ?? $ext);
						$dept = $agent['department'];
						$a_total = $agent['total_calls'];
						$a_answered = $agent['answered'];
						$a_incoming = $agent['incoming'];
						$a_outgoing = $agent['outgoing'];
						$a_failed = $agent['failed'];
						$a_missed = $agent['missed'];
						$a_no_answer = $agent['no_answer'];
						$a_unanswered = $a_total - $a_answered;
						$a_internal = $a_total - $a_incoming - $a_outgoing;
						if ($a_internal < 0) $a_internal = 0;
						$a_rate = ($a_total > 0) ? round(($a_answered / $a_total) * 100, 1) : 0;

						$a_unique = $agent['unique_numbers'] ?? 0;
						$a_period_tgt = $report_day_span * $kpi_targets['calls_per_agent_per_day'];
						$a_daily_avg = ($report_day_span > 0) ? round($a_total / $report_day_span, 1) : 0;
						$a_vs_60 = round($a_daily_avg - $kpi_targets['calls_per_agent_per_day'], 1);
						$vs60_color = ($a_vs_60 >= 0) ? '#166534' : '#b91c1c';

						$grand_total += $a_total;
						$grand_answered += $a_answered;
						$grand_unanswered += $a_unanswered;
						$grand_failed += $a_failed;
						$grand_missed += $a_missed;
						$grand_no_answer += $a_no_answer;
						$grand_unique += $a_unique;

						$badge_class = 'cd-badge-' . strtolower($dept);
						$bar_color = ($a_rate >= 80) ? '#03c04a' : (($a_rate >= 60) ? '#f59e0b' : '#ef4444');
						$rate_bg = ($a_rate >= 80) ? '#f0fdf4' : (($a_rate >= 60) ? '#fffbeb' : '#fef2f2');

						$tip_internal = ($a_internal > 0) ? "<div class='cd-tip-row'><span>Internal</span><span>{$a_internal}</span></div>" : "";

						echo "<tr>";
						// Agent Info
						echo "<td class='cd-col-agent'>{$ext}</td>";
						echo "<td class='cd-col-agent cd-agent-name'>{$name}</td>";
						echo "<td class='cd-col-agent'><span class='cd-badge {$badge_class}'>{$dept}</span></td>";
						// Call Volume
						echo "<td class='cd-col-calls num cd-total-tip'><strong>{$a_total}</strong>";
						echo "<div class='cd-tip-box'>";
						echo "<div class='cd-tip-head'>By Status</div>";
						echo "<div class='cd-tip-row'><span>Answered</span><span>{$a_answered}</span></div>";
						echo "<div class='cd-tip-row'><span>Failed</span><span>{$a_failed}</span></div>";
						echo "<div class='cd-tip-row'><span>Missed</span><span>{$a_missed}</span></div>";
						echo "<div class='cd-tip-row'><span>No Answer</span><span>{$a_no_answer}</span></div>";
						echo "<hr class='cd-tip-hr'>";
						echo "<div class='cd-tip-head'>By Direction</div>";
						echo "<div class='cd-tip-row'><span>Incoming</span><span>{$a_incoming}</span></div>";
						echo "<div class='cd-tip-row'><span>Outgoing</span><span>{$a_outgoing}</span></div>";
						echo $tip_internal;
						echo "<hr class='cd-tip-hr'>";
						echo "<div class='cd-tip-row cd-tip-total-row'><span>Total</span><span>{$a_total}</span></div>";
						echo "</div></td>";
						echo "<td class='cd-col-calls num' title=\"" . (int)$report_day_span . " days × " . (int)$kpi_targets['calls_per_agent_per_day'] . "\">{$a_period_tgt}</td>";
						echo "<td class='cd-col-calls num'>{$a_daily_avg}</td>";
						echo "<td class='cd-col-calls num' style='font-weight:600;color:{$vs60_color};'>" . ($a_vs_60 >= 0 ? '+' : '') . "{$a_vs_60}</td>";
						echo "<td class='cd-col-calls num' style='color:#8b5cf6;font-weight:600;'>{$a_unique}</td>";
						echo "<td class='cd-col-calls num cd-answered'>{$a_answered}</td>";
						echo "<td class='cd-col-calls num cd-unanswered'>{$a_unanswered}</td>";
						// Unanswered Breakdown
						echo "<td class='cd-col-status num'>{$a_failed}</td>";
						echo "<td class='cd-col-status num'>{$a_missed}</td>";
						echo "<td class='cd-col-status num'>{$a_no_answer}</td>";
						// Answer Rate
						echo "<td class='cd-col-rate num' style='background:{$rate_bg};'>";
						echo "<div style='display:flex;align-items:center;justify-content:center;gap:8px;'>";
						echo "<strong style='color:{$bar_color};font-size:14px;'>{$a_rate}%</strong>";
						echo "<div class='cd-progress' style='width:60px;'><div class='cd-progress-bar' style='width:{$a_rate}%;background:{$bar_color};'></div></div>";
						echo "</div></td>";
						echo "</tr>\n";
					}
				}
				$grand_rate = ($grand_total > 0) ? round(($grand_answered / $grand_total) * 100, 1) : 0;
				$grand_bar = ($grand_rate >= 80) ? '#03c04a' : (($grand_rate >= 60) ? '#f59e0b' : '#ef4444');
				$grand_period_tgt_sum = $mapped_agent_count * $report_day_span * $kpi_targets['calls_per_agent_per_day'];
				$grand_vs_60_sum = round($team_avg_daily - $kpi_targets['calls_per_agent_per_day'], 1);
				$grand_vs_60_color = ($grand_vs_60_sum >= 0) ? '#166534' : '#b91c1c';
				echo "<tr class='cd-agent-total'>";
				echo "<td colspan='3'>TOTAL <span style='color:#888;'>(".count($agent_data ?? [])." Agents)</span></td>";
				echo "<td class='num'><strong>".number_format($grand_total)."</strong></td>";
				echo "<td class='num'>".number_format($grand_period_tgt_sum)."</td>";
				echo "<td class='num'><strong>{$team_avg_daily}</strong></td>";
				echo "<td class='num' style='font-weight:700;color:{$grand_vs_60_color};'>".($grand_vs_60_sum >= 0 ? '+' : '') . "{$grand_vs_60_sum}</td>";
				echo "<td class='num' style='color:#8b5cf6;font-weight:700;'>".number_format($grand_unique)."</td>";
				echo "<td class='num'>".number_format($grand_answered)."</td>";
				echo "<td class='num'>".number_format($grand_unanswered)."</td>";
				echo "<td class='num'>".number_format($grand_failed)."</td>";
				echo "<td class='num'>".number_format($grand_missed)."</td>";
				echo "<td class='num'>".number_format($grand_no_answer)."</td>";
				echo "<td class='num'><strong style='color:{$grand_bar};font-size:14px;'>{$grand_rate}%</strong></td>";
				echo "</tr>";
				?>
				</tbody>
			</table>
		</div>
	</div>

	<!-- Individual Number Call Count per Agent -->
	<div class="cd-panel cd-number-section">
		<div class="cd-panel-title">Individual Number Call Count (Agent Wise)</div>
		<div class="cd-number-filter">
			<input type="text" id="cd-number-search" placeholder="Search phone number..." onkeyup="cdFilterNumbers()">
			<select id="cd-agent-filter" onchange="cdFilterNumbers()">
				<option value="">All Agents</option>
				<?php
				foreach ($agent_data as $a) {
					echo "<option value='".htmlspecialchars($a['ext'])."'>".htmlspecialchars($a['ext'].' - '.($a['agent_name'] ?? $a['ext']))."</option>\n";
				}
				?>
			</select>
			<select id="cd-dir-filter" onchange="cdFilterNumbers()">
				<option value="">All Directions</option>
				<option value="inbound">Incoming</option>
				<option value="outbound">Outgoing</option>
				<option value="local">Internal</option>
			</select>
		</div>
		<div id="cd-number-groups">
		<?php
		// find max call count for bar width calculation
		$max_count = 1;
		foreach ($number_by_agent as $ext => $numbers) {
			foreach ($numbers as $n) {
				if ($n['call_count'] > $max_count) $max_count = $n['call_count'];
			}
		}

		foreach ($agent_data as $agent) {
			$ext = $agent['ext'];
			if (!isset($number_by_agent[$ext]) || empty($number_by_agent[$ext])) continue;
			$numbers = $number_by_agent[$ext];
			$num_count = count($numbers);
			$agent_name_safe = htmlspecialchars($agent['agent_name'] ?? $ext);
			$dept = $extension_departments[$ext] ?? 'Other';
			$badge_class = 'cd-badge-' . strtolower($dept);
		?>
		<div class="cd-agent-group" data-ext="<?php echo $ext; ?>">
			<div class="cd-agent-group-header" onclick="cdToggleGroup(this)">
				<span class="cd-agent-ext"><?php echo $ext; ?></span>
				<span class="cd-agent-label"><?php echo $agent_name_safe; ?></span>
				<span class="cd-badge <?php echo $badge_class; ?>" style="font-size:10px;"><?php echo $dept; ?></span>
				<span class="cd-agent-count"><?php echo $num_count; ?> numbers &bull; <?php echo $agent['total_calls']; ?> calls</span>
				<span class="cd-toggle-icon fas fa-chevron-down"></span>
			</div>
			<div class="cd-number-table-wrap">
				<table class="cd-number-table">
					<thead>
						<tr>
							<th style="width:40px;">#</th>
							<th>Phone Number</th>
							<th style="width:90px;">Direction</th>
							<th style="width:100px;">Calls</th>
							<th style="width:80px;" class="num">Answered</th>
							<th style="width:90px;" class="num">Unanswered</th>
							<th style="width:140px;">Last Call</th>
						</tr>
					</thead>
					<tbody>
					<?php
					$sn = 0;
					foreach ($numbers as $n) {
						$sn++;
						$phone = htmlspecialchars($n['phone_number'] ?? 'Unknown');
						$dir = $n['direction'];
						$dir_label = ($dir === 'inbound') ? "<span class='cd-dir-in'>Incoming</span>" :
							(($dir === 'outbound') ? "<span class='cd-dir-out'>Outgoing</span>" : "<span class='cd-dir-local'>Internal</span>");
						$bar_width = round(($n['call_count'] / $max_count) * 80);
						$last_call = !empty($n['last_call']) ? date('d M H:i', strtotime($n['last_call'])) : '-';
						$ans_color = ($n['answered'] > 0) ? '#166534' : '#888';
						$unans_color = ($n['unanswered'] > 0) ? '#dc2626' : '#888';

						echo "<tr data-phone='{$phone}' data-dir='{$dir}'>";
						echo "<td class='num' style='color:#aaa;'>{$sn}</td>";
						echo "<td><strong>{$phone}</strong></td>";
						echo "<td>{$dir_label}</td>";
						echo "<td><span class='cd-call-bar' style='width:{$bar_width}px;'></span><strong>{$n['call_count']}</strong></td>";
						echo "<td class='num' style='color:{$ans_color};font-weight:600;'>{$n['answered']}</td>";
						echo "<td class='num' style='color:{$unans_color};font-weight:".($n['unanswered'] > 0 ? '600' : '400').";'>{$n['unanswered']}</td>";
						echo "<td style='font-size:12px;color:#666;'>{$last_call}</td>";
						echo "</tr>\n";
					}
					?>
					</tbody>
				</table>
			</div>
		</div>
		<?php } ?>
		</div>
	</div>

</div>

<!-- Chart.js Scripts -->
<script src="<?php echo PROJECT_PATH; ?>/resources/chartjs/chart.min.js"></script>
<script>

// ---- Call Status Doughnut Chart ----
new Chart(document.getElementById('statusDoughnutChart').getContext('2d'), {
	type: 'doughnut',
	data: {
		labels: ['Answered', 'No Answer', 'Busy', 'Missed', 'Voicemail', 'Cancelled', 'Failed'],
		datasets: [{
			data: [
				<?php echo $answered; ?>,
				<?php echo $no_answer; ?>,
				<?php echo $busy; ?>,
				<?php echo $missed; ?>,
				<?php echo $voicemail; ?>,
				<?php echo $cancelled; ?>,
				<?php echo $failed; ?>
			],
			backgroundColor: [
				'#03c04a',
				'#f59e0b',
				'#ef4444',
				'#ff6b6b',
				'#8b5cf6',
				'#6b7280',
				'#dc2626'
			],
			borderWidth: 2,
			borderColor: '#fff'
		}]
	},
	options: {
		responsive: true,
		maintainAspectRatio: true,
		cutout: '60%',
		plugins: {
			legend: {
				display: true,
				position: 'bottom',
				labels: {
					padding: 12,
					usePointStyle: true,
					pointStyle: 'circle',
					font: { size: 11 }
				}
			},
			tooltip: {
				callbacks: {
					label: function(ctx) {
						var total = ctx.dataset.data.reduce((a, b) => a + b, 0);
						var pct = total > 0 ? ((ctx.parsed / total) * 100).toFixed(1) : 0;
						return ctx.label + ': ' + ctx.parsed + ' (' + pct + '%)';
					}
				}
			}
		}
	},
	plugins: [{
		id: 'centerText',
		beforeDraw(chart) {
			const {ctx, chartArea: {top, width, height}} = chart;
			ctx.save();
			ctx.font = 'bold 28px Arial';
			ctx.textBaseline = 'middle';
			ctx.textAlign = 'center';
			ctx.fillStyle = '#333';
			ctx.fillText('<?php echo $answer_rate; ?>%', width / 2, top + height / 2 - 8);
			ctx.font = '12px Arial';
			ctx.fillStyle = '#888';
			ctx.fillText('Answer Rate', width / 2, top + height / 2 + 16);
			ctx.restore();
		}
	}]
});

// ---- Daily Call Trend Line Chart ----
new Chart(document.getElementById('dailyTrendChart').getContext('2d'), {
	type: 'line',
	data: {
		labels: <?php echo json_encode($daily_labels); ?>,
		datasets: [
			{
				label: 'Total Calls',
				data: <?php echo json_encode($daily_total); ?>,
				borderColor: '#2a9df4',
				backgroundColor: 'rgba(42, 157, 244, 0.1)',
				fill: true,
				tension: 0.3,
				pointRadius: 3,
				pointHoverRadius: 6,
				borderWidth: 2
			},
			{
				label: 'Answered',
				data: <?php echo json_encode($daily_answered); ?>,
				borderColor: '#03c04a',
				backgroundColor: 'rgba(3, 192, 74, 0.05)',
				fill: false,
				tension: 0.3,
				pointRadius: 2,
				pointHoverRadius: 5,
				borderWidth: 2
			},
			{
				label: 'Incoming',
				data: <?php echo json_encode($daily_incoming); ?>,
				borderColor: '#8b5cf6',
				fill: false,
				tension: 0.3,
				pointRadius: 2,
				pointHoverRadius: 5,
				borderWidth: 1.5,
				borderDash: [5, 3]
			},
			{
				label: 'Outgoing',
				data: <?php echo json_encode($daily_outgoing); ?>,
				borderColor: '#f59e0b',
				fill: false,
				tension: 0.3,
				pointRadius: 2,
				pointHoverRadius: 5,
				borderWidth: 1.5,
				borderDash: [5, 3]
			},
			{
				label: 'Failed',
				data: <?php echo json_encode($daily_failed); ?>,
				borderColor: '#ef4444',
				fill: false,
				tension: 0.3,
				pointRadius: 2,
				pointHoverRadius: 5,
				borderWidth: 1.5
			}
		]
	},
	options: {
		responsive: true,
		maintainAspectRatio: false,
		interaction: {
			mode: 'index',
			intersect: false
		},
		plugins: {
			legend: {
				display: true,
				position: 'top',
				labels: {
					usePointStyle: true,
					pointStyle: 'line',
					font: { size: 11 },
					padding: 15
				}
			},
			tooltip: {
				mode: 'index',
				intersect: false
			}
		},
		scales: {
			x: {
				grid: { display: false },
				ticks: { font: { size: 10 }, maxRotation: 45 }
			},
			y: {
				beginAtZero: true,
				grid: { color: 'rgba(0,0,0,0.05)' },
				ticks: { font: { size: 11 } }
			}
		}
	}
});

// ---- Department Performance Bar Chart ----
new Chart(document.getElementById('deptBarChart').getContext('2d'), {
	type: 'bar',
	data: {
		labels: <?php echo json_encode(array_keys($departments)); ?>,
		datasets: [
			{
				label: 'Total Calls',
				data: <?php echo json_encode(array_values(array_map(function($d) { return $d['total_calls']; }, $departments))); ?>,
				backgroundColor: 'rgba(42, 157, 244, 0.7)',
				borderColor: '#2a9df4',
				borderWidth: 1,
				borderRadius: 4
			},
			{
				label: 'Answered',
				data: <?php echo json_encode(array_values(array_map(function($d) { return $d['answered']; }, $departments))); ?>,
				backgroundColor: 'rgba(3, 192, 74, 0.7)',
				borderColor: '#03c04a',
				borderWidth: 1,
				borderRadius: 4
			},
			{
				label: 'Unanswered',
				data: <?php echo json_encode(array_values(array_map(function($d) { return $d['unanswered']; }, $departments))); ?>,
				backgroundColor: 'rgba(239, 68, 68, 0.7)',
				borderColor: '#ef4444',
				borderWidth: 1,
				borderRadius: 4
			}
		]
	},
	options: {
		responsive: true,
		maintainAspectRatio: false,
		plugins: {
			legend: {
				display: true,
				position: 'top',
				labels: {
					usePointStyle: true,
					pointStyle: 'rect',
					font: { size: 11 },
					padding: 12
				}
			}
		},
		scales: {
			x: {
				grid: { display: false }
			},
			y: {
				beginAtZero: true,
				grid: { color: 'rgba(0,0,0,0.05)' }
			}
		}
	}
});

// ---- Individual Number Section: Toggle & Filter ----
function cdToggleGroup(header) {
	var wrap = header.nextElementSibling;
	if (wrap.style.display === 'none') {
		wrap.style.display = '';
		header.classList.remove('collapsed');
	} else {
		wrap.style.display = 'none';
		header.classList.add('collapsed');
	}
}

(function() {
	var exportBase = 'call_dashboard_export.php';
	function cdUpdateExportLink() {
		var sd = document.getElementById('cd-start-date');
		var ed = document.getElementById('cd-end-date');
		var dept = document.getElementById('cd-export-dept');
		var a = document.getElementById('cd-export-link');
		if (!sd || !ed || !dept || !a) return;
		var q = 'start_date=' + encodeURIComponent(sd.value) + '&end_date=' + encodeURIComponent(ed.value) + '&dept=' + encodeURIComponent(dept.value);
		a.href = exportBase + '?' + q;
	}
	function cdInitExportLink() {
		cdUpdateExportLink();
		var deptEl = document.getElementById('cd-export-dept');
		var form = document.getElementById('cd-filter-form');
		if (deptEl) deptEl.addEventListener('change', cdUpdateExportLink);
		if (form) form.addEventListener('submit', function() { setTimeout(cdUpdateExportLink, 0); });
		['cd-start-date','cd-end-date'].forEach(function(id) {
			var el = document.getElementById(id);
			if (el) el.addEventListener('change', cdUpdateExportLink);
		});
	}
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', cdInitExportLink);
	} else {
		cdInitExportLink();
	}
})();

function cdFilterNumbers() {
	var search = document.getElementById('cd-number-search').value.toLowerCase();
	var agentFilter = document.getElementById('cd-agent-filter').value;
	var dirFilter = document.getElementById('cd-dir-filter').value;
	var groups = document.querySelectorAll('.cd-agent-group');

	groups.forEach(function(group) {
		var ext = group.getAttribute('data-ext');
		// agent filter
		if (agentFilter && ext !== agentFilter) {
			group.style.display = 'none';
			return;
		}
		group.style.display = '';

		var rows = group.querySelectorAll('tbody tr');
		var visibleCount = 0;
		rows.forEach(function(row) {
			var phone = row.getAttribute('data-phone') || '';
			var dir = row.getAttribute('data-dir') || '';
			var showPhone = !search || phone.toLowerCase().indexOf(search) !== -1;
			var showDir = !dirFilter || dir === dirFilter;
			if (showPhone && showDir) {
				row.style.display = '';
				visibleCount++;
			} else {
				row.style.display = 'none';
			}
		});
		// hide entire group if no rows match
		if (visibleCount === 0 && (search || dirFilter)) {
			group.style.display = 'none';
		}
	});
}

</script>

<?php

//include footer
	require_once "resources/footer.php";

?>
