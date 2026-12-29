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
	Portions created by the Initial Developer are Copyright (C) 2018-2025
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once "resources/paging.php";

//check permissions
	if (!permission_exists('fax_file_view')) {
		echo "access denied";
		exit;
	}

//add global variables
	global $database, $settings;

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//get variables used to control the order
	$order_by = $_REQUEST["order_by"] ?? null;
	$order = $_REQUEST["order"] ?? null;

//get the box being viewed, only inbox and sent are accepted
	$box = '';
	if (isset($_REQUEST["box"]) && in_array($_REQUEST["box"], ['inbox', 'sent'])) {
		$box = $_REQUEST["box"];
	}

//get the fax extension, the fax extension must be assigned to the user
//this check runs before any action or download is processed so the request can not bypass it
	$fax_uuid = '';
	if (!empty($_GET["id"]) && is_uuid($_GET["id"])) {
		$fax_uuid = $_GET["id"];
	}
	else if (!empty($_POST["fax_uuid"]) && is_uuid($_POST["fax_uuid"])) {
		$fax_uuid = $_POST["fax_uuid"];
	}
	if (empty($fax_uuid)) {
		echo "access denied";
		exit;
	}
	if (permission_exists('fax_extension_view_domain')) {
		//show all fax extensions
		$sql = "select fax_name, fax_extension ";
		$sql .= "from v_fax ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and fax_uuid = :fax_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
		$parameters['fax_uuid'] = $fax_uuid;
	}
	else {
		//show only assigned fax extensions
		$sql = "select fax_name, fax_extension ";
		$sql .= "from v_fax as f, v_fax_users as u ";
		$sql .= "where f.fax_uuid = u.fax_uuid ";
		$sql .= "and f.domain_uuid = :domain_uuid ";
		$sql .= "and f.fax_uuid = :fax_uuid ";
		$sql .= "and u.user_uuid = :user_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
		$parameters['fax_uuid'] = $fax_uuid;
		$parameters['user_uuid'] = $_SESSION['user_uuid'];
	}
	$row = $database->select($sql, $parameters, 'row');
	if (is_array($row) && @sizeof($row) != 0) {
		//set database fields as variables
		$fax_name = $row["fax_name"];
		$fax_extension = $row["fax_extension"];
	}
	else {
		echo "access denied";
		exit;
	}
	unset($sql, $parameters, $row);

//get the http post data
	if (!empty($_POST['fax_files']) && is_array($_POST['fax_files'])) {
		$action = $_POST['action'];
		if (isset($_POST['box']) && in_array($_POST['box'], ['inbox', 'sent'])) {
			$box = $_POST['box'];
		}
		$fax_files = $_POST['fax_files'];
	}

//process the http post data by action
	if (!empty($action) && !empty($fax_files) && is_array($fax_files) && @sizeof($fax_files) != 0) {
		//validate the token
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'], 'negative');
			header('Location: fax_files.php?order_by='.urlencode((string)($order_by ?? '')).'&order='.($order == 'desc' ? 'desc' : 'asc').'&id='.urlencode($fax_uuid).'&box='.urlencode($box));
			exit;
		}
		switch ($action) {
			case 'toggle':
				if (permission_exists('fax_file_edit')) {
					$fax = new fax;
					$fax->domain_uuid = $_SESSION['domain_uuid'];
					$fax_files_toggled = $fax->fax_file_toggle($fax_files);
					unset($fax, $fax_files);

					if ($fax_files_toggled != 0) {
						message::add($text['message-toggle'].': '.$fax_files_toggled);
					}
				}
				break;
			case 'delete':
				if (permission_exists('fax_file_delete')) {
					$obj = new fax;
					$obj->fax_uuid = $fax_uuid;
					$obj->box = $box;
					$obj->delete_files($fax_files);
				}
				break;
		}

		header('Location: fax_files.php?order_by='.urlencode((string)($order_by ?? '')).'&order='.($order == 'desc' ? 'desc' : 'asc').'&id='.urlencode($fax_uuid).'&box='.urlencode($box));
		exit;
	}

