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
	Portions created by the Initial Developer are Copyright (C) 2008-2026
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//set the max php execution time
	ini_set('max_execution_time', 7200);

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!permission_exists('voicemail_greeting_view') || (!permission_exists('voicemail_view') && !extension_assigned($_REQUEST["id"]))) {
		echo "access denied";
		return;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//check for speech app
	$speech_enabled = $settings->get('speech', 'enabled');

//set the defaults
	$sql_file_size = '';

//get the http get values and set them as php variables
	$voicemail_id = $_REQUEST["id"] ?? '';
	$order_by = preg_replace('#[^a-zA-Z0-9_\-]#', '', $_GET["order_by"] ?? '');
	$order = ($_GET["order"] ?? '') === 'desc' ? 'desc' : 'asc';

//the voicemail id is used to build file system paths, only allow a numeric value
	if ($voicemail_id !== '' && !is_numeric($voicemail_id)) {
		echo "access denied";
		return;
	}

//set the back button url
	//only accept a relative, same-origin path for the untrusted 'back' parameter
	//to prevent reflected XSS (e.g. back=javascript:...) and open redirect
	$back_url = !empty($_GET['back']) ? urldecode($_GET['back']) : '';
	if ($back_url === '' || !is_safe_relative_url($back_url)) {
		//ignore the untrusted value; keep the previously stored path
		$back_url = $_SESSION['back'][$_SERVER['PHP_SELF']] ?? '';
	}
	$_SESSION['back'][$_SERVER['PHP_SELF']] = $back_url;

//define order by default
	if ($order_by == '') {
		$order_by = "greeting_id";
		$order = "asc";
	}

//used (above) to search the array to determine if an extension is assigned to the user
	/**
	 * Checks if the given extension number is assigned to the user.
	 *
	 * @param string $number The extension number to check.
	 *
	 * @return bool True if the extension number is assigned, False otherwise.
	 */
	function extension_assigned($number) {
		foreach ($_SESSION['user']['extension'] as $row) {
			if ((is_numeric($row['number_alias']) && $row['number_alias'] == $number) || $row['user'] == $number) {
				return true;
			}
		}
		return false;
	}

//get currently selected greeting
	$sql = "select greeting_id from v_voicemails ";
	$sql .= "where domain_uuid = :domain_uuid ";
	$sql .= "and voicemail_id = :voicemail_id ";
	$parameters = [];
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['voicemail_id'] = $voicemail_id;
	$selected_greeting_id = $database->select($sql, $parameters, 'column');
	unset($sql, $parameters);

//define greeting directory
	$greeting_dir = $settings->get('switch', 'voicemail').'/default/'.$_SESSION['domains'][$domain_uuid]['domain_name'].'/'.$voicemail_id;

//download the greeting
	if (!empty($_GET['a']) && $_GET['a'] == "download" && (permission_exists('voicemail_greeting_play') || permission_exists('voicemail_greeting_download'))) {
		if ($_GET['type'] == "rec") {
			//get the id
			$voicemail_greeting_uuid = $_GET['uuid'] ?? '';

			//the greeting uuid is used to look up the recording, require a valid uuid
			if (!is_uuid($voicemail_greeting_uuid)) {
				exit;
			}

			//get voicemail greeting details from db, restrict the results to the current voicemail box when known
			$sql = "select greeting_filename, greeting_base64, greeting_id ";
			$sql .= "from v_voicemail_greetings ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and voicemail_greeting_uuid = :voicemail_greeting_uuid ";
			$parameters = [];
			$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
			$parameters['voicemail_greeting_uuid'] = $voicemail_greeting_uuid;
			if ($voicemail_id !== '') {
				$sql .= "and voicemail_id = :voicemail_id ";
				$parameters['voicemail_id'] = $voicemail_id;
			}
			$row = $database->select($sql, $parameters, 'row');
			if (is_array($row) && @sizeof($row) != 0) {
				//the stored file name is used to build a file system path, remove any path components
				$greeting_filename = basename((string)$row['greeting_filename']);
				$greeting_id = $row['greeting_id'];
				if (!empty($settings->get('voicemail', 'storage_type')) && $settings->get('voicemail', 'storage_type') == 'base64' && $row['greeting_base64'] != '') {
					$greeting_decoded = base64_decode($row['greeting_base64']);
					file_put_contents($greeting_dir.'/'.$greeting_filename, $greeting_decoded);
				}
			}
			unset($sql, $row, $greeting_decoded);
			if (file_exists($greeting_dir.'/'.$greeting_filename)) {

				$fd = fopen($greeting_dir.'/'.$greeting_filename, "rb");
				if (!empty($_GET['t']) && $_GET['t'] == "bin") {
					header("Content-Type: application/force-download");
					header("Content-Type: application/octet-stream");
					header("Content-Type: application/download");
					header("Content-Description: File Transfer");
				}
				else {
					$file_ext = pathinfo($greeting_filename, PATHINFO_EXTENSION);
					switch ($file_ext) {
						case "wav" : header("Content-Type: audio/x-wav"); break;
						case "mp3" : header("Content-Type: audio/mpeg"); break;
						case "ogg" : header("Content-Type: audio/ogg"); break;
					}
				}
				header('Content-Disposition: attachment; filename="'.addcslashes($greeting_filename, "\"\\").'"');
				header("Cache-Control: no-cache, must-revalidate"); // HTTP/1.1
				header("Expires: Sat, 26 Jul 1997 05:00:00 GMT"); // Date in the past
				if (!empty($_GET['t']) && $_GET['t'] == "bin") {
					header("Content-Length: ".filesize($greeting_dir.'/'.$greeting_filename));
				}
				ob_clean();

				//content-range
				if (isset($_SERVER['HTTP_RANGE']) && (empty($_GET['t']) || $_GET['t'] != "bin")) {
					range_download($greeting_dir.'/'.$greeting_filename);
				}

				fpassthru($fd);
			}

			//if base64, remove temp greeting file (if not currently selected greeting)
			if (!empty($settings->get('voicemail', 'storage_type')) && $settings->get('voicemail', 'storage_type') == 'base64' && $row['greeting_base64'] != '') {
				if ($greeting_id != $selected_greeting_id) {
					@unlink($greeting_dir.'/'.$greeting_filename);
				}
			}
		}
		exit;
	}

//greeting limit
	if (!empty($_POST['limit_reached']) && $_POST['limit_reached'] == 'true'){
		message::add($text['message-maximum_voicemail_greetings'].' 9', 'negative');
		header('Location: voicemail_greetings.php?id='.urlencode($voicemail_id));
		exit;
	}

//upload the greeting
	if (!empty($_POST['a']) && $_POST['a'] == "upload" && permission_exists('voicemail_greeting_upload')
		&& $_POST['type'] == 'rec' && is_uploaded_file($_FILES['file']['tmp_name'])) {

		//validate the token
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'],'negative');
			header('Location: voicemail_greetings.php?id='.urlencode($voicemail_id));
			exit;
		}

		//get the file extension
		$file_name = $_FILES['file']['name'];
		$file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

		//define the allowed file extensions
		$allowed_extensions = ['wav', 'mp3', 'ogg'];

		//check file extension
		if (in_array($file_ext, $allowed_extensions)) {

			//find the next available greeting id starting at 1
			$greeting_id = 1;
			for ($i = 1; $i <= 9; $i++) {
				$found_existing_file = false;

				//check for wav, mp3, and ogg files with the current greeting id
				foreach ($allowed_extensions as $extension) {
					$potential_file_name = "greeting_{$i}.{$extension}";
					if (file_exists($greeting_dir . '/' . $potential_file_name)) {
						$found_existing_file = true;
						break;
					}
				}

				if (!$found_existing_file) {
					//found an available greeting id
					$greeting_id = $i;
					break;
				}
			}

			//set the greeting file name
			$greeting_file_name = "greeting_{$greeting_id}.{$file_ext}";

			//move the uploaded greeting
			if (!empty($greeting_dir) && !file_exists($greeting_dir)) {
				mkdir($greeting_dir, 0770, false);
			}
			move_uploaded_file($_FILES['file']['tmp_name'], $greeting_dir.'/'.$greeting_file_name);

			//set newly uploaded greeting as active greeting for voicemail box
			$sql = "update v_voicemails ";
			$sql .= "set greeting_id = :greeting_id ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and voicemail_id = :voicemail_id ";
			$parameters = [];
			$parameters['greeting_id'] = $greeting_id;
			$parameters['domain_uuid'] = $domain_uuid;
			$parameters['voicemail_id'] = $voicemail_id;
			$database->execute($sql, $parameters);
			unset($sql, $parameters);

			//build insert array
			$x = 0;
			$array['voicemail_greetings'][$x]['voicemail_greeting_uuid'] = uuid();
			$array['voicemail_greetings'][$x]['domain_uuid'] = $domain_uuid;
			$array['voicemail_greetings'][$x]['voicemail_id'] = $voicemail_id;
			$array['voicemail_greetings'][$x]['greeting_id'] = $greeting_id;
			$array['voicemail_greetings'][$x]['greeting_name'] = $text['label-greeting'].' '.$greeting_id;
			$array['voicemail_greetings'][$x]['greeting_filename'] = $greeting_file_name;
			$array['voicemail_greetings'][$x]['greeting_description'] = '';
			if (!empty($settings->get('voicemail', 'storage_type')) && $settings->get('voicemail', 'storage_type') == 'base64') {
				$array['voicemail_greetings'][$x]['greeting_base64'] = base64_encode(file_get_contents($greeting_dir.'/'.$greeting_file_name));
			}

			//save the array
			if (is_array($array) && @sizeof($array) != 0) {

				//grant temporary permissions
				$p = permissions::new();
				$p->add('voicemail_greeting_add', 'temp');
				$p->add('voicemail_greeting_edit', 'temp');

				//execute inserts/updates
				$database->save($array);
				unset($array);

				//revoke temporary permissions
				$p->delete('voicemail_greeting_add', 'temp');
				$p->delete('voicemail_greeting_edit', 'temp');
			}
			else {
				echo __line__;
			}

			//set message
			message::add($text['message-uploaded'].": ".$_FILES['file']['name']);

		}

		//set the file name to be inserted as the greeting description
		$greeting_description = base64_encode($_FILES['file']['name']);
		header("Location: voicemail_greetings.php?id=".urlencode($voicemail_id)."&order_by=".urlencode($order_by)."&order=".urlencode($order)."&gd=".$greeting_description);
		exit;
	}

