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
	Portions created by the Initial Developer are Copyright (C) 2018-2026
	the Initial Developer. All Rights Reserved.
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once "resources/paging.php";

//check permissions
	if (!permission_exists('user_log_view')) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//set config object
	global $config;
	if (!($config instanceof config)) {
		$config = config::load();
	}

//set database object
	global $database;
	if (!($database instanceof database)) {
		$database = database::new(['config' => $config]);
	}
//check for the new column
	$table_prefix = database::TABLE_PREFIX;
	$has_column_detail = $database->column_exists("{$table_prefix}user_logs", 'detail');

//get the http post data
	if (!empty($_POST['user_logs']) && is_array($_POST['user_logs'])) {
		$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
		$search = is_string($_POST['search'] ?? null) ? $_POST['search'] : '';
		$user_logs = $_POST['user_logs'];
	}

//process the http post data by action
	if (!empty($action) && !empty($user_logs) && is_array($user_logs) && @sizeof($user_logs) != 0) {

		//validate the token
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'],'negative');
			header('Location: user_logs.php');
			exit;
		}

		//prepare the array
		if (!empty($user_logs)) {
			$x = 0;
			foreach ($user_logs as $row) {
				//validate the uuid
				if (empty($row['user_log_uuid']) || !is_uuid($row['user_log_uuid'])) {
					continue;
				}

				$array['user_logs'][$x]['checked'] = $row['checked'];
				$array['user_logs'][$x]['user_log_uuid'] = $row['user_log_uuid'];

				//increment the id
				$x++;
			}
		}

		//send the array to the database class
		if (!empty($action) && $action == 'delete' && permission_exists('user_log_delete')) {

			//verify the records belong to the current domain unless allowed to delete all domains
			if (!empty($array['user_logs']) && !permission_exists('user_log_all')) {
				foreach ($array['user_logs'] as $i => $row) {
					$sql = "select user_log_uuid from v_user_logs ";
					$sql .= "where domain_uuid = :domain_uuid ";
					$sql .= "and user_log_uuid = :user_log_uuid ";
					$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
					$parameters['user_log_uuid'] = $row['user_log_uuid'];
					$row = $database->select($sql, $parameters, 'row');
					if (empty($row)) {
						unset($array['user_logs'][$i]);
					}
					unset($sql, $parameters, $row);
				}
			}

			//delete the checked rows
			if (!empty($array['user_logs'])) {
				$database->delete($array);
			}
		}

		//redirect the user
		header('Location: user_logs.php'.($search != '' ? '?search='.urlencode($search) : ''));
		exit;
	}

//get the session path
	$session_path = session_save_path();

//get the server hostname
	$hostname = gethostname();

//get order and order by
	$order_by = preg_replace('#[^a-zA-Z0-9_\-]#', '', is_string($_GET["order_by"] ?? null) ? $_GET["order_by"] : '');
	$order = is_string($_GET["order"] ?? null) ? $_GET["order"] : '';

	//limit the order by to the columns shown in the list
	$allowed_order_by = ['domain_name', 'username', 'type', 'result', 'remote_address', 'user_agent', 'timestamp'];
	if ($has_column_detail) {
		$allowed_order_by[] = 'detail';
	}
	if (!in_array($order_by, $allowed_order_by, true)) {
		$order_by = '';
	}

//define the variables
	$search = '';
	$show = '';

//add the search variable
	if (!empty($_GET["search"])) {
		$search = strtolower(is_string($_GET["search"]) ? $_GET["search"] : '');
	}

//add the show variable
	if (!empty($_GET["show"])) {
		$show = $_GET["show"];
	}

