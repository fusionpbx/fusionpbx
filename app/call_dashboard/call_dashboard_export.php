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

// Excel exports can exceed default PHP max_execution_time (30s)
	set_time_limit(240);
	ini_set('max_execution_time', '240');

//set timezone
	$time_zone = $_SESSION['domain']['time_zone']['name'] ?? 'UTC';

//get date range from request or default to current month
	$start_date = $_GET['start_date'] ?? date('Y-m-01');
	$end_date = $_GET['end_date'] ?? date('Y-m-d');
	$start_stamp = $start_date . ' 00:00:00';
	$end_stamp = $end_date . ' 23:59:59';
	$report_day_span = max(1, (new DateTime($start_date))->diff(new DateTime($end_date))->days + 1);

//get export format
	$format = $_GET['format'] ?? 'csv';

//get department filter (default: full org for leadership exports)
	$dept_filter = $_GET['dept'] ?? 'All';

// base url for recording downloads
	$base_url = ($_SERVER['HTTPS'] ?? '' === 'on' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
	$recording_base = $base_url . PROJECT_PATH . '/app/xml_cdr/download.php';

// ============================================================
// DEPARTMENT MAPPING
// ============================================================
	$extension_departments = [
		'102' => 'Sales', '103' => 'Sales', '104' => 'Sales', '105' => 'Sales',
		'106' => 'Sales', '107' => 'Sales', '108' => 'Sales', '109' => 'Sales',
		'110' => 'Sales', '111' => 'Billing', '112' => 'Billing', '113' => 'Billing',
		'114' => 'Billing', '115' => 'Support', '116' => 'Support', '117' => 'Support',
		'118' => 'Support', '119' => 'Support', '120' => 'Sales', '121' => 'Sales',
		'122' => 'Sales', '123' => 'Sales', '124' => 'Sales', '125' => 'Sales',
	];

	$kpi_targets = [
		'answer_rate_pct' => 80,
		'unanswered_max_pct' => 35,
		'calls_per_agent_per_day' => 60,
	];
	$domain_report_name = $_SESSION['domain_name'] ?? 'Organization';

// ============================================================
// QUERY 1: Per-extension agent summary
// ============================================================
	$sql = "SELECT ";
	$sql .= "e.extension AS ext, ";
	$sql .= "COALESCE(e.effective_caller_id_name, e.description) AS agent_name, ";
	$sql .= "COUNT(c.xml_cdr_uuid) AS total_calls, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.direction = 'inbound') AS incoming, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.direction = 'outbound') AS outgoing, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE (c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AND (c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE'))) AS failed, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE (c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AND c.missed_call = true AND NOT (c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE'))) AS missed, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE (c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AND NOT (c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE')) AND (c.missed_call IS DISTINCT FROM true)) AS no_answer, ";
	$sql .= "COUNT(c.xml_cdr_uuid) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL AND c.record_name IS NOT NULL AND c.record_name != '') AS has_recording, ";
	$sql .= "COALESCE(SUM(c.duration) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL), 0) AS total_talk_time, ";
	$sql .= "COALESCE(ROUND(AVG(c.duration) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL)), 0) AS avg_talk_time ";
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

	$agent_data = [];
	if (is_array($agent_data_raw)) {
		foreach ($agent_data_raw as $row) {
			if (!isset($extension_departments[$row['ext']])) continue;
			$row['department'] = $extension_departments[$row['ext']];
			// filter by selected department
			if ($dept_filter !== 'All' && $row['department'] !== $dept_filter) continue;
			$row['agent_name'] = $row['agent_name'] ?? $row['ext'];
			$agent_data[] = $row;
		}
	}
	usort($agent_data, function($a, $b) {
		if ($b['total_calls'] != $a['total_calls']) return $b['total_calls'] - $a['total_calls'];
		return strcmp($a['ext'], $b['ext']);
	});

// build list of filtered extensions for SQL IN clause
	$filtered_exts = array_column($agent_data, 'ext');

// ============================================================
// QUERY 2: Date-wise summary (filtered by department extensions)
// ============================================================
	$sql = "SELECT ";
	$sql .= "CAST(c.start_stamp AS date) AS call_date, ";
	$sql .= "COUNT(*) AS total_calls, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(*) FILTER(WHERE c.direction = 'inbound') AS incoming, ";
	$sql .= "COUNT(*) FILTER(WHERE c.direction = 'outbound') AS outgoing, ";
	$sql .= "COUNT(*) FILTER(WHERE c.missed_call = true) AS missed, ";
	$sql .= "COUNT(*) FILTER(WHERE c.status = 'failed' OR c.hangup_cause IN ('NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE')) AS failed, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL AND c.record_name IS NOT NULL AND c.record_name != '') AS has_recording ";
	$sql .= "FROM v_xml_cdr c ";
	$sql .= "INNER JOIN v_extensions e ON c.extension_uuid = e.extension_uuid ";
	$sql .= "WHERE c.domain_uuid = :domain_uuid ";
	$sql .= "AND c.start_stamp >= :start_stamp::timestamptz ";
	$sql .= "AND c.start_stamp <= :end_stamp::timestamptz ";
	$sql .= "AND (c.leg = 'a' OR c.leg IS NULL) ";
	// filter by extension numbers
	if (!empty($filtered_exts)) {
		$ext_placeholders = [];
		foreach ($filtered_exts as $i => $ext) {
			$ext_placeholders[] = ':ext_' . $i;
			$parameters['ext_' . $i] = $ext;
		}
		$sql .= "AND e.extension IN (" . implode(',', $ext_placeholders) . ") ";
	} else {
		$sql .= "AND 1=0 "; // no extensions matched
	}
	$sql .= "GROUP BY CAST(c.start_stamp AS date) ";
	$sql .= "ORDER BY call_date ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp'] = $start_stamp;
	$parameters['end_stamp'] = $end_stamp;
	$daily_data = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

// ============================================================
// QUERY 3: Per-agent number-wise call count
// ============================================================
	$sql = "SELECT ";
	$sql .= "e.extension AS ext, ";
	$sql .= "COALESCE(e.effective_caller_id_name, e.description) AS agent_name, ";
	$sql .= "CASE WHEN c.direction = 'inbound' THEN c.caller_id_number ELSE c.destination_number END AS phone_number, ";
	$sql .= "COUNT(*) AS call_count, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NULL OR c.bridge_uuid IS NULL) AS unanswered, ";
	$sql .= "COUNT(*) FILTER(WHERE c.answer_stamp IS NOT NULL AND c.bridge_uuid IS NOT NULL AND c.record_name IS NOT NULL AND c.record_name != '') AS has_recording ";
	$sql .= "FROM v_extensions e ";
	$sql .= "INNER JOIN v_xml_cdr c ON c.extension_uuid = e.extension_uuid ";
	$sql .= "AND c.domain_uuid = :domain_uuid2 ";
	$sql .= "AND c.start_stamp >= :start_stamp2::timestamptz ";
	$sql .= "AND c.start_stamp <= :end_stamp2::timestamptz ";
	$sql .= "AND (c.leg = 'a' OR c.leg IS NULL) ";
	$sql .= "WHERE e.domain_uuid = :domain_uuid ";
	$sql .= "AND e.enabled = 'true' ";
	$sql .= "GROUP BY e.extension, agent_name, phone_number ";
	$sql .= "ORDER BY e.extension, call_count DESC ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['domain_uuid2'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp2'] = $start_stamp;
	$parameters['end_stamp2'] = $end_stamp;
	$number_data = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

	// filter to department extensions
	$number_data_filtered = [];
	if (is_array($number_data)) {
		foreach ($number_data as $row) {
			if (!isset($extension_departments[$row['ext']])) continue;
			if ($dept_filter !== 'All' && ($extension_departments[$row['ext']] ?? '') !== $dept_filter) continue;
			$number_data_filtered[] = $row;
		}
	}

// ============================================================
// QUERY 4: Detailed call records for each agent (with recording link)
// ============================================================
	$sql = "SELECT ";
	$sql .= "e.extension AS ext, ";
	$sql .= "COALESCE(e.effective_caller_id_name, e.description) AS agent_name, ";
	$sql .= "c.xml_cdr_uuid, ";
	$sql .= "c.direction, ";
	$sql .= "c.caller_id_name, ";
	$sql .= "c.caller_id_number, ";
	$sql .= "c.destination_number, ";
	$sql .= "c.start_stamp, ";
	$sql .= "c.answer_stamp, ";
	$sql .= "c.end_stamp, ";
	$sql .= "c.duration, ";
	$sql .= "c.billsec, ";
	$sql .= "c.status, ";
	$sql .= "c.hangup_cause, ";
	$sql .= "c.missed_call, ";
	$sql .= "c.bridge_uuid, ";
	$sql .= "c.record_name, ";
	$sql .= "c.record_path ";
	$sql .= "FROM v_extensions e ";
	$sql .= "INNER JOIN v_xml_cdr c ON c.extension_uuid = e.extension_uuid ";
	$sql .= "AND c.domain_uuid = :domain_uuid2 ";
	$sql .= "AND c.start_stamp >= :start_stamp2::timestamptz ";
	$sql .= "AND c.start_stamp <= :end_stamp2::timestamptz ";
	$sql .= "AND (c.leg = 'a' OR c.leg IS NULL) ";
	$sql .= "WHERE e.domain_uuid = :domain_uuid ";
	$sql .= "AND e.enabled = 'true' ";
	$sql .= "ORDER BY e.extension ASC, c.start_stamp DESC ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['domain_uuid2'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp2'] = $start_stamp;
	$parameters['end_stamp2'] = $end_stamp;
	$detail_data = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

	// filter to department extensions
	$detail_data_filtered = [];
	if (is_array($detail_data)) {
		foreach ($detail_data as $row) {
			if (!isset($extension_departments[$row['ext']])) continue;
			if ($dept_filter !== 'All' && ($extension_departments[$row['ext']] ?? '') !== $dept_filter) continue;
			$detail_data_filtered[] = $row;
		}
	}

// ============================================================
// FORMAT HELPER
// ============================================================
	function format_duration($seconds) {
		$seconds = (int)$seconds;
		$h = floor($seconds / 3600);
		$m = floor(($seconds % 3600) / 60);
		$s = $seconds % 60;
		if ($h > 0) return sprintf('%d:%02d:%02d', $h, $m, $s);
		return sprintf('%d:%02d', $m, $s);
	}

	function call_status_label($row) {
		if (!empty($row['answer_stamp']) && !empty($row['bridge_uuid'] ?? null)) return 'Answered';
		if ($row['missed_call'] ?? false) return 'Missed';
		if (in_array($row['status'] ?? '', ['failed'])) return 'Failed';
		if (in_array($row['hangup_cause'] ?? '', ['NORMAL_TEMPORARY_FAILURE','CALL_REJECTED','RECOVERY_ON_TIMER_EXPIRE'])) return 'Failed';
		if (($row['status'] ?? '') === 'voicemail') return 'Voicemail';
		if (($row['hangup_cause'] ?? '') === 'ORIGINATOR_CANCEL') return 'Cancelled';
		if (($row['hangup_cause'] ?? '') === 'USER_BUSY') return 'Busy';
		return 'No Answer';
	}

// ============================================================
// OUTPUT EXCEL (.xlsx) with PhpSpreadsheet
// ============================================================
	require_once __DIR__ . '/vendor/autoload.php';

	use PhpOffice\PhpSpreadsheet\Spreadsheet;
	use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
	use PhpOffice\PhpSpreadsheet\Style\Alignment;
	use PhpOffice\PhpSpreadsheet\Style\Border;
	use PhpOffice\PhpSpreadsheet\Style\Fill;
	use PhpOffice\PhpSpreadsheet\Style\Font;
	use PhpOffice\PhpSpreadsheet\Style\Color;
	use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

	$spreadsheet = new Spreadsheet();
	$spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
	$spreadsheet->getProperties()
		->setCreator('FusionPBX Call Dashboard')
		->setTitle($dept_filter . ' Call Report ' . $start_date . ' to ' . $end_date);

	// ---- Color constants ----
	$clrPrimary   = '1B4F72';  // dark blue
	$clrAccent    = '2A9DF4';  // bright blue
	$clrGreen     = '03C04A';
	$clrRed       = 'EF4444';
	$clrOrange    = 'F59E0B';
	$clrPurple    = '8B5CF6';
	$clrLightBlue = 'D6EAF8';
	$clrLightGreen= 'D5F5E3';
	$clrLightRed  = 'FADBD8';
	$clrLightGray = 'F2F3F4';
	$clrWhite     = 'FFFFFF';
	$clrDarkText  = '1C2833';
	$clrGrayText  = '5D6D7E';

	// ---- Style helpers ----
	function styleTitle($sheet, $range, $clrPrimary, $clrWhite) {
		$sheet->getStyle($range)->applyFromArray([
			'font' => ['bold' => true, 'size' => 16, 'color' => ['argb' => $clrWhite]],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $clrPrimary]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
		]);
		$sheet->getRowDimension(1)->setRowHeight(36);
	}

	function styleHeader($sheet, $range, $bgColor, $fontColor = '1C2833') {
		$sheet->getStyle($range)->applyFromArray([
			'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => $fontColor]],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $bgColor]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
			'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => '85929E']]],
		]);
	}

	function styleTotalRow($sheet, $range, $bgColor = 'D6EAF8') {
		$sheet->getStyle($range)->applyFromArray([
			'font' => ['bold' => true, 'size' => 11],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $bgColor]],
			'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => '85929E']]],
		]);
	}

	function styleDataArea($sheet, $range) {
		$sheet->getStyle($range)->applyFromArray([
			'borders' => [
				'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'D5D8DC']],
			],
			'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
		]);
	}

	function styleZebra($sheet, $row, $colStart, $colEnd) {
		if ($row % 2 == 0) {
			$sheet->getStyle($colStart . $row . ':' . $colEnd . $row)->getFill()
				->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('F8F9FA');
		}
	}

	function autoWidth($sheet, $columns) {
		foreach ($columns as $col) {
			$sheet->getColumnDimension($col)->setAutoSize(true);
		}
	}

	// ---- Compute grand totals ----
	$grand_total = 0; $grand_answered = 0; $grand_incoming = 0; $grand_outgoing = 0;
	$grand_failed = 0; $grand_missed = 0; $grand_no_answer = 0; $grand_recording = 0;
	$grand_talk_time = 0;
	foreach ($agent_data as $a) {
		$grand_total += $a['total_calls'];
		$grand_answered += $a['answered'];
		$grand_incoming += $a['incoming'];
		$grand_outgoing += $a['outgoing'];
		$grand_failed += $a['failed'];
		$grand_missed += $a['missed'];
		$grand_no_answer += $a['no_answer'];
		$grand_recording += $a['has_recording'];
		$grand_talk_time += $a['total_talk_time'];
	}
	$grand_unanswered = $grand_total - $grand_answered;
	$grand_rate_val = ($grand_total > 0) ? round(($grand_answered / $grand_total) * 100, 1) : 0;
	$grand_unanswered_pct = ($grand_total > 0) ? round(($grand_unanswered / $grand_total) * 100, 1) : 0;
	$kpi_answer_gap = round($grand_rate_val - $kpi_targets['answer_rate_pct'], 1);
	$kpi_unanswered_headroom = round($kpi_targets['unanswered_max_pct'] - $grand_unanswered_pct, 1);

	$mapped_agent_count = count($agent_data);
	$team_avg_daily = ($mapped_agent_count > 0 && $report_day_span > 0)
		? round($grand_total / $mapped_agent_count / $report_day_span, 1)
		: 0;
	$kpi_daily_gap_calls = round($team_avg_daily - $kpi_targets['calls_per_agent_per_day'], 1);
	$org_volume_target = $mapped_agent_count * $report_day_span * $kpi_targets['calls_per_agent_per_day'];

	$exec_dept_snapshot = [];
	foreach ($agent_data as $a) {
		$dn = $a['department'];
		if (!isset($exec_dept_snapshot[$dn])) {
			$exec_dept_snapshot[$dn] = ['extensions' => 0, 'total_calls' => 0, 'answered' => 0];
		}
		$exec_dept_snapshot[$dn]['extensions']++;
		$exec_dept_snapshot[$dn]['total_calls'] += $a['total_calls'];
		$exec_dept_snapshot[$dn]['answered'] += $a['answered'];
	}
	ksort($exec_dept_snapshot);

	$best_agent = null;
	$worst_agent = null;
	$best_rate = -1.0;
	$worst_rate = 101.0;
	foreach ($agent_data as $a) {
		if ($a['total_calls'] < 5) {
			continue;
		}
		$ar = ($a['total_calls'] > 0) ? round(($a['answered'] / $a['total_calls']) * 100, 1) : 0;
		if ($ar > $best_rate) {
			$best_rate = $ar;
			$best_agent = $a;
		}
		if ($ar < $worst_rate) {
			$worst_rate = $ar;
			$worst_agent = $a;
		}
	}

	$exec_notes = [];
	if ($grand_total === 0) {
		$exec_notes[] = 'No calls matched this period for the selected scope.';
	} else {
		if ($grand_rate_val < $kpi_targets['answer_rate_pct']) {
			$exec_notes[] = 'Overall answer rate is below the ' . $kpi_targets['answer_rate_pct'] . '% service benchmark — review coverage and peak-hour staffing.';
		}
		if ($grand_unanswered_pct > $kpi_targets['unanswered_max_pct']) {
			$exec_notes[] = 'Unanswered share exceeds the ' . $kpi_targets['unanswered_max_pct'] . '% ceiling — validate hunt groups, ring time, and voicemail fallbacks.';
		}
		if ($mapped_agent_count > 0 && $team_avg_daily < $kpi_targets['calls_per_agent_per_day']) {
			$exec_notes[] = 'Team average is ' . $team_avg_daily . ' calls per person per day vs the ' . $kpi_targets['calls_per_agent_per_day'] . ' daily target (' . $report_day_span . ' calendar day(s), ' . $mapped_agent_count . ' agents).';
		}
		if (empty($exec_notes)) {
			$exec_notes[] = 'Service metrics are within the defined targets for this period.';
		}
	}

