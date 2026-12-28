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
	Portions created by the Initial Developer are Copyright (C) 2013-2025
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
	James Rose <james.o.rose@gmail.com>
*/

//includes files
	require_once  dirname(__DIR__, 4) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!permission_exists('ring_group_view')) {
		return;
	}

//convert to a key
	$widget_key = str_replace(' ', '_', strtolower($widget_name));

//add multi-lingual support
	$language = new text;
	$text = $language->get($settings->get('domain', 'language', 'en-us'), 'app/ring_groups');

//get the dashboard label
	$widget_label = $text['header-'.$widget_key] ?? $widget_name;

//get the list
	if (permission_exists('ring_group_add') || permission_exists('ring_group_edit')) {
		$domain_uuid = $_SESSION['domain_uuid'];
	}
	else {
		//show only assigned ring groups
		$domain_uuid = $_SESSION['user']['domain_uuid'];
	}

//find the path
	switch ($_SERVER['REQUEST_URI']) {
		case PROJECT_PATH."/core/dashboard/index.php":
			$validated_path = PROJECT_PATH."/core/dashboard/index.php";
			break;
		case PROJECT_PATH."/app/ring_groups/ring_group_forward.php":
			$validated_path = PROJECT_PATH."/app/ring_groups/ring_group_forward.php";
			break;
		default:
			$validated_path = PROJECT_PATH."/app/ring_groups/resources/dashboard/ring_group_forward.php";
	}

//update ring group forwarding
	if (isset($_POST['ring_groups']) && is_array($_POST['ring_groups']) && @sizeof($_POST['ring_groups']) != 0 && permission_exists('ring_group_forward')) {

		//validate the token
			$token = new token;
			if (!$token->validate('/app/ring_groups/ring_group_forward.php')) {
				message::add($text['message-invalid_token'],'negative');
				header('Location: '.$validated_path);
				exit;
			}

		$x = 0;
		foreach ($_POST['ring_groups'] as $row) {
			//build array
				if (is_uuid($row['ring_group_uuid'])) {
					//verify the ring group is in the current domain and assigned to the user when not allowed all domains
					if (permission_exists('ring_group_domain') || permission_exists('ring_group_all')) {
						$sql = "select ring_group_uuid from v_ring_groups ";
						$sql .= "where domain_uuid = :domain_uuid ";
						$sql .= "and ring_group_uuid = :ring_group_uuid ";
						$parameters['domain_uuid'] = $domain_uuid;
					}
					else {
						$sql = "select r.ring_group_uuid from v_ring_groups as r, v_ring_group_users as u ";
						$sql .= "where r.domain_uuid = :domain_uuid ";
						$sql .= "and r.ring_group_uuid = u.ring_group_uuid ";
						$sql .= "and u.user_uuid = :user_uuid ";
						$sql .= "and r.ring_group_uuid = :ring_group_uuid ";
						$parameters['domain_uuid'] = $_SESSION['user']['domain_uuid'];
						$parameters['user_uuid'] = $_SESSION['user']['user_uuid'];
					}
					$parameters['ring_group_uuid'] = $row['ring_group_uuid'];
					$row_owned = $database->select($sql, $parameters, 'row');
					if (empty($row_owned)) {
						continue;
					}
					unset($sql, $parameters, $row_owned);

					$array['ring_groups'][$x]['ring_group_uuid'] = $row['ring_group_uuid'];
					$array['ring_groups'][$x]['ring_group_forward_enabled'] = $row['ring_group_forward_enabled'] == 'true' && $row['ring_group_forward_destination'] != '' ? 'true' : 'false';
					$array['ring_groups'][$x]['ring_group_forward_destination'] = $row['ring_group_forward_destination'];

					//increment counter
						$x++;
				}
		}

		if (is_array($array) && sizeof($array) != 0) {
			//update ring group
				$p = permissions::new();
				$p->add('ring_group_edit', 'temp');

				$database->save($array);
				unset($array);

				$p->delete('ring_group_edit', 'temp');

			//set message
				message::add($text['message-update']);
				$validated_path = PROJECT_PATH."/core/dashboard/index.php";

			//redirect the user
				header("Location: ".$validated_path);
				exit;
		}
	}

//get the list
	if (permission_exists('ring_group_domain') || permission_exists('ring_group_all')) {
		//show all ring groups for the current domain
		$sql = "select * from v_ring_groups ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $domain_uuid;
	}
	else {
		//show only assigned ring groups
		$sql = "select r.ring_group_uuid, r.ring_group_name, r.ring_group_extension, r.ring_group_strategy, ";
		$sql .= "r.ring_group_forward_destination, r.ring_group_forward_enabled, r.ring_group_description ";
		$sql .= "from v_ring_groups as r, v_ring_group_users as u ";
		$sql .= "where r.domain_uuid = :domain_uuid ";
		$sql .= "and r.ring_group_uuid = u.ring_group_uuid ";
		$sql .= "and u.user_uuid = :user_uuid ";
		$parameters['domain_uuid'] = $_SESSION['user']['domain_uuid'];
		$parameters['user_uuid'] = $_SESSION['user']['user_uuid'];
	}
	$sql .= "order by ring_group_extension asc ";
	$result = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

