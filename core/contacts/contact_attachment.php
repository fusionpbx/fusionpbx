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
	Portions created by the Initial Developer are Copyright (C) 2016-2024
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//get attachment uuid
	$contact_attachment_uuid = $_GET['id'] ?? '';
	$action = $_GET['action'] ?? '';
	$session_id = $_GET['sid'] ?? '';

//get media
	if (!empty($contact_attachment_uuid) && is_uuid($contact_attachment_uuid)) {

		$sql = "select attachment_filename, attachment_content from v_contact_attachments ";
		$sql .= "where contact_attachment_uuid = :contact_attachment_uuid ";
		$sql .= "and (domain_uuid = :domain_uuid or domain_uuid is null) ";
		$parameters['contact_attachment_uuid'] = $contact_attachment_uuid;
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
		$attachment = $database->select($sql, $parameters ?? null, 'row');
		unset($sql, $parameters);

		$attachment_type = strtolower(pathinfo($attachment['attachment_filename'] ?? '', PATHINFO_EXTENSION));

		//determine mime type
		$content_type = 'application/octet-stream'; //set default
		$allowed_attachment_types = json_decode($settings->get('contact', 'allowed_attachment_types') ?? '', true);
		if (!empty($allowed_attachment_types)) {
			if ($allowed_attachment_types[$attachment_type] != '') {
				$content_type = $allowed_attachment_types[$attachment_type];
			}
		}

		switch ($action) {
			case 'download':
				header("Content-type: ".$content_type."; charset=utf-8");
				//sanitize the file name to prevent response header injection (strip CR/LF and control characters)
				$download_filename = preg_replace('/[\r\n\t\x00-\x1f\x7f]/', '', (string)($attachment['attachment_filename'] ?? ''));
				header("Content-Disposition: attachment; filename=\"".$download_filename."\"");
				header("Content-Length: ".strlen(base64_decode($attachment['attachment_content'])));
				if (!empty($session_id)) {
					header("Cache-Control: max-age=86400"); // 24h
					header("Expires: ". gmdate('D, d M Y H:i:s \G\M\T', time() + 86400)); // 24h
				}
				echo base64_decode($attachment['attachment_content']);
				break;
			case 'display':
				echo "	<table cellpadding='0' cellspacing='0' border='0' width='100%' height='100%'>\n";
				echo "		<tr>\n";
				echo "			<td align='center' valign='middle'>\n";
				echo "				<img src=\"data:".$content_type.";base64,".$attachment['attachment_content']."\" style='width: auto; max-width: 95%; height: auto; max-height: 800px; box-shadow: 0px 1px 20px #888; background-color: #fff; cursor: pointer;' onclick=\"ui_effects.fade_out('contact_attachment_layer', 200);\" oncontextmenu=\"window.open('contact_attachment.php?id=".$contact_attachment_uuid."&action=download'); return false;\" title=\"\">\n";
				echo "			</td>\n";
				echo "		</tr>\n";
				echo "	</table>\n";
				break;
		}

	}

?>