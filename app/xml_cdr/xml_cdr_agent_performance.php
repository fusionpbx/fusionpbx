<?php
/*
	FusionPBX
	Version: MPL 1.1

	Agent Performance: per-extension metrics with CSV export using the same query as the on-screen table.
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//permissions
	if (permission_exists('xml_cdr_view')) {
		//access granted
	}
	else {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

/**
 * Format seconds as H:MM:SS when over one hour, otherwise M:SS (matches common reporting exports).
 */
	function format_agent_talk_duration(?int $seconds): string {
		$seconds = max(0, (int) $seconds);
		$h = intdiv($seconds, 3600);
		$m = intdiv($seconds % 3600, 60);
		$s = $seconds % 60;
		if ($h > 0) {
			return sprintf('%d:%02d:%02d', $h, $m, $s);
		}
		return sprintf('%d:%02d', $m, $s);
	}

//retrieve submitted data
	if (!empty($_REQUEST)) {
		$quick_select = $_REQUEST['quick_select'] ?? null;
		$start_stamp_begin = $_REQUEST['start_stamp_begin'] ?? null;
		$start_stamp_end = $_REQUEST['start_stamp_end'] ?? null;
		$include_internal = $_REQUEST['include_internal'] ?? null;
	}
	else {
		$quick_select = 3;
	}

//convert time format to 24 hour
	if (!empty($start_stamp_begin)) {
		$start_stamp_begin_formatted = ($settings->get('domain', 'time_format') == '24h' ? $start_stamp_begin : DateTime::createFromFormat('Y-m-d h:i a', $start_stamp_begin)->format('Y-m-d H:i'));
	}
	if (!empty($start_stamp_end)) {
		$start_stamp_end_formatted = ($settings->get('domain', 'time_format') == '24h' ? $start_stamp_end : DateTime::createFromFormat('Y-m-d h:i a', $start_stamp_end)->format('Y-m-d H:i'));
	}

	$cdr = new xml_cdr;
	$cdr->domain_uuid = $_SESSION['domain_uuid'];
	$cdr->quick_select = $quick_select;
	$cdr->start_stamp_begin = $start_stamp_begin_formatted ?? null;
	$cdr->start_stamp_end = $start_stamp_end_formatted ?? null;
	$cdr->include_internal = $include_internal ?? null;
	$rows = $cdr->agent_performance();

//build display/export rows (same structure for HTML and CSV)
	$export = [];
	foreach ($rows as $r) {
		$total = (int) ($r['total_calls'] ?? 0);
		$answered = (int) ($r['answered'] ?? 0);
		$rate = (float) ($r['answer_rate_pct'] ?? 0);
		$export[] = [
			'domain_name' => $r['domain_name'] ?? '',
			'extension' => $r['extension'] ?? '',
			'agent_name' => $r['agent_name'] ?? '',
			'department' => $r['department'] ?? '',
			'total_calls' => $total,
			'answered' => $answered,
			'unanswered' => (int) ($r['unanswered'] ?? 0),
			'inbound_calls' => (int) ($r['inbound_calls'] ?? 0),
			'outbound_calls' => (int) ($r['outbound_calls'] ?? 0),
			'failed' => (int) ($r['failed'] ?? 0),
			'missed' => (int) ($r['missed'] ?? 0),
			'no_answer' => (int) ($r['no_answer'] ?? 0),
			'unique_inbound_callers' => (int) ($r['unique_inbound_callers'] ?? 0),
			'recordings' => (int) ($r['recordings'] ?? 0),
			'answer_rate_pct' => $rate,
			'total_talk_fmt' => format_agent_talk_duration((int) ($r['total_talk_sec'] ?? 0)),
			'avg_talk_fmt' => format_agent_talk_duration((int) ($r['avg_talk_sec'] ?? 0)),
		];
	}