//determine keys and stats
	unset($stats);

//set defaults
	$stats['forwarding'] = 0;
	$stats['active'] = 0;

	if (is_array($result) && @sizeof($result) != 0) {
		foreach ($result as $row) {
			$stats['forwarding'] += $row['ring_group_forward_enabled'] == true && $row['ring_group_forward_destination'] ? 1 : 0;
		}
		$stats['active'] = @sizeof($result) - $stats['forwarding'];
	}

//set the row style
	$c = 0;
	$row_style["0"] = "row_style0";
	$row_style["1"] = "row_style1";

//create token
	if (permission_exists('ring_group_forward')) {
		$object = new token;
		$token = $object->create('/app/ring_groups/ring_group_forward.php');
	}

//ring group forward
	echo "<div class='hud_box'>\n";

	echo "	<div class='hud_content' ".($widget_details_state == "disabled" ?: "onclick=\"ui_effects.slide_toggle('hud_ring_group_forward_details', 200);\"").">\n";
	echo "		<span class='hud_title'>".escape($widget_label)."</span>\n";

//doughnut chart
	if (empty($widget_chart_type) ||$widget_chart_type == "doughnut") {
		echo "	<div class='hud_chart' style='width: 275px;'><canvas id='ring_group_forward_chart'></canvas></div>\n";

		echo "<script>\n";
		echo "	window.ring_group_forward_chart = new Chart(\n";
		echo "		document.getElementById('ring_group_forward_chart').getContext('2d'),\n";
		echo "		{\n";
		echo "			type: 'doughnut',\n";
		echo "			data: {\n";
		echo "				labels: [\n";
		echo "					'".$text['label-active'].": ".$stats['active']."',\n";
		echo "					'".$text['label-forwarding'].": ".$stats['forwarding']."',\n";
		echo "				],\n";
		echo "				datasets: [{\n";
		echo "					data: [\n";
		echo "						'".$stats['active']."',\n";
		echo "						'".$stats['forwarding']."',\n";
		echo "						0.00001,\n";
		echo "					],\n";
		echo "					backgroundColor: [\n";
		echo "						'".($settings->get('theme', 'dashboard_ring_group_forward_chart_color_active') ?? '#d4d4d4')."',\n";
		echo "						'".($settings->get('theme', 'dashboard_ring_group_forward_chart_color_forwarding') ?? '#ea4c46')."'\n";
		echo "					],\n";
		echo "					borderColor: '".$settings->get('theme', 'dashboard_chart_border_color')."',\n";
		echo "					borderWidth: '".$settings->get('theme', 'dashboard_chart_border_width')."'\n";
		echo "				}]\n";
		echo "			},\n";
		echo "			options: {\n";
		echo "				plugins: {\n";
		echo "					chart_number: {\n";
		echo "						text: '".$stats['forwarding']."'\n";
		echo "					},\n";
		echo "					legend: {\n";
		echo "						display: true,\n";
		echo "						position: 'right',\n";
		echo "						reverse: true,\n";
		echo "						labels: {\n";
		echo "							usePointStyle: true,\n";
		echo "							pointStyle: 'rect',\n";
		echo "							color: '".$widget_label_text_color."'\n";
		echo "						}\n";
		echo "					},\n";
		echo "					title: {\n";
		echo "						text: '".$text['header-ring-group-forward']."',\n";
		echo "						color: '".$widget_label_text_color."'\n";
		echo "					}\n";
		echo "				}\n";
		echo "			},\n";
		echo "			plugins: [{\n";
		echo "				id: 'chart_number',\n";
		echo "				beforeDraw(chart, args, options){\n";
		echo "					const {ctx, chartArea: {top, right, bottom, left, width, height} } = chart;\n";
		echo "					ctx.font = chart_text_size + ' ' + chart_text_font;\n";
		echo "					ctx.textBaseline = 'middle';\n";
		echo "					ctx.textAlign = 'center';\n";
		echo "					ctx.fillStyle = '".$widget_number_text_color."';\n";
		echo "					ctx.fillText(options.text, width / 2, top + (height / 2));\n";
		echo "					ctx.save();\n";
		echo "				}\n";
		echo "			}]\n";
		echo "		}\n";
		echo "	);\n";
		echo "	if (window.ring_group_forward_chart.tooltip) {\n";
		echo "		window.ring_group_forward_chart.tooltip._chart = window.ring_group_forward_chart;\n";
		echo "	}\n";
		echo "</script>\n";
	}
	if ($widget_chart_type == "number") {
		echo "	<span class='hud_stat'>".$stats['forwarding']."</span>";
	}
	echo "	</div>\n";

