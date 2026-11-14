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
	Portions created by the Initial Developer are Copyright (C) 2008-2012
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//includes files
require_once dirname(__DIR__, 2) . "/resources/require.php";
require_once "resources/check_auth.php";
if (permission_exists('call_broadcast_send')) {
	//access granted
}
else {
	echo "access denied";
	exit;
}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//validate the token, this endpoint changes state (it deletes scheduled calls)
	$token = new token;
	if (!$token->validate($_SERVER['PHP_SELF'])) {
		message::add($text['message-invalid_token'],'negative');
		header('Location: call_broadcast.php');
		exit;
	}

//get the html values and set them as variables
	$uuid = trim($_GET["id"] ?? "");

	if (is_uuid($uuid)) {
		//verify the call broadcast belongs to the current domain unless allowed to access all domains
			if (!permission_exists('call_broadcast_all')) {
				$sql = "select call_broadcast_uuid from v_call_broadcasts ";
				$sql .= "where call_broadcast_uuid = :call_broadcast_uuid ";
				$sql .= "and (domain_uuid = :domain_uuid or domain_uuid is null) ";
				$parameters['call_broadcast_uuid'] = $uuid;
				$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
				$row = $database->select($sql, $parameters, 'row');
				if (empty($row)) {
					echo "access denied";
					exit;
				}
				unset($sql, $parameters, $row);
			}

		//show the result
			if (count($_GET) > 0) {
				$fp = event_socket::create();
				if ($fp !== false) {
					$cmd = "sched_del ".$uuid;
					$result = event_socket::api($cmd);
					message::add(htmlentities($result));
				}
			}

		//redirect
			header('Location: call_broadcast_edit.php?id='.$uuid);
			exit;
	}

//default redirect
	header('Location: call_broadcasts.php');
	exit;

?>