//check the permission
	if (!permission_exists('voicemail_greeting_view')) {
		echo "access denied";
		exit;
	}

//set the greeting
	if (!empty($_REQUEST['action']) && $_REQUEST['action'] == "set") {
		//validate the token
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'],'negative');
			header('Location: voicemail_greetings.php?id='.urlencode($voicemail_id));
			exit;
		}

		//save the greeting_id to a variable, only allow a whole number
		$greeting_id = $_REQUEST['greeting_id'] ?? '';
		if (!is_scalar($greeting_id) || !ctype_digit((string)$greeting_id)) {
			exit;
		}

		//set the greeting_id
		$sql = "update v_voicemails ";
		$sql .= "set greeting_id = :greeting_id ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and voicemail_id = :voicemail_id ";
		$parameters = [];
		$parameters['greeting_id'] = $greeting_id;
		$parameters['domain_uuid'] = $domain_uuid;
		$parameters['voicemail_id'] = $voicemail_id;
		$database->execute($sql, $parameters);
		unset($sql, $parameters);

		//set message
		message::add($text['message-greeting_selected']);

		//redirect
		header("Location: voicemail_greetings.php?id=".$voicemail_id."&order_by=".$order_by."&order=".$order);
		exit;
	}

//get the http post data
	if (!empty($_POST['voicemail_greetings'])) {
		$action = $_POST['action'];
		$voicemail_id = $_POST['voicemail_id'];
		$voicemail_greetings = $_POST['voicemail_greetings'];
	}