//totals row
	$agent_count = count($export);
	if ($agent_count > 0) {
		$sum_total = array_sum(array_column($export, 'total_calls'));
		$sum_answered = array_sum(array_column($export, 'answered'));
		$sum_unanswered = array_sum(array_column($export, 'unanswered'));
		$sum_in = array_sum(array_column($export, 'inbound_calls'));
		$sum_out = array_sum(array_column($export, 'outbound_calls'));
		$sum_failed = array_sum(array_column($export, 'failed'));
		$sum_missed = array_sum(array_column($export, 'missed'));
		$sum_na = array_sum(array_column($export, 'no_answer'));
		$sum_rec = array_sum(array_column($export, 'recordings'));
		$sum_talk = 0;
		foreach ($rows as $raw) {
			$sum_talk += (int) ($raw['total_talk_sec'] ?? 0);
		}
		$total_rate = ($sum_total > 0) ? round(100.0 * $sum_answered / $sum_total, 1) : 0.0;
		$avg_all = ($sum_answered > 0) ? (int) round($sum_talk / $sum_answered) : 0;
		$export[] = [
			'domain_name' => '',
			'extension' => '',
			'agent_name' => 'TOTAL ('.$agent_count.' Agents)',
			'department' => '',
			'total_calls' => $sum_total,
			'answered' => $sum_answered,
			'unanswered' => $sum_unanswered,
			'inbound_calls' => $sum_in,
			'outbound_calls' => $sum_out,
			'failed' => $sum_failed,
			'missed' => $sum_missed,
			'no_answer' => $sum_na,
			'unique_inbound_callers' => '',
			'recordings' => $sum_rec,
			'answer_rate_pct' => $total_rate,
			'total_talk_fmt' => format_agent_talk_duration($sum_talk),
			'avg_talk_fmt' => format_agent_talk_duration($avg_all),
		];
	}