//set the fax directory
	if (!empty($settings->get('switch', 'storage'))) {
		$fax_dir = $settings->get('switch', 'storage').'/fax/'.$_SESSION['domain_name'];
	}

//download the fax
	if (isset($fax_dir) && !empty($_GET['a']) && ($_GET['a'] == "download" || $_GET['a'] == 'download_link')) {

		//resolve the fax file from the database, the file must belong to the fax extension
		//verified above; the caller supplied ext is never used to build the path
		$download_filename = null;
		$fax_box = null;
		$fax_filename = null;
		if (!empty($_GET['fax_file_uuid']) && is_uuid($_GET['fax_file_uuid'])) {
			$sql = "select fax_file_path, fax_mode ";
			$sql .= "from v_fax_files ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and fax_uuid = :fax_uuid ";
			$sql .= "and fax_file_uuid = :fax_file_uuid ";
			$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
			$parameters['fax_uuid'] = $fax_uuid;
			$parameters['fax_file_uuid'] = $_GET['fax_file_uuid'];
			$row = $database->select($sql, $parameters, 'row');
			unset($sql, $parameters);
			if (is_array($row) && @sizeof($row) != 0) {
				//set the fax box from the fax mode, not from the caller supplied type
				if ($row['fax_mode'] == 'rx') {
					$fax_box = 'inbox';
				}
				else if ($row['fax_mode'] == 'tx') {
					$fax_box = 'sent';
				}
				//get the file name from the stored path
				$fax_filename = basename($row['fax_file_path']);
				//use the pdf rendition when it was requested and it exists
				if (!empty($_GET['filename']) && !empty($fax_box)) {
					$requested_filename = basename(preg_replace('/[\/\\\&\%\#\r\n]/', '', $_GET['filename']));
					$file_base = preg_replace('/\.(tif|tiff|pdf)$/i', '', $fax_filename);
					if ($requested_filename === $file_base.'.pdf' && file_exists($fax_dir.'/'.$fax_extension.'/'.$fax_box.'/'.$file_base.'.pdf')) {
						$fax_filename = $file_base.'.pdf';
					}
				}
			}
		}
		//fallback for download links without a fax file uuid (ex: fax outbox)
		//the file name is sanitized and is only used inside the verified fax extension directory
		else {
			if ($_GET['type'] == "fax_inbox") {
				$fax_box = 'inbox';
			}
			else if ($_GET['type'] == "fax_sent") {
				$fax_box = 'sent';
			}
			if (!empty($_GET['filename'])) {
				$fax_filename = basename(preg_replace('/[\/\\\&\%\#\r\n]/', '', $_GET['filename']));
				if (!preg_match('/\.(tif|tiff|pdf|png|jpg)$/i', $fax_filename)) {
					$fax_filename = null;
				}
			}
		}

		//check if the file is in the inbox or sent directory
		if (!empty($fax_box) && !empty($fax_filename)) {
			if (file_exists($fax_dir.'/'.$fax_extension.'/'.$fax_box.'/'.$fax_filename)) {
				$download_filename = $fax_dir.'/'.$fax_extension.'/'.$fax_box.'/'.$fax_filename;
			}
		}

		//mark fax file as read if in inbox
		if ($fax_box == 'inbox' && !empty($_GET['fax_file_uuid']) && is_uuid($_GET['fax_file_uuid'])) {
			$fax_files[0] = ['checked'=>'true','uuid'=>$_GET['fax_file_uuid']];
			$fax = new fax;
			$fax->domain_uuid = $_SESSION['domain_uuid'];
			$fax->fax_uuid = $fax_uuid;
			$fax->order_by = $_GET['order_by'] ?? '';
			$fax->order = $_GET['order'] ?? '';
			$fax->box = $box;
			$fax->download = $_GET['a'] == 'download_link' ? true : false;
			$fax->fax_file_toggle($fax_files);
			unset($fax, $fax_files);
		}

		//add the headers and stream the file
		if (!empty($download_filename)) {
			$fd = fopen($download_filename, "rb");
			if ($_GET['t'] == "bin") {
				header("Content-Type: application/force-download");
				header("Content-Type: application/octet-stream");
				header("Content-Description: File Transfer");
				header('Content-Disposition: attachment; filename="'.$fax_filename.'"');
			}
			else {
				$file_ext = substr($fax_filename, -3);
				if ($file_ext == "tif") {
					header("Content-Type: image/tiff");
				}
				else if ($file_ext == "png") {
					header("Content-Type: image/png");
				}
				else if ($file_ext == "jpg") {
					header('Content-Type: image/jpeg');
				}
				else if ($file_ext == "pdf") {
					header("Content-Type: application/pdf");
				}
			}
			header('Accept-Ranges: bytes');
			header("Cache-Control: no-cache, must-revalidate"); // HTTP/1.1
			header("Expires: Sat, 26 Jul 1997 05:00:00 GMT"); // date in the past
			header("Content-Length: ".filesize($download_filename));
			fpassthru($fd);
		}
		else {
			echo $text['label-file'];
		}
		exit;
	}