// ================================================================
// SHEET 0: Executive Summary (leadership)
// ================================================================
	$wsExec = $spreadsheet->getActiveSheet();
	$wsExec->setTitle('Executive Summary');
	$wsExec->getTabColor()->setARGB('1B4F72');

	$wsExec->mergeCells('A1:E1');
	$wsExec->setCellValue('A1', 'EXECUTIVE CALL REPORT');
	$wsExec->getStyle('A1:E1')->applyFromArray([
		'font' => ['bold' => true, 'size' => 22, 'color' => ['argb' => $clrWhite]],
		'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => '0F172A']],
		'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
	]);
	$wsExec->getRowDimension(1)->setRowHeight(46);

	$wsExec->mergeCells('A2:E2');
	$wsExec->setCellValue('A2', $domain_report_name);
	$wsExec->getStyle('A2:E2')->applyFromArray([
		'font' => ['bold' => true, 'size' => 15, 'color' => ['argb' => $clrPrimary]],
		'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'DBEAFE']],
		'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
	]);
	$wsExec->getRowDimension(2)->setRowHeight(30);

	$scope_label = ($dept_filter === 'All') ? 'All mapped departments' : ($dept_filter . ' department');
	$wsExec->mergeCells('A3:E3');
	$wsExec->setCellValue('A3', 'Scope: ' . $scope_label . '  •  Period: ' . $start_date . ' → ' . $end_date . '  •  Generated: ' . date('Y-m-d H:i'));
	$wsExec->getStyle('A3:E3')->applyFromArray([
		'font' => ['size' => 10, 'color' => ['argb' => $clrGrayText]],
		'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
		'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'F8FAFC']],
	]);
	$wsExec->getRowDimension(3)->setRowHeight(22);

	$er = 5;
	$wsExec->mergeCells("A{$er}:E{$er}");
	$wsExec->setCellValue("A{$er}", 'KEY SERVICE TARGETS — NEED vs HAVE');
	$wsExec->getStyle("A{$er}:E{$er}")->applyFromArray([
		'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => $clrWhite]],
		'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $clrPrimary]],
		'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
	]);
	$wsExec->getRowDimension($er)->setRowHeight(28);

	$er++;
	$wsExec->setCellValue("A{$er}", 'Metric');
	$wsExec->setCellValue("B{$er}", 'Target (need)');
	$wsExec->setCellValue("C{$er}", 'Actual (have)');
	$wsExec->setCellValue("D{$er}", 'Gap');
	$wsExec->setCellValue("E{$er}", 'Status');
	styleHeader($wsExec, "A{$er}:E{$er}", $clrLightBlue);
	$wsExec->getRowDimension($er)->setRowHeight(28);

	$er++;
	$ans_status = ($grand_rate_val >= $kpi_targets['answer_rate_pct']) ? 'Meets target' : 'Below target';
	$ans_gap_txt = ($kpi_answer_gap >= 0 ? '+' : '') . $kpi_answer_gap . ' pts';
	$wsExec->setCellValue("A{$er}", 'Answer rate');
	$wsExec->setCellValue("B{$er}", $kpi_targets['answer_rate_pct'] . '%');
	$wsExec->setCellValue("C{$er}", $grand_rate_val . '%');
	$wsExec->setCellValue("D{$er}", $ans_gap_txt);
	$wsExec->setCellValue("E{$er}", $ans_status);
	$wsExec->getStyle("A{$er}:E{$er}")->applyFromArray([
		'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'D5D8DC']]],
		'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
	]);
	$wsExec->getStyle("B{$er}:E{$er}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$wsExec->getStyle("D{$er}")->getFont()->setBold(true)->setColor(new Color($kpi_answer_gap >= 0 ? '27AE60' : 'C0392B'));
	$wsExec->getStyle("E{$er}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(
		$grand_rate_val >= $kpi_targets['answer_rate_pct'] ? $clrLightGreen : $clrLightRed
	);

	$er++;
	$un_met = ($grand_unanswered_pct <= $kpi_targets['unanswered_max_pct']);
	$un_status = $un_met ? 'Within limit' : 'Over limit';
	if ($un_met) {
		$un_gap_txt = ($kpi_unanswered_headroom >= 0 ? 'Headroom ' . $kpi_unanswered_headroom . ' pts' : '');
	} else {
		$un_gap_txt = 'Over by ' . round($grand_unanswered_pct - $kpi_targets['unanswered_max_pct'], 1) . ' pts';
	}
	$wsExec->setCellValue("A{$er}", 'Unanswered share (of total)');
	$wsExec->setCellValue("B{$er}", '≤ ' . $kpi_targets['unanswered_max_pct'] . '%');
	$wsExec->setCellValue("C{$er}", $grand_unanswered_pct . '%');
	$wsExec->setCellValue("D{$er}", $un_gap_txt);
	$wsExec->setCellValue("E{$er}", $un_status);
	$wsExec->getStyle("A{$er}:E{$er}")->applyFromArray([
		'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'D5D8DC']]],
		'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
	]);
	$wsExec->getStyle("B{$er}:E{$er}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$wsExec->getStyle("E{$er}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($un_met ? $clrLightGreen : $clrLightRed);

	$er++;
	$daily_met = ($mapped_agent_count === 0) ? true : ($team_avg_daily >= $kpi_targets['calls_per_agent_per_day']);
	$daily_status = ($mapped_agent_count === 0) ? 'N/A' : ($daily_met ? 'Meets target' : 'Below target');
	$daily_gap_txt = ($mapped_agent_count === 0) ? '—' : (($kpi_daily_gap_calls >= 0 ? '+' : '') . $kpi_daily_gap_calls . ' /day');
	$wsExec->setCellValue("A{$er}", 'Avg calls / person / day (team)');
	$wsExec->setCellValue("B{$er}", (string) $kpi_targets['calls_per_agent_per_day']);
	$wsExec->setCellValue("C{$er}", $mapped_agent_count > 0 ? (string) $team_avg_daily : '—');
	$wsExec->setCellValue("D{$er}", $daily_gap_txt);
	$wsExec->setCellValue("E{$er}", $daily_status);
	$wsExec->getStyle("A{$er}:E{$er}")->applyFromArray([
		'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'D5D8DC']]],
		'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
	]);
	$wsExec->getStyle("B{$er}:E{$er}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$wsExec->getStyle("D{$er}")->getFont()->setBold(true)->setColor(new Color($kpi_daily_gap_calls >= 0 ? '27AE60' : 'C0392B'));
	$wsExec->getStyle("E{$er}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(
		$mapped_agent_count === 0 ? 'FBFCFD' : ($daily_met ? $clrLightGreen : $clrLightRed)
	);

	$er++;
	$wsExec->setCellValue("A{$er}", 'Call volume (mapped agents)');
	$wsExec->setCellValue("B{$er}", $org_volume_target > 0 ? number_format($org_volume_target) : '—');
	$wsExec->setCellValue("C{$er}", (string) $grand_total);
	$wsExec->setCellValue("D{$er}", 'Answered: ' . $grand_answered . ' · ' . $report_day_span . ' day(s)');
	$vol_status = 'No data';
	if ($grand_total > 0) {
		if ($org_volume_target > 0) {
			$vol_status = ($grand_total >= $org_volume_target) ? 'At/above volume goal' : 'Below volume goal';
		} else {
			$vol_status = 'No agents in scope';
		}
	}
	$wsExec->setCellValue("E{$er}", $vol_status);
	$wsExec->getStyle("A{$er}:E{$er}")->applyFromArray([
		'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'D5D8DC']]],
		'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
	]);
	$wsExec->getStyle("B{$er}:E{$er}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$wsExec->getStyle("A{$er}:E{$er}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FBFCFD');

	$er += 2;
	if (!empty($exec_dept_snapshot)) {
		$wsExec->mergeCells("A{$er}:G{$er}");
		$wsExec->setCellValue("A{$er}", 'DEPARTMENT SNAPSHOT');
		$wsExec->getStyle("A{$er}:G{$er}")->applyFromArray([
			'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => $clrWhite]],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => '334155']],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
		]);
		$wsExec->getRowDimension($er)->setRowHeight(26);
		$er++;
		$wsExec->setCellValue("A{$er}", 'Department');
		$wsExec->setCellValue("B{$er}", 'Agents');
		$wsExec->setCellValue("C{$er}", 'Total calls');
		$wsExec->setCellValue("D{$er}", 'Answered');
		$wsExec->setCellValue("E{$er}", 'Answer rate');
		$wsExec->setCellValue("F{$er}", 'vs ' . $kpi_targets['answer_rate_pct'] . '% target');
		$wsExec->setCellValue("G{$er}", 'Assessment');
		styleHeader($wsExec, "A{$er}:G{$er}", $clrLightBlue);
		$wsExec->getRowDimension($er)->setRowHeight(28);
		$er++;
		foreach ($exec_dept_snapshot as $dn => $dv) {
			$drate = ($dv['total_calls'] > 0) ? round(($dv['answered'] / $dv['total_calls']) * 100, 1) : 0;
			$dgap = round($drate - $kpi_targets['answer_rate_pct'], 1);
			$assess = ($drate >= $kpi_targets['answer_rate_pct']) ? 'At or above target' : 'Below target';
			$wsExec->setCellValue("A{$er}", $dn);
			$wsExec->setCellValue("B{$er}", $dv['extensions']);
			$wsExec->setCellValue("C{$er}", $dv['total_calls']);
			$wsExec->setCellValue("D{$er}", $dv['answered']);
			$wsExec->setCellValue("E{$er}", $drate . '%');
			$wsExec->setCellValue("F{$er}", ($dgap >= 0 ? '+' : '') . $dgap . ' pts');
			$wsExec->setCellValue("G{$er}", $assess);
			$wsExec->getStyle("A{$er}:G{$er}")->applyFromArray([
				'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'D5D8DC']]],
				'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
			]);
			$wsExec->getStyle("B{$er}:G{$er}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
			styleZebra($wsExec, $er, 'A', 'G');
			$er++;
		}
	}

	$er++;
	$wsExec->mergeCells("A{$er}:G{$er}");
	$wsExec->setCellValue("A{$er}", 'LEADERSHIP INSIGHTS');
	$wsExec->getStyle("A{$er}:G{$er}")->applyFromArray([
		'font' => ['bold' => true, 'size' => 12, 'color' => ['argb' => $clrWhite]],
		'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $clrAccent]],
		'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
	]);
	$wsExec->getRowDimension($er)->setRowHeight(26);
	$er++;
	foreach ($exec_notes as $note) {
		$wsExec->mergeCells("A{$er}:G{$er}");
		$wsExec->setCellValue("A{$er}", '• ' . $note);
		$wsExec->getStyle("A{$er}:G{$er}")->applyFromArray([
			'font' => ['size' => 11, 'color' => ['argb' => $clrDarkText]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true, 'indent' => 1],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'F1F5F9']],
		]);
		$wsExec->getRowDimension($er)->setRowHeight(36);
		$er++;
	}
	if ($best_agent) {
		$wsExec->mergeCells("A{$er}:G{$er}");
		$wsExec->setCellValue("A{$er}", '• Highest answer rate (agents with ≥5 calls): Ext ' . $best_agent['ext'] . ' — ' . ($best_agent['agent_name'] ?? '') . ' — ' . $best_rate . '%');
		$wsExec->getStyle("A{$er}:G{$er}")->applyFromArray([
			'font' => ['italic' => true, 'size' => 10, 'color' => ['argb' => $clrGrayText]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
		]);
		$er++;
	}
	if ($worst_agent && $grand_total > 0 && $best_agent && ($worst_agent['ext'] !== $best_agent['ext'])) {
		$wsExec->mergeCells("A{$er}:G{$er}");
		$wsExec->setCellValue("A{$er}", '• Lowest answer rate (≥5 calls): Ext ' . $worst_agent['ext'] . ' — ' . ($worst_agent['agent_name'] ?? '') . ' — ' . $worst_rate . '% — consider coaching or load balancing.');
		$wsExec->getStyle("A{$er}:G{$er}")->applyFromArray([
			'font' => ['italic' => true, 'size' => 10, 'color' => ['argb' => $clrGrayText]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
		]);
		$er++;
	}

	autoWidth($wsExec, ['A', 'B', 'C', 'D', 'E', 'F', 'G']);
	$wsExec->freezePane('A6');

// ================================================================
// SHEET 1: Summary & Agent Performance
// ================================================================
	$ws1 = $spreadsheet->createSheet();
	$ws1->setTitle('Summary');
	$ws1->getTabColor()->setARGB($clrAccent);

	// Title row
	$ws1->mergeCells('A1:R1');
	$ws1->setCellValue('A1', ($dept_filter === 'All' ? 'ALL DEPARTMENTS' : strtoupper($dept_filter) . ' DEPARTMENT') . ' — CALL PERFORMANCE REPORT');
	styleTitle($ws1, 'A1:R1', $clrPrimary, $clrWhite);

	// Report info
	$ws1->setCellValue('A2', 'Date Range:');
	$ws1->setCellValue('B2', $start_date . '  to  ' . $end_date . ' (' . $report_day_span . ' day(s))');
	$ws1->setCellValue('D2', 'Daily target:');
	$ws1->setCellValue('E2', $kpi_targets['calls_per_agent_per_day'] . ' calls/person/day');
	$ws1->setCellValue('F2', 'Generated:');
	$ws1->setCellValue('G2', date('Y-m-d H:i:s'));
	$ws1->getStyle('A2:G2')->getFont()->setSize(10)->setColor(new Color($clrGrayText));
	$ws1->getStyle('A2')->getFont()->setBold(true);
	$ws1->getStyle('D2')->getFont()->setBold(true);
	$ws1->getStyle('F2')->getFont()->setBold(true);

	// ---- Overall Summary Cards (row 4-5) ----
	$r = 4;
	$summary_items = [
		['A', 'Total Calls',   $grand_total,       $clrAccent,  $clrWhite],
		['C', 'Incoming',      $grand_incoming,     $clrGreen,   $clrWhite],
		['E', 'Outgoing',      $grand_outgoing,     $clrOrange,  $clrWhite],
		['G', 'Answered',      $grand_answered,     '27AE60',    $clrWhite],
		['I', 'Unanswered',    $grand_unanswered,   $clrRed,     $clrWhite],
		['K', 'Recordings',    $grand_recording,    $clrPurple,  $clrWhite],
		['M', 'Answer Rate',   $grand_rate_val . '%', '1ABC9C',  $clrWhite],
	];
	foreach ($summary_items as $item) {
		$col = $item[0];
		$col2 = chr(ord($col) + 1);
		$ws1->mergeCells($col . $r . ':' . $col2 . $r);
		$ws1->mergeCells($col . ($r+1) . ':' . $col2 . ($r+1));
		$ws1->setCellValue($col . $r, $item[1]);
		$ws1->setCellValue($col . ($r+1), $item[2]);
		// Label style
		$ws1->getStyle($col . $r . ':' . $col2 . $r)->applyFromArray([
			'font' => ['bold' => true, 'size' => 9, 'color' => ['argb' => $clrWhite]],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $item[3]]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
		]);
		// Value style
		$ws1->getStyle($col . ($r+1) . ':' . $col2 . ($r+1))->applyFromArray([
			'font' => ['bold' => true, 'size' => 18, 'color' => ['argb' => $item[3]]],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $clrWhite]],
			'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
			'borders' => ['outline' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => $item[3]]]],
		]);
	}

	// ---- Agent Performance Table (row 8+) ----
	$r = 8;
	$ws1->mergeCells("A{$r}:R{$r}");
	$ws1->setCellValue("A{$r}", 'AGENT PERFORMANCE');
	$ws1->getStyle("A{$r}:R{$r}")->applyFromArray([
		'font' => ['bold' => true, 'size' => 13, 'color' => ['argb' => $clrPrimary]],
		'borders' => ['bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['argb' => $clrAccent]]],
	]);
	$ws1->getRowDimension($r)->setRowHeight(28);

	$r = 9;
	$headers = ['Ext', 'Agent Name', 'Department', 'Total', 'Period target', 'Daily avg', 'vs ' . $kpi_targets['calls_per_agent_per_day'] . '/d', 'Answered', 'Unanswered', 'Incoming', 'Outgoing', 'Failed', 'Missed', 'No Answer', 'Recordings', 'Answer Rate', 'Total Talk', 'Avg Talk'];
	$cols = range('A', 'R');
	foreach ($headers as $i => $h) {
		$ws1->setCellValue($cols[$i] . $r, $h);
	}
	styleHeader($ws1, "A{$r}:C{$r}", $clrLightBlue);
	styleHeader($ws1, "D{$r}:K{$r}", $clrLightGreen);
	styleHeader($ws1, "L{$r}:N{$r}", $clrLightRed);
	styleHeader($ws1, "O{$r}:R{$r}", 'E8DAEF');
	$ws1->getRowDimension($r)->setRowHeight(30);

	$r = 10;
	$dataStartRow = $r;
	foreach ($agent_data as $a) {
		$a_unanswered = $a['total_calls'] - $a['answered'];
		$a_rate = ($a['total_calls'] > 0) ? round(($a['answered'] / $a['total_calls']) * 100, 1) : 0;
		$a_period_tgt = $report_day_span * $kpi_targets['calls_per_agent_per_day'];
		$a_daily_avg = ($report_day_span > 0) ? round($a['total_calls'] / $report_day_span, 1) : 0;
		$a_vs_60 = round($a_daily_avg - $kpi_targets['calls_per_agent_per_day'], 1);
		$ws1->setCellValue("A{$r}", $a['ext']);
		$ws1->setCellValue("B{$r}", $a['agent_name']);
		$ws1->setCellValue("C{$r}", $a['department']);
		$ws1->setCellValue("D{$r}", $a['total_calls']);
		$ws1->setCellValue("E{$r}", $a_period_tgt);
		$ws1->setCellValue("F{$r}", $a_daily_avg);
		$ws1->setCellValue("G{$r}", ($a_vs_60 >= 0 ? '+' : '') . $a_vs_60);
		$ws1->setCellValue("H{$r}", $a['answered']);
		$ws1->setCellValue("I{$r}", $a_unanswered);
		$ws1->setCellValue("J{$r}", $a['incoming']);
		$ws1->setCellValue("K{$r}", $a['outgoing']);
		$ws1->setCellValue("L{$r}", $a['failed']);
		$ws1->setCellValue("M{$r}", $a['missed']);
		$ws1->setCellValue("N{$r}", $a['no_answer']);
		$ws1->setCellValue("O{$r}", $a['has_recording']);
		$ws1->setCellValue("P{$r}", $a_rate . '%');
		$ws1->setCellValue("Q{$r}", format_duration($a['total_talk_time']));
		$ws1->setCellValue("R{$r}", format_duration($a['avg_talk_time']));

		$ws1->getStyle("G{$r}")->getFont()->setBold(true)->setColor(new Color($a_vs_60 >= 0 ? '27AE60' : 'C0392B'));

		// color the answer rate cell
		if ($a_rate >= 80) { $rateBg = $clrLightGreen; }
		elseif ($a_rate >= 60) { $rateBg = 'FEF9E7'; }
		else { $rateBg = $clrLightRed; }
		$ws1->getStyle("P{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($rateBg);
		$ws1->getStyle("P{$r}")->getFont()->setBold(true);

		// answered green, unanswered red
		$ws1->getStyle("H{$r}")->getFont()->setColor(new Color('27AE60'));
		$ws1->getStyle("I{$r}")->getFont()->setColor(new Color('E74C3C'));

		styleZebra($ws1, $r, 'A', 'R');
		$r++;
	}

	// Total row
	$ws1->setCellValue("A{$r}", '');
	$ws1->setCellValue("B{$r}", 'TOTAL (' . count($agent_data) . ' Agents)');
	$ws1->setCellValue("D{$r}", $grand_total);
	$ws1->setCellValue("E{$r}", $org_volume_target);
	$ws1->setCellValue("F{$r}", $mapped_agent_count > 0 ? $team_avg_daily : '');
	$ws1->setCellValue("G{$r}", $mapped_agent_count > 0 ? (($kpi_daily_gap_calls >= 0 ? '+' : '') . $kpi_daily_gap_calls) : '');
	$ws1->setCellValue("H{$r}", $grand_answered);
	$ws1->setCellValue("I{$r}", $grand_unanswered);
	$ws1->setCellValue("J{$r}", $grand_incoming);
	$ws1->setCellValue("K{$r}", $grand_outgoing);
	$ws1->setCellValue("L{$r}", $grand_failed);
	$ws1->setCellValue("M{$r}", $grand_missed);
	$ws1->setCellValue("N{$r}", $grand_no_answer);
	$ws1->setCellValue("O{$r}", $grand_recording);
	$ws1->setCellValue("P{$r}", $grand_rate_val . '%');
	$ws1->setCellValue("Q{$r}", format_duration($grand_talk_time));
	styleTotalRow($ws1, "A{$r}:R{$r}", $clrLightBlue);

	styleDataArea($ws1, "A{$dataStartRow}:R{$r}");
	$ws1->getStyle("D{$dataStartRow}:R{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	autoWidth($ws1, $cols);

	// freeze panes
	$ws1->freezePane('A10');

// ================================================================
// SHEET 2: Date-wise Summary
// ================================================================
	$ws2 = $spreadsheet->createSheet();
	$ws2->setTitle('Date Wise');
	$ws2->getTabColor()->setARGB($clrGreen);

	$ws2->mergeCells('A1:I1');
	$ws2->setCellValue('A1', strtoupper($dept_filter) . ' - DATE WISE CALL SUMMARY');
	styleTitle($ws2, 'A1:I1', $clrPrimary, $clrWhite);

	$r = 3;
	$dh = ['Date', 'Total Calls', 'Answered', 'Incoming', 'Outgoing', 'Missed', 'Failed', 'Recordings', 'Answer Rate'];
	$dc = ['A','B','C','D','E','F','G','H','I'];
	foreach ($dh as $i => $h) {
		$ws2->setCellValue($dc[$i] . $r, $h);
	}
	styleHeader($ws2, "A{$r}:I{$r}", $clrLightBlue);
	$ws2->getRowDimension($r)->setRowHeight(28);

	$r = 4;
	$dStartRow = $r;
	$dt_total = 0; $dt_answered = 0;
	if (is_array($daily_data)) {
		foreach ($daily_data as $day) {
			$d_rate = ($day['total_calls'] > 0) ? round(($day['answered'] / $day['total_calls']) * 100, 1) : 0;
			$ws2->setCellValue("A{$r}", $day['call_date']);
			$ws2->setCellValue("B{$r}", $day['total_calls']);
			$ws2->setCellValue("C{$r}", $day['answered']);
			$ws2->setCellValue("D{$r}", $day['incoming']);
			$ws2->setCellValue("E{$r}", $day['outgoing']);
			$ws2->setCellValue("F{$r}", $day['missed']);
			$ws2->setCellValue("G{$r}", $day['failed']);
			$ws2->setCellValue("H{$r}", $day['has_recording']);
			$ws2->setCellValue("I{$r}", $d_rate . '%');

			if ($d_rate >= 80) { $rbg = $clrLightGreen; }
			elseif ($d_rate >= 60) { $rbg = 'FEF9E7'; }
			else { $rbg = $clrLightRed; }
			$ws2->getStyle("I{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($rbg);
			$ws2->getStyle("I{$r}")->getFont()->setBold(true);

			$dt_total += $day['total_calls'];
			$dt_answered += $day['answered'];
			styleZebra($ws2, $r, 'A', 'I');
			$r++;
		}
	}
	// total
	$ws2->setCellValue("A{$r}", 'TOTAL');
	$ws2->setCellValue("B{$r}", $dt_total);
	$ws2->setCellValue("C{$r}", $dt_answered);
	$dt_rate_val = ($dt_total > 0) ? round(($dt_answered / $dt_total) * 100, 1) : 0;
	$ws2->setCellValue("I{$r}", $dt_rate_val . '%');
	styleTotalRow($ws2, "A{$r}:I{$r}");

	styleDataArea($ws2, "A{$dStartRow}:I{$r}");
	$ws2->getStyle("B{$dStartRow}:I{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	autoWidth($ws2, $dc);
	$ws2->freezePane('A4');

// ================================================================
// SHEET 3: Number-wise Call Count per Agent
// ================================================================
	$ws3 = $spreadsheet->createSheet();
	$ws3->setTitle('Number Wise');
	$ws3->getTabColor()->setARGB($clrOrange);

	$ws3->mergeCells('A1:G1');
	$ws3->setCellValue('A1', strtoupper($dept_filter) . ' - INDIVIDUAL NUMBER CALL COUNT');
	styleTitle($ws3, 'A1:G1', $clrPrimary, $clrWhite);

	$r = 3;
	$nh = ['Extension', 'Agent Name', 'Phone Number', 'Call Count', 'Answered', 'Unanswered', 'Recordings'];
	$nc = ['A','B','C','D','E','F','G'];
	foreach ($nh as $i => $h) {
		$ws3->setCellValue($nc[$i] . $r, $h);
	}
	styleHeader($ws3, "A{$r}:G{$r}", $clrLightBlue);
	$ws3->getRowDimension($r)->setRowHeight(28);

	$r = 4;
	$nStartRow = $r;
	$current_ext = '';
	foreach ($number_data_filtered as $row) {
		// agent group header
		if ($row['ext'] !== $current_ext) {
			if ($current_ext !== '') {
				// subtotal separator
				$ws3->getStyle("A{$r}:G{$r}")->getFill()
					->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('EAECEE');
				$r++;
			}
			$current_ext = $row['ext'];
			// agent label row
			$ws3->mergeCells("A{$r}:G{$r}");
			$ws3->setCellValue("A{$r}", 'Ext ' . $row['ext'] . ' - ' . ($row['agent_name'] ?? $row['ext']));
			$ws3->getStyle("A{$r}:G{$r}")->applyFromArray([
				'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => $clrPrimary]],
				'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'EBF5FB']],
				'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => $clrAccent]]],
			]);
			$r++;
		}
		$ws3->setCellValue("A{$r}", $row['ext']);
		$ws3->setCellValue("B{$r}", $row['agent_name'] ?? $row['ext']);
		$ws3->setCellValue("C{$r}", $row['phone_number']);
		$ws3->setCellValue("D{$r}", $row['call_count']);
		$ws3->setCellValue("E{$r}", $row['answered']);
		$ws3->setCellValue("F{$r}", $row['unanswered']);
		$ws3->setCellValue("G{$r}", $row['has_recording']);

		$ws3->getStyle("E{$r}")->getFont()->setColor(new Color('27AE60'));
		$ws3->getStyle("F{$r}")->getFont()->setColor(new Color('E74C3C'));
		styleZebra($ws3, $r, 'A', 'G');
		$r++;
	}

	styleDataArea($ws3, "A{$nStartRow}:G{$r}");
	$ws3->getStyle("D{$nStartRow}:G{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	autoWidth($ws3, $nc);
	$ws3->freezePane('A4');

// ================================================================
// SHEET 4: Detailed Call Records
// ================================================================
	$ws4 = $spreadsheet->createSheet();
	$ws4->setTitle('Call Details');
	$ws4->getTabColor()->setARGB($clrPurple);

	$ws4->mergeCells('A1:Q1');
	$ws4->setCellValue('A1', strtoupper($dept_filter) . ' - DETAILED CALL RECORDS WITH RECORDINGS');
	styleTitle($ws4, 'A1:Q1', $clrPrimary, $clrWhite);

	$r = 3;
	$ch = ['Ext', 'Agent', 'Dept', 'Direction', 'Caller Name', 'Caller Number', 'Destination', 'Date', 'Start', 'Answer', 'End', 'Duration', 'Billable', 'Status', 'Hangup Cause', 'Recording', 'Recording Link'];
	$cc = range('A', 'Q');
	foreach ($ch as $i => $h) {
		$ws4->setCellValue($cc[$i] . $r, $h);
	}
	styleHeader($ws4, "A{$r}:C{$r}", $clrLightBlue);
	styleHeader($ws4, "D{$r}:G{$r}", $clrLightGreen);
	styleHeader($ws4, "H{$r}:K{$r}", 'FEF9E7');
	styleHeader($ws4, "L{$r}:M{$r}", 'E8DAEF');
	styleHeader($ws4, "N{$r}:O{$r}", $clrLightRed);
	styleHeader($ws4, "P{$r}:Q{$r}", 'D5F5E3');
	$ws4->getRowDimension($r)->setRowHeight(28);

	$r = 4;
	$cStartRow = $r;
	$current_ext = '';
	foreach ($detail_data_filtered as $row) {
		// agent separator
		if ($row['ext'] !== $current_ext) {
			if ($current_ext !== '') {
				$ws4->mergeCells("A{$r}:Q{$r}");
				$ws4->getStyle("A{$r}:Q{$r}")->getFill()
					->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('EAECEE');
				$ws4->getRowDimension($r)->setRowHeight(6);
				$r++;
			}
			$current_ext = $row['ext'];
			// agent header
			$ws4->mergeCells("A{$r}:Q{$r}");
			$ws4->setCellValue("A{$r}", 'Ext ' . $row['ext'] . ' - ' . ($row['agent_name'] ?? $row['ext']) . ' (' . ($extension_departments[$row['ext']] ?? '') . ')');
			$ws4->getStyle("A{$r}:Q{$r}")->applyFromArray([
				'font' => ['bold' => true, 'size' => 11, 'color' => ['argb' => $clrWhite]],
				'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $clrAccent]],
			]);
			$ws4->getRowDimension($r)->setRowHeight(24);
			$r++;
		}

		// only show recording for truly connected calls (bridge_uuid present)
		$truly_answered = !empty($row['answer_stamp']) && !empty($row['bridge_uuid']);
		$has_rec = ($truly_answered && !empty($row['record_name'])) ? 'Yes' : 'No';
		$rec_link = '';
		if ($truly_answered && !empty($row['record_name'])) {
			$rec_link = $recording_base . '?id=' . urlencode($row['xml_cdr_uuid']) . '&t=bin';
		}

		$call_date = !empty($row['start_stamp']) ? date('Y-m-d', strtotime($row['start_stamp'])) : '';
		$start_time = !empty($row['start_stamp']) ? date('H:i:s', strtotime($row['start_stamp'])) : '';
		$answer_time = !empty($row['answer_stamp']) ? date('H:i:s', strtotime($row['answer_stamp'])) : '';
		$end_time = !empty($row['end_stamp']) ? date('H:i:s', strtotime($row['end_stamp'])) : '';
		$status = call_status_label($row);

		$ws4->setCellValue("A{$r}", $row['ext']);
		$ws4->setCellValue("B{$r}", $row['agent_name'] ?? $row['ext']);
		$ws4->setCellValue("C{$r}", $extension_departments[$row['ext']] ?? 'Other');
		$ws4->setCellValue("D{$r}", ucfirst($row['direction']));
		$ws4->setCellValue("E{$r}", $row['caller_id_name']);
		$ws4->setCellValue("F{$r}", $row['caller_id_number']);
		$ws4->setCellValue("G{$r}", $row['destination_number']);
		$ws4->setCellValue("H{$r}", $call_date);
		$ws4->setCellValue("I{$r}", $start_time);
		$ws4->setCellValue("J{$r}", $answer_time);
		$ws4->setCellValue("K{$r}", $end_time);
		$ws4->setCellValue("L{$r}", $row['duration']);
		$ws4->setCellValue("M{$r}", $row['billsec']);
		$ws4->setCellValue("N{$r}", $status);
		$ws4->setCellValue("O{$r}", $row['hangup_cause']);
		$ws4->setCellValue("P{$r}", $has_rec);

		// recording link as clickable hyperlink
		if (!empty($rec_link)) {
			$ws4->setCellValue("Q{$r}", 'Download');
			$ws4->getCell("Q{$r}")->getHyperlink()->setUrl($rec_link);
			$ws4->getStyle("Q{$r}")->getFont()->setColor(new Color($clrAccent))->setUnderline(true);
		}

		// color status
		$statusColors = [
			'Answered' => ['bg' => $clrLightGreen, 'fg' => '27AE60'],
			'Missed'   => ['bg' => $clrLightRed,   'fg' => 'E74C3C'],
			'Failed'   => ['bg' => $clrLightRed,   'fg' => 'C0392B'],
			'No Answer'=> ['bg' => 'FEF9E7',       'fg' => $clrOrange],
			'Busy'     => ['bg' => 'FEF9E7',       'fg' => 'E67E22'],
		];
		if (isset($statusColors[$status])) {
			$sc = $statusColors[$status];
			$ws4->getStyle("N{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($sc['bg']);
			$ws4->getStyle("N{$r}")->getFont()->setBold(true)->setColor(new Color($sc['fg']));
		}

		// recording Yes = green badge
		if ($has_rec === 'Yes') {
			$ws4->getStyle("P{$r}")->getFont()->setBold(true)->setColor(new Color('27AE60'));
			$ws4->getStyle("P{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($clrLightGreen);
		}

		styleZebra($ws4, $r, 'A', 'Q');
		$r++;
	}

	styleDataArea($ws4, "A{$cStartRow}:Q{$r}");
	$ws4->getStyle("A{$cStartRow}:A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$ws4->getStyle("D{$cStartRow}:D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$ws4->getStyle("H{$cStartRow}:N{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	$ws4->getStyle("P{$cStartRow}:P{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
	autoWidth($ws4, $cc);
	$ws4->freezePane('A4');

// ================================================================
// OUTPUT
// ================================================================
	$fn_scope = ($dept_filter === 'All') ? 'all_departments' : strtolower(preg_replace('/[^a-z0-9_-]+/i', '_', $dept_filter));
	$filename = 'executive_call_report_' . $fn_scope . '_' . $start_date . '_to_' . $end_date . '.xlsx';
	header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
	header('Content-Disposition: attachment; filename="' . $filename . '"');
	header('Cache-Control: no-cache, no-store, must-revalidate');

	$spreadsheet->setActiveSheetIndex(0);
	$writer = new Xlsx($spreadsheet);
	$writer->save('php://output');
	$spreadsheet->disconnectWorksheets();
	unset($spreadsheet);
	exit;

?>