//get the count
	$sql = "select count(user_log_uuid) ";
	$sql .= "from v_user_logs ";
	if (permission_exists('user_log_all') && $show == 'all') {
		$sql .= "where true ";
	}
	else {
		$sql .= "where domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	}
	if (!empty($search)) {
		$sql .= "and ( ";
		$sql .= "	lower(username) like :search ";
		$sql .= "	or lower(type) like :search ";
		$sql .= "	or lower(result) like :search ";
		$sql .= "	or lower(remote_address) like :search ";
		$sql .= "	or lower(user_agent) like :search ";
		$sql .= ") ";
		$parameters['search'] = '%'.$search.'%';
	}
	$num_rows = $database->select($sql, $parameters ?? null, 'column');
	unset($sql, $parameters);

//prepare to page the results
	$rows_per_page = $settings->get('domain', 'paging', 50);
	$param = '';
	if (!empty($search)) {
		$param .= "&search=".$search;
	}
	if (!empty($_GET['page']) && $show == 'all' && permission_exists('user_log_all')) {
		$param .= "&show=all";
	}
	if (!empty($order_by)) {
		$param .= "&order_by=".$order_by;
	}
	if (!empty($order)) {
		$param .= "&order=".$order;
	}
	$page = !empty($_GET['page']) && is_numeric($_GET['page']) ? $_GET['page'] : 0;
	list($paging_controls, $rows_per_page) = paging($num_rows, $param, $rows_per_page);
	list($paging_controls_mini, $rows_per_page) = paging($num_rows, $param, $rows_per_page, true);
	$offset = $rows_per_page * $page;
	if (!empty($order_by)) {
		$param = str_replace("&order_by=".$order_by, '', $param);
	}
	if (!empty($order)) {
		$param = str_replace("&order=".$order, '', $param);
	}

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
	$sql = "select ";
	$sql .= "u.user_log_uuid, ";
	$sql .= "u.hostname, ";
	$sql .= "u.domain_uuid, ";
	$sql .= "d.domain_name, ";
	$sql .= "to_char(timezone(:time_zone, timestamp), 'DD Mon YYYY') as date_formatted, ";
	$sql .= "to_char(timezone(:time_zone, timestamp), '".$time_format."') as time_formatted, ";
	$sql .= "user_uuid, ";
	$sql .= "username, ";
	$sql .= "type, ";
	$sql .= "result, ";
	$sql .= "remote_address, ";
	$sql .= "user_agent, ";
	if ($has_column_detail) {
		$sql .= "detail, ";
	}
	$sql .= "session_id ";
	$sql .= "from v_user_logs as u, v_domains as d ";
	if (permission_exists('user_log_all') && $show == 'all') {
		$sql .= "where true ";
	}
	else {
		$sql .= "where u.domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	}
	if (!empty($search)) {
		$sql .= "and ( ";
		$sql .= "	lower(username) like :search ";
		$sql .= "	or lower(type) like :search ";
		$sql .= "	or lower(result) like :search ";
		$sql .= "	or lower(remote_address) like :search ";
		$sql .= "	or lower(user_agent) like :search ";
		$sql .= ") ";
		$parameters['search'] = '%'.$search.'%';
	}
	$sql .= "and u.domain_uuid = d.domain_uuid ";
	$sql .= order_by($order_by, $order, 'timestamp', 'desc');
	$sql .= limit_offset($rows_per_page, $offset);
	$parameters['time_zone'] = $time_zone;
	$user_logs = $database->select($sql, $parameters ?? null, 'all');
	unset($sql, $parameters);

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//additional includes
	$document['title'] = $text['title-user_logs'];
	require_once "resources/header.php";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-user_logs']."</b><div class='count'>".number_format($num_rows)."</div></div>\n";
	echo "	<div class='actions'>\n";
	if (permission_exists('user_log_delete') && $user_logs) {
		echo button::create(['type'=>'button','label'=>$text['button-delete'],'icon'=>$settings->get('theme', 'button_icon_delete'),'id'=>'btn_delete','name'=>'btn_delete','style'=>'display:none;','onclick'=>"modal_open('modal-delete','btn_delete');"]);
	}
	echo 		"<form id='form_search' class='inline' method='get'>\n";
	if (permission_exists('user_log_all')) {
		if ($show == 'all') {
			echo "		<input type='hidden' name='show' value='all'>\n";
		}
		else {
			echo button::create(['type'=>'button','label'=>$text['button-show_all'],'icon'=>$settings->get('theme', 'button_icon_all'),'link'=>'?show=all&search='.$search]);
		}
	}
	echo 		"<input type='text' class='txt list-search' name='search' id='search' value=\"".escape($search)."\" placeholder=\"".$text['label-search']."\" onkeydown=''>";
	echo button::create(['label'=>$text['button-search'],'icon'=>$settings->get('theme', 'button_icon_search'),'type'=>'submit','id'=>'btn_search']);
	if ($paging_controls_mini != '') {
		echo 	"<span style='margin-left: 15px;'>".$paging_controls_mini."</span>\n";
	}
	echo "		</form>\n";
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	if (permission_exists('user_log_delete') && $user_logs) {
		echo modal::create(['id'=>'modal-delete','type'=>'delete','actions'=>button::create(['type'=>'button','label'=>$text['button-continue'],'icon'=>'check','id'=>'btn_delete','style'=>'float: right; margin-left: 15px;','collapse'=>'never','onclick'=>"modal_close(); list_action_set('delete'); list_form_submit('form_list');"])]);
	}

	echo $text['title_description-user_logs']."\n";
	echo "<br /><br />\n";

	echo "<form id='form_list' method='post'>\n";
	echo "<input type='hidden' id='action' name='action' value=''>\n";
	echo "<input type='hidden' name='search' value=\"".escape($search ?? '')."\">\n";

	echo "<div class='card'>\n";
	echo "<table class='list'>\n";
	echo "<tr class='list-header'>\n";
	if (permission_exists('user_log_delete')) {
		echo "	<th class='checkbox'>\n";
		echo "		<input type='checkbox' id='checkbox_all' name='checkbox_all' onclick='list_all_toggle(); checkbox_on_change(this);' ".empty($user_logs ? "style='visibility: hidden;'" : null).">\n";
		echo "	</th>\n";
	}
	if ($show == 'all' && permission_exists('user_log_all')) {
		echo th_order_by('domain_name', $text['label-domain'], $order_by, $order, null, null, $param);
	}
	echo "<th class='left'>".$text['label-date']."</th>\n";
	echo "<th class='left hide-md-dn'>".$text['label-time']."</th>\n";
	echo "<th class='shrink hide-md-dn'>".$text['label-hostname']."</th>\n";
	echo "<th class='right'>".$text['label-status']."</th>\n";
	echo th_order_by('username', $text['label-username'], $order_by, $order, null, null, $param);
	echo th_order_by('type', $text['label-type'], $order_by, $order, null, null, $param);
	echo th_order_by('result', $text['label-result'], $order_by, $order, null, null, $param);
	if ($has_column_detail) {
		echo th_order_by('detail', $text['label-detail'], $order_by, $order, null, null, $param);
	}
	echo th_order_by('remote_address', $text['label-remote_address'], $order_by, $order, null, null, $param);
	echo th_order_by('user_agent', $text['label-user_agent'], $order_by, $order, null, null, $param);
	echo "</tr>\n";

	if (!empty($user_logs) && is_array($user_logs) && @sizeof($user_logs) != 0) {
		$x = 0;
		foreach ($user_logs as $row) {
			//check the session status, validate the session id before using it as a file name
			$session_status = '';
			$session_file = 'sess_'.$row['session_id'];
			if (!empty($row['result']) && $row['result'] == 'success') {
				$session_status = (!empty($row['session_id']) && preg_match('/^[a-zA-Z0-9,-]+$/', $row['session_id']) && file_exists($session_path.'/'.$session_file)) ? 'active' : 'inactive';
			}
			elseif (!empty($row['result']) && $row['result'] == 'failure') {
				$session_status = 'failed';
			}

			echo "<tr class='list-row'>\n";
			if (permission_exists('user_log_delete')) {
				echo "	<td class='checkbox'>\n";
				echo "		<input type='checkbox' name='user_logs[$x][checked]' id='checkbox_".$x."' value='true' onclick=\"checkbox_on_change(this); if (!this.checked) { document.getElementById('checkbox_all').checked = false; }\">\n";
				echo "		<input type='hidden' name='user_logs[$x][user_log_uuid]' value='".escape($row['user_log_uuid'])."' />\n";
				echo "	</td>\n";
			}
			if ($show == 'all' && permission_exists('user_log_all')) {
				echo "	<td>".escape($row['domain_name'])."</td>\n";
			}
			echo "	<td>".escape($row['date_formatted'])."</td>\n";
			echo "	<td class='left hide-md-dn'>".escape($row['time_formatted'])."</td>\n";
			echo "	<td class='hide-md-dn'>".escape($row['hostname'])."</td>\n";
			echo "	<td style='text-align: right; padding-right: 20px;'><div class='list-status-".$session_status."'></div></td>\n";
			echo "	<td>".escape($row['username'])."</td>\n";
			echo "	<td>".escape($row['type'])."</td>\n";
			echo "	<td>".escape($row['result'])."</td>\n";
			if ($has_column_detail) {
				echo "	<td>".escape($row['detail'])."</td>\n";
			}
			echo "	<td>".escape($row['remote_address'])."</td>\n";
			echo "	<td>".escape($row['user_agent'])."</td>\n";
			echo "</tr>\n";
			$x++;
		}
		unset($user_logs);
	}

	echo "</table>\n";
	echo "</div>\n";
	echo "<br />\n";
	echo "<div align='center'>".$paging_controls."</div>\n";
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";
	echo "</form>\n";

//include the footer
	require_once "resources/footer.php";

?>