//process the http post data by action
	if (!empty($action) && !empty($voicemail_greetings)) {
		switch ($action) {
			case 'delete':
				if (permission_exists('voicemail_greeting_delete')) {
					$obj = new voicemail_greetings;
					$obj->voicemail_id = $voicemail_id;
					$obj->delete($voicemail_greetings);
				}
				break;
		}

		header('Location: voicemail_greetings.php?id='.urlencode($voicemail_id).'&back='.urlencode(PROJECT_PATH.'/app/voicemails/voicemails.php'));
		exit;
	}

//get the greetings list
	if (!empty($settings->get('voicemail', 'storage_type')) && $settings->get('voicemail', 'storage_type') == 'base64') {
		switch ($db_type) {
			case 'pgsql': $sql_file_size = ", length(decode(greeting_base64,'base64')) as greeting_size "; break;
			case 'mysql': $sql_file_size = ", length(from_base64(greeting_base64)) as greeting_size "; break;
		}
	}
	$sql = "select * ".$sql_file_size." from v_voicemail_greetings ";
	$sql .= "where domain_uuid = :domain_uuid ";
	$sql .= "and voicemail_id = :voicemail_id ";
	$sql .= order_by($order_by, $order);
	$parameters = [];
	$parameters['domain_uuid'] = $domain_uuid;
	$parameters['voicemail_id'] = $voicemail_id;
	$greetings = $database->select($sql, $parameters, 'all');
	$num_rows = is_array($greetings) ? @sizeof($greetings) : 0;
	unset($sql, $parameters);

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	$document['title'] = $text['title'];
	require_once "resources/header.php";