//get the fax extension
	if (isset($fax_dir) && !empty($fax_extension)) {
		//set the fax directories. example /usr/local/freeswitch/storage/fax/329/inbox
			$dir_fax_inbox = $fax_dir.'/'.$fax_extension.'/inbox';
			$dir_fax_sent = $fax_dir.'/'.$fax_extension.'/sent';
			$dir_fax_temp = $fax_dir.'/'.$fax_extension.'/temp';

		//make sure the directories exist
			if (!empty($settings->get('switch', 'storage')) && !is_dir($settings->get('switch', 'storage'))) {
				mkdir($settings->get('switch', 'storage'), 0770, false);
			}
			if (!is_dir($fax_dir.'/'.$fax_extension)) {
				mkdir($fax_dir.'/'.$fax_extension, 0770, false);
			}
			if (!is_dir($dir_fax_inbox)) {
				mkdir($dir_fax_inbox, 0770, false);
			}
			if (!is_dir($dir_fax_sent)) {
				mkdir($dir_fax_sent, 0770, false);
			}
			if (!is_dir($dir_fax_temp)) {
				mkdir($dir_fax_temp, 0770, false);
			}
	}

//prepare to page the results
	$sql = "select count(fax_file_uuid) ";
	$sql .= "from v_fax_files ";
	$sql .= "where fax_uuid = :fax_uuid ";
	$sql .= "and domain_uuid = :domain_uuid ";
	if ($box == 'inbox') {
		$sql .= "and fax_mode = 'rx' ";
	}
	if ($box == 'sent') {
		$sql .= "and fax_mode = 'tx' ";
	}
	$parameters['fax_uuid'] = $fax_uuid;
	$parameters['domain_uuid'] = $domain_uuid;
	$num_rows = $database->select($sql, $parameters, 'column');
	unset($sql, $parameters);

//prepare to page the results
	$rows_per_page = $settings->get('domain', 'paging', 50);
	$param = "&id=".urlencode($fax_uuid)."&box=".urlencode($box).(!empty($_GET['order_by']) ? "&order_by=".urlencode(preg_replace('#[^a-zA-Z0-9_\-]#', '', $_GET['order_by'])) : null).(!empty($_GET['order']) ? "&order=".urlencode(strtolower($_GET['order']) == 'desc' ? 'desc' : 'asc') : null);
	$page = !empty($_GET['page']) && is_numeric($_GET['page']) ? $_GET['page'] : 0;
	list($paging_controls, $rows_per_page) = paging($num_rows, $param, $rows_per_page);
	list($paging_controls_mini, $rows_per_page) = paging($num_rows, $param, $rows_per_page, true);
	$offset = $rows_per_page * $page;