//csv export (same rows as table, including totals)
	if (!empty($_REQUEST['type']) && $_REQUEST['type'] == 'csv') {
		header('Content-type: application/octet-binary; charset=utf-8');
		header('Content-Disposition: attachment; filename=agent-performance.csv');

		$headers = [
			$text['label-extension'] ?? 'Ext',
			$text['label-agent_name'] ?? 'Agent Name',
			$text['label-department'] ?? 'Department',
			$text['label-total'] ?? 'Total',
			$text['label-answered'] ?? 'Answered',
			$text['label-unanswered'] ?? 'Unanswered',
			$text['label-incoming'] ?? 'Incoming',
			$text['label-outgoing'] ?? 'Outgoing',
			$text['label-failed'] ?? 'Failed',
			$text['label-missed'] ?? 'Missed',
			$text['label-no_answer'] ?? 'No Answer',
			$text['label-unique_inbound_callers'] ?? 'Unique Callers',
			$text['label-recordings'] ?? 'Recordings',
			$text['label-answer_rate'] ?? 'Answer Rate',
			$text['label-total_talk'] ?? 'Total Talk',
			$text['label-avg_talk'] ?? 'Avg Talk',
		];
		if (!empty($_GET['show']) && $_GET['show'] === 'all' && permission_exists('xml_cdr_extension_summary_all')) {
			array_unshift($headers, $text['label-domain'] ?? 'Domain');
		}
		echo '"'.implode('","', array_map(function ($h) {
			return str_replace('"', '""', $h);
		}, $headers))."\"\n";

		foreach ($export as $line) {
			$csv = [];
			if (!empty($_GET['show']) && $_GET['show'] === 'all' && permission_exists('xml_cdr_extension_summary_all')) {
				$csv[] = $line['domain_name'] ?? '';
			}
			$csv = array_merge($csv, [
				$line['extension'],
				$line['agent_name'],
				$line['department'],
				$line['total_calls'],
				$line['answered'],
				$line['unanswered'],
				$line['inbound_calls'],
				$line['outbound_calls'],
				$line['failed'],
				$line['missed'],
				$line['no_answer'],
				$line['unique_inbound_callers'],
				$line['recordings'],
				(is_numeric($line['answer_rate_pct']) ? $line['answer_rate_pct'].'%' : ''),
				$line['total_talk_fmt'],
				$line['avg_talk_fmt'],
			]);
			echo '"'.implode('","', array_map(function ($v) {
				return str_replace('"', '""', (string) $v);
			}, $csv))."\"\n";
		}
		exit;
	}

	$document['title'] = $text['title-agent_performance'] ?? 'Agent Performance';
	require_once "resources/header.php";

	echo "<style>\n";
	echo "	div.form_grid {\n";
	echo "		grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));\n";
	echo "		}\n";
	echo "	table.list.agent-performance th, table.list.agent-performance td { white-space: nowrap; }\n";
	echo "</style>\n";

	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".escape($document['title'])."</b></div>\n";
	echo "	<div class='actions'>\n";
	if (permission_exists('xml_cdr_extension_summary_all') && ($_GET['show'] ?? '') != 'all') {
		echo button::create(['type'=>'button','label'=>$text['button-show_all'],'icon'=>$settings->get('theme', 'button_icon_all'),'collapse'=>'hide-sm-dn','link'=>'xml_cdr_agent_performance.php?show=all']);
	}
	echo button::create(['type'=>'button','label'=>$text['button-download_csv'],'icon'=>$settings->get('theme', 'button_icon_download'),'collapse'=>'hide-sm-dn','link'=>'xml_cdr_agent_performance.php?'.(!empty($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'].'&' : '').'type=csv']);
	echo button::create(['type'=>'button','label'=>$text['button-reset'],'icon'=>$settings->get('theme', 'button_icon_reset'),'collapse'=>'hide-xs','style'=>'margin-left: 15px;','link'=>'xml_cdr_agent_performance.php']);
	echo button::create(['type'=>'button','label'=>$text['button-update'],'icon'=>$settings->get('theme', 'button_icon_save'),'id'=>'btn_save','collapse'=>'hide-xs','onclick'=>"document.getElementById('frm').submit();"]);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	if (permission_exists('xml_cdr_search')) {
		echo "<form name='frm' id='frm' method='get'>\n";
		echo "<div class='card' style='margin-bottom: 30px;'>\n";
		echo "<div class='form_grid'>\n";
		echo "	<div class='form_set'>\n";
		echo "		<div class='label'>".$text['label-preset']."</div>\n";
		echo "		<div class='field'>\n";
		echo "			<select class='formfld' name='quick_select' id='quick_select' onchange=\"if (this.selectedIndex != 0) { document.getElementById('start_stamp_begin').value = ''; document.getElementById('start_stamp_end').value = ''; document.getElementById('frm').submit(); }\">\n";
		echo "				<option value=''></option>\n";
		echo "				<option value='1' ".(($quick_select == 1) ? "selected='selected'" : null).">".$text['option-last_seven_days']."</option>\n";
		echo "				<option value='2' ".(($quick_select == 2) ? "selected='selected'" : null).">".$text['option-last_hour']."</option>\n";
		echo "				<option value='3' ".(($quick_select == 3) ? "selected='selected'" : null).">".$text['option-today']."</option>\n";
		echo "				<option value='4' ".(($quick_select == 4) ? "selected='selected'" : null).">".$text['option-yesterday']."</option>\n";
		echo "				<option value='5' ".(($quick_select == 5) ? "selected='selected'" : null).">".$text['option-this_week']."</option>\n";
		echo "				<option value='6' ".(($quick_select == 6) ? "selected='selected'" : null).">".$text['option-this_month']."</option>\n";
		echo "				<option value='7' ".(($quick_select == 7) ? "selected='selected'" : null).">".$text['option-this_year']."</option>\n";
		echo "			</select>\n";
		echo "		</div>\n";
		echo "		<div class='label'>".$text['label-include_internal']."</div>\n";
		echo "		<div class='field'>\n";
		echo "			<select class='formfld' id='include_internal' name='include_internal'>\n";
		echo "				<option value='false' ".(!empty($include_internal) && $include_internal === 'false' ? "selected='selected'" : null).">".$text['option-false']."</option>\n";
		echo "				<option value='true' ".(!empty($include_internal) && $include_internal === 'true' ? "selected='selected'" : null).">".$text['option-true']."</option>\n";
		echo "			</select>\n";
		echo "		</div>\n";
		echo "	</div>\n";
		echo "	<div class='form_set'>\n";
		echo "		<div class='label'>".$text['label-start_date_time']."</div>\n";
		echo "		<div class='field'>\n";
		echo "			<input type='text' class='formfld datetimepicker' data-toggle='datetimepicker' data-target='#start_stamp_begin' onblur=\"$(this).datetimepicker('hide');\" style='".($settings->get('domain', 'time_format') == '24h' ? 'min-width: 115px; width: 115px;' : 'min-width: 130px; width: 130px;')."' name='start_stamp_begin' id='start_stamp_begin' placeholder='".$text['label-from']."' value='".escape($start_stamp_begin ?? '')."' onchange=\"document.getElementById('quick_select').value = '';\">\n";
		echo "		</div>\n";
		echo "		<div class='label'>".$text['label-end_date_time']."</div>\n";
		echo "		<div class='field'>\n";
		echo "			<input type='text' class='formfld datetimepicker' data-toggle='datetimepicker' data-target='#start_stamp_end' onblur=\"$(this).datetimepicker('hide');\" style='".($settings->get('domain', 'time_format') == '24h' ? 'min-width: 115px; width: 115px;' : 'min-width: 130px; width: 130px;')."' name='start_stamp_end' id='start_stamp_end' placeholder='".$text['label-to']."' value='".escape($start_stamp_end ?? '')."' onchange=\"document.getElementById('quick_select').value = '';\">\n";
		echo "		</div>\n";
		echo "	</div>\n";
		echo "</div>\n";
		echo "</div>\n";
		if (!empty($_GET['show']) && $_GET['show'] == 'all' && permission_exists('xml_cdr_extension_summary_all')) {
			echo "<input type='hidden' name='show' value='all'>";
		}
		echo "</form>\n";
	}

	echo "<p class='text'>".escape($text['description-agent_performance'] ?? '')."</p>\n";

	echo "<div class='card' style='overflow-x: auto;'>\n";
	echo "<table class='list agent-performance'>\n";
	echo "	<tr class='list-header'>\n";
	if (!empty($_GET['show']) && $_GET['show'] === 'all' && permission_exists('xml_cdr_extension_summary_all')) {
		echo "		<th>".$text['label-domain']."</th>\n";
	}
	echo "		<th>".$text['label-extension']."</th>\n";
	echo "		<th>".escape($text['label-agent_name'] ?? 'Agent Name')."</th>\n";
	echo "		<th>".escape($text['label-department'] ?? 'Department')."</th>\n";
	echo "		<th class='center'>".escape($text['label-total'] ?? 'Total')."</th>\n";
	echo "		<th class='center'>".escape($text['label-unique_inbound_callers'] ?? 'Unique Callers')."</th>\n";
	echo "		<th class='center'>".escape($text['label-answered'] ?? 'Answered')."</th>\n";
	echo "		<th class='center'>".escape($text['label-unanswered'] ?? 'Unanswered')."</th>\n";
	echo "		<th class='center'>".escape($text['label-incoming'] ?? 'Incoming')."</th>\n";
	echo "		<th class='center'>".escape($text['label-outgoing'] ?? 'Outgoing')."</th>\n";
	echo "		<th class='center'>".escape($text['label-failed'] ?? 'Failed')."</th>\n";
	echo "		<th class='center'>".$text['label-missed']."</th>\n";
	echo "		<th class='center'>".$text['label-no_answer']."</th>\n";
	echo "		<th class='center'>".escape($text['label-recordings'] ?? 'Recordings')."</th>\n";
	echo "		<th class='center'>".escape($text['label-answer_rate'] ?? 'Answer Rate')."</th>\n";
	echo "		<th class='center'>".escape($text['label-total_talk'] ?? 'Total Talk')."</th>\n";
	echo "		<th class='center'>".escape($text['label-avg_talk'] ?? 'Avg Talk')."</th>\n";
	echo "	</tr>\n";

	foreach ($export as $line) {
		$is_total = (strpos($line['agent_name'], 'TOTAL') === 0);
		echo "<tr class='list-row".($is_total ? " list-header" : "")."'>\n";
		if (!empty($_GET['show']) && $_GET['show'] === 'all' && permission_exists('xml_cdr_extension_summary_all')) {
			echo "	<td>".escape($line['domain_name'] ?? '')."</td>\n";
		}
		echo "	<td>".escape($line['extension'])."</td>\n";
		echo "	<td>".escape($line['agent_name'])."</td>\n";
		echo "	<td>".escape($line['department'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['total_calls'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['unique_inbound_callers'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['answered'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['unanswered'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['inbound_calls'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['outbound_calls'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['failed'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['missed'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['no_answer'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['recordings'])."</td>\n";
		echo "	<td class='center'>".escape((string) $line['answer_rate_pct'])."%</td>\n";
		echo "	<td class='center'>".escape($line['total_talk_fmt'])."</td>\n";
		echo "	<td class='center'>".escape($line['avg_talk_fmt'])."</td>\n";
		echo "</tr>\n";
	}

	echo "</table>\n";
	echo "</div>\n";

	require_once "resources/footer.php";

?>