//details
	if ($widget_details_state != 'disabled') {
		if (permission_exists('ring_group_forward')) {
			echo "<form id='form_list_ring_group_forward' method='post' action='".$validated_path."'>\n";
		}

		echo "<div class='hud_details hud_box' id='hud_ring_group_forward_details' style='text-align: right;'>";

		if (is_array($result) && @sizeof($result) != 0 && permission_exists('ring_group_forward')) {
			echo button::create(['type'=>'button','label'=>$text['button-save'],'icon'=>$settings->get('theme', 'button_icon_save'),'collapse'=>false,'style'=>"position: absolute; margin-top: -35px; margin-left: -72px;",'onclick'=>"list_form_submit('form_list_ring_group_forward');"]);
		}

		echo "<table class='tr_hover' width='100%' cellpadding='0' cellspacing='0' border='0'>\n";
		echo "<tr style='position: -webkit-sticky; position: sticky; z-index: 5; top: 0;'>\n";
		echo "<th class='hud_heading'>".$text['label-name']."</th>\n";
		echo "<th class='hud_heading'>".$text['label-extension']."</th>\n";
		echo "<th class='hud_heading'>".$text['label-forwarding']."</th>\n";
		echo "<th class='hud_heading'>".$text['label-destination']."</th>\n";
		echo "</tr>\n";

	//data
		if (is_array($result) && @sizeof($result) != 0) {
			$x = 0;
			foreach ($result as $row) {
				$tr_link = PROJECT_PATH."/app/ring_groups/ring_group_edit.php?id=".$row['ring_group_uuid'];
				echo "<tr href='".$tr_link."'>\n";
				echo "	<td valign='top' class='".$row_style[$c]." hud_text'>".escape($row['ring_group_name'])."</td>\n";
				echo "	<td valign='top' class='".$row_style[$c]." hud_text'><a href='".$tr_link."' title=\"".$text['button-edit']."\">".escape($row['ring_group_extension'])."</a></td>\n";
				if (permission_exists('ring_group_forward')) {
					echo "	<td valign='top' class='".$row_style[$c]." hud_text input tr_link_void' style='width: 1%; text-align: center;'>";
					echo "		<input type='hidden' name='ring_groups[".$x."][ring_group_uuid]' value=\"".escape($row["ring_group_uuid"])."\">";
					if ($input_toggle_style_switch) {
						echo "	<span class='switch'>\n";
					}
					echo "	<select class='formfld' id='".escape($row['ring_group_uuid'])."' name='ring_groups[".$x."][ring_group_forward_enabled]' onchange=\"this.value == 'true' && document.getElementById('destination_".$x."').value == '' ? document.getElementById('destination_".$x."').focus() : null;\">\n";
					echo "		<option value='false' ".($row["ring_group_forward_enabled"] == false ? "selected='selected'" : null).">".$text['option-false']."</option>\n";
					echo "		<option value='true' ".($row["ring_group_forward_enabled"] == true ? "selected='selected'" : null).">".$text['option-true']."</option>\n";
					echo "	</select>\n";
					if ($input_toggle_style_switch) {
						echo "		<span class='slider'></span>\n";
						echo "	</span>\n";
					}
				}
				else {
					echo "	<td valign='top' class='".$row_style[$c]." hud_text' style='width: 1%; text-align: left;'>";
					echo $row["ring_group_forward_enabled"] === true ? $text['option-enabled'] : $text['option-disabled'];
				}
				echo "	</td>\n";
				if (permission_exists('ring_group_forward')) {
					echo "	<td valign='top' class='".$row_style[$c]." hud_text input tr_link_void'>";
					echo "		<input class='formfld' style='width: 100%; min-width: 80px;' type='text' name='ring_groups[".$x."][ring_group_forward_destination]' id='destination_".$x."' placeholder=\"".$text['label-forward_destination']."\" maxlength='255' value=\"".escape($row["ring_group_forward_destination"])."\">";
				}
				else {
					echo "	<td valign='top' class='".$row_style[$c]." hud_text'>";
					echo escape(format_phone($row["ring_group_forward_destination"] ?? ''));
				}
				echo "	</td>\n";
				echo "</tr>\n";
				$x++;
				$c = ($c) ? 0 : 1;
			}
			unset($result);
		}

		echo "</table>\n";
		echo "</div>";

		if (permission_exists('ring_group_forward')) {
			echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
			echo "</form>\n";
		}

		echo "<span class='hud_expander' onclick=\"ui_effects.slide_toggle('hud_ring_group_forward_details', 200);\"><span class='fas fa-ellipsis-h'></span></span>";
	}
	echo "</div>\n";

?>
