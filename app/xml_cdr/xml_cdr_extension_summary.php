<?php
/*
	FusionPBX
	Version: MPL 1.1

	The contents of this file are subject to the Mozilla Public License Version
	1.1 (the "License"); you may not use this file except in compliance with
	the License. You may obtain a copy of the License at
	http://www.mozilla.org/MPL/

	Software distributed under the License is distributed on an "AS IS" basis,
	WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
	for the specific language governing rights and limitations under the
	License.

	The Original Code is FusionPBX

	The Initial Developer of the Original Code is
	Mark J Crane <markjcrane@fusionpbx.com>
	Portions created by the Initial Developer are Copyright (C) 2008-2025
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
	Luis Daniel Lucio Quiroz <dlucio@okay.com.mx>
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//permisisions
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

//retrieve submitted data
	if (!empty($_REQUEST)) {
		$quick_select = $_REQUEST['quick_select'] ?? null;
		$start_stamp_begin = $_REQUEST['start_stamp_begin'] ?? null;
		$start_stamp_end = $_REQUEST['start_stamp_end'] ?? null;
		$include_internal = $_REQUEST['include_internal'] ?? null;
	}
	else {
		$quick_select = 3; //set default
	}

//convert time format to 24 hour
	if (!empty($start_stamp_begin)) {
		$start_stamp_begin_formatted = ($settings->get('domain', 'time_format') == '24h' ? $start_stamp_begin : DateTime::createFromFormat('Y-m-d h:i a', $start_stamp_begin)->format('Y-m-d H:i'));
	}
	if (!empty($start_stamp_end)) {
		$start_stamp_end_formatted = ($settings->get('domain', 'time_format') == '24h' ? $start_stamp_end : DateTime::createFromFormat('Y-m-d h:i a', $start_stamp_end)->format('Y-m-d H:i'));
	}

//get the summary
	$xml_cdr = new xml_cdr(["database" => $database, "settings" => $settings, "destinations" => $destinations ?? null, "domain_uuid" => $domain_uuid]);
	$xml_cdr->quick_select = $quick_select;
	$xml_cdr->start_stamp_begin = $start_stamp_begin_formatted ?? null;
	$xml_cdr->start_stamp_end = $start_stamp_end_formatted ?? null;
	$xml_cdr->include_internal = $include_internal ?? null;
	$summary = $xml_cdr->user_summary();

//set the http header
	if (!empty($_REQUEST['type']) && $_REQUEST['type'] == "csv") {

		//set the headers
			header('Content-type: application/octet-binary');
			header('Content-Disposition: attachment; filename=extension-summary.csv');

		//show the column names on the first line
			$z = 0;
			foreach($summary[1] as $key => $val) {
				if ($z == 0) {
					echo '"'.$key.'"';
				}
				else {
					echo ',"'.$key.'"';
				}
				$z++;
			}
			echo "\n";

		//add the values to the csv
			$x = 0;
			foreach($summary as $users) {
				$z = 0;
				foreach($users as $key => $val) {
					if ($z == 0) {
						echo '"'.$summary[$x][$key].'"';
					}
					else {
						echo ',"'.$summary[$x][$key].'"';
					}
					$z++;
				}
				echo "\n";
				$x++;
			}
			exit;
	}

//include the header
	$document['title'] = $text['title-extension_summary'];
	require_once "resources/header.php";

//css grid adjustment
	echo "<style>\n";
	echo "	div.form_grid {\n";
	echo "		grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));\n";
	echo "		}\n";
	echo "</style>\n";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-extension_summary']."</b></div>\n";
	echo "	<div class='actions'>\n";
	if (substr_count($_SERVER['HTTP_REFERER'], 'app/xml_cdr/xml_cdr_statistics.php') != 0) {
		echo button::create(['type'=>'button','label'=>$text['button-back'],'icon'=>$settings->get('theme', 'button_icon_back'),'id'=>'btn_back','style'=>'margin-right: 15px;','link'=>'xml_cdr_statistics.php']);
	}
	if (permission_exists('xml_cdr_extension_summary_all') && $_GET['show'] != 'all') {
		echo button::create(['type'=>'button','label'=>$text['button-show_all'],'icon'=>$settings->get('theme', 'button_icon_all'),'collapse'=>'hide-sm-dn','link'=>'xml_cdr_extension_summary.php?show=all']);
	}
	echo button::create(['type'=>'button','label'=>$text['button-download_csv'],'icon'=>$settings->get('theme', 'button_icon_download'),'collapse'=>'hide-sm-dn','link'=>'xml_cdr_extension_summary.php?'.(!empty($_SERVER["QUERY_STRING"]) ? $_SERVER["QUERY_STRING"].'&' : null).'type=csv']);
	echo button::create(['type'=>'button','label'=>$text['button-reset'],'icon'=>$settings->get('theme', 'button_icon_reset'),'collapse'=>'hide-xs','style'=>'margin-left: 15px;','link'=>'xml_cdr_extension_summary.php']);
	echo button::create(['type'=>'button','label'=>$text['button-update'],'icon'=>$settings->get('theme', 'button_icon_save'),'id'=>'btn_save','collapse'=>'hide-xs','onclick'=>"document.getElementById('frm').submit();"]);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	if (permission_exists('xml_cdr_search')) {
		echo "<form name='frm' id='frm' method='get'>\n";

		echo "<div class='card' style='margin-bottom: 30px;'>\n";
		echo "<div class='form_grid'>\n";

		echo "	<div class='form_set'>\n";

		echo "		<div class='label'>\n";
		echo "			".$text['label-preset']."\n";
		echo "		</div>\n";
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

		echo "		<div class='label'>\n";
		echo "			".$text['label-include_internal']."\n";
		echo "		</div>\n";
		echo "		<div class='field'>\n";
		if ($input_toggle_style_switch) {
			echo "		<span class='switch'>\n";
		}
		echo "			<select class='formfld' id='include_internal' name='include_internal'>\n";
		echo "				<option value='false' ".(!empty($include_internal) && $include_internal === 'false' ? "selected='selected'" : null).">".$text['option-false']."</option>\n";
		echo "				<option value='true' ".(!empty($include_internal) && $include_internal === 'true' ? "selected='selected'" : null).">".$text['option-true']."</option>\n";
		echo "			</select>\n";
		if ($input_toggle_style_switch) {
			echo "			<span class='slider'></span>\n";
			echo "		</span>\n";
		}
		echo "		</div>\n";

		echo "	</div>\n";
		echo "	<div class='form_set'>\n";

		echo "		<div class='label'>\n";
		echo "			".$text['label-start_date_time']."\n";
		echo "		</div>\n";
		echo "		<div class='field'>\n";
		echo "			<input type='text' class='formfld datetimepicker' data-toggle='datetimepicker' data-target='#start_stamp_begin' onblur=\"$(this).datetimepicker('hide');\" style='".($settings->get('domain', 'time_format') == '24h' ? 'min-width: 115px; width: 115px;' : 'min-width: 130px; width: 130px;')."' name='start_stamp_begin' id='start_stamp_begin' placeholder='".$text['label-from']."' value='".escape($start_stamp_begin ?? '')."' onchange=\"document.getElementById('quick_select').value = '';\">\n";
		echo "		</div>\n";

		echo "		<div class='label'>\n";
		echo "			".$text['label-end_date_time']."\n";
		echo "		</div>\n";
		echo "		<div class='field'>\n";
		echo "			<input type='text' class='formfld datetimepicker' data-toggle='datetimepicker' data-target='#start_stamp_end' onblur=\"$(this).datetimepicker('hide');\" style='".($settings->get('domain', 'time_format') == '24h' ? 'min-width: 115px; width: 115px;' : 'min-width: 130px; width: 130px;')."' name='start_stamp_end' id='start_stamp_end' placeholder='".$text['label-to']."' value='".escape($start_stamp_end ?? '')."' onchange=\"document.getElementById('quick_select').value = '';\">\n";
		echo "		</div>\n";

		echo "	</div>\n";

		echo "</div>\n";
		echo "</div>\n";

		if (!empty($_GET['show']) && $_GET['show'] == 'all' && permission_exists('xml_cdr_extension_summary_all')) {
			echo "<input type='hidden' name='show' value='all'>";
		}

		echo "</form>";
	}

//show the results
	echo "<div class='card'>\n";
	echo "<table class='list'>\n";
	echo "	<tr class='list-header'>\n";
	if (!empty($_GET['show']) && $_GET['show'] === "all" && permission_exists('xml_cdr_extension_summary_all')) {
		echo "		<th>".$text['label-domain']."</th>\n";
	}
	echo "		<th>".$text['label-extension']."</th>\n";
	if (permission_exists('number_alias')) {
		echo "		<th>".$text['label-number_alias']."</th>\n";
	}
	if (permission_exists('xml_cdr_answered')) {
		echo "		<th class='center'>".$text['label-answered']."</th>\n";
	}
	if (permission_exists('xml_cdr_answered_inbound')) {
		echo "		<th class='center'>".$text['label-answered_inbound']."</th>\n";
	}
	if (permission_exists('xml_cdr_answered_outbound')) {
		echo "		<th class='center'>".$text['label-answered_outbound']."</th>\n";
	}
	echo "		<th class='center'>".$text['label-missed']."</th>\n";
	echo "		<th class='center'>".$text['label-voicemail']."</th>\n";
	echo "		<th class='center'>".$text['label-no_answer']."</th>\n";
	echo "		<th class='center'>".$text['label-busy']."</th>\n";
	echo "		<th class='center' title='".$text['description-aloc']."'>".$text['label-aloc']."</th>\n";
	echo "		<th class='center'>".$text['label-inbound_calls']."</th>\n";
	echo "		<th class='center'>".$text['label-inbound_duration']."</th>\n";
	echo "		<th class='center'>".$text['label-outbound_calls']."</th>\n";
	echo "		<th class='center'>".$text['label-outbound_duration']."</th>\n";
	echo "		<th class='hide-sm-dn'>".$text['label-description']."</th>\n";
	echo "	</tr>\n";

	if (is_array($summary)) {
		foreach ($summary as $key => $row) {
			echo "<tr class='list-row'>\n";
			if (!empty($_GET['show']) && $_GET['show'] === "all" && permission_exists('xml_cdr_extension_summary_all')) {
				echo "	<td>".escape($row['domain_name'])."</td>\n";
			}
			echo "	<td>".escape($row['extension'])."</td>\n";
			if (permission_exists('number_alias')) {
				echo "	<td>".escape($row['number_alias'])."&nbsp;</td>\n";
			}
			if (permission_exists('xml_cdr_answered')) {
				echo "	<td class='center'>".escape($row['answered'])."&nbsp;</td>\n";
			}
			if (permission_exists('xml_cdr_answered_inbound')) {
				echo "	<td class='center'>".escape($row['answered_inbound'])."&nbsp;</td>\n";
			}
			if (permission_exists('xml_cdr_answered_outbound')) {
				echo "	<td class='center'>".escape($row['answered_outbound'])."&nbsp;</td>\n";
			}
			echo "	<td class='center'>".escape($row['missed'])."&nbsp;</td>\n";
			echo "	<td class='center'>".escape($row['voicemail'])."&nbsp;</td>\n";
			echo "	<td class='center'>".escape($row['no_answer'])."&nbsp;</td>\n";
			echo "	<td class='center'>".escape($row['busy'])."&nbsp;</td>\n";
			echo "  <td class='center'>".format_hours($row['aloc'])."&nbsp;</td>\n";
			echo "	<td class='center'>". escape($row['inbound_calls'])."&nbsp;</td>\n";
			echo "	<td class='center'>".(($row['inbound_duration'] != '0') ? format_hours($row['inbound_duration']) : '0:00:00')."</td>\n";
			echo "	<td class='center'>".(($row['outbound_calls'] != '') ? escape($row['outbound_calls']) : "0")."&nbsp;</td>\n";
			echo "	<td class='center'>".(($row['outbound_duration'] != '') ? format_hours($row['outbound_duration']) : '0:00:00')."</td>\n";
			echo "	<td class='description overflow hide-sm-dn'>".escape($row['description'])."&nbsp;</td>\n";
			echo "</tr>\n";
		}
	}

	echo "</table>\n";
	echo "</div>\n";
	echo "<br />\n";

//show the footer
	require_once "resources/footer.php";

?>