//file type check script
	echo "<script language='JavaScript' type='text/javascript'>\n";
	echo "	function check_file_type(file_input) {\n";
	echo "		file_ext = file_input.value.substr((~-file_input.value.lastIndexOf('.') >>> 0) + 2).toLowerCase();\n";
	echo "		if (file_ext != 'mp3' && file_ext != 'wav' && file_ext != 'ogg' && file_ext != '') {\n";
	echo "			display_message(\"".$text['message-unsupported_file_type']."\", 'negative', '2750');\n";
	echo "			document.getElementById('form_upload').reset();\n";
	echo "		}\n";
	echo "	}\n";
	echo "</script>";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title']."</b><div class='count'>".number_format($num_rows)."</div></div>\n";
	echo "	<div class='actions'>\n";
	echo button::create(['type'=>'button','label'=>$text['button-back'],'icon'=>$settings->get('theme', 'button_icon_back'),'id'=>'btn_back','link'=>$_SESSION['back'][$_SERVER['PHP_SELF']]]);
	$margin_left = false;
	if (permission_exists('voicemail_greeting_add') && is_array($greetings) && $speech_enabled == 'true') {
		echo button::create(['type'=>'button','label'=>$text['button-add'],'icon'=>$settings->get('theme', 'button_icon_add'),'id'=>'btn_add','style'=>'margin-left: 15px;','link'=>'voicemail_greeting_edit.php?voicemail_id='.urlencode($voicemail_id)]);
		$margin_left = true;
	}
	if (permission_exists('voicemail_greeting_upload') && is_array($greetings) && @sizeof($greetings) < 9) {
		echo "	<form id='form_upload' class='inline' method='post' enctype='multipart/form-data'>\n";
		echo "	<input name='a' type='hidden' value='upload'>\n";
		echo "	<input type='hidden' name='id' value='".escape($voicemail_id)."'>\n";
		echo "	<input type='hidden' name='type' value='rec'>\n";
		echo "	<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
		echo button::create(['type'=>'button','label'=>$text['button-upload'],'icon'=>$settings->get('theme', 'button_icon_add'),'id'=>'btn_upload','style'=>(!$margin_left ? 'margin-left: 15px;' : null),'onclick'=>"ui_effects.fade_out(this, 250, function(){ ui_effects.fade_in('form_upload', 250); document.getElementById('ulfile').click(); });"]);
		echo "	<span id='form_upload' style='display: none;'>";
		echo button::create(['label'=>$text['button-cancel'],'icon'=>$settings->get('theme', 'button_icon_cancel'),'type'=>'button','id'=>'btn_upload_cancel','style'=>'margin-left: 15px;','onclick'=>"ui_effects.fade_out('form_upload', 250, function(){ document.getElementById('form_upload').reset(); ui_effects.fade_in('btn_upload', 250) });"]);
		echo "		<input type='text' class='txt' style='width: 100px; cursor: pointer;' id='filename' placeholder='Select...' onclick=\"document.getElementById('ulfile').click(); this.blur();\" onfocus='this.blur();'>";
		echo "		<input type='file' id='ulfile' name='file' style='display: none;' accept='.wav,.mp3,.ogg' onchange=\"document.getElementById('filename').value = this.files.item(0).name; check_file_type(this);\">";
		echo button::create(['type'=>'submit','label'=>$text['button-upload'],'icon'=>$settings->get('theme', 'button_icon_upload')]);
		echo "	</span>\n";
		echo "	</form>\n";
		$margin_left = true;
	}
	else if (permission_exists('voicemail_greeting_upload') && is_array($greetings) && @sizeof($greetings) >= 9) {
		echo "	<form class='inline' method='post'>\n";
		echo "	<input type='hidden' name='limit_reached' value='true'>\n";
		echo button::create(['type'=>'submit','label'=>$text['button-upload'],'icon'=>$settings->get('theme', 'button_icon_add')]);
		echo "	</form>\n";
		$margin_left = true;
	}
	if (permission_exists('voicemail_greeting_call') && class_exists('recording_call') && is_array($greetings) && @sizeof($greetings) < 9) {
		echo recording_call::button('', '', ['type' => 'greeting', 'voicemail_id' => $voicemail_id, 'label' => true, 'style' => 'margin-left: 15px;']);
		$margin_left = true;
	}
	if (permission_exists('voicemail_greeting_delete') && $greetings) {
		echo button::create(['type'=>'button','label'=>$text['button-delete'],'icon'=>$settings->get('theme', 'button_icon_delete'),'id'=>'btn_delete','name'=>'btn_delete','style'=>'display: none; '.(!$margin_left ? 'margin-left: 15px;' : null),'onclick'=>"modal_open('modal-delete','btn_delete');"]);
		$margin_left = true;
	}
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	if (permission_exists('voicemail_greeting_delete') && $greetings) {
		echo modal::create(['id'=>'modal-delete','type'=>'delete','actions'=>button::create(['type'=>'button','label'=>$text['button-continue'],'icon'=>'check','id'=>'btn_delete','style'=>'float: right; margin-left: 15px;','collapse'=>'never','onclick'=>"modal_close(); list_action_set('delete'); list_form_submit('form_list');"])]);
	}

	echo $text['description']." <strong>".escape($voicemail_id)."</strong>\n";
	echo "<br /><br />\n";

	echo "<form id='form_list' method='post'>\n";
	echo "<input type='hidden' id='action' name='action' value=''>\n";
	echo "<input type='hidden' id='voicemail_id' name='voicemail_id' value='".escape($voicemail_id)."'>\n";

	echo "<div class='card'>\n";
	echo "<table class='list'>\n";
	echo "<tr class='list-header'>\n";
	$col_count = 0;
	if (permission_exists('voicemail_greeting_delete')) {
		echo "	<th class='checkbox'>\n";
		echo "		<input type='checkbox' id='checkbox_all' name='checkbox_all' onclick='list_all_toggle(); checkbox_on_change(this);' ".(empty($greetings) ? "style='visibility: hidden;'" : null).">\n";
		echo "	</th>\n";
		$col_count++;
	}
	echo "<th class='shrink center'>".$text['label-selected']."</th>\n";
	$col_count++;
 	echo th_order_by('greeting_id', $text['label-number'], $order_by, $order, null, "class='center shrink'", "id=".urlencode($voicemail_id));
	$col_count++;
	echo th_order_by('greeting_name', $text['label-name'], $order_by, $order, null, null, "id=".urlencode($voicemail_id));
	$col_count++;
	if (empty($settings->get('voicemail', 'storage_type')) || $settings->get('voicemail', 'storage_type') != 'base64') {
		echo th_order_by('greeting_filename', $text['label-filename'], $order_by, $order, null, "class='hide-sm-dn'", "id=".urlencode($voicemail_id));
		$col_count++;
	}
	if (permission_exists('voicemail_greeting_play') || permission_exists('voicemail_greeting_download')) {
		echo "<th class='center'>".$text['label-tools']."</th>\n";
		$col_count++;
	}
	echo "<th class='center no-wrap hide-xs'>".$text['label-size']."</th>\n";
	$col_count++;
	if (empty($settings->get('voicemail', 'storage_type')) || $settings->get('voicemail', 'storage_type') != 'base64') {
		echo "<th class='center no-wrap hide-xs'>".$text['label-uploaded']."</th>\n";
		$col_count++;
	}
	echo th_order_by('greeting_description', $text['label-description'], $order_by, $order, null, "class='hide-sm-dn pct-25'", "id=".urlencode($voicemail_id));
	$col_count++;
	if (permission_exists('voicemail_greeting_edit') && $settings->get('theme', 'list_row_edit_button', false)) {
		echo "	<td class='action-button'>&nbsp;</td>\n";
	}
	echo "</tr>\n";

	if (is_array($greetings) && @sizeof($greetings) != 0) {
		$x = 0;
		foreach ($greetings as $row) {
			//playback progress bar
			if (permission_exists('voicemail_greeting_play')) {
				echo "<tr class='list-row' id='recording_progress_bar_".escape($row['voicemail_greeting_uuid'])."' onclick=\"recording_seek(event,'".escape($row['voicemail_greeting_uuid'])."')\" style='display: none;'><td id='playback_progress_bar_background_".escape($row['voicemail_greeting_uuid'])."' class='playback_progress_bar_background' style='padding: 0; border: none;' colspan='".$col_count."'><span class='playback_progress_bar' id='recording_progress_".escape($row['voicemail_greeting_uuid'])."'></span></td></tr>\n";
				echo "<tr class='list-row' style='display: none;'><td></td></tr>\n"; // dummy row to maintain alternating background color
			}
			$list_row_url = '';
			if (permission_exists('voicemail_greeting_edit')) {
				$list_row_url = "voicemail_greeting_edit.php?id=".urlencode($row['voicemail_greeting_uuid'])."&voicemail_id=".urlencode($voicemail_id);
				if ($row['domain_uuid'] != $_SESSION['domain_uuid'] && permission_exists('domain_select')) {
					$list_row_url .= '&domain_uuid='.urlencode($row['domain_uuid']).'&domain_change=true';
				}
			}
			echo "<tr class='list-row' href='".$list_row_url."'>\n";
			if (permission_exists('voicemail_greeting_delete')) {
				echo "	<td class='checkbox'>\n";
				echo "		<input type='checkbox' name='voicemail_greetings[$x][checked]' id='checkbox_".$x."' value='true' onclick=\"if (!this.checked) { document.getElementById('checkbox_all').checked = false; } checkbox_on_change(this);\">\n";
				echo "		<input type='hidden' name='voicemail_greetings[$x][uuid]' value='".escape($row['voicemail_greeting_uuid'])."' />\n";
				echo "	</td>\n";
			}
			echo "	<td class='center no-link'>";
			$selected = ($row['greeting_id'] == $selected_greeting_id) ? true : false;
			echo 		"<input type='radio' onclick=\"window.location='".PROJECT_PATH."/app/voicemail_greetings/voicemail_greetings.php?id=".urlencode($voicemail_id)."&greeting_id=".urlencode($row['greeting_id'])."&action=set&order_by=".$order_by."&order=".$order."&".$token['name']."=".$token['hash']."';\" name='greeting_id' value='".escape($row['greeting_id'])."' ".(($selected) ? "checked='checked'" : null)." style='display: block; width: 20px; height: auto; margin: auto calc(50% - 10px);'>\n";
			echo "	</td>\n";
			echo "	<td class='center'>".escape($row['greeting_id'])."</td>\n";
			echo "	<td class='no-wrap'>";
			if (permission_exists('voicemail_greeting_edit')) {
				echo "<a href='".$list_row_url."' title=\"".$text['button-edit']."\">".escape($row['greeting_name'])."</a>";
			}
			else {
				echo escape($row['greeting_name']);
			}
			echo "	</td>\n";
			if (empty($settings->get('voicemail', 'storage_type')) || $settings->get('voicemail', 'storage_type') != 'base64') {
				echo "	<td class='hide-sm-dn'>".escape($row['greeting_filename'])."</td>\n";
			}
			if (permission_exists('voicemail_greeting_play') || permission_exists('voicemail_greeting_download')) {
				echo "	<td class='middle button center no-link no-wrap'>";
				if (permission_exists('voicemail_greeting_play')) {
					$greeting_file_path = $row['greeting_filename'];
					$greeting_file_name = strtolower(pathinfo($greeting_file_path, PATHINFO_BASENAME));
					$greeting_file_ext = pathinfo($greeting_file_name, PATHINFO_EXTENSION);
					switch ($greeting_file_ext) {
						case "wav" : $greeting_type = "audio/wav"; break;
						case "mp3" : $greeting_type = "audio/mpeg"; break;
						case "ogg" : $greeting_type = "audio/ogg"; break;
					}
					echo "<audio id='recording_audio_".escape($row['voicemail_greeting_uuid'])."' style='display: none;' preload='none' ontimeupdate=\"update_progress('".escape($row['voicemail_greeting_uuid'])."')\" onended=\"recording_reset('".escape($row['voicemail_greeting_uuid'])."');\" src=\"voicemail_greetings.php?id=".urlencode($voicemail_id)."&a=download&type=rec&uuid=".urlencode($row['voicemail_greeting_uuid'])."\" type='".$greeting_type."'></audio>";
					echo button::create(['type'=>'button','title'=>$text['label-play'].' / '.$text['label-pause'],'icon'=>$settings->get('theme', 'button_icon_play'),'id'=>'recording_button_'.escape($row['voicemail_greeting_uuid']),'onclick'=>"recording_play('".escape($row['voicemail_greeting_uuid'])."','".escape($voicemail_id).'|'.escape($row['voicemail_greeting_uuid'])."')"]);
				}
				if (permission_exists('voicemail_greeting_download')) {
					echo button::create(['type'=>'button','title'=>$text['label-download'],'icon'=>$settings->get('theme', 'button_icon_download'),'link'=>"voicemail_greetings.php?a=download&type=rec&t=bin&id=".urlencode($voicemail_id)."&uuid=".urlencode($row['voicemail_greeting_uuid'])]);
				}
				echo "	</td>\n";
			}

			if (!empty($settings->get('voicemail', 'storage_type')) && $settings->get('voicemail', 'storage_type') == 'base64') {
				$file_size = byte_convert($row['greeting_size']);
				echo "	<td class='center no-wrap hide-xs'>".$file_size."</td>\n";
			}
			else {
				//the stored file name is used to build a file system path, remove any path components
				$greeting_stat_path = $greeting_dir.'/'.basename((string)$row['greeting_filename']);
				if (file_exists($greeting_stat_path)) {
					date_default_timezone_set($settings->get('domain', 'time_zone', date_default_timezone_get()));
					if ($settings->get('domain', 'time_format') == '24h') {
						$time_format = 'H:i:s';
					}
					else {
						$time_format = 'h:i:s a';
					}
					$file_size = byte_convert(filesize($greeting_stat_path));
					$file_date = date("M d, Y ".$time_format, filemtime($greeting_stat_path));
				} else {
					$file_size = 0;
					$file_date = '';
				}
				echo "	<td class='center no-wrap hide-xs'>".$file_size."</td>\n";
				echo "	<td class='center no-wrap hide-xs'>".$file_date."</td>\n";
			}
			echo "	<td class='description overflow hide-sm-dn'>".escape($row['greeting_description'])."&nbsp;</td>\n";
			if (permission_exists('voicemail_greeting_edit') && $settings->get('theme', 'list_row_edit_button', false)) {
				echo "	<td class='action-button'>";
				echo button::create(['type'=>'button','title'=>$text['button-edit'],'icon'=>$settings->get('theme', 'button_icon_edit'),'link'=>$list_row_url]);
				echo "	</td>\n";
			}
			echo "</tr>\n";
			$x++;
		}
		unset($greetings);
	}

	echo "</table>\n";
	echo "</div>\n";
	echo "<br />\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "</form>\n";