//set the time zone
	$time_zone = $settings->get('domain', 'time_zone', date_default_timezone_get());

//set the time format options: 12h, 24h
	if ($settings->get('domain', 'time_format') == '24h') {
		$time_format = 'HH24:MI:SS';
	}
	else {
		$time_format = 'HH12:MI:SS am';
	}

//get the list
	$sql = "select domain_uuid, fax_file_uuid, fax_uuid, fax_mode, \n";
	$sql .= "fax_destination, fax_file_type, fax_file_path, fax_caller_id_name, \n";
	$sql .= "fax_caller_id_number, fax_recipient, fax_epoch, fax_date, \n";
	$sql .= "to_char(timezone(:time_zone, fax_date), 'DD Mon YYYY') as fax_date_formatted, \n";
	$sql .= "to_char(timezone(:time_zone, fax_date), '".$time_format."') as fax_time_formatted, \n";
	$sql .= "to_char(timezone(:time_zone, read_date), 'YYYY-MM-DD') as read_date_formatted \n";
	$sql .= "from v_fax_files \n";
	$sql .= "where fax_uuid = :fax_uuid \n";
	$sql .= "and domain_uuid = :domain_uuid \n";
	if ($box == 'inbox') {
		$sql .= "and fax_mode = 'rx' \n";
	}
	if ($box == 'sent') {
		$sql .= "and fax_mode = 'tx' \n";
	}
	$parameters['fax_uuid'] = $fax_uuid;
	$parameters['domain_uuid'] = $domain_uuid;
	$sql .= order_by($order_by, $order, 'fax_date', 'desc');
	$sql .= limit_offset($rows_per_page, $offset);
	$parameters['time_zone'] = $time_zone;
	$fax_files = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);

//set the fax directory for the box being viewed, it does not change per row
	$dir_fax = null;
	if ($box == 'inbox' && permission_exists('fax_inbox_view')) {
		$dir_fax = $dir_fax_inbox ?? null;
	}
	if ($box == 'sent' && permission_exists('fax_sent_view')) {
		$dir_fax = $dir_fax_sent ?? null;
	}

//get the fax storage type, fax files are stored in the database as base64 only when it is set to base64
	$fax_storage_type = $settings->get('fax', 'storage_type');

//find the rows on this page that are missing their file on disk and still have a base64 copy in the database
	//one small query per page replaces one query per row, because selecting the blob for every row exhausts memory
	$fax_base64_uuids = [];
	if ($fax_storage_type == 'base64' && !empty($dir_fax) && is_array($fax_files)) {
		$fax_file_uuids = [];
		foreach ($fax_files as $fax_file) {
			if (!empty($fax_file['fax_file_uuid']) && !file_exists($dir_fax.'/'.basename($fax_file['fax_file_path']))) {
				$fax_file_uuids[] = $fax_file['fax_file_uuid'];
			}
		}
		if (@sizeof($fax_file_uuids) != 0) {
			$sql = "select fax_file_uuid from v_fax_files ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and fax_base64 is not null and fax_base64 <> '' ";
			$sql .= "and fax_file_uuid in (";
			foreach ($fax_file_uuids as $i => $fax_file_uuid) {
				if ($i > 0) {
					$sql .= ", ";
				}
				$sql .= ":fax_file_uuid_".$i;
				$parameters['fax_file_uuid_'.$i] = $fax_file_uuid;
			}
			$sql .= ")";
			$parameters['domain_uuid'] = $domain_uuid;
			$rows = $database->select($sql, $parameters, 'all');
			if (is_array($rows)) {
				foreach ($rows as $base64_row) {
					$fax_base64_uuids[$base64_row['fax_file_uuid']] = true;
				}
			}
			unset($sql, $parameters, $rows);
		}
		unset($fax_file_uuids);
	}

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	if ($box == 'inbox' && permission_exists('fax_inbox_view')) {
		$document['title'] = escape($fax_name)." [".escape($fax_extension)."]: ".$text['title-inbox'];
	}
	if ($box == 'sent' && permission_exists('fax_sent_view')) {
		$document['title'] = escape($fax_name)." [".escape($fax_extension)."]: ".$text['title-sent_faxes'];
	}
	require_once "resources/header.php";

