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
	Portions created by the Initial Developer are Copyright (C) 2017-2024
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permisions
	if (permission_exists('xml_cdr_recording_play') || permission_exists('xml_cdr_recording_download')) {
		//access granted
	}
	else {
		echo "access denied";
		exit;
	}

//download
	if (is_uuid($_GET['id'])) {
		if ($_GET['id'] == call_recordings::hidden_call_recording_uuid()) {
			http_response_code(404);
			exit;
		}
		$xml_cdr = new xml_cdr(["database" => $database, "settings" => $settings, "domain_uuid" => $domain_uuid]);
		$xml_cdr->recording_uuid = $_GET['id'];
		$xml_cdr->binary = isset($_GET['t']) && $_GET['t'] == 'bin' ? true : false;
		$xml_cdr->download();
	}

?>