//include the footer
	require_once "resources/footer.php";

//define the download function (helps safari play audio sources)
	/**
	 * Handles a range download request for the given file.
	 *
	 * @param string $file The path to the file being downloaded.
	 */
	function range_download($file) {
		$fp = @fopen($file, 'rb');

		$size   = filesize($file); // File size
		$length = $size;           // Content length
		$start  = 0;               // Start byte
		$end    = $size - 1;       // End byte
		// Now that we've gotten so far without errors we send the accept range header
		/* At the moment we only support single ranges.
		* Multiple ranges requires some more work to ensure it works correctly
		* and comply with the spesifications: http://www.w3.org/Protocols/rfc2616/rfc2616-sec19.html#sec19.2
		*
		* Multirange support annouces itself with:
		* header('Accept-Ranges: bytes');
		*
		* Multirange content must be sent with multipart/byteranges mediatype,
		* (mediatype = mimetype)
		* as well as a boundry header to indicate the various chunks of data.
		*/
		header("Accept-Ranges: 0-$length");
		// header('Accept-Ranges: bytes');
		// multipart/byteranges
		// http://www.w3.org/Protocols/rfc2616/rfc2616-sec19.html#sec19.2
		if (isset($_SERVER['HTTP_RANGE'])) {

			$c_start = $start;
			$c_end   = $end;
			// Extract the range string
			[, $range] = explode('=', $_SERVER['HTTP_RANGE'], 2);
			// Make sure the client hasn't sent us a multibyte range
			if (strpos($range, ',') !== false) {
				// (?) Shoud this be issued here, or should the first
				// range be used? Or should the header be ignored and
				// we output the whole content?
				header('HTTP/1.1 416 Requested Range Not Satisfiable');
				header("Content-Range: bytes $start-$end/$size");
				// (?) Echo some info to the client?
				exit;
			}
			// If the range starts with an '-' we start from the beginning
			// If not, we forward the file pointer
			// And make sure to get the end byte if spesified
			if (!empty($range0) && $range0 == '-') {
				// The n-number of the last bytes is requested
				$c_start = $size - substr($range, 1);
			}
			else {
				$range  = explode('-', $range);
				$c_start = $range[0];
				$c_end   = (isset($range[1]) && is_numeric($range[1])) ? $range[1] : $size;
			}
			/* Check the range and make sure it's treated according to the specs.
			* http://www.w3.org/Protocols/rfc2616/rfc2616-sec14.html
			*/
			// End bytes can not be larger than $end.
			$c_end = ($c_end > $end) ? $end : $c_end;
			// Validate the requested range and return an error if it's not correct.
			if ($c_start > $c_end || $c_start > $size - 1 || $c_end >= $size) {

				header('HTTP/1.1 416 Requested Range Not Satisfiable');
				header("Content-Range: bytes $start-$end/$size");
				// (?) Echo some info to the client?
				exit;
			}
			$start  = $c_start;
			$end    = $c_end;
			$length = $end - $start + 1; // Calculate new content length
			fseek($fp, $start);
			header('HTTP/1.1 206 Partial Content');
		}
		// Notify the client the byte range we'll be outputting
		header("Content-Range: bytes $start-$end/$size");
		header("Content-Length: $length");

		// Start buffered download
		$buffer = 1024 * 8;
		while(!feof($fp) && ($p = ftell($fp)) <= $end) {
			if ($p + $buffer > $end) {
				// In case we're only outputtin a chunk, make sure we don't
				// read past the length
				$buffer = $end - $p + 1;
			}
			set_time_limit(0); // Reset time limit for big files
			echo fread($fp, $buffer);
			flush(); // Free up memory. Otherwise large files will trigger PHP's memory limit.
		}

		fclose($fp);
	}