//pdf script, style and container
	echo "<script>\n";
	echo "	function fade_in(id, url) {\n";
	echo "		var pdf_container = document.getElementById(id);\n";
	echo "		pdf_container.style.opacity = 1;\n";
	echo "		pdf_container.style.zIndex = 999999;\n";
	echo "		document.getElementById('pdf-iframe').src = url;";
	echo "	}\n";
	echo "	function fade_out(pdf_container) {\n";
	echo "		pdf_container.style.opacity = 0;\n";
	echo "		setTimeout(function(){ pdf_container.style.zIndex = -1; }, 1000);\n";
	echo "	}\n";
	echo "</script>\n";
	echo "\n";
	echo "<style>\n";
	echo "	div#pdf-container {\n";
	echo "		z-index: -1;\n";
	echo "		position: fixed;\n";
	echo "		top: 0;\n";
	echo "		left: 0;\n";
	echo "		width: 100%;\n";
	echo "		height: 100%;\n";
	echo "		opacity: 0;\n";
	echo "		transition: opacity .5s;\n";
	echo "		padding: 20px;\n";
	echo "	}\n";
	echo "	div#pdf-div {\n";
	echo "		display: block;\n";
	//echo "		margin: max(0px, 0px) auto;\n";
	echo "		width: 100%;\n";
	echo "		max-width: 600px;\n";
	echo "		min-width: 300px;\n";
	echo "		height: auto;\n";
	echo "		max-height: 800px;\n";
	echo "		margin:0 auto; \n";
	echo "		padding:0px;\n";
	//echo "		-webkit-box-shadow: 0px 1px 20px #888;\n";
	//echo "		-moz-box-shadow: 0px 1px 20px #888;\n";
	//echo "		box-shadow: 0px 1px 20px #888;\n";
	//echo "		border: 0px solid #fff;\n";
	echo "	}\n";
	echo "</style>";
	echo "<div id='pdf-container' onclick='fade_out(this);'>\n";
	echo "	<div id='pdf-div'>\n";
	echo "		<iframe id=\"pdf-iframe\" src=\"\" width=\"600\" height=\"800\"></iframe>\n";
	echo "	</div>\n";
	echo "</div>\n";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'>";
	if ($box == 'inbox' && permission_exists('fax_inbox_view')) {
		echo "<b>".escape($fax_name)." [".escape($fax_extension)."]: ".$text['header-inbox']."</b><div class='count'>".number_format($num_rows)."</div>";
	}
	if ($box == 'sent' && permission_exists('fax_sent_view')) {
		echo "<b>".escape($fax_name)." [".escape($fax_extension)."]: ".$text['header-sent_faxes']."</b><div class='count'>".number_format($num_rows)."</div>";
	}
	echo "	</div>\n";
	echo "	<div class='actions'>\n";

	echo button::create(['type'=>'button','label'=>$text['button-back'],'icon'=>$settings->get('theme', 'button_icon_back'),'id'=>'btn_back','link'=>'fax.php']);
	$margin_left = false;
	if (permission_exists('fax_file_edit') && $box == 'inbox' && $fax_files) {
		echo button::create(['type'=>'button','label'=>$text['button-toggle'],'icon'=>$settings->get('theme', 'button_icon_toggle'),'id'=>'btn_toggle','name'=>'btn_toggle','collapse'=>'hide-xs','style'=>'display: none; margin-left: 15px;','onclick'=>"modal_open('modal-toggle','btn_toggle');"]);
		$margin_left = true;
	}
	if (permission_exists('fax_file_delete') && $fax_files) {
		echo button::create(['type'=>'button','label'=>$text['button-delete'],'icon'=>$settings->get('theme', 'button_icon_delete'),'id'=>'btn_delete','name'=>'btn_delete','style'=>'display: none; '.(!$margin_left ? 'margin-left: 15px;' : null),'onclick'=>"modal_open('modal-delete','btn_delete');"]);
	}
	if ($paging_controls_mini != '') {
		echo 	"<span style='margin-left: 15px;'>".$paging_controls_mini."</span>\n";
	}
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	if (permission_exists('fax_file_edit') && $box == 'inbox' && $fax_files) {
		echo modal::create(['id'=>'modal-toggle','type'=>'toggle','actions'=>button::create(['type'=>'button','label'=>$text['button-continue'],'icon'=>'check','id'=>'btn_toggle','style'=>'float: right; margin-left: 15px;','collapse'=>'never','onclick'=>"modal_close(); list_action_set('toggle'); list_form_submit('form_list');"])]);
	}
	if (permission_exists('fax_file_delete') && $fax_files) {
		echo modal::create(['id'=>'modal-delete','type'=>'delete','actions'=>button::create(['type'=>'button','label'=>$text['button-continue'],'icon'=>'check','id'=>'btn_delete','style'=>'float: right; margin-left: 15px;','collapse'=>'never','onclick'=>"modal_close(); list_action_set('delete'); list_form_submit('form_list');"])]);
	}

	echo "<form id='form_list' method='post'>\n";
	echo "<input type='hidden' id='action' name='action' value=''>\n";
	echo "<input type='hidden' name='fax_uuid' value='".escape($fax_uuid)."'>\n";
	echo "<input type='hidden' name='box' value='".escape($box)."'>\n";

	echo "<div class='card'>\n";
	echo "<table class='list'>\n";
	echo "<tr class='list-header'>\n";
	if (permission_exists('fax_file_delete') || permission_exists('fax_file_edit')) {
		echo "	<th class='checkbox'>\n";
		echo "		<input type='checkbox' id='checkbox_all' name='checkbox_all' onclick='list_all_toggle(); checkbox_on_change(this);' ".(empty($fax_files) ? "style='visibility: hidden;'" : null).">\n";
		echo "	</th>\n";
	}
	echo th_order_by('fax_caller_id_name', $text['label-fax_caller_id_name'], $order_by, $order, null, null, ['id' => $fax_uuid, 'box' => $box, 'page' => $page]);
	echo th_order_by('fax_caller_id_number', $text['label-fax_caller_id_number'], $order_by, $order, null, null, ['id' => $fax_uuid, 'box' => $box, 'page' => $page]);
	if ($box == 'sent') {
		if (permission_exists('fax_sent_recipient')) {
			echo th_order_by('fax_recipient', $text['label-fax_recipient'], $order_by, $order, null, null, ['id' => $fax_uuid, 'box' => $box, 'page' => $page]);
		}
		echo th_order_by('fax_destination', $text['label-fax_destination'], $order_by, $order, null, null, ['id' => $fax_uuid, 'box' => $box, 'page' => $page]);
	}
	if (permission_exists('fax_download_view')) {
		echo "<th>".$text['table-file']."</th>\n";
	}
	echo "<th width='10%'>".$text['table-view']."</th>\n";
	echo th_order_by('fax_date', $text['label-fax_date'], $order_by, $order, null, null, ['id' => $fax_uuid, 'box' => $box, 'page' => $page]);
	echo "</tr>\n";

	if (is_array($fax_files) && @sizeof($fax_files) != 0) {
		$x = 0;
		foreach ($fax_files as $row) {
			$file = basename($row['fax_file_path']);
			if (strtolower(substr($file, -3)) == "tif" || strtolower(substr($file, -3)) == "pdf") {
				$file_name = substr($file, 0, (strlen($file) -4));
			}
			//restore the file from the database only when it is missing from disk
			//the base64 is fetched for one row at a time because selecting it for every row on the page exhausted memory
			if ($fax_storage_type == 'base64' && !empty($dir_fax) && !file_exists($dir_fax.'/'.$file) && !empty($fax_base64_uuids[$row['fax_file_uuid']])) {
				$sql = "select fax_base64 from v_fax_files ";
				$sql .= "where fax_file_uuid = :fax_file_uuid ";
				$sql .= "and domain_uuid = :domain_uuid";
				$parameters['fax_file_uuid'] = $row['fax_file_uuid'];
				$parameters['domain_uuid'] = $row['domain_uuid'];
				$fax_base64 = $database->select($sql, $parameters, 'column');
				unset($sql, $parameters);
				if (!empty($fax_base64)) {
					file_put_contents($dir_fax.'/'.$file, base64_decode($fax_base64));
				}
				unset($fax_base64);
			}

			//convert the tif to pdf
			if (!empty($dir_fax) && !file_exists($dir_fax.'/'.$file_name.".pdf")) {
				//change the working directory
				chdir($dir_fax);

				//get fax resolution (ppi, W & H)
				$resp = exec('tiffinfo ' . escapeshellarg($file_name . '.tif') . " | grep 'Resolution:'");
				$resp_array = explode(' ', trim($resp));
				$ppi_w = (int) $resp_array[1];
				$ppi_h = (int) $resp_array[2];
				unset($resp_array);
				$gs_r = $ppi_w.'x'.$ppi_h; //used by ghostscript

				//get page dimensions/size (pixels/inches, W & H)
				$response = exec('tiffinfo ' . escapeshellarg($file_name . '.tif') . " | grep 'Image Width:'");
				if (!empty($response)) {
					$response_array = explode(' ', trim($response));
					$pix_w = $response_array[2];
					$pix_h = $response_array[5];
					unset($resp_array);
					$gs_g = $pix_w.'x'.$pix_h; //used by ghostscript
					$page_width = $pix_w / $ppi_w;
					$page_height = $pix_h / $ppi_h;
					if ($page_width > 8.4 && $page_height > 13) {
						$page_width = 8.5;
						$page_height = 14;
						$page_size = 'legal';
					}
					else if ($page_width > 8.4 && $page_height < 12) {
						$page_width = 8.5;
						$page_height = 11;
						$page_size = 'letter';
					}
					else if ($page_width < 8.4 && $page_height > 11) {
						$page_width = 8.3;
						$page_height = 11.7;
						$page_size = 'a4';
					}

					//generate pdf from tif
					$cmd_tif2pdf = 'tiff2pdf -u i -p ' . escapeshellarg($page_size)
						. ' -w ' . escapeshellarg($page_width)
						. ' -l ' . escapeshellarg($page_height)
						. ' -f -o ' . escapeshellarg($dir_fax . '/' . $file_name . '.pdf')
						. ' ' . escapeshellarg($dir_fax . '/' . $file_name . '.tif');
					exec($cmd_tif2pdf);
					//echo $cmd_tif2pdf."<br >\n";
				}

				//clean up temporary files, if any
				if (file_exists($dir_fax_temp.'/'.$file_name.'.pdf')) { @unlink($dir_fax_temp.'/'.$file_name.'.pdf'); }
				if (file_exists($dir_fax_temp.'/'.$file_name.'.tif')) { @unlink($dir_fax_temp.'/'.$file_name.'.tif'); }
			}

			//set fax as bold if unread and normal font weight if read
			$bold = $box == 'inbox' && empty($row['read_date_formatted']) ? 'font-weight: bold;' : null;

			$list_row_url = null;
			if (permission_exists('fax_inbox_view') || permission_exists('fax_sent_view')) {
				$list_row_url = "fax_files.php?id=".urlencode($fax_uuid);
				$list_row_url .= "&fax_file_uuid=".urlencode($row['fax_file_uuid']);
				$list_row_url .= "&a=download";
				$list_row_url .= "&type=fax_".urlencode($box);
				$list_row_url .= "&t=bin";
				$list_row_url .= "&order_by=".urlencode($_REQUEST['order_by'] ?? '');
				$list_row_url .= "&order=".urlencode($_REQUEST['order'] ?? '');
				$list_row_url .= "&box=".urlencode($box);
				$list_row_url .= "&ext=".urlencode($fax_extension);
				$list_row_url .= "&".$token['name']."=".$token['hash'];
				$list_row_url .= "&filename=".urlencode($file);
			}

			echo "<tr class='list-row' href='".$list_row_url."'>\n";
			if (permission_exists('fax_file_delete') || permission_exists('fax_file_edit')) {
				echo "	<td class='checkbox'>\n";
				echo "		<input type='checkbox' name='fax_files[$x][checked]' id='checkbox_".$x."' value='true' onclick=\"if (!this.checked) { document.getElementById('checkbox_all').checked = false; } checkbox_on_change(this);\">\n";
				echo "		<input type='hidden' name='fax_files[$x][uuid]' value='".escape($row['fax_file_uuid'])."' />\n";
				echo "	</td>\n";
			}
			echo "	<td style='".$bold."'>".escape($row['fax_caller_id_name'])."&nbsp;</td>\n";
			echo "	<td style='".$bold."'>".escape(format_phone($row['fax_caller_id_number']))."&nbsp;</td>\n";
			if ($box == 'sent') {
				if (permission_exists('fax_sent_recipient')) {
					echo "	<td>".escape($row['fax_recipient'])."&nbsp;</td>\n";
				}
				echo "	<td>".escape(format_phone($row['fax_destination']))."&nbsp;</td>\n";
			}
			if (permission_exists('fax_download_view')) {
				echo "  <td style='".$bold."'>\n";
				echo "		<a href='".$list_row_url."'>".$file_name."</a>";
				echo "	</td>\n";
			}
			echo "  <td class='no-link' style='".$bold."'>\n";
			if (!empty($dir_fax) && file_exists($dir_fax.'/'.$file_name.".pdf")) {
				echo "		<a href=\"javascript:void(0);\" onclick=\"fade_in('pdf-container', '".substr(str_replace("&t=bin", "", $list_row_url), 0, -4).".pdf');\">View</a>\n";
				echo "		&nbsp;&nbsp;\n";
				echo "		<a href=\"".substr($list_row_url, 0, -4).".pdf\">PDF</a>\n";
			}
			echo "  </td>\n";
			echo "	<td style='".$bold."'>".$row['fax_date_formatted']." ".$row['fax_time_formatted']."&nbsp;</td>\n";
			echo "</tr>\n";
			$x++;
		}
	}
	unset($dir_fax, $fax_base64_uuids);

	echo "</table>\n";
	echo "</div>\n";
	echo "<br />\n";
	echo "<div align='center'>".$paging_controls."</div>\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "</form>\n";

//unbold new fax rows when clicked/downloaded
	if ($box == 'inbox') {
		echo "<script>\n";
		echo "	$(document).ready(function() {\n";
		echo "		$('.list-row').each(function(i,e) {\n";
		echo "			$(e).children('td:not(.checkbox)').on('click',function() {\n";
		echo "				$(this).closest('tr').children('td').css('font-weight','normal');\n";
		echo "			});\n";
		echo "			$(e).children('td').children('button').on('click',function() {\n";
		echo "				$(this).closest('tr').children('td').css('font-weight','normal');\n";
		echo "			});\n";
		echo "		});\n";
		echo "	});\n";
		echo "</script>\n";
	}

//include the footer
	require_once "resources/footer.php";

?>
