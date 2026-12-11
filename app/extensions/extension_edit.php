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
	Luis Daniel Lucio Quiroz <dlucio@okay.com.mx>
*/

//includes files
require_once dirname(__DIR__, 2) . "/resources/require.php";
require_once "resources/check_auth.php";

//check permissions
if (!(permission_exists('extension_add') || permission_exists('extension_edit'))) {
	echo "access denied";
	exit;
}

//define global variable(s)
global $database;

//get the domain and user UUIDs
$domain_uuid = $_SESSION['domain_uuid'] ?? '';
$domain_name = $_SESSION['domain_name'] ?? '';
$user_uuid = $_SESSION['user_uuid'] ?? '';

//add multi-lingual support
$language = new text;
$text = $language->get();

/**
 * Returns the first item of a given value.
 *
 * If the value is an array, returns the first element of the array.
 * Otherwise, returns the value as is.
 *
 * @param mixed $value The value to retrieve the first item from.
 *
 * @return mixed The first item of the value.
 */
function get_first_item($value) {
	return is_array($value) ? $value[0] : $value;
}

//initialize the settings object
$settings = new settings(['database' => $database, 'domain_uuid' => $domain_uuid, 'user_uuid' => $user_uuid]);

//set the defaults
$limit_extensions							= $settings->get('limit', 'extensions', null);
$limit_devices								= $settings->get('limit', 'devices', null);
$extension_limit_max						= $settings->get('extension', 'limit_max', 5);
$extension_call_timeout						= $settings->get('extension', 'call_timeout', 30);
$extension_max_registrations				= $settings->get('extension', 'max_registrations', null);
$extension_password_strength				= $settings->get('extension', 'password_strength', 4);      //set default to use numbers, uppercase and lowercase letters, special characters
$extension_password_length					= $settings->get('extension', 'password_length', 20);       //set default to 20
$extension_password_number					= $settings->get('extension', 'password_number', false);
$extension_password_lowercase				= $settings->get('extension', 'password_lowercase', false);
$extension_password_uppercase				= $settings->get('extension', 'password_uppercase', false);
$extension_password_special					= $settings->get('extension', 'password_special', false);
$extension_user_record_default				= $settings->get('extension', 'user_record_default', '');
$extension_required_fields					= $settings->get('extension', 'required_fields', []);
$effective_caller_id_name_required			= in_array('effective_caller_id_name', is_array($extension_required_fields) ? $extension_required_fields : []) ? " required='required'" : "";
$effective_caller_id_number_required		= in_array('effective_caller_id_number', is_array($extension_required_fields) ? $extension_required_fields : []) ? " required='required'" : "";
$outbound_caller_id_name_required			= in_array('outbound_caller_id_name', is_array($extension_required_fields) ? $extension_required_fields : []) ? " required='required'" : "";
$outbound_caller_id_number_required			= in_array('outbound_caller_id_number', is_array($extension_required_fields) ? $extension_required_fields : []) ? " required='required'" : "";
$emergency_caller_id_name_required			= in_array('emergency_caller_id_name', is_array($extension_required_fields) ? $extension_required_fields : []) ? " required='required'" : "";
$emergency_caller_id_number_required		= in_array('emergency_caller_id_number', is_array($extension_required_fields) ? $extension_required_fields : []) ? " required='required'" : "";
$effective_caller_id_number_format			= $settings->get('extension', 'effective_caller_id_number_format', '');
$outbound_caller_id_number_format			= $settings->get('extension', 'outbound_caller_id_number_format', '');
$emergency_caller_id_number_format			= $settings->get('extension', 'emergency_caller_id_number_format', '');
$extension_type								= $settings->get('extension', 'type', 'default');
$provision_path								= $settings->get('provision', 'path', '');
$provision_line_label						= $settings->get('provision', 'line_label', null);
$provision_line_display_name				= $settings->get('provision', 'line_display_name', null);
$provision_outbound_proxy_primary			= $settings->get('provision', 'outbound_proxy_primary', null);
$provision_outbound_proxy_secondary			= $settings->get('provision', 'outbound_proxy_secondary', null);
$provision_server_address_primary			= $settings->get('provision', 'server_address_primary', null);
$provision_server_address_secondary			= $settings->get('provision', 'server_address_secondary', null);
$provision_line_sip_port					= $settings->get('provision', 'line_sip_port', null);
$provision_line_sip_transport				= $settings->get('provision', 'line_sip_transport', null);
$provision_line_register_expires			= $settings->get('provision', 'line_register_expires', null);
$theme_input_toggle_style					= $settings->get('theme', 'input_toggle_style', '');                    //set default to empty string
$voicemail_password_length					= $settings->get('voicemail', 'password_length', 6);                   //set default to 6
$voicemail_transcription_enabled_default	= $settings->get('voicemail', 'transcription_enabled_default', false); //set default to false
$voicemail_enabled_default					= $settings->get('voicemail', 'enabled_default', true);
$switch_voicemail							= $settings->get('switch', 'voicemail', '/var/lib/freeswitch/storage/voicemail') . "/default/$domain_name";
$switch_extensions							= $settings->get('switch', 'extensions', '/etc/freeswitch/directory');
$switch_sounds								= $settings->get('switch', 'sounds', '/usr/share/freeswitch/sounds');
$transcribe_enabled							= $settings->get('transcribe', 'enabled', false);

//resolve the label cell class for each caller id field (vncellreq when required, otherwise vncell)
$effective_caller_id_name_cell		= required_field_vncell_class('effective_caller_id_name', $extension_required_fields);
$effective_caller_id_number_cell	= required_field_vncell_class('effective_caller_id_number', $extension_required_fields);
$emergency_caller_id_name_cell		= required_field_vncell_class('emergency_caller_id_name', $extension_required_fields);
$emergency_caller_id_number_cell	= required_field_vncell_class('emergency_caller_id_number', $extension_required_fields);
$outbound_caller_id_name_cell		= required_field_vncell_class('outbound_caller_id_name', $extension_required_fields);
$outbound_caller_id_number_cell		= required_field_vncell_class('outbound_caller_id_number', $extension_required_fields);

//cast to integers if they have values
if ($limit_extensions !== null) $limit_extensions = intval($limit_extensions);
if ($limit_devices !== null) $limit_devices = intval($limit_devices);
if ($extension_password_length !== null) $extension_password_length = intval($extension_password_length);
if ($extension_max_registrations !== null) $extension_max_registrations = intval($extension_max_registrations);

//set the action as an add or an update
if (!empty($_REQUEST["id"]) && is_uuid($_REQUEST["id"])) {
	$action = "update";
	$extension_uuid = $_REQUEST["id"];
} else {
	$action = "add";
}

//verify the extension belongs to the current domain unless allowed to select a domain or access all domains
if (!permission_exists('extension_domain') && !permission_exists('extension_all')) {
	$checked_uuids = [];
	if (is_uuid($_REQUEST["id"] ?? '')) {
		$checked_uuids[] = $_REQUEST["id"];
	}
	if (is_uuid($_POST["extension_uuid"] ?? '')) {
		$checked_uuids[] = $_POST["extension_uuid"];
	}
	foreach ($checked_uuids as $checked_uuid) {
		$sql = "select extension_uuid from v_extensions ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and extension_uuid = :extension_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
		$parameters['extension_uuid'] = $checked_uuid;
		$row = $database->select($sql, $parameters, 'row');
		if (empty($row)) {
			echo "access denied";
			exit;
		}
		unset($sql, $parameters, $row);
	}
	unset($checked_uuids);
}

// Set variables from http GET parameters
$page = is_numeric($_GET['page'] ?? '') ? $_GET['page'] : 0;
$order_by = preg_replace('#[^a-zA-Z0-9_\-]#', '', $_GET['order_by'] ?? '');
$order = ($_GET['order'] ?? '') === 'desc' ? 'desc' : 'asc';
$search = is_string($_GET['search'] ?? null) ? $_GET['search'] : '';
$show = $_GET['show'] ?? '';

// Build the query string
$url_params = [];
if (!empty($page)) {
	$url_params['page'] = $page;
}
if (!empty($_GET['order_by'])) {
	$url_params['order_by'] = $order_by;
}
if (!empty($_GET['order'])) {
	$url_params['order'] = $order;
}
if (!empty($search)) {
	$url_params['search'] = $search;
}
if (!empty($show) && $show == 'all' && permission_exists('extension_all')) {
	$url_params['show'] = $show;
}
$query_string = http_build_query($url_params);

//get total extension count from the database, check limit, if defined
if ($action == 'add' && $limit_extensions != '') {
	$sql = "select count(extension_uuid) ";
	$sql .= "from v_extensions ";
	$sql .= "where domain_uuid = :domain_uuid ";
	$parameters['domain_uuid'] = $domain_uuid;
	$total_extensions = $database->select($sql, $parameters, 'column');
	unset($sql, $parameters);

	if ($total_extensions >= $limit_extensions) {
		message::add($text['message-maximum_extensions'] . ' ' . $limit_extensions, 'negative');
		header('Location: extensions.php'.($query_string ? '?'.$query_string : ''));
		exit;
	}
}

//get the http values and set them as php variables
if (!empty($_POST)) {

	//get the values from the HTTP POST and save them as PHP variables
	if ($action == 'add' || permission_exists("extension_extension")) {
		$extension = str_replace(' ', '-', $_POST["extension"]);
		//remove characters that are invalid in a file or directory name
		$extension = preg_replace('#[*:\\/<>|"\'?]#', '', $extension);
	} else { //lookup extension based on submitted uuid
		$sql = "select extension from v_extensions where extension_uuid = :extension_uuid";
		$parameters['extension_uuid'] = $extension_uuid;
		$extension = $database->select($sql, $parameters, 'column');
		unset($sql, $parameters);
	}
	$number_alias = $_POST["number_alias"] ?? null;
	//the number alias is used as the voicemail id and directory name, allow digits only
	if (!empty($number_alias)) {
		$number_alias = preg_replace('#[^0-9]#', '', (string) $number_alias);
	}
	$password = $_POST["password"] ?? null;

	//server verification on account code
	$accountcode = $_POST["accountcode"];

	$effective_caller_id_name = $_POST["effective_caller_id_name"];
	$effective_caller_id_number = $_POST["effective_caller_id_number"];
	$outbound_caller_id_name = $_POST["outbound_caller_id_name"];
	$outbound_caller_id_number = $_POST["outbound_caller_id_number"];
	$emergency_caller_id_name = $_POST["emergency_caller_id_name"] ?? null;
	$emergency_caller_id_number = $_POST["emergency_caller_id_number"] ?? null;
	$directory_first_name = $_POST["directory_first_name"];
	$directory_last_name = $_POST["directory_last_name"];
	$directory_visible = $_POST["directory_visible"];
	$directory_exten_visible = $_POST["directory_exten_visible"];
	$max_registrations = $_POST["max_registrations"];
	$limit_max = $_POST["limit_max"];
	$limit_destination = $_POST["limit_destination"];
	//$device_uuid = $_POST["device_uuid"];
	//$device_line = $_POST["device_line"];
	$voicemail_password = $_POST["voicemail_password"];
	$voicemail_enabled = $_POST["voicemail_enabled"];
	$voicemail_mail_to = $_POST["voicemail_mail_to"];
	$voicemail_transcription_enabled = $_POST["voicemail_transcription_enabled"];
	$voicemail_transcription_prompt_enabled = $_POST["voicemail_transcription_prompt_enabled"] ?? 'false';
	$voicemail_transcription_prompt = $_POST["voicemail_transcription_prompt"] ?? '';
	$voicemail_file = $_POST["voicemail_file"];
	$voicemail_local_after_email = $_POST["voicemail_local_after_email"];
	$user_context = $_POST["user_context"];
	//the context becomes a directory name when the extension xml is written, remove path separators
	$user_context = preg_replace('#[/\\\\]#', '', $user_context);
	$range = $_POST["range"] ?? null;
	//the range is a loop count, require a number within the values offered by the form
	if (isset($range) && (!is_numeric($range) || $range < 1 || $range > 5000)) {
		unset($range);
	} elseif (isset($range)) {
		$range = intval($range);
	}
	$missed_call_app = $_POST["missed_call_app"];
	$missed_call_data = $_POST["missed_call_data"];
	$toll_allow = $_POST["toll_allow"];
	$call_timeout = $_POST["call_timeout"];
	$call_group = $_POST["call_group"];
	$call_screen_enabled = $_POST["call_screen_enabled"];
	$user_record = $_POST["user_record"];
	$hold_music = $_POST["hold_music"];
	$auth_acl = $_POST["auth_acl"];
	$cidr = $_POST["cidr"];
	$sip_force_contact = $_POST["sip_force_contact"];
	$sip_force_expires = $_POST["sip_force_expires"];
	$nibble_account = $_POST["nibble_account"] ?? null;
	$mwi_account = $_POST["mwi_account"];
	$sip_bypass_media = $_POST["sip_bypass_media"];
	$absolute_codec_string = $_POST["absolute_codec_string"];
	$force_ping = $_POST["force_ping"];
	$dial_string = $_POST["dial_string"];
	$extension_language = $_POST["extension_language"];
	$extension_type = $_POST["extension_type"];
	$enabled = $_POST["enabled"];
	$description = $_POST["description"];

	//set defaults
	$extension_language = $extension_language ?? '';

	//outbound caller id number - only allow numeric and +
	if (!empty($outbound_caller_id_number)) {
		$outbound_caller_id_number = preg_replace('#[^\+0-9]#', '', $outbound_caller_id_number);
	}

	$voicemail_id = $extension;
	if (permission_exists('number_alias') && !empty($number_alias)) {
		$voicemail_id = $number_alias;
	}

	$cidrs = preg_split("/[\s,]+/", $cidr);
	$ips = array();
	foreach ($cidrs as $ipaddr) {
		$cx = strpos($ipaddr, '/');
		if ($cx) {
			$subnet = (int)(substr($ipaddr, $cx + 1));
			$ipaddr = substr($ipaddr, 0, $cx);
		} else {
			$subnet = 32;
		}

		if (($addr = inet_pton($ipaddr)) !== false) {
			$ips[] = $ipaddr . '/' . $subnet;
		}
	}
	$cidr = implode(',', $ips);

	//change toll allow delimiter
	$toll_allow = str_replace(',', ':', $toll_allow);

	//set assigned user variables
	$user_uuid = $_POST["extension_users"][0]["user_uuid"] ?? null;

	//device provisioning variables
	if (!empty($_POST["devices"])) {

		//get the devices
		$sql = "select count(device_uuid) from v_devices ";
		$sql .= "where domain_uuid = :domain_uuid ";
		if (!permission_exists('device_all') && !permission_exists('device_domain_all')) {
			$sql .= "and device_user_uuid = :user_uuid ";
			$parameters['user_uuid'] = $user_uuid;
		}
		$parameters['domain_uuid'] = $domain_uuid;
		$total_devices = $database->select($sql, $parameters, 'column');
		unset($sql, $parameters);

		foreach ($_POST["devices"] as $d => $device) {
			if (
				!empty($device["device_address"]) &&
				strtolower($device["device_address"]) == 'uuid' &&
				(
					$limit_devices === null ||
					$total_devices < $limit_devices
				)
			) {
				$device_address = strtolower(uuid());
			} else {
				$device_address = strtolower($device["device_address"]);
			}
			$device_address = preg_replace('#[^a-fA-F0-9./]#', '', $device_address);
			$line_numbers[$d] = $device["line_number"];
			$device_addresses[$d] = $device_address;
			$device_templates[$d] = $device["device_template"];
		}
	}

	//get or set the device_uuid
	if (!empty($device_addresses) && is_array($device_addresses) && @sizeof($device_addresses) != 0) {
		foreach ($device_addresses as $d => $device_address) {
			$device_address = strtolower($device_address);
			$device_address = preg_replace('#[^a-fA-F0-9./]#', '', $device_address);

			$sql = "select ";
			$sql .= "d1.device_uuid, ";
			$sql .= "d1.domain_uuid, ";
			$sql .= "d2.domain_name ";
			$sql .= "from ";
			$sql .= "v_devices as d1, ";
			$sql .= "v_domains as d2 ";
			$sql .= "where ";
			$sql .= "d1.domain_uuid = d2.domain_uuid and ";
			$sql .= "d1.device_address = :device_address ";
			$parameters['device_address'] = $device_address;
			$row = $database->select($sql, $parameters, 'row');
			if (is_array($row)) {
				if ($domain_uuid == $row['domain_uuid']) {
					$device_uuid = $row['device_uuid'];
					$device_domain_name = $row['device_domain_name'];
					$device_unique = true;
				} else {
					$device_domain_name = $row['device_domain_name'];
					$device_unique = false;
				}
			} else {
				$device_unique = true;
			}
			unset($sql, $parameters);

			$device_uuids[$d] = !empty($device_uuid) && is_uuid($device_uuid) ? $device_uuid : uuid();
		}
	}
}

//delete the user from the v_extension_users
if (!empty($_REQUEST["delete_type"]) && $_REQUEST["delete_type"] == "user" && is_uuid($_REQUEST["delete_uuid"]) && permission_exists("extension_delete")) {
	//validate the token
	$token = new token;
	if (!$token->validate($_SERVER['PHP_SELF'])) {
		message::add($text['message-invalid_token'], 'negative');
		header('Location: extensions.php'.($query_string ? '?'.$query_string : ''));
		exit;
	}

	//set the variables
	$extension_uuid = $_REQUEST["id"];
	$user_uuid = $_REQUEST["delete_uuid"];

	//delete the group from the users
	$array['extension_users'][0]['extension_uuid'] = $extension_uuid;
	$array['extension_users'][0]['user_uuid'] = $user_uuid;

	//add temporary permission
	$p = permissions::new();
	$p->add('extension_user_delete', 'temp');

	//save the array
	$database->delete($array);
	unset($array);

	//remove temporary permission
	$p->delete('extension_user_delete', 'temp');

	//redirect
	header("Location: extension_edit.php?id=".$extension_uuid.($query_string ? '&'.$query_string : ''));
	exit;
}

//delete the line from the v_device_lines
if (is_dir(dirname(__DIR__, 2) . '/app/devices')) {
	if (!empty($_REQUEST["delete_type"]) && $_REQUEST["delete_type"] == "device_line" && is_uuid($_REQUEST["delete_uuid"]) && permission_exists("extension_delete")) {
		//validate the token
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'], 'negative');
			header('Location: extensions.php'.($query_string ? '?'.$query_string : ''));
			exit;
		}

		//set the variables
		$device_line_uuid = $_REQUEST["delete_uuid"];

		//verify the device line belongs to the current domain
		$sql = "select device_line_uuid from v_device_lines ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and device_line_uuid = :device_line_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'] ?? ($domain_uuid ?? null);
		$parameters['device_line_uuid'] = $device_line_uuid;
		$row = $database->select($sql, $parameters, 'row');
		if (empty($row)) {
			echo "access denied";
			exit;
		}
		unset($sql, $parameters, $row);

		//delete device_line
		$array['device_lines'][0]['device_line_uuid'] = $device_line_uuid;

		//add temporary permission
		$p = permissions::new();
		$p->add('device_line_delete', 'temp');

		//save the array
		$database->delete($array);
		unset($array);

		//remove temporary permission
		$p->delete('device_line_delete', 'temp');

		//redirect
		header("Location: extension_edit.php?id=".$extension_uuid.($query_string ? '&'.$query_string : ''));
		exit;
	}
}

//process the user data and save it to the database
if (!empty($_POST) && empty($_POST["persistformvar"])) {

	//set the domain_uuid
	if (permission_exists('extension_domain') && is_uuid($_POST["domain_uuid"])) {
		$domain_uuid = $_POST["domain_uuid"];
	}

	//validate the token
	$token = new token;
	if (!$token->validate($_SERVER['PHP_SELF'])) {
		message::add($text['message-invalid_token'], 'negative');
		header('Location: extensions.php'.($query_string ? '?'.$query_string : ''));
		exit;
	}

	//initialize
	$invalid = [];

	//check required values
	if (empty($extension)) {
		$invalid[] = $text['label-extension'];
	}
	//check required fields defined in the extension/required setting
	if (is_array($extension_required_fields)) {
		foreach ($extension_required_fields as $required_field) {
			if (permission_exists($required_field) && empty($_POST[$required_field] ?? null)) {
				$invalid[] = $text['label-'.$required_field] ?? $required_field;
			}
		}
	}
	//check the caller id number format, when a format is defined for each field (extension/{effective,outbound,emergency}_caller_id_number_format)
	$caller_id_number_format_fields = [
		'effective_caller_id_number' => ['label' => $text['label-effective_caller_id_number'], 'format' => $effective_caller_id_number_format],
		'emergency_caller_id_number' => ['label' => $text['label-emergency_caller_id_number'], 'format' => $emergency_caller_id_number_format],
		'outbound_caller_id_number' => ['label' => $text['label-outbound_caller_id_number'], 'format' => $outbound_caller_id_number_format],
	];
	foreach ($caller_id_number_format_fields as $caller_id_field => $caller_id_details) {
		if (empty($caller_id_details['format'])) {
			continue;
		}
		if (!permission_exists($caller_id_field)) {
			continue;
		}
		$caller_id_value = trim($_POST[$caller_id_field] ?? '');
		if ($caller_id_value !== '' && !caller_id_number_format_valid($caller_id_value, $caller_id_details['format'])) {
			message::add($text['message-caller_id_number_format'] . $caller_id_details['label'] . ' (' . $caller_id_details['format'] . ')', 'negative', 7500);
		}
	}




	//require passwords with the defined required attributes: length, number, lower case, upper case, and special characters
	// if (permission_exists('extension_password') && !empty($password)) {
	// 	if (strlen($password) < $extension_password_length) {
	// 		$invalid[] = $text['label-password'].": ".$text['label-characters'];
	// 	}
	// 	if ($extension_password_number) {
	// 		if (!preg_match('/(?=.*[\d])/', $password)) {
	// 			$invalid[] = $text['label-password'].": ".$text['label-numbers'];
	// 		}
	// 	}
	// 	if ($extension_password_lowercase) {
	// 		if (!preg_match('/(?=.*[a-z])/', $password)) {
	// 			$invalid[] = $text['label-password'].": ".$text['label-lowercase_letters'];
	// 		}
	// 	}
	// 	if ($extension_password_uppercase) {
	// 		if (!preg_match('/(?=.*[A-Z])/', $password)) {
	// 			$invalid[] = $text['label-password'].": ".$text['label-uppercase_letters'];
	// 		}
	// 	}
	// 	if ($extension_password_special) {
	// 		if (!preg_match('/(?=.*[\W])/', $password)) {
	// 			$invalid[] = $text['label-password'].": ".$text['label-special_characters'];
	// 		}
	// 	}
	// }

	//check for a duplicate when adding a single extension
	if ($action == 'add' && (!isset($range) || $range == 1) && !empty($extension) && extension_exists($extension)) {
		message::add($text['message-duplicate'] . ': ' . $extension, 'negative', 7500);
	}

	//return if error
	if (message::count() != 0 || !empty($invalid)) {
		if ($invalid) {
			message::add($text['message-required'] . implode(', ', $invalid), 'negative', 7500);
		}
		persistent_form_values('store', $_POST);
		header("Location: extension_edit.php?" . (permission_exists('extension_edit') && $action != 'add' ? "&id=" . urlencode($extension_uuid) : null) . ($query_string ? '&'.$query_string : ''));
		exit;
	} else {
		persistent_form_values('clear');
	}

	//prevent users from bypassing extension limit by using range
	if (isset($total_extensions) && ($total_extensions ?? 0) + $range > $limit_extensions) {
		$range = $limit_extensions - $total_extensions;
	}

	//add or update the database
	if (empty($_POST["persistformvar"]) || $_POST["persistformvar"] != "true") {

		//prep missed call values for db insert/update
		switch ($missed_call_app) {
			case 'email':
				$missed_call_data = str_replace(';', ',', $missed_call_data);
				$missed_call_data = str_replace(' ', '', $missed_call_data);
				if (substr_count($missed_call_data, ',') > 0) {
					$missed_call_data_array = explode(',', $missed_call_data);
					foreach ($missed_call_data_array as $array_index => $email_address) {
						if (!valid_email($email_address)) {
							unset($missed_call_data_array[$array_index]);
						}
					}
					//echo "<pre>".print_r($missed_call_data_array, true)."</pre><br><br>";
					if (sizeof($missed_call_data_array) > 0) {
						$missed_call_data = implode(',', $missed_call_data_array);
					} else {
						unset($missed_call_app, $missed_call_data);
					}
					//echo "Multiple Emails = ".$missed_call_data;
				} else {
					//echo "Single Email = ".$missed_call_data."<br>";
					if (!valid_email($missed_call_data)) {
						//echo "Invalid Email<br><br>";
						unset($missed_call_app, $missed_call_data);
					}
				}
				break;
			case 'text':
				$missed_call_data = str_replace('-', '', $missed_call_data);
				$missed_call_data = str_replace('.', '', $missed_call_data);
				$missed_call_data = str_replace('(', '', $missed_call_data);
				$missed_call_data = str_replace(')', '', $missed_call_data);
				$missed_call_data = str_replace(' ', '', $missed_call_data);
				if (!is_numeric($missed_call_data)) {
					unset($missed_call_app, $missed_call_data);
				}
				break;
		}

		//build the data array
		if (!isset($range)) {
			$range = 1;
		}
		$j = 0;
		$extensions_skipped = [];
		for ($i = 0; $i < $range; $i++) {

			//check if the extension exists
			$extension_exists = $action == "add" && extension_exists($extension);
			if ($extension_exists) {
				//extension exists, skip it
				$extensions_skipped[] = $extension;
			} else {
				//password permission not assigned get the password from the database
				if ($action == "update" && !permission_exists('extension_password')) {
					$sql = "select password from v_extensions ";
					$sql .= "where extension_uuid = :extension_uuid ";
					$sql .= "and domain_uuid = :domain_uuid ";
					$parameters['domain_uuid'] = $domain_uuid;
					$parameters['extension_uuid'] = $extension_uuid;
					$row = $database->select($sql, $parameters, 'row');
					if (is_array($row) && @sizeof($row) != 0) {
						$password = $row["password"];
					}
					unset($sql, $parameters, $row);
				}

				//get the password length and strength
				$password_length = $extension_password_length;
				$password_strength = $extension_password_strength;

				//extension does not exist add it
				if ($action == "add" || $range > 1) {
					$extension_uuid = uuid();
					$voicemail_uuid = uuid();
					$password = generate_password($password_length, $password_strength);
				}

				//prepare the values for mwi account
				if (!empty($mwi_account) && strpos($mwi_account, '@') === false) {
					$mwi_account .= "@" . $domain_name;
				}

				//generate a password
				if ($action == "add" && empty($password)) {
					$password = generate_password($password_length, $password_strength);
				}
				if ($action == "update" && permission_exists('extension_password') && empty($password)) {
					$password = generate_password($password_length, $password_strength);
				}

				//seperate the language components into language, dialect and voice
				$language_array = explode("/", $extension_language);
				$extension_language = $language_array[0] ?? 'en';
				$extension_dialect = $language_array[1] ?? 'us';
				$extension_voice = $language_array[2] ?? 'callie';

				//create the data array
				$array["extensions"][$i]["domain_uuid"] = $domain_uuid;
				$array["extensions"][$i]["extension_uuid"] = $extension_uuid;
				$array["extensions"][$i]["extension"] = $extension;
				if (permission_exists('number_alias')) {
					$array["extensions"][$i]["number_alias"] = $number_alias;
				}
				if (!empty($password)) {
					$array["extensions"][$i]["password"] = $password;
				}
				if (permission_exists('extension_accountcode')) {
					$array["extensions"][$i]["accountcode"] = $accountcode;
				} else {
					if ($action == "add") {
						$array["extensions"][$i]["accountcode"] = get_accountcode();
					}
				}
				if (permission_exists("effective_caller_id_name")) {
					$array["extensions"][$i]["effective_caller_id_name"] = $effective_caller_id_name;
				}
				if (permission_exists("effective_caller_id_number")) {
					$array["extensions"][$i]["effective_caller_id_number"] = $effective_caller_id_number;
				}
				if (permission_exists("outbound_caller_id_name")) {
					$array["extensions"][$i]["outbound_caller_id_name"] = $outbound_caller_id_name;
				}
				if (permission_exists("outbound_caller_id_number")) {
					$array["extensions"][$i]["outbound_caller_id_number"] = $outbound_caller_id_number;
				}
				if (permission_exists("emergency_caller_id_name")) {
					$array["extensions"][$i]["emergency_caller_id_name"] = $emergency_caller_id_name;
				}
				if (permission_exists("emergency_caller_id_number")) {
					$array["extensions"][$i]["emergency_caller_id_number"] = $emergency_caller_id_number;
				}
				if (permission_exists("extension_directory")) {
					$array["extensions"][$i]["directory_first_name"] = $directory_first_name;
					$array["extensions"][$i]["directory_last_name"] = $directory_last_name;
					$array["extensions"][$i]["directory_visible"] = $directory_visible;
					$array["extensions"][$i]["directory_exten_visible"] = $directory_exten_visible;
				}
				if (permission_exists("extension_max_registrations")) {
					$array["extensions"][$i]["max_registrations"] = $max_registrations;
				} else {
					if ($action == "add") {
						$array["extensions"][$i]["max_registrations"] = $extension_max_registrations;
					}
				}
				if (permission_exists("extension_limit")) {
					$array["extensions"][$i]["limit_max"] = $limit_max;
					$array["extensions"][$i]["limit_destination"] = $limit_destination;
				}
				if (permission_exists("extension_user_context")) {
					$array["extensions"][$i]["user_context"] = $user_context;
				} else {
					if ($action == "add") {
						$array["extensions"][$i]["user_context"] = $domain_name;
					}
				}
				if (permission_exists('extension_missed_call')) {
					$array["extensions"][$i]["missed_call_app"] = $missed_call_app;
					$array["extensions"][$i]["missed_call_data"] = $missed_call_data;
				}
				if (permission_exists('extension_toll')) {
					$array["extensions"][$i]["toll_allow"] = $toll_allow;
				}
				if (!empty($call_timeout)) {
					$array["extensions"][$i]["call_timeout"] = $call_timeout;
				}
				if (permission_exists("extension_call_group")) {
					$array["extensions"][$i]["call_group"] = $call_group;
				}
				$array["extensions"][$i]["call_screen_enabled"] = $call_screen_enabled;
				if (permission_exists('extension_user_record')) {
					$array["extensions"][$i]["user_record"] = $user_record;
				}
				if (permission_exists('extension_hold_music')) {
					$array["extensions"][$i]["hold_music"] = $hold_music;
				}
				if (permission_exists("extension_advanced")) {
					$array["extensions"][$i]["auth_acl"] = $auth_acl;
					if (permission_exists("extension_cidr")) {
						$array["extensions"][$i]["cidr"] = $cidr;
					}
					$array["extensions"][$i]["sip_force_contact"] = $sip_force_contact;
					$array["extensions"][$i]["sip_force_expires"] = $sip_force_expires;
					if (permission_exists('extension_nibble_account')) {
						if (!empty($nibble_account)) {
							$array["extensions"][$i]["nibble_account"] = $nibble_account;
						}
					}
					$array["extensions"][$i]["mwi_account"] = $mwi_account;
					$array["extensions"][$i]["sip_bypass_media"] = $sip_bypass_media;
					if (permission_exists('extension_absolute_codec_string')) {
						$array["extensions"][$i]["absolute_codec_string"] = $absolute_codec_string;
					}
					if (permission_exists('extension_force_ping')) {
						$array["extensions"][$i]["force_ping"] = $force_ping;
					}
					if (permission_exists('extension_dial_string')) {
						$array["extensions"][$i]["dial_string"] = $dial_string;
					}
				}
				if (permission_exists('extension_language')) {
					$array['extensions'][0]["extension_language"] = $extension_language;
					$array['extensions'][0]["extension_dialect"] = $extension_dialect;
					$array['extensions'][0]["extension_voice"] = $extension_voice;
				}
				if (permission_exists('extension_type')) {
					$array["extensions"][$i]["extension_type"] = $extension_type;
				}
				if (permission_exists('extension_enabled')) {
					$array["extensions"][$i]["enabled"] = $enabled;
				}
				$array["extensions"][$i]["description"] = $description;

				//assign the user to the extension
				if (is_uuid($user_uuid)) {
					$array["extension_users"][$i]["extension_user_uuid"] = uuid();
					$array["extension_users"][$i]["domain_uuid"] = $domain_uuid;
					$array["extension_users"][$i]["user_uuid"] = $user_uuid;
					$array["extension_users"][$i]["extension_uuid"] = $extension_uuid;
				}

				//assign the device to the extension(s)
				if (is_array($device_addresses) && @sizeof($device_addresses) != 0) {
					foreach ($device_addresses as $d => $device_address) {
						if (!empty($device_address)) {
							//get the device vendor
							if (isset($device_templates[$d])) {
								//use the the template to get the vendor
								$template_array = explode("/", $device_templates[$d]);
								$device_vendor = $template_array[0];
							} else {
								//use the device address to get the vendor
								$device_vendor = device::get_vendor($device_address);
							}

							//determine the name
							if (!empty($effective_caller_id_name)) {
								$name = $effective_caller_id_name;
							} elseif (strlen($directory_first_name) > 0 && !empty($directory_last_name)) {
								$name = $directory_first_name . ' ' . $directory_last_name;
							} elseif (!empty($directory_first_name)) {
								$name = $directory_first_name;
							} elseif (!empty($directory_first_name)) {
								$name = $directory_first_name . ' ' . $directory_last_name;
							} else {
								$name = '';
							}

							//get the dislplay label
							if ($provision_line_label == 'auto') {
								$line_label = $extension;
							} else {
								$line_label = $provision_line_label;
								$line_label = str_replace("\${name}", $name, $line_label);
								$line_label = str_replace("\${effective_caller_id_name}", $effective_caller_id_name, $line_label);
								$line_label = str_replace("\${caller_id_name}", $effective_caller_id_name, $line_label);
								$line_label = str_replace("\${first_name}", $directory_first_name, $line_label);
								$line_label = str_replace("\${last_name}", $directory_last_name, $line_label);
								$line_label = str_replace("\${user_id}", $extension, $line_label);
								$line_label = str_replace("\${auth_id}", $extension, $line_label);
								$line_label = str_replace("\${extension}", $extension, $line_label);
								$line_label = str_replace("\${description}", $description, $line_label);
							}

							//get the dislplay name
							if ($provision_line_display_name == 'auto') {
								$line_display_name = $name;
							} else {
								$line_display_name = $provision_line_display_name;
								$line_display_name = str_replace("\${name}", $name, $line_display_name);
								$line_display_name = str_replace("\${effective_caller_id_name}", $effective_caller_id_name, $line_display_name);
								$line_display_name = str_replace("\${caller_id_name}", $effective_caller_id_name, $line_display_name);
								$line_display_name = str_replace("\${first_name}", $directory_first_name, $line_display_name);
								$line_display_name = str_replace("\${last_name}", $directory_last_name, $line_display_name);
								$line_display_name = str_replace("\${user_id}", $extension, $line_display_name);
								$line_display_name = str_replace("\${auth_id}", $extension, $line_display_name);
								$line_display_name = str_replace("\${extension}", $extension, $line_display_name);
								$line_display_name = str_replace("\${description}", $description, $line_display_name);
							}

							//build the devices array
							if (($device_unique && $device_address != '000000000000') || $device_address == '000000000000') {
								$array["devices"][$j]["device_uuid"] = $device_uuids[$d];
								$array["devices"][$j]["domain_uuid"] = $domain_uuid;
								$array["devices"][$j]["device_address"] = $device_address;
								$array["devices"][$j]["device_label"] = $extension;
								if (!empty($device_vendor)) {
									$array["devices"][$j]["device_vendor"] = $device_vendor;
								}
								if (!empty($device_templates[$d])) {
									$array["devices"][$j]["device_template"] = $device_templates[$d];
								}
								$array["devices"][$j]["device_enabled"] = true;
								$array["devices"][$j]["device_lines"][0]["device_uuid"] = $device_uuids[$d];
								$array["devices"][$j]["device_lines"][0]["device_line_uuid"] = uuid();
								$array["devices"][$j]["device_lines"][0]["domain_uuid"] = $domain_uuid;
								$array["devices"][$j]["device_lines"][0]["server_address"] = $domain_name;

								$array["devices"][$j]["device_lines"][0]["outbound_proxy_primary"] = get_first_item($provision_outbound_proxy_primary);
								$array["devices"][$j]["device_lines"][0]["outbound_proxy_secondary"] = get_first_item($provision_outbound_proxy_secondary);
								$array["devices"][$j]["device_lines"][0]["server_address_primary"] = get_first_item($provision_server_address_primary);
								$array["devices"][$j]["device_lines"][0]["server_address_secondary"] = get_first_item($provision_server_address_secondary);
								$array["devices"][$j]["device_lines"][0]["label"] = $line_label;
								$array["devices"][$j]["device_lines"][0]["display_name"] = $line_display_name;
								$array["devices"][$j]["device_lines"][0]["user_id"] = $extension;
								$array["devices"][$j]["device_lines"][0]["auth_id"] = $extension;
								$array["devices"][$j]["device_lines"][0]["password"] = $password;
								$array["devices"][$j]["device_lines"][0]["line_number"] = is_numeric($line_numbers[$d]) ? $line_numbers[$d] : '1';
								if ($provision_line_sip_port !== null) $array["devices"][$j]["device_lines"][0]["sip_port"] = $provision_line_sip_port;
								if ($provision_line_sip_transport !== null) $array["devices"][$j]["device_lines"][0]["sip_transport"] = $provision_line_sip_transport;
								if ($provision_line_register_expires !== null) $array["devices"][$j]["device_lines"][0]["register_expires"] = $provision_line_register_expires;
								$array["devices"][$j]["device_lines"][0]["enabled"] = "true";
							} else {
								//send a message to the user the device is not unique
								$message = $text['message-duplicate'] . (if_group("superadmin") && $domain_name != $device_domain_name ? ": " . $device_domain_name : null);
								message::add($message, 'negative');
							}

							//increment
							$j++;
						}
					}
				}
			}

			//add or update voicemail, unless the extension was skipped as a duplicate
			if (!$extension_exists && is_dir(dirname(__DIR__, 2) . '/app/voicemails')) {
				//set the voicemail password
				if (empty($voicemail_password)) {
					$voicemail_password = generate_password($voicemail_password_length, 1);
				}

				//add  the voicemail to the array
				if ($voicemail_id !== NULL) {
					//get the voicemail_uuid
					$sql = "select voicemail_uuid from v_voicemails ";
					$sql .= "where voicemail_id = :voicemail_id ";
					$sql .= "and domain_uuid = :domain_uuid ";
					$parameters['voicemail_id'] = $voicemail_id;
					$parameters['domain_uuid'] = $domain_uuid;
					$row = $database->select($sql, $parameters, 'row');
					if (is_array($row) && @sizeof($row) != 0) {
						$voicemail_uuid = $row["voicemail_uuid"];
					}
					unset($sql, $parameters, $row);

					//if voicemail_uuid does not exist then get a new uuid
					if (!is_uuid($voicemail_uuid)) {
						$voicemail_uuid = uuid();
						$voicemail_tutorial = true;
						//if adding a mailbox and don't have the transcription permission, set the default transcribe behavior
						if (!permission_exists('voicemail_transcription_enabled')) {
							$voicemail_transcription_enabled = $voicemail_transcription_enabled_default;
						}
					}

					//add the voicemail to the array
					$array["voicemails"][$i]["domain_uuid"] = $domain_uuid;
					$array["voicemails"][$i]["voicemail_uuid"] = $voicemail_uuid;
					$array["voicemails"][$i]["voicemail_id"] = $voicemail_id;

					$array["voicemails"][$i]["voicemail_password"] = $voicemail_password;
					//$array["voicemails"][$i]["greeting_id"] = $greeting_id;
					//$array["voicemails"][$i]["voicemail_alternate_greet_id"] = $alternate_greet_id;
					$array["voicemails"][$i]["voicemail_mail_to"] = $voicemail_mail_to;
					//$array["voicemails"][$i]["voicemail_attach_file"] = $voicemail_attach_file;
					if (permission_exists('voicemail_file')) {
						$array["voicemails"][$i]["voicemail_file"] = $voicemail_file;
					}
					if (permission_exists('voicemail_local_after_email')) {
						$array["voicemails"][$i]["voicemail_local_after_email"] = $voicemail_local_after_email;
					}
					$array["voicemails"][$i]["voicemail_transcription_enabled"] = $voicemail_transcription_enabled;
					if ($transcribe_enabled && permission_exists('voicemail_transcription_enabled')) {
						$array["voicemails"][$i]["voicemail_transcription_prompt_enabled"] = $voicemail_transcription_prompt_enabled;
						$array["voicemails"][$i]["voicemail_transcription_prompt"] = $voicemail_transcription_prompt;
					}
					$array["voicemails"][$i]["voicemail_tutorial"] = $voicemail_tutorial ?? null;
					$array["voicemails"][$i]["voicemail_enabled"] = $voicemail_enabled;
					$array["voicemails"][$i]["voicemail_description"] = $description;

					//make sure the voicemail directory exists
					if (!file_exists($switch_voicemail . '/' . $voicemail_id)) {
						mkdir($switch_voicemail . "/" . $voicemail_id, 0770, true);
					}
				}
			}

			//increment the extension number
			if ($action != "update") {
				$extension++;
				$voicemail_id = $extension;

				if (!empty($number_alias)) {
					$number_alias++;
					$voicemail_id = $number_alias;
				}
			}
		}

		//update devices having extension assigned to line(s) with new password
		if ($action == "update" && $range == 1 && permission_exists('extension_password')) {
			$sql = "update v_device_lines set ";
			$sql .= "password = :password ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and server_address = :server_address ";
			$sql .= "and user_id = :user_id ";
			$parameters['password'] = $password;
			$parameters['domain_uuid'] = $domain_uuid;
			$parameters['server_address'] = $domain_name;
			$parameters['user_id'] = $extension;
			$database->execute($sql, $parameters);
			unset($sql, $parameters);
		}

		//update device key label
		if (!empty($effective_caller_id_name)) {
			$sql = "update v_device_keys set ";
			$sql .= "device_key_label = :device_key_label ";
			$sql .= "where domain_uuid = :domain_uuid ";
			$sql .= "and device_key_value = :device_key_value ";
			$parameters['device_key_label'] = $effective_caller_id_name;
			$parameters['domain_uuid'] = $domain_uuid;
			$parameters['device_key_value'] = $extension;
			$database->execute($sql, $parameters);
			unset($sql, $parameters);
		}

		//save to the data';
		if (!empty($array)) {
			$message = $database->save($array);
		}
		unset($array);

		//reload the access control list
		if (permission_exists("extension_cidr")) {
			$event_socket = event_socket::create();
			if ($event_socket->is_connected()) {
				event_socket::api("reloadacl");
			}
		}

		//check the permissions
		if (permission_exists('extension_add') || permission_exists('extension_edit')) {

			//synchronize configuration
			if (is_writable($switch_extensions)) {
				$ext = new extension;
				$ext->xml();
				unset($ext);
			}

			//write the provision files
			if (!empty($provision_path) && is_dir(dirname(__DIR__, 2) . '/app/provision')) {
				$prov = new provision(['settings'=>$settings, 'domain_uuid'=>$domain_uuid, 'domain_name'=>$domain_name, 'user_uuid'=>$user_uuid]);
				$response = $prov->write();
			}

			//clear the cache
			if (!permission_exists("extension_user_context") && $action == "update") {
				$sql = "select user_context from v_extensions ";
				$sql .= "where extension_uuid = :extension_uuid ";
				$parameters['extension_uuid'] = $extension_uuid;
				$user_context = $database->select($sql, $parameters, 'column');
			}
			$cache = new cache;
			$cache->delete("directory:" . $extension . "@" . $user_context);
			if (permission_exists('number_alias') && !empty($number_alias)) {
				$cache->delete("directory:" . $number_alias . "@" . $user_context);
			}

			//clear the destinations session array
			if (isset($_SESSION['destinations']['array'])) {
				unset($_SESSION['destinations']['array']);
			}
		}

		//set the message and redirect
		if ($action == "add") {
			if (!empty($extensions_skipped)) {
				$skipped = implode(', ', array_slice($extensions_skipped, 0, 10)) . (sizeof($extensions_skipped) > 10 ? ', ...' : '');
				message::add($text['message-duplicate'] . ': ' . $skipped, 'negative', 7500);
			}
			if (sizeof($extensions_skipped) < $range) {
				message::add($text['message-add']);
			}
		}
		if ($action == "update") {
			message::add($text['message-update']);
		}
		if ($range > 1) {
			header("Location: extensions.php".($query_string ? '?'.$query_string : ''));
		} else {
			header("Location: extension_edit.php?id=".$extension_uuid.($query_string ? '&'.$query_string : ''));
		}
		exit;
	}
}

//pre-populate the form
if (!empty($_GET) && (empty($_POST["persistformvar"]) || $_POST["persistformvar"] != "true")) {
	$extension_uuid = $_GET["id"];
	$sql = "select * from v_extensions ";
	$sql .= "where extension_uuid = :extension_uuid ";
	$parameters['extension_uuid'] = $extension_uuid;
	$row = $database->select($sql, $parameters, 'row');
	if (is_array($row) && @sizeof($row) != 0) {
		$domain_uuid = $row["domain_uuid"];
		$extension = $row["extension"];
		$number_alias = $row["number_alias"];
		$password = $row["password"];
		$accountcode = $row["accountcode"];
		$effective_caller_id_name = $row["effective_caller_id_name"];
		$effective_caller_id_number = $row["effective_caller_id_number"];
		$outbound_caller_id_name = $row["outbound_caller_id_name"];
		$outbound_caller_id_number = $row["outbound_caller_id_number"];
		$emergency_caller_id_name = $row["emergency_caller_id_name"];
		$emergency_caller_id_number = $row["emergency_caller_id_number"];
		$directory_first_name = $row["directory_first_name"];
		$directory_last_name = $row["directory_last_name"];
		$directory_visible = $row["directory_visible"];
		$directory_exten_visible = $row["directory_exten_visible"];
		$max_registrations = $row["max_registrations"];
		$limit_max = $row["limit_max"];
		$limit_destination = $row["limit_destination"];
		$user_context = $row["user_context"];
		$missed_call_app = $row["missed_call_app"];
		$missed_call_data = $row["missed_call_data"];
		$toll_allow = $row["toll_allow"];
		$call_timeout = $row["call_timeout"];
		$call_group = $row["call_group"];
		$call_screen_enabled = $row["call_screen_enabled"];
		$user_record = $row["user_record"];
		$hold_music = $row["hold_music"];
		$auth_acl = $row["auth_acl"];
		$cidr = $row["cidr"];
		$sip_force_contact = $row["sip_force_contact"];
		$sip_force_expires = $row["sip_force_expires"];
		$nibble_account = $row["nibble_account"];
		$mwi_account = $row["mwi_account"];
		$sip_bypass_media = $row["sip_bypass_media"];
		$absolute_codec_string = $row["absolute_codec_string"];
		$force_ping = $row["force_ping"];
		$dial_string = $row["dial_string"];
		$extension_language = $row["extension_language"];
		$extension_voice = $row["extension_voice"];
		$extension_dialect = $row["extension_dialect"];
		$extension_type = $row["extension_type"];
		$enabled = $row["enabled"];
		$description = $row["description"];
	}
	unset($sql, $parameters, $row);

	//outbound caller id number - only allow numeric and +
	if (!empty($outbound_caller_id_number)) {
		$outbound_caller_id_number = preg_replace('#[^\+0-9]#', '', $outbound_caller_id_number);
	}

	//get the voicemail data
	if (is_dir(dirname(__DIR__, 2) . '/app/voicemails')) {
		$sql = "select * from v_voicemails ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and voicemail_id = :voicemail_id ";
		$parameters['domain_uuid'] = $domain_uuid;
		$parameters['voicemail_id'] = is_numeric($number_alias) ? $number_alias : $extension;
		$row = $database->select($sql, $parameters, 'row');
		if (is_array($row) && @sizeof($row) != 0) {
			$voicemail_password = str_replace("#", "", $row["voicemail_password"] ?? '');
			$voicemail_mail_to = str_replace(" ", "", $row["voicemail_mail_to"] ?? '');
			$voicemail_transcription_enabled = $row["voicemail_transcription_enabled"];
			$voicemail_transcription_prompt_enabled = $row["voicemail_transcription_prompt_enabled"] ?? false;
			$voicemail_transcription_prompt = $row["voicemail_transcription_prompt"] ?? '';
			$voicemail_tutorial = $row["voicemail_tutorial"];
			$voicemail_file = $row["voicemail_file"];
			$voicemail_local_after_email = $row["voicemail_local_after_email"];
			$voicemail_enabled = $row["voicemail_enabled"];
		}
		unset($sql, $parameters, $row);
	}
} else {
	$voicemail_file = $settings->get('voicemail', 'voicemail_file', 'attach');
	$voicemail_local_after_email = $settings->get('voicemail', 'keep_local', true);
}

//get the device lines
$sql = "select d.device_address, d.device_template, d.device_description, l.device_line_uuid, l.device_uuid, l.line_number ";
$sql .= "from v_device_lines as l, v_devices as d ";
$sql .= "where (l.user_id = :user_id_1 or l.user_id = :user_id_2)";
$sql .= "and l.password = :password ";
$sql .= "and l.domain_uuid = :domain_uuid ";
$sql .= "and l.device_uuid = d.device_uuid ";
$sql .= "order by l.line_number, d.device_address asc ";
$parameters['user_id_1'] = $extension ?? null;
$parameters['user_id_2'] = $number_alias ?? null;
$parameters['password'] = $password ?? null;
$parameters['domain_uuid'] = $domain_uuid;
$device_lines = $database->select($sql, $parameters, 'all');
unset($sql, $parameters);

//get the devices
$sql = "select * from v_devices ";
$sql .= "where domain_uuid = :domain_uuid ";
if (!permission_exists('device_all') && !permission_exists('device_domain_all')) {
	$sql .= "and device_user_uuid = :user_uuid ";
	$parameters['user_uuid'] = $user_uuid;
}
$sql .= "order by device_address asc ";
$parameters['domain_uuid'] = $domain_uuid;
$devices = $database->select($sql, $parameters, 'all');
if (!empty($devices) && is_array($devices)) {
	$total_devices = @sizeof($devices);
}
unset($sql, $parameters);

//get the device vendors
$sql = "select name ";
$sql .= "from v_device_vendors ";
$sql .= "where enabled = true ";
$sql .= "order by name asc ";
$device_vendors = $database->select($sql, null, 'all');
unset($sql);

//get the assigned users. kept as a uuid => username map as well as a list of uuids:
//the devices section shows the user a phone belongs to next to each provisioning row,
//and that table is keyed by device - not by user - so it needs to look the name up from
//the device_user_uuid it already has. one query serves both the assignment list below
//and that lookup; no extra round trip per row.
$user_lookup = [];
if (!empty($extension_uuid) && is_uuid($extension_uuid)) {
	$sql = "select u.username, e.user_uuid ";
	$sql .= "from v_extension_users as e ";
	$sql .= "join v_users u on e.user_uuid = u.user_uuid ";
	$sql .= "where u.domain_uuid = :domain_uuid ";
	$sql .= "and u.user_enabled = true ";
	$sql .= "and e.domain_uuid = :domain_uuid ";
	$sql .= "and e.extension_uuid = :extension_uuid ";
	$sql .= "order by u.username asc ";
	$parameters['domain_uuid'] = $domain_uuid;
	$parameters['extension_uuid'] = $extension_uuid;
	$assigned_users = $database->select($sql, $parameters, 'all');
	if (is_array($assigned_users) && @sizeof($assigned_users) != 0) {
		foreach ($assigned_users as $row) {
			$assigned_user_uuids[] = $row['user_uuid'];
			$user_lookup[$row['user_uuid']] = $row['username'];
		}
	}
	unset($sql, $parameters, $row);
}

//get the users
$sql = "select * from v_users ";
$sql .= "where domain_uuid = :domain_uuid ";
if (!empty($assigned_user_uuids) && is_array($assigned_user_uuids) && @sizeof($assigned_user_uuids) != 0) {
	foreach ($assigned_user_uuids as $index => $assigned_user_uuid) {
		$sql .= "and user_uuid <> :user_uuid_" . $index . " ";
		$parameters['user_uuid_' . $index] = $assigned_user_uuid;
	}
}
$sql .= "and user_enabled = true ";
$sql .= "order by username asc ";
$parameters['domain_uuid'] = $domain_uuid;
$users = $database->select($sql, $parameters, 'all');
unset($sql, $parameters, $assigned_user_uuids, $assigned_user_uuid);

//get the destinations
$sql = "select * from v_destinations ";
$sql .= "where domain_uuid = :domain_uuid ";
$sql .= "and destination_type = 'inbound' ";
$sql .= "order by destination_number asc ";
$parameters['domain_uuid'] = $domain_uuid;
$destinations = $database->select($sql, $parameters, 'all');
unset($sql, $parameters);

//get the emergency destinations
if (permission_exists('emergency_caller_id_select')) {
	$sql = "select * from v_destinations ";
	$sql .= "where domain_uuid = :domain_uuid ";
	$sql .= "and destination_type = 'inbound' ";
	$sql .= "and destination_type_emergency = 1 ";
	$sql .= "order by destination_number asc ";
	$parameters['domain_uuid'] = $domain_uuid;
	$emergency_destinations = $database->select($sql, $parameters, 'all');
	unset($sql, $parameters);
}

//change toll allow delimiter
$toll_allow = str_replace(':', ',', $toll_allow ?? '');

//get installed languages
$language_paths = glob($switch_sounds . "/*/*/*");
foreach ($language_paths as $key => $path) {
	$path = str_replace($switch_sounds . '/', "", $path);
	$path_array = explode('/', $path);
	if (count($path_array) <> 3 || strlen($path_array[0]) <> 2 || strlen($path_array[1]) <> 2) {
		unset($language_paths[$key]);
	}
	$language_paths[$key] = str_replace($switch_sounds . "/", "", $language_paths[$key] ?? '');
	if (empty($language_paths[$key])) {
		unset($language_paths[$key]);
	}
}

//set the defaults - extension
if (empty($user_context)) {
	$user_context = $domain_name;
}
if (empty($max_registrations)) {
	$max_registrations = $extension_max_registrations ?? '';
}
if (empty($accountcode)) {
	$accountcode = get_accountcode();
}
if (!isset($limit_max)) {
	$limit_max = $extension_limit_max;
}
if (empty($limit_destination)) {
	$limit_destination = '!USER_BUSY';
}
if (empty($call_timeout)) {
	$call_timeout = $extension_call_timeout;
}
if (empty($user_record)) {
	$user_record = $extension_user_record_default;
}
if (!isset($directory_visible)) {
	$directory_visible = false;
}
if (!isset($directory_exten_visible)) {
	$directory_exten_visible = false;
}
if (!isset($call_screen_enabled)) {
	$call_screen_enabled = false;
}
if (!isset($force_ping)) {
	$force_ping = false;
}
if (!isset($enabled)) {
	$enabled = true;
}

//set the defaults - voicemail
if (!isset($voicemail_local_after_email)) {
	$voicemail_local_after_email = $settings->get('voicemail', 'keep_local', true);
}
if (!isset($voicemail_enabled)) {
	$voicemail_enabled = $settings->get('voicemail', 'enabled_default', true);
}
if (!isset($voicemail_transcription_enabled)) {
	$voicemail_transcription_enabled = $settings->get('voicemail', 'transcription_enabled_default', false);
}
if (!isset($voicemail_transcription_prompt_enabled)) {
	$voicemail_transcription_prompt_enabled = false;
}
if (!isset($voicemail_transcription_prompt)) {
	$voicemail_transcription_prompt = '';
}
if (!isset($voicemail_tutorial)) {
	$voicemail_tutorial = false;
}
if (!isset($voicemail_recording_instructions)) {
	$voicemail_recording_instructions = true;
}
if (!isset($voicemail_recording_options)) {
	$voicemail_recording_options = true;
}

//create token
$object = new token;
$token = $object->create($_SERVER['PHP_SELF']);

//create a token for the state changing copy link (it validates against its own path)
$token_copy = $object->create(dirname($_SERVER['PHP_SELF']) . '/extension_copy.php');

//set the back button
$_SESSION['call_forward_back'] = $_SERVER['PHP_SELF'] . (!empty($extension_uuid) ? '?id=' . $extension_uuid : null);

//begin the page content
require_once "resources/header.php";
if ($action == "update") {
	$document['title'] = $text['title-extension-edit'];
} elseif ($action == "add") {
	$document['title'] = $text['title-extension-add'];
}


//form sections -----------------------------------------------------------------
//The extension form is long, so settings are grouped into titled cards. This one
//ordered list is the single source of truth: it drives both the jump navigation
//and each card heading, so the two can never drift apart. A section is only shown
//when at least one of its fields is available to the current user, which stops
//empty headings from appearing.

$voicemail_app_available = is_dir(dirname(__DIR__, 2) . '/app/voicemails');
$voicemail_section_visible = permission_exists('voicemail_edit') && $voicemail_app_available;

//the MWI account field moved into this card but keeps its own extension_advanced
//gate, so the card must render when either group has something to show - otherwise
//a user with extension_advanced but not voicemail_edit would lose access to MWI.
$voicemail_card_visible = $voicemail_section_visible || permission_exists('extension_advanced');

$caller_id_fields = ['effective_caller_id_name', 'effective_caller_id_number', 'outbound_caller_id_name',
	'outbound_caller_id_number', 'emergency_caller_id_name', 'emergency_caller_id_number'];
$caller_id_section_visible = false;
foreach ($caller_id_fields as $caller_id_field) {
	if (permission_exists($caller_id_field)) {
		$caller_id_section_visible = true;
		break;
	}
}

$devices_section_visible = permission_exists('device_edit')
	&& (empty($extension_type) || $extension_type != 'virtual')
	&& is_dir(dirname(__DIR__, 2) . '/app/devices');

//Security card holds the registration limits plus the ACL / CIDR access controls. Each
//field keeps its own gate; the card only renders when at least one will render, so it can
//never appear as an empty box. auth_acl needs extension_advanced, cidr needs
//extension_advanced AND extension_cidr - so extension_advanced alone is enough here.
$security_section_visible =
	permission_exists('extension_max_registrations')
	|| permission_exists('extension_limit')
	|| permission_exists('extension_advanced');

//domain / context / account code are gated by their OWN permission only (not
//extension_advanced). auth_acl / cidr now live in the Security card, so
//extension_advanced no longer guarantees a field here and must not keep this card open
//on its own - otherwise Advanced would render as an empty box.
$advanced_section_visible =
	permission_exists('extension_nibble_account')
	|| permission_exists('extension_dial_string')
	|| permission_exists('extension_domain')
	|| permission_exists('extension_user_context')
	|| permission_exists('extension_accountcode');

$extension_form_sections = [
	['id' => 'sec-general', 'icon' => 'gear', 'title' => $text['header-general'] ?? 'General',
		'visible' => true],
	['id' => 'sec-caller-id', 'icon' => 'id-card', 'title' => $text['header-caller_id'] ?? 'Caller ID',
		'visible' => $caller_id_section_visible],
	['id' => 'sec-directory', 'icon' => 'address-book', 'title' => $text['header-directory'] ?? 'Directory',
		'visible' => permission_exists('extension_directory')],
	['id' => 'sec-calling', 'icon' => 'phone-volume', 'title' => $text['header-call_handling'] ?? 'Call Handling',
		'visible' => true],
	['id' => 'sec-voicemail', 'icon' => 'envelope-open-text', 'title' => $text['header-voicemail'] ?? 'Voicemail',
		'visible' => $voicemail_card_visible],
	['id' => 'sec-devices', 'icon' => 'tablet-screen-button', 'title' => $text['header-devices'] ?? 'Devices',
		'visible' => $devices_section_visible],
	['id' => 'sec-security', 'icon' => 'shield-halved', 'title' => $text['header-security'] ?? 'Security',
		'visible' => $security_section_visible],
	['id' => 'sec-sip', 'icon' => 'tower-broadcast', 'title' => $text['header-sip_settings'] ?? 'SIP Settings',
		'visible' => permission_exists('extension_advanced')],
	['id' => 'sec-advanced', 'icon' => 'screwdriver-wrench', 'title' => $text['header-advanced'] ?? 'Advanced',
		'visible' => $advanced_section_visible],
];

//layout of the grouped settings, chosen by the 'extension / form_layout' default
//setting. kept as data (not scattered conditionals) so a template engine can later
//render each mode from this list: grid fills the width side by side, list stacks one
//panel per row at every screen size, tabs shows a single panel at a time.
$extension_form_layouts = ['grid', 'list', 'tabs'];
$extension_form_layout = strtolower((string) $settings->get('extension', 'form_layout', 'grid'));
if (!in_array($extension_form_layout, $extension_form_layouts, true)) {
	$extension_form_layout = 'grid'; //unknown or empty value falls back to the default
}

//the first visible section is the one tabs mode opens on; recorded here so both the
//tab buttons and the panels read the same flag instead of each guessing.
$extension_form_first_visible = '';
foreach ($extension_form_sections as $extension_form_section) {
	if (!empty($extension_form_section['visible'])) {
		$extension_form_first_visible = $extension_form_section['id'];
		break;
	}
}

//lookup by id, so a card can find its own heading from the registry above
$extension_form_section_index = [];
foreach ($extension_form_sections as $extension_form_section) {
	$extension_form_section_index[$extension_form_section['id']] = $extension_form_section;
}

//section helpers ---------------------------------------------------------------

//returns " required" when the theme's required-field helper resolved to vncellreq,
//so dynamically-computed labels keep their red highlight in the grid layout.
function extension_label_suffix($class) {
	return (strpos((string) $class, 'vncellreq') !== false) ? ' required' : '';
}

function extension_section_open($id) {
	global $text, $settings, $extension_form_section_index, $extension_form_layout, $extension_form_first_visible;

	$section = $extension_form_section_index[$id] ?? null;
	if ($section === null) {
		return;
	}

	//form_set card: the same responsive two-column grid used by core/contacts/contact_edit.php.
	//in tabs mode each card is also a panel, hidden unless it is the active one.
	$classes = 'form_set card';
	if ($extension_form_layout === 'tabs') {
		$classes .= ' extension-tab-panel';
		if ($id === $extension_form_first_visible) {
			$classes .= ' is-active';
		}
	}
	echo "<div class='" . escape($classes) . "' id='" . escape($id) . "'>\n";
	echo "	<div class='heading'>\n";
	echo "		<span class='heading-label'><span class='fa-solid fa-" . escape($section['icon']) . " fa-fw'></span><b>" . $section['title'] . "</b></span>\n";
	echo "	</div>\n";
}

function extension_section_close() {
	echo "</div>\n";
}

//page styles. The responsive grid itself (.form_grid / .form_set / .label / .field)
//comes from the theme; this block only adds what the theme does not provide for a
//card heading, plus page-specific tweaks (anchors, nav bar, overflow).
//gutter between grouped cards; kept identical to core/contacts/contact_edit.php
$card_gap = $settings->get('theme', 'extension_form_card_margin', '20px');
//control widths used by the device provisioning card. defined here, above the
//style block, because both the css rules and the markup below read them.
$device_address_min_width = $settings->get('theme', 'extension_device_address_min_width', '255px');
$device_template_min_width = $settings->get('theme', 'extension_device_template_min_width', '90px');
//widest a list or select inside a full-width panel is allowed to stretch. in list
//and tabs layouts a panel fills the whole content area (measured ~1400px at a 1400px
//viewport), which made the assigned-users list and the device provisioning rows
//stretch edge to edge with mostly empty space. capped here; grid mode is untouched
//because its panels are already narrow enough.
$narrow_field_width = $settings->get('theme', 'extension_form_narrow_field_width', '500px');

echo "<style>\n";
//the grid track width. the theme defines this as div.form_grid (themes/default/
//css.php), which out-specifies a plain .form_grid selector, so the element must be
//part of the selector here or the rule is silently ignored - verified by measuring
//in chromium with a deliberately different value and seeing no effect.
//auto-fit (not auto-fill): auto-fill keeps empty tracks reserved, so the last
//row leaves unused space at the right edge; auto-fit collapses those tracks and
//the surviving 1fr tracks stretch to fill the content area exactly.
echo "	div.form_grid,\n";
echo "	div.form_set {\n";
echo "		box-sizing: border-box;\n";
echo "		}\n";
echo "	div.form_grid {\n";
echo "		grid-template-columns: repeat(auto-fit, minmax(" . $settings->get('theme', 'extension_form_column_min_width', '400px') . ", 1fr));\n";
echo "		}\n";
//on large displays (1920x1080 and above) raise the minimum track width so fewer,
//wider panels are used. minmax(N, 1fr) with auto-fit: N sets how wide a panel is
//before another column is added, and the 1fr lets each row's panels stretch to fill
//the content area exactly (measured: 3 columns at 1920px, 4 at 2560px).
//SUPERSEDED APPROACH: an earlier round used fixed tracks - repeat(auto-fill, 582px) -
//to hold panels at ~604px. That cannot fill a row, so it left 132-230px of unused
//space at the right edge (measured at 1920-2560px). auto-fit + minmax(...,1fr) fixes
//that; the minimum here is what controls panel size now.
//the 20px gutter between panels is unchanged and matches core/contacts/contact_edit.php.
echo "	@media screen and (min-width: " . $settings->get('theme', 'extension_form_wide_breakpoint', '1850px') . ") {\n";
echo "		div.form_grid {\n";
echo "			grid-template-columns: repeat(auto-fit, minmax(" . $settings->get('theme', 'extension_form_column_width_wide', '560px') . ", 1fr));\n";
echo "			}\n";
echo "		}\n";
//card spacing mirrors core/contacts/contact_edit.php exactly: a 20px gutter between
//cards on every side. The grid is widened by one gutter and each card narrowed by
//one, so the right-hand edge still lines up with the rest of the page.
echo "	div.card {\n";
echo "		margin-bottom: " . $card_gap . ";\n";
echo "		}\n";
//xs: one panel per row. div.form_grid is required here - as a plain '.form_grid'
//selector this rule (0,1,0) loses to the theme's 'div.form_grid' (0,1,1) and is
//silently ignored, which is why single-column collapse had stopped working.
//the theme also sets .form_set to '150px minmax(200px, 1fr)', a hard ~350px minimum
//that made cards wider than the viewport on phones (measured docScroll 392 at a
//375px viewport); narrowing both inner columns lets a card match the viewport while
//keeping the familiar label/field layout instead of stacking them.
echo "	@media screen and (max-width: 600px) {\n";
echo "		div.form_grid {\n";
echo "			width: 100%;\n";
echo "			grid-template-columns: 1fr;\n";
echo "			}\n";
echo "		div.form_set {\n";
echo "			width: 100% !important;\n";
echo "			padding: " . $card_gap . ";\n";
echo "			grid-template-columns: minmax(90px, auto) minmax(120px, 1fr);\n";
echo "			}\n";
echo "		div.form_set > .label {\n";
echo "			white-space: normal;\n";
echo "			}\n";
//xs: tabs stretch across the row with tighter padding, the same sizes the
//email template edit tabs use on phones.
echo "		.extension-tab-bar .extension-tab {\n";
echo "			flex: 1 1 auto;\n";
echo "			padding: 10px 8px;\n";
echo "			text-align: center;\n";
echo "			}\n";
echo "		}\n";
echo "	@media screen and (min-width: 601px) {\n";
echo "		div.form_grid {\n";
echo "			width: calc(100% + " . $card_gap . ");\n";
echo "			}\n";
echo "		div.form_set {\n";
echo "			width: calc(100% - " . $card_gap . ");\n";
echo "			padding: " . $card_gap . ";\n";
echo "			}\n";
echo "		}\n";
//card headings inherit the page font size and family on purpose, to match
//core/contacts/contact_edit.php: that page applies no CSS to .heading at all and
//just wraps each category name in <b>. Only layout is set here (span the card,
//left align) plus the bold weight - never size, family or colour.
echo "	.form_set > .heading {\n";
echo "		grid-column: 1 / -1;\n";
echo "		font-weight: bold;\n";
echo "		text-align: left;\n";
echo "		}\n";
//icon and category name share one line. The label is a block container so that
//text-overflow can ellipsize long names ("Voicemail & Notifications"); the icon
//and <b> stay inline inside it, and there is no whitespace between them in the
//markup, so nothing wraps to a second line.
echo "\t.form_set > .heading .heading-label {\n";
echo "\t\tdisplay: block;\n";
echo "\t\twhite-space: nowrap;\n";
echo "\t\toverflow: hidden;\n";
echo "\t\ttext-overflow: ellipsis;\n";
echo "\t\t}\n";
//gap between the icon and the name. contact_edit.php has no card icons at all
//(plain <b> only), so this follows FusionPBX's own convention instead:
//button.php pairs an icon with a label and themes/default/css.php spaces them
//6px (.button-label.pad). Same 6px, applied to the title rather than the icon.
echo "\t.form_set > .heading .heading-label b {\n";
echo "\t\tmargin-left: 6px;\n";
echo "\t\t}\n";
//long help text must wrap inside a narrow grid column rather than overflow it
echo "	.form_set > .field {\n";
echo "		min-width: 0;\n";
echo "		word-wrap: break-word;\n";
echo "		overflow-wrap: break-word;\n";
echo "		}\n";
//grid alignment. .form_set is display:grid (themes/default/css.php), where the
//theme's vertical-align on .field has no effect - grid items are aligned with
//align-items / align-content, not vertical-align. Two things are needed:
//  align-content: start - stops the browser stretching the auto rows to fill the
//    card height. Cards in a row are equal height (the outer .form_grid stretches
//    them), so without this the few fields in Caller ID / Directory spread apart
//    with gaps between every row instead of sitting together at the top.
//  align-items: stretch - keeps each label band and its field band the same
//    height, so the coloured columns stay continuous down the card. Content then
//    starts at the top of each cell (normal block flow).
echo "	.form_set {\n";
echo "		align-content: start;\n";
echo "		align-items: stretch;\n";
echo "		}\n";
//inline controls sit flush with the top of the text line they share, rather than
//on the baseline - this matters where a control is followed by a button or icon.
echo "	.form_set > .field input,\n";
echo "	.form_set > .field select,\n";
echo "	.form_set > .field textarea,\n";
echo "	.form_set > .field button,\n";
echo "	.form_set > .field .switch {\n";
echo "		vertical-align: top;\n";
echo "		}\n";
//form controls must never exceed the grid column they sit in. The theme gives
//.formfld no width and no box-sizing, so a fixed or 100% width plus padding would
//spill past the cell edge (the transcription textarea did exactly this). border-box
//makes width include padding/border, and max-width caps anything set inline.
echo "	.form_set > .field input,\n";
echo "	.form_set > .field select,\n";
echo "	.form_set > .field textarea {\n";
echo "		max-width: 100%;\n";
echo "		box-sizing: border-box;\n";
echo "		}\n";
//the transcription textarea fills its field cell instead of a fixed 280px, so it
//shrinks with the column rather than running out of bounds.
echo "	.form_set > .field textarea {\n";
echo "		width: 100%;\n";
echo "		}\n";
//the provisioning table is wide: let it scroll instead of overflowing the card
echo "	.form_set > .field > table {\n";
echo "		max-width: 100%;\n";
echo "		display: block;\n";
echo "		overflow-x: auto;\n";
echo "		}\n";
//the assigned-users list must fill the width of its field cell. the generic rule
//above sets display:block, which makes a table shrink-wrap to its content and then
//clips it with overflow-x - that is what truncated the user names. restoring real
//table layout (display:table) and width:100% lets every column show in full; the
//device provisioning table below is left untouched by this rule.
echo "	.form_set > .field table.user_list {\n";
echo "		display: table;\n";
echo "		width: 100%;\n";
echo "		max-width: 100%;\n";
echo "		overflow-x: visible;\n";
echo "		border-collapse: collapse;\n";
echo "		}\n";
//the device provisioning card keeps the theme's two column layout (150px label +
//field), exactly like every other category, and carries a 'Devices' label cell.
//its rows wrap rather than overflow (see .prov-row) so no fixed width is needed.
//the list of already-assigned lines is a real table. the generic display:block
//rule above would shrink-wrap it and clip trailing columns, so restore table
//layout here exactly as done for the assigned-users list.
	echo "	#sec-devices > .field > table.prov-list {\n";
	echo "		display: table;\n";
	echo "		table-layout: fixed;\n";
	echo "		width: 100%;\n";
	echo "		max-width: 100%;\n";
	echo "		overflow-x: visible;\n";
	echo "		border-collapse: collapse;\n";
	echo "		}\n";
	echo "	#sec-devices .prov-list th:nth-child(1),\n";
	echo "	#sec-devices .prov-list td:nth-child(1) {\n";
	echo "		width: 9%;\n";
	echo "		}\n";
	echo "	#sec-devices .prov-list th:nth-child(2),\n";
	echo "	#sec-devices .prov-list td:nth-child(2) {\n";
	echo "		width: 46%;\n";
	echo "		word-break: break-all;\n";
	echo "		}\n";
	echo "	#sec-devices .prov-list th:nth-child(3),\n";
	echo "	#sec-devices .prov-list td:nth-child(3) {\n";
	echo "		width: 32%;\n";
	echo "		word-break: break-all;\n";
	echo "		}\n";
	echo "	#sec-devices .prov-list th:nth-child(4),\n";
	echo "	#sec-devices .prov-list td:nth-child(4) {\n";
	echo "		width: 13%;\n";
	echo "		text-align: right;\n";
	echo "		}\n";
//one provisioning row: controls sit side by side and move onto a second line only
//when the card is too narrow to hold them, rather than overflowing or scrolling.
echo "	#sec-devices .prov-row {\n";
echo "		display: flex;\n";
echo "		flex-wrap: wrap;\n";
echo "		align-items: flex-end;\n";
echo "		gap: 4px 6px;\n";
echo "		padding: 3px 0;\n";
echo "		}\n";
//each item stacks its own label above its control, so a wrapped row still reads
//clearly with no column headers to line up against.
echo "	#sec-devices .prov-item {\n";
echo "		display: flex;\n";
echo "		flex-direction: column;\n";
echo "		min-width: 0;\n";
echo "		}\n";
echo "	#sec-devices .prov-lab {\n";
echo "		display: block;\n";
echo "		margin-bottom: 2px;\n";
echo "		opacity: 0.8;\n";
echo "		}\n";
//line number is a short list; address and template share what is left over
echo "	#sec-devices .prov-line select {\n";
echo "		width: auto;\n";
echo "		}\n";
//the basis covers the select plus its back button (255 + 26 + gap), not the select
//alone. sizing for the select only left no room for the button, which then spilled
//past the card edge by exactly its width - measured at 26px in chromium. accounting
//for the button lets flexbox wrap the row before anything can overflow.
echo "	#sec-devices .prov-addr {\n";
echo "		flex: 1 1 290px;\n";
echo "		}\n";
echo "	#sec-devices .prov-tmpl {\n";
echo "		flex: 1 1 140px;\n";
echo "		}\n";
//the address select and its back button stay together on one line
	echo "	#sec-devices .prov-inline {\n";
	echo "		display: flex;\n";
	echo "		align-items: center;\n";
	echo "		gap: 2px;\n";
	echo "		min-width: 0;\n";
	echo "		flex-wrap: wrap;\n";
	echo "		}\n";
//the template list fills the width its item is given; it never shrinks below the
//min-width set inline in the markup - that is what keeps a full uuid readable.
	echo "	#sec-devices .prov-tmpl select {\n";
	echo "		width: 100%;\n";
	echo "		}\n";
//the 'Line' column header is narrow (9% of the card). when the card is too narrow
//its text wraps onto two lines, which looks broken and makes the header row taller
//than the columns beside it. at that point the label is hidden instead: only the
//span is removed, never the th, so table-layout:fixed keeps every column - and the
//values below it - exactly where they are. the fit test itself is done in js because
//label-line measures 9px in ko-kr and 59px in pl-pl, so no fixed breakpoint could be
//correct for every language.
	echo "	#sec-devices .prov-list th .prov-head.no-fit {\n";
	echo "		display: none;\n";
	echo "		}\n";
//the address control shares a flex row with its back button, so it takes the
//remaining space rather than all of it - width:100% here pushes the button outside
//the card. the inline min-width still guards uuid readability.
	echo "	#sec-devices .prov-inline select {\n";
	echo "		flex: 1 1 auto;\n";
	echo "		min-width: min(" . $device_address_min_width . ", 100%);\n";
	echo "		width: auto;\n";
	echo "		}\n";
	echo "	#sec-devices .prov-inline input[type='button'] {\n";
	echo "		flex: 0 0 auto;\n";
	echo "		}\n";
//jump-link targets need clearance below the sticky action bar
echo "	.form_set[id^=\"sec-\"] {\n";
echo "		scroll-margin-top: 120px;\n";
echo "		}\n";

echo "	.extension-section-nav {\n";
echo "		display: block;\n";
echo "		padding: 4px 0 16px 0;\n";
echo "		font-size: 9pt;\n";
echo "		text-align: left;\n";
echo "		line-height: 2.3em;\n";
echo "		}\n";
echo "	.extension-section-nav a {\n";
echo "		display: inline-block;\n";
echo "		padding: 3px 11px;\n";
echo "		margin: 0 5px 2px 0;\n";
echo "		border: 1px solid " . $settings->get('theme', 'form_table_field_border_color', '#e5e9f0') . ";\n";
echo "		border-radius: 14px;\n";
echo "		white-space: nowrap;\n";
echo "		}\n";
//icon spacing inside the jump links - same 6px gap the tab strip uses.
echo "	.extension-section-nav a .fa-solid {\n";
echo "		margin-right: 6px;\n";
echo "	}\n";
echo "	.extension-section-nav a:hover {\n";
echo "		background: " . $settings->get('theme', 'form_table_label_background_color', '#e5e9f0') . ";\n";
echo "		}\n";
echo "	.extension-form-actions-bottom {\n";
echo "		text-align: right;\n";
echo "		padding: 6px 0 4px 0;\n";
echo "		}\n";
//xs: collapse to a single column, matching the theme's own breakpoint behaviour

//layout modes. the grid rules above ARE the 'grid' mode and are unchanged; list and
//tabs override only what differs, so all three share the same card markup, heading
//style, label/field styling and gutter. nothing in the markup is mode-specific - a
//template engine can render one partial and just switch the container class.
echo "	div.form_grid.layout-list,\n";
echo "	div.form_grid.layout-tabs {\n";
echo "		grid-template-columns: 1fr;\n";
echo "		}\n";
//tabs mode uses exactly the same panel geometry as list mode - see the shared rule
//above - and only adds the show/hide behaviour and the tab strip.
echo "	div.form_grid.layout-tabs > .extension-tab-panel {\n";
echo "		display: none;\n";
echo "		}\n";
echo "	div.form_grid.layout-tabs > .extension-tab-panel.is-active {\n";
echo "		display: grid;\n";
echo "		}\n";
//tab strip. the active tab is joined to the panel below it: it shares the panel's
//background and border colour, sits one pixel lower so its bottom edge overlaps the
//panel's top border instead of drawing a second line, and has no bottom border or
//bottom radius. inactive tabs carry no visible border (the 1px transparent border
//only keeps the box geometry stable between states); hover marks them instead.
//nudge: relative offset lifts the strip 2px above its layout position;
//the panel below is untouched, so the active tab sits flush with the card top.
echo "	.extension-tab-bar {\n";
echo "		display: flex;\n";
echo "		flex-wrap: wrap;\n";
echo "		gap: 4px;\n";
echo "		padding: 4px 0 0 0;\n";
echo "		position: relative;\n";
echo "		top: -2px;\n";
echo "		z-index: 2;\n";
echo "		margin-bottom: -1px;\n";
echo "		}\n";
echo "	.extension-tab-bar .extension-tab {\n";
echo "		display: inline-flex;\n";
echo "		align-items: center;\n";
echo "		padding: 8px 16px;\n";
echo "		border: 1px solid transparent;\n";
echo "		border-radius: 4px 4px 0 0;\n";
echo "		background: transparent;\n";
echo "		cursor: pointer;\n";
echo "		white-space: nowrap;\n";
echo "		font-family: inherit;\n";
echo "		font-size: inherit;\n";
echo "		color: inherit;\n";
echo "		position: relative;\n";
echo "		top: 1px;\n";
echo "		}\n";
echo "	.extension-tab-bar .extension-tab:hover {\n";
echo "		background: " . $settings->get('theme', 'form_table_label_background_color', '#e5e9f0') . ";\n";
echo "		}\n";
echo "	.extension-tab-bar .extension-tab.is-active {\n";
echo "		border-bottom: none;\n";
echo "		background: " . $settings->get('theme', 'card_background_color', '#ffffff') . ";\n";
echo "		border-color: " . $settings->get('theme', 'form_table_field_border_color', '#e5e9f0') . ";\n";
echo "		font-weight: bold;\n";
echo "		cursor: default;\n";
echo "		}\n";
echo "	.extension-tab-bar .extension-tab .fa-solid {\n";
echo "		margin-right: 6px;\n";
echo "		}\n";
//full-width panels (list and tabs) cap the width of a field's block-level content.
//only applied where the markup opts in with the 'narrow' class on a field cell -
//currently the assigned-users list and the device provisioning card - so a template
//engine can apply the same behaviour to any future field by adding that one class.
//the field CELL itself is left full width on purpose: it carries the theme's field
//background, and narrowing it would break the continuous coloured band the other
//rows form down the card. only the content inside is capped.
//specificity note: this must out-specify '.form_set > .field table.user_list'
//(0,3,1), which sets width/max-width 100%. five classes here beat it.
echo "	div.form_grid.layout-list .form_set > .field.narrow > *,\n";
echo "	div.form_grid.layout-tabs .form_set > .field.narrow > * {\n";
echo "		max-width: " . $narrow_field_width . ";\n";
echo "		}\n";
//a capped table still needs its columns to share the reduced width rather than
//overflow it; width:100% plus the max-width above resolves to 500px.
echo "	div.form_grid.layout-list .form_set > .field.narrow > table,\n";
echo "	div.form_grid.layout-tabs .form_set > .field.narrow > table {\n";
echo "		width: 100%;\n";
echo "		}\n";
//the assigned-lines table needs its own pair of rules. the rule that sizes it
//#sec-devices > .field > table.prov-list carries an ID (specificity 1,2,1), and an
//ID outranks any number of classes, so the class-only cap above is ignored for it -
//measured at 1196px uncapped while the users list capped correctly at 500px. this
//this rule carries that same ID plus four more classes (0,5,2 vs 0,2,1 counting the
//element selectors), so it out-specifies the original outright rather than relying on
//source order - verified by measuring: uncapped 1196px before, 500px after.
echo "	div.form_grid.layout-list #sec-devices > .field.narrow > table.prov-list,\n";
echo "	div.form_grid.layout-tabs #sec-devices > .field.narrow > table.prov-list {\n";
echo "		max-width: " . $narrow_field_width . ";\n";
echo "		width: 100%;\n";
echo "		}\n";
echo "</style>\n";
echo "<script type=\"text/javascript\" language=\"JavaScript\">\n";
echo "\n";
echo "	//tabs layout only: switch the visible panel. panels are hidden with a class rather
	//than inline styles, matching the server-side render, so the markup and this script
	//never disagree about which panel is open. values in hidden panels stay in the form
	//and submit unchanged - nothing here removes or clears a field.
	function extension_tab_select(target) {
		var grid = document.querySelector('.form_grid.layout-tabs');
		if (grid === null) { return; }
		var panels = grid.querySelectorAll(':scope > .extension-tab-panel');
		for (var i = 0; i < panels.length; i++) {
			panels[i].classList.toggle('is-active', panels[i].id === target);
		}
		var bar = document.querySelector('.extension-tab-bar');
		if (bar !== null) {
			var tabs = bar.querySelectorAll('.extension-tab');
			for (var j = 0; j < tabs.length; j++) {
				var on = tabs[j].getAttribute('data-target') === target;
				tabs[j].classList.toggle('is-active', on);
				tabs[j].setAttribute('aria-selected', on ? 'true' : 'false');
				tabs[j].tabIndex = on ? 0 : -1;
			}
		}
	}

	function extension_tabs_init() {
		var bar = document.querySelector('.extension-tab-bar');
		if (bar === null) { return; }
		bar.addEventListener('click', function (e) {
			var tab = e.target.closest ? e.target.closest('.extension-tab') : null;
			if (tab !== null && tab.getAttribute('data-target')) {
				extension_tab_select(tab.getAttribute('data-target'));
			}
		});
		//arrow-key navigation across the strip, as expected of a tablist
		bar.addEventListener('keydown', function (e) {
			var keys = ['ArrowRight', 'ArrowLeft', 'Home', 'End'];
			if (keys.indexOf(e.key) === -1) { return; }
			var tabs = bar.querySelectorAll('.extension-tab');
			if (tabs.length === 0) { return; }
			var index = -1;
			for (var i = 0; i < tabs.length; i++) {
				if (tabs[i].classList.contains('is-active')) { index = i; break; }
			}
			if (index === -1) { return; }
			e.preventDefault();
			var next = index;
			if (e.key === 'ArrowRight') { next = (index + 1) % tabs.length; }
			if (e.key === 'ArrowLeft') { next = (index - 1 + tabs.length) % tabs.length; }
			if (e.key === 'Home') { next = 0; }
			if (e.key === 'End') { next = tabs.length - 1; }
			extension_tab_select(tabs[next].getAttribute('data-target'));
			tabs[next].focus();
		});
	}

	document.addEventListener('DOMContentLoaded', extension_tabs_init);

	//toggle a logical form row: in the grid layout each row is two elements\n";
echo "	function extension_toggle_rows(name, show) {\n";
echo "		var cells = document.querySelectorAll('.' + name);\n";
echo "		for (var i = 0; i < cells.length; i++) {\n";
echo "			cells[i].style.display = show ? '' : 'none';\n";
echo "		}\n";
echo "	}\n";
echo "	\n";
echo "	//show/hide the transcription prompt fields as a pair. they are only hidden,\n";
echo "	//never removed from the form, so their stored values keep submitting unchanged\n";
echo "	//when transcription is switched off.\n";
echo "	function extension_toggle_transcription() {\n";
echo "	var transcription = document.getElementById('voicemail_transcription_enabled');\n";
echo "	var custom_prompt = document.getElementById('voicemail_transcription_prompt_enabled');\n";
echo "	if (transcription === null) { return; }\n";
echo "	var transcription_on = transcription.value === 'true';\n";
echo "	extension_toggle_rows('voicemail-prompt-controls-row', transcription_on);\n";
echo "	//the prompt text itself needs both switches on before it is shown\n";
echo "	var show_prompt = transcription_on && custom_prompt !== null && custom_prompt.value === 'true';\n";
echo "	extension_toggle_rows('voicemail-prompt-row', show_prompt);\n";
echo "	}\n";
echo "	\n";
echo "function copy_extension() {\n";
echo "	var new_ext = prompt('" . $text['message-extension'] . "');\n";
echo "	if (new_ext != null) {\n";
echo "		if (!isNaN(new_ext)) {\n";
echo "			document.location.href='extension_copy.php?id=" . escape($extension_uuid ?? '') . "&ext=' + new_ext + '" . ($query_string ? '&'.$query_string : '') . '&'.$token_copy['name'].'='.$token_copy['hash'] . "';\n";
echo "		}\n";
echo "		else {\n";
echo "			var new_number_alias = prompt('" . $text['message-number_alias'] . "');\n";
echo "			if (new_number_alias != null) {\n";
echo "				if (!isNaN(new_number_alias)) {\n";
echo "					document.location.href='extension_copy.php?id=" . escape($extension_uuid ?? '') . "&ext=' + new_ext + '&alias=' + new_number_alias + '" . ($query_string ? '&'.$query_string : '') . '&'.$token_copy['name'].'='.$token_copy['hash'] . "';\n";
echo "				}\n";
echo "			}\n";
echo "		}\n";
echo "	}\n";
echo "}\n";
echo "</script>";

echo "<form method='post' name='frm' id='frm'>\n";

echo "<div class='action_bar' id='action_bar'>\n";
echo "	<div class='heading'>";
if ($action == "add") {
	echo "<b>" . $text['header-extension-add'] . "</b>";
}
if ($action == "update") {
	echo "<b>" . $text['header-extension-edit'] . "</b>";
}
echo 	"</div>\n";
echo "	<div class='actions'>\n";
echo button::create(['type' => 'button', 'label' => $text['button-back'], 'icon' => $settings->get('theme', 'button_icon_back'), 'id' => 'btn_back', 'link' => 'extensions.php'.($query_string ? '?'.$query_string : '')]);
if ($action == 'update') {
	$button_margin = 'margin-left: 15px;';
	if (permission_exists('xml_cdr_view')) {
		echo button::create(['type' => 'button', 'label' => $text['button-cdr'], 'icon' => 'info-circle', 'style' => ($button_margin ?? ''), 'link' => '../xml_cdr/xml_cdr.php?extension_uuid=' . urlencode($extension_uuid)]);
		unset($button_margin);
	}
	if (permission_exists('follow_me') || permission_exists('call_forward') || permission_exists('do_not_disturb')) {
		echo button::create(['type' => 'button', 'label' => $text['button-call_forward'], 'icon' => 'diagram-project', 'style' => ($button_margin ?? ''), 'link' => '../call_forward/call_forward_edit.php?id=' . urlencode($extension_uuid)]);
		unset($button_margin);
	}
	if (permission_exists('extension_setting_view')) {
		echo button::create(['type' => 'button', 'label' => $text['button-settings'], 'icon' => $settings->get('theme', 'button_icon_settings'), 'id' => 'btn_settings', 'style' => '', 'link' => PROJECT_PATH . '/app/extension_settings/extension_settings.php?id=' . urlencode($extension_uuid)]);
	}
	if (permission_exists('extension_copy')) {
		echo button::create(['type' => 'button', 'label' => $text['button-copy'], 'icon' => $settings->get('theme', 'button_icon_copy'), 'id' => 'btn_copy', 'style' => 'margin-left: 15px;', 'onclick' => "copy_extension();"]);
	}
}
if (permission_exists('extension_add') || permission_exists('extension_edit')) {
	echo button::create(['type' => 'button', 'label' => $text['button-save'], 'icon' => $settings->get('theme', 'button_icon_save'), 'id' => 'btn_save', 'style' => 'margin-left: 15px;', 'onclick' => 'submit_form();']);
}
echo "	</div>\n";
echo "	<div style='clear: both;'></div>\n";
echo "</div>\n";

//section navigation. Built from the same registry the card headings use, and only
//after visibility has been computed, so a link can never point at a group that was
//not rendered. grid/list modes get jump links; tabs mode gets buttons that switch
//panels, because in that mode every panel is on one page and jumping is meaningless.
$extension_section_nav = '';
foreach ($extension_form_sections as $extension_form_section) {
	if (empty($extension_form_section['visible'])) {
		continue;
	}
	if ($extension_form_layout === 'tabs') {
		$is_active = ($extension_form_section['id'] === $extension_form_first_visible);
		$extension_section_nav .= "<button type='button' class='extension-tab" . ($is_active ? " is-active" : "") . "'"
			. " id='tab-" . escape($extension_form_section['id']) . "'"
			. " data-target='" . escape($extension_form_section['id']) . "'"
			. ($is_active ? " aria-selected='true'" : " aria-selected='false'")
			. " tabindex='" . ($is_active ? "0" : "-1") . "'>"
			. "<span class='fa-solid fa-" . escape($extension_form_section['icon']) . " fa-fw'></span>"
			. $extension_form_section['title']
			. "</button>\n";
	} else {
	$extension_section_nav .= "<a href='#" . escape($extension_form_section['id']) . "'>"
		. "<span class='fa-solid fa-" . escape($extension_form_section['icon']) . " fa-fw'></span>"
		. $extension_form_section['title'] . "</a>\n";
	}
}
if ($extension_section_nav !== '') {
	$nav_class = ($extension_form_layout === 'tabs') ? 'extension-tab-bar' : 'extension-section-nav';
	echo "<div class='" . $nav_class . "' role='" . (($extension_form_layout === 'tabs') ? "tablist" : "") . "'>\n";
	echo $extension_section_nav;
	echo "</div>\n";
}

//one container holds every group; the layout modifier class selects how the panels are
//arranged. grid mode is unchanged from before: the browser places the cards side by side
//(or stacked) according to available width - same approach as core/contacts/contact_edit.php.
echo "<div class='form_grid layout-" . escape($extension_form_layout) . "'>\n";

extension_section_open('sec-general');
echo "<div class='label required'>\n";
echo "    " . $text['label-extension'] . "\n";
echo "</div>\n";
echo "<div class='field'>\n";
if ($action == "add" || permission_exists("extension_extension")) {
	echo "    <input class='formfld' type='text' name='extension' autocomplete='new-password' maxlength='255' value=\"" . escape($extension ?? '') . "\" required='required' placeholder=\"" . $settings->get('extension', 'extension_range', '') . "\">\n";
	echo "    <input type='text' style='display: none;' disabled='disabled'>\n"; //help defeat browser auto-fill
	echo "<br />\n";
	echo $text['description-extension'] . "\n";
} else {
	echo escape($extension);
}
echo "</div>\n";

if (permission_exists('number_alias')) {
	echo "<div class='label'>\n";
	echo "    " . $text['label-number_alias'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <input class='formfld' type='number' name='number_alias' autocomplete='new-password' maxlength='255' min='0' step='1' value=\"" . escape($number_alias ?? '') . "\">\n";
	echo "    <input type='text' style='display: none;' disabled='disabled'>\n"; //help defeat browser auto-fill
	echo "<br />\n";
	echo $text['description-number_alias'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_password') && $action == "update") {
	echo "<div class='label required'>\n";
	echo "    " . $text['label-password'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <input type='password' style='display: none;' disabled='disabled'>\n"; //help defeat browser auto-fill
	echo "    <input class='formfld password' type='password' name='password' id='password' autocomplete='new-password' onmouseover=\"this.type='text';\" onfocus=\"this.type='text';\" onmouseout=\"if (!$(this).is(':focus')) { this.type='password'; }\" onblur=\"this.type='password';\" maxlength='50' value=\"" . escape($password ?? '') . "\">\n";
	echo "    <br />\n";
	echo "    " . $text['description-password'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_user_edit')) {
	echo "		<div class='label'>" . ($action == "update" ? $text['label-users'] : $text['label-user']) . "</div>";
	echo "		<div class='field narrow'>";
	if (!empty($assigned_users) && is_array($assigned_users) && @sizeof($assigned_users) != 0 && $action == "update") {
		echo "		<table class='user_list'>\n";
		foreach ($assigned_users as $field) {
			echo "		<tr>\n";
			echo "			<td class='vtable'><a href='/core/users/user_edit.php?id=" . escape($field['user_uuid']) . "'>" . escape($field['username']) . "</a></td>\n";
			echo "			<td>\n";
			echo "				<a href='#' onclick=\"if (confirm('" . $text['confirm-delete'] . "')) { document.getElementById('delete_type').value = 'user'; document.getElementById('delete_uuid').value = '" . $field['user_uuid'] . "'; document.getElementById('frm').submit(); }\" alt='" . $text['button-delete'] . "'>$v_link_label_delete</a>\n";
			echo "			</td>\n";
			echo "		</tr>\n";
		}
		echo "		</table>\n";
		echo "		<br />\n";
	}
	if (is_array($users) && @sizeof($users) != 0) {
		echo "			<select name='extension_users[0][user_uuid]' id='user_uuid' class='formfld' style='width: auto;'>\n";
		echo "			<option value=''></option>\n";
		foreach ($users as $field) {
			echo "			<option value='" . escape($field['user_uuid']) . "'>" . escape($field['username']) . "</option>\n";
		}
		echo "			</select>";
		if ($action == "update") {
			echo button::create(['type' => 'submit', 'label' => $text['button-add'], 'icon' => $settings->get('theme', 'button_icon_add')]);
		}
		echo "			<br>\n";
	}
	echo "			" . $text['description-user_list'] . "\n";
	echo "			<br />\n";
	echo "		</div>";
}

if ($action == "add") {
	echo "<div class='label'>\n";
	echo "    " . $text['label-range'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <select class='formfld' name='range'>\n";
	echo "    <option value='1'>1</option>\n";
	echo "    <option value='2'>2</option>\n";
	echo "    <option value='3'>3</option>\n";
	echo "    <option value='4'>4</option>\n";
	echo "    <option value='5'>5</option>\n";
	echo "    <option value='6'>6</option>\n";
	echo "    <option value='7'>7</option>\n";
	echo "    <option value='8'>8</option>\n";
	echo "    <option value='9'>9</option>\n";
	echo "    <option value='10'>10</option>\n";
	echo "    <option value='15'>15</option>\n";
	echo "    <option value='20'>20</option>\n";
	echo "    <option value='25'>25</option>\n";
	echo "    <option value='30'>30</option>\n";
	echo "    <option value='35'>35</option>\n";
	echo "    <option value='40'>40</option>\n";
	echo "    <option value='45'>45</option>\n";
	echo "    <option value='50'>50</option>\n";
	echo "    <option value='75'>75</option>\n";
	echo "    <option value='100'>100</option>\n";
	echo "    <option value='150'>150</option>\n";
	echo "    <option value='200'>200</option>\n";
	echo "    <option value='250'>250</option>\n";
	echo "    <option value='500'>500</option>\n";
	echo "    <option value='750'>750</option>\n";
	echo "    <option value='1000'>1000</option>\n";
	echo "    <option value='5000'>5000</option>\n";
	echo "    </select>\n";
	echo "<br />\n";
	echo $text['description-range'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_language')) {
	echo "<div class='label'>\n";
	echo "	" . $text['label-language'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "  <select class='formfld' type='text' name='extension_language'>\n";
	echo "		<option></option>\n";
	if (!empty($extension_language) && !empty($extension_dialect) && !empty($extension_voice)) {
		$language_formatted = $extension_language . "-" . $extension_dialect . " " . $extension_voice;
		echo "		<option value='" . escape($extension_language . '/' . $extension_dialect . '/' . $extension_voice) . "' selected='selected'>" . escape($language_formatted) . "</option>\n";
	}
	if (!empty($language_paths)) {
		foreach ($language_paths as $key => $language_variables) {
			$language_variables = explode('/', $language_paths[$key]);
			$language = $language_variables[0];
			$dialect = $language_variables[1];
			$voice = $language_variables[2];
			if (empty($language_formatted) || $language_formatted != $language . '-' . $dialect . ' ' . $voice) {
				echo "		<option value='" . $language . "/" . $dialect . "/" . $voice . "'>" . $language . "-" . $dialect . " " . $voice . "</option>\n";
			}
		}
	}
	echo "  </select>\n";
	echo "<br />\n";
	echo $text['description-language'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_type')) {
	echo "<div class='label'>\n";
	echo "	" . $text['label-extension_type'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<select class='formfld' name='extension_type' id='extension_type'>\n";
	echo "		<option value='default' " . (($extension_type == "default") ? "selected='selected'" : null) . ">" . $text['label-default'] . "</option>\n";
	echo "		<option value='virtual' " . (($extension_type == "virtual") ? "selected='selected'" : null) . ">" . $text['label-virtual'] . "</option>\n";
	echo "	</select>\n";
	echo "<br />\n";
	echo $text['description-extension_type'] . "\n";
	echo "</div>\n";
}

	if (permission_exists('extension_enabled')) {
		echo "<div class='label required'>\n";
		echo "    " . $text['label-enabled'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if ($input_toggle_style_switch) {
			echo "	<span class='switch'>\n";
		}
		echo "	<select class='formfld' id='enabled' name='enabled'>\n";
		echo "		<option value='true' " . ($enabled == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
		echo "		<option value='false' " . ($enabled == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
		echo "	</select>\n";
		if ($input_toggle_style_switch) {
			echo "		<span class='slider'></span>\n";
			echo "	</span>\n";
		}
		echo "<br />\n";
		echo $text['description-enabled'] . "\n";
		echo "</div>\n";
	}

echo "<div class='label'>\n";
echo "    " . $text['label-description'] . "\n";
echo "</div>\n";
echo "<div class='field'>\n";
echo "    <input type='text' class='formfld' name='description' value=\"" . escape($description ?? '') . "\">\n";
echo "<br />\n";
echo $text['description-description'] . "\n";
echo "</div>\n";

extension_section_close();

if ($caller_id_section_visible) {
	extension_section_open('sec-caller-id');
	if (permission_exists("effective_caller_id_name")) {
		echo "<div class='label'" . extension_label_suffix($effective_caller_id_name_cell) . ">\n";
		echo "    " . $text['label-effective_caller_id_name'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='effective_caller_id_name' maxlength='255' value=\"" . escape($effective_caller_id_name ?? '') . "\"" . $effective_caller_id_name_required . ">\n";
		echo "<br />\n";
		echo $text['description-effective_caller_id_name'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists("effective_caller_id_number")) {
		echo "<div class='label'" . extension_label_suffix($effective_caller_id_number_cell) . ">\n";
		echo "    " . $text['label-effective_caller_id_number'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='effective_caller_id_number' min='0' step='1' maxlength='255' value=\"" . escape($effective_caller_id_number ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-effective_caller_id_number'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists("outbound_caller_id_name")) {
		echo "<div class='label'" . extension_label_suffix($outbound_caller_id_name_cell) . ">\n";
		echo "    " . $text['label-outbound_caller_id_name'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if (permission_exists('outbound_caller_id_select')) {
			if (!empty($destinations)) {
				echo "	<select name='outbound_caller_id_name' id='outbound_caller_id_name' class='formfld'" . $outbound_caller_id_name_required . ">\n";
				echo "	<option value=''></option>\n";
				foreach ($destinations as $row) {
					if (!empty($row["destination_caller_id_name"])) {
						if (!empty($outbound_caller_id_name) && $row["destination_caller_id_name"] == $outbound_caller_id_name) {
							echo "		<option value='" . escape($row["destination_caller_id_name"]) . "' selected='selected'>" . escape($row["destination_caller_id_name"]) . "</option>\n";
						} else {
							echo "		<option value='" . escape($row["destination_caller_id_name"]) . "'>" . escape($row["destination_caller_id_name"]) . "</option>\n";
						}
					}
				}
				echo "		</select>\n";
				echo "<br />\n";
				echo $text['description-outbound_caller_id_name-select'] . "\n";
			} else {
				echo "	<input type='button' class='btn' name='' alt=\"" . $text['button-add'] . "\" onclick=\"window.location='" . PROJECT_PATH . "/app/destinations/destinations.php'\" value='" . $text['button-add'] . "'>\n";
			}
		} else {
			echo "    <input class='formfld' type='text' name='outbound_caller_id_name' maxlength='255' value=\"" . escape($outbound_caller_id_name ?? '') . "\"" . $outbound_caller_id_name_required . ">\n";
			echo "<br />\n";
			echo $text['description-outbound_caller_id_name-custom'] . "\n";
		}
		echo "</div>\n";
	}

	if (permission_exists("outbound_caller_id_number")) {
		echo "<div class='label'" . extension_label_suffix($outbound_caller_id_number_cell) . ">\n";
		echo "    " . $text['label-outbound_caller_id_number'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if (permission_exists('outbound_caller_id_select')) {
			if (!empty($destinations)) {
				echo "	<select name='outbound_caller_id_number' id='outbound_caller_id_number' class='formfld'" . $outbound_caller_id_number_required . ">\n";
				echo "	<option value=''></option>\n";
				foreach ($destinations as $row) {
					$tmp = $row["destination_caller_id_number"];
					if (empty($tmp)) {
						$tmp = $row["destination_number"];
					}
					if (!empty($tmp)) {
						if (!empty($outbound_caller_id_number) && $outbound_caller_id_number == $tmp) {
							echo "		<option value='" . escape($tmp) . "' selected='selected'>" . escape($tmp) . "</option>\n";
						} else {
							echo "		<option value='" . escape($tmp) . "'>" . escape($tmp) . "</option>\n";
						}
					}
				}
				echo "		</select>\n";
				echo "<br />\n";
				echo $text['description-outbound_caller_id_number-select'] . "\n";
			} else {
				echo "	<input type='submit' class='btn' name='' alt=\"" . $text['button-add'] . "\" onclick=\"window.location='" . PROJECT_PATH . "/app/destinations/destinations.php'\" value='" . $text['button-add'] . "'>\n";
			}
		} else {
			echo "    <input class='formfld' type='text' name='outbound_caller_id_number' maxlength='255' min='0' step='1' value=\"" . escape($outbound_caller_id_number ?? '') . "\"" . $outbound_caller_id_number_required . ">\n";
			echo "<br />\n";
			echo $text['description-outbound_caller_id_number-custom'] . "\n";
		}
		echo "</div>\n";
	}

	if (permission_exists("emergency_caller_id_name")) {
		echo "<div class='label'" . extension_label_suffix($emergency_caller_id_name_cell) . ">\n";
		echo "    " . $text['label-emergency_caller_id_name'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if (permission_exists('emergency_caller_id_select')) {
			if (!empty($emergency_destinations)) {
				echo "	<select name='emergency_caller_id_name' id='emergency_caller_id_name' class='formfld'" . $emergency_caller_id_name_required . ">\n";
				echo "		<option value=''></option>\n";
				foreach ($emergency_destinations as $row) {
					$tmp = $row["destination_caller_id_name"];
					if (empty($tmp)) {
						$tmp = $row["destination_description"];
					}
					if (!empty($tmp)) {
						if ($emergency_caller_id_name == $tmp) {
							echo "		<option value='" . escape($tmp) . "' selected='selected'>" . escape($tmp) . "</option>\n";
						} else {
							echo "		<option value='" . escape($tmp) . "'>" . escape($tmp) . "</option>\n";
						}
					}
				}
				echo "	</select>\n";
			} else {
				echo "	<input type=\"button\" class=\"btn\" name=\"\" alt=\"" . $text['button-add'] . "\" onclick=\"window.location='" . PROJECT_PATH . "/app/destinations/destinations.php'\" value='" . $text['button-add'] . "'>\n";
			}
		} else {
			echo "	<input class='formfld' type='text' name='emergency_caller_id_name' maxlength='255' value=\"" . escape($emergency_caller_id_name ?? '') . "\"" . $emergency_caller_id_name_required . ">\n";
		}
		echo "<br />\n";
		if (permission_exists('outbound_caller_id_select') && count($destinations) > 0) {
			echo $text['description-emergency_caller_id_name-select'] . "\n";
		} else {
			echo $text['description-emergency_caller_id_name'] . "\n";
		}
		echo "</div>\n";
	}

	if (permission_exists("emergency_caller_id_number")) {
		echo "<div class='label'" . extension_label_suffix($emergency_caller_id_number_cell) . ">\n";
		echo "    " . $text['label-emergency_caller_id_number'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if (permission_exists('emergency_caller_id_select')) {
			if (!empty($emergency_destinations)) {
				echo "	<select name='emergency_caller_id_number' id='emergency_caller_id_number' class='formfld'>\n";
				if (permission_exists('emergency_caller_id_select_empty')) {
					echo "		<option value=''></option>\n";
				}
				foreach ($emergency_destinations as $row) {
					$tmp = $row["destination_caller_id_number"];
					if (empty($tmp)) {
						$tmp = $row["destination_number"];
					}
					if (!empty($tmp)) {
						if ($emergency_caller_id_number == $tmp) {
							echo "		<option value='" . escape($tmp) . "' selected='selected'>" . escape($tmp) . "</option>\n";
						} else {
							echo "		<option value='" . escape($tmp) . "'>" . escape($tmp) . "</option>\n";
						}
					}
				}
				echo "		</select>\n";
			} else {
				echo "	<input type=\"button\" class=\"btn\" name=\"\" alt=\"" . $text['button-add'] . "\" onclick=\"window.location='" . PROJECT_PATH . "/app/destinations/destinations.php'\" value='" . $text['button-add'] . "'>\n";
			}
		} else {
			echo "    <input class='formfld' type='text' name='emergency_caller_id_number' maxlength='255' min='0' step='1' value=\"" . escape($emergency_caller_id_number ?? '') . "\">\n";
		}
		echo "<br />\n";
		if (permission_exists('emergency_caller_id_select') && !empty($emergency_destinations)) {
			echo $text['description-emergency_caller_id_number-select'] . "\n";
		} elseif (permission_exists('outbound_caller_id_select') && !empty($destinations)) {
			echo $text['description-emergency_caller_id_number-select'] . "\n";
		} else {
			echo $text['description-emergency_caller_id_number'] . "\n";
		}
		echo "</div>\n";
	}

	extension_section_close();
}

if (permission_exists('extension_directory')) {
	extension_section_open('sec-directory');
	echo "<div class='label'>\n";
	echo "    " . $text['label-directory_full_name'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <input class='formfld' type='text' name='directory_first_name' maxlength='255' value=\"" . escape($directory_first_name ?? '') . "\">\n";
	echo "    <input class='formfld' type='text' name='directory_last_name' maxlength='255' value=\"" . escape($directory_last_name ?? '') . "\">\n";
	echo "<br />\n";
	echo $text['description-directory_full_name'] . "\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "    " . $text['label-directory_visible'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if ($input_toggle_style_switch) {
		echo "	<span class='switch'>\n";
	}
	echo "	<select class='formfld' id='directory_visible' name='directory_visible'>\n";
	echo "		<option value='true' " . ($directory_visible == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
	echo "		<option value='false' " . ($directory_visible == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
	echo "	</select>\n";
	if ($input_toggle_style_switch) {
		echo "		<span class='slider'></span>\n";
		echo "	</span>\n";
	}
	echo "<br />\n";
	echo $text['description-directory_visible'] . "\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "    " . $text['label-directory_exten_visible'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if ($input_toggle_style_switch) {
		echo "	<span class='switch'>\n";
	}
	echo "	<select class='formfld' id='directory_exten_visible' name='directory_exten_visible'>\n";
	echo "		<option value='true' " . ($directory_exten_visible == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
	echo "		<option value='false' " . ($directory_exten_visible == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
	echo "	</select>\n";
	if ($input_toggle_style_switch) {
		echo "		<span class='slider'></span>\n";
		echo "	</span>\n";
	}
	echo "<br />\n";
	echo $text['description-directory_exten_visible'] . "\n";
	echo "</div>\n";
	extension_section_close();
}

extension_section_open('sec-calling');
echo "<div class='label'>\n";
echo "	" . $text['label-call_timeout'] . "\n";
echo "</div>\n";
echo "<div class='field'>\n";
echo "	<input class='formfld' type='number' name='call_timeout' maxlength='255' min='1' step='1' value=\"" . escape($call_timeout ?? '') . "\">\n";
echo "<br />\n";
echo $text['description-call_timeout'] . "\n";
echo "</div>\n";

if (permission_exists("extension_call_group")) {
	echo "<div class='label'>\n";
	echo "	" . $text['label-call_group'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if (!empty($settings->get('call_group', 'name')) && is_array($settings->get('call_group', 'name'))) {
		echo "	<select class='formfld' name='call_group'>\n";
		echo "		<option value=''></option>\n";
		foreach ($settings->get('call_group', 'name') as $name) {
			if ($name == $call_group) {
				echo "		<option value='" . escape($name) . "' selected='selected'>" . escape($name) . "</option>\n";
			} else {
				echo "		<option value='" . escape($name) . "'>" . escape($name) . "</option>\n";
			}
		}
		echo "	</select>\n";
	} else {
		echo "	<input class='formfld' type='text' name='call_group' maxlength='255' value=\"" . escape($call_group ?? '') . "\">\n";
	}
	echo "<br />\n";
	echo $text['description-call_group'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_call_screen')) {
	echo "<div class='label'>\n";
	echo "    " . $text['label-call_screen_enabled'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if ($input_toggle_style_switch) {
		echo "	<span class='switch'>\n";
	}
	echo "	<select class='formfld' id='call_screen_enabled' name='call_screen_enabled'>\n";
	echo "		<option value='true' " . ($call_screen_enabled == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
	echo "		<option value='false' " . ($call_screen_enabled == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
	echo "	</select>\n";
	if ($input_toggle_style_switch) {
		echo "		<span class='slider'></span>\n";
		echo "	</span>\n";
	}
	echo "<br />\n";
	echo $text['description-call_screen_enabled'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_user_record')) {
	echo "<div class='label'>\n";
	echo "    " . $text['label-user_record'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <select class='formfld' name='user_record'>\n";
	echo "    <option value=''>" . $text['label-user_record_none'] . "</option>\n";
	if ($user_record == "all") {
		echo "    <option value='all' selected='selected'>" . $text['label-user_record_all'] . "</option>\n";
	} else {
		echo "    <option value='all'>" . $text['label-user_record_all'] . "</option>\n";
	}
	if ($user_record == "local") {
		echo "    <option value='local' selected='selected'>" . $text['label-user_record_local'] . "</option>\n";
	} else {
		echo "    <option value='local'>" . $text['label-user_record_local'] . "</option>\n";
	}
	if ($user_record == "inbound") {
		echo "    <option value='inbound' selected='selected'>" . $text['label-user_record_inbound'] . "</option>\n";
	} else {
		echo "    <option value='inbound'>" . $text['label-user_record_inbound'] . "</option>\n";
	}
	if ($user_record == "outbound") {
		echo "    <option value='outbound' selected='selected'>" . $text['label-user_record_outbound'] . "</option>\n";
	} else {
		echo "    <option value='outbound'>" . $text['label-user_record_outbound'] . "</option>\n";
	}
	echo "    </select>\n";
	echo "<br />\n";
	echo $text['description-user_record'] . "\n";
	echo "</div>\n";
}

if (is_dir(dirname(__DIR__, 2) . '/app/music_on_hold') && permission_exists('extension_hold_music')) {
	echo "<div class='label'>\n";
	echo "	" . $text['label-hold_music'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	$options = '';
	$moh = new switch_music_on_hold;
	echo $moh->select('hold_music', $hold_music ?? '', $options);
	echo "	<br />\n";
	echo $text['description-hold_music'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_toll')) {
	echo "<div class='label'>\n";
	echo "    " . $text['label-toll_allow'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if (!empty($_SESSION['toll allow']['name']) && is_array($_SESSION['toll allow']['name'])) {
		echo "	<select class='formfld' name='toll_allow' id='toll_allow'>\n";
		echo "		<option value=''></option>\n";
		foreach ($_SESSION['toll allow']['name'] as $name) {
			if ($name == $toll_allow) {
				echo "		<option value='" . escape($name) . "' selected='selected'>" . escape($name) . "</option>\n";
			} else {
				echo "		<option value='" . escape($name) . "'>" . escape($name) . "</option>\n";
			}
		}
		echo "	</select>\n";
	} else {
		echo "    <input class='formfld' type='text' name='toll_allow' maxlength='255' value=\"" . escape($toll_allow ?? '') . "\">\n";
	}
	echo "<br />\n";
	echo $text['description-toll_allow'] . "\n";
	echo "</div>\n";
}

if (permission_exists('extension_missed_call')) {
	echo "<div class='label'>\n";
	echo "    " . $text['label-missed_call'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <select class='formfld' name='missed_call_app' id='missed_call_app' onchange=\"if (this.selectedIndex != 0) { document.getElementById('missed_call_data').style.display = ''; document.getElementById('missed_call_data').focus(); } else { document.getElementById('missed_call_data').style.display='none'; }\">\n";
	echo "		<option value=''></option>\n";
	echo "    	<option value='email' " . ((!empty($missed_call_app) && $missed_call_app == "email" && !empty($missed_call_data) && !empty($missed_call_data)) ? "selected='selected'" : null) . ">" . $text['label-email'] . "</option>\n";
	//echo "    	<option value='text' ".(($missed_call_app == "text" && !empty($missed_call_data)) ? "selected='selected'" : null).">".$text['label-text']."</option>\n";
	//echo "    	<option value='url' ".(($missed_call_app == "url" && !empty($missed_call_data)) ? "selected='selected'" : null).">".$text['label-url']."</option>\n";
	echo "    </select>\n";
	$missed_call_data = !empty($missed_call_app) && $missed_call_app == 'text' ? format_phone($missed_call_data ?? '') : $missed_call_data ?? '';
	echo "    <input class='formfld' type='text' name='missed_call_data' id='missed_call_data' maxlength='255' value=\"" . escape($missed_call_data ?? '') . "\" style='min-width: 200px; width: 200px; " . ((empty($missed_call_app) || empty($missed_call_data)) ? "display: none;" : null) . "'>\n";
	echo "<br />\n";
	echo $text['description-missed_call'] . "\n";
	echo "</div>\n";
}

extension_section_close();


if ($voicemail_card_visible) {
	extension_section_open('sec-voicemail');
if (permission_exists('voicemail_edit') && is_dir(dirname(__DIR__, 2) . '/app/voicemails')) {
	echo "<div class='label'>\n";
	echo "    " . $text['label-voicemail_password'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <input type='password' style='display: none;' disabled='disabled'>\n"; //help defeat browser auto-fill
	echo "    <input class='formfld' type='password' name='voicemail_password' id='voicemail_password' autocomplete='new-password' onmouseover=\"this.type='text';\" onfocus=\"this.type='text';\" onmouseout=\"if (!$(this).is(':focus')) { this.type='password'; }\" onblur=\"this.type='password';\" maxlength='255' value='" . escape($voicemail_password ?? '') . "'>\n";
	echo "    <br />\n";
	echo "    " . $text['description-voicemail_password'] . "\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "    " . $text['label-voicemail_enabled'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if ($input_toggle_style_switch) {
		echo "	<span class='switch'>\n";
	}
	echo "	<select class='formfld' id='voicemail_enabled' name='voicemail_enabled'>\n";
	echo "		<option value='true' " . ($voicemail_enabled == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
	echo "		<option value='false' " . ($voicemail_enabled == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
	echo "	</select>\n";
	if ($input_toggle_style_switch) {
		echo "		<span class='slider'></span>\n";
		echo "	</span>\n";
	}
	echo "<br />\n";
	echo $text['description-voicemail_enabled'] . "\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "    " . $text['label-voicemail_mail_to'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <input class='formfld' type='text' name='voicemail_mail_to' maxlength='1024' value=\"" . escape($voicemail_mail_to ?? '') . "\">\n";
	echo "<br />\n";
	echo $text['description-voicemail_mail_to'] . "\n";
	echo "</div>\n";

	if (permission_exists('voicemail_transcription_enabled') && $transcribe_enabled) {
		echo "<div class='label'>\n";
		echo "	" . $text['label-voicemail_transcription_enabled'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if ($input_toggle_style_switch) {
			echo "	<span class='switch'>\n";
		}
		echo "	<select class='formfld' id='voicemail_transcription_enabled' name='voicemail_transcription_enabled' onchange=\"extension_toggle_transcription();\">\n";
		echo "		<option value='true' " . ($voicemail_transcription_enabled == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
		echo "		<option value='false' " . ($voicemail_transcription_enabled == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
		echo "	</select>\n";
		if ($input_toggle_style_switch) {
			echo "		<span class='slider'></span>\n";
			echo "	</span>\n";
		}
		echo "<br />\n";
		echo $text['description-voicemail_transcription_enabled'] . "\n";
		echo "</div>\n";

		//transcription off hides both prompt fields; their values are left untouched
		//because the controls stay in the form and simply submit what was loaded.
		$transcription_on = in_array($voicemail_transcription_enabled, [true, 'true', 't'], true);
		$prompt_controls_style = $transcription_on ? "" : "display:none;";

		echo "<div class='label voicemail-prompt-controls-row' style='" . $prompt_controls_style . "'>\n";
		echo "	" . $text['label-voicemail_transcription_prompt_enabled'] . "\n";
		echo "</div>\n";
		echo "<div class='field voicemail-prompt-controls-row' style='" . $prompt_controls_style . "'>\n";
		if ($input_toggle_style_switch) {
			echo "	<span class='switch'>\n";
		}
		echo "	<select class='formfld' id='voicemail_transcription_prompt_enabled' name='voicemail_transcription_prompt_enabled' onchange=\"extension_toggle_transcription();\">\n";
		echo "		<option value='true' " . ($voicemail_transcription_prompt_enabled == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
		echo "		<option value='false' " . ($voicemail_transcription_prompt_enabled == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
		echo "	</select>\n";
		if ($input_toggle_style_switch) {
			echo "		<span class='slider'></span>\n";
			echo "	</span>\n";
		}
		echo "<br />\n";
		echo $text['description-voicemail_transcription_prompt_enabled'] . "\n";
		echo "</div>\n";

		$prompt_row_style = ($transcription_on && in_array($voicemail_transcription_prompt_enabled, [true, 'true', 't'], true)) ? "" : "display:none;";
		echo "<div class='label voicemail-prompt-row' style='" . $prompt_row_style . "'>\n";
		echo "	" . $text['label-voicemail_transcription_prompt'] . "\n";
		echo "</div>\n";
		echo "<div class='field voicemail-prompt-row' style='" . $prompt_row_style . "'>\n";
		echo "	<textarea class='formfld' name='voicemail_transcription_prompt' style='height: 80px;'>" . escape($voicemail_transcription_prompt) . "</textarea>\n";
		echo "<br />\n";
		echo $text['description-voicemail_transcription_prompt'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('voicemail_file')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-voicemail_file'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <select class='formfld' name='voicemail_file' id='voicemail_file' onchange=\"if (this.selectedIndex != 2) { document.getElementById('voicemail_local_after_email').selectedIndex = 0; }\">\n";
		echo "    	<option value=''>" . $text['option-voicemail_file_listen'] . "</option>\n";
		echo "    	<option value='link' " . (($voicemail_file == "link") ? "selected='selected'" : null) . ">" . $text['option-voicemail_file_link'] . "</option>\n";
		echo "    	<option value='attach' " . (($voicemail_file == "attach") ? "selected='selected'" : null) . ">" . $text['option-voicemail_file_attach'] . "</option>\n";
		echo "    </select>\n";
		echo "<br />\n";
		echo $text['description-voicemail_file'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('voicemail_local_after_email')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-voicemail_local_after_email'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if ($input_toggle_style_switch) {
			echo "	<span class='switch'>\n";
		}
		echo "	<select class='formfld' id='voicemail_local_after_email' name='voicemail_local_after_email'>\n";
		echo "		<option value='true' " . ($voicemail_local_after_email == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
		echo "		<option value='false' " . ($voicemail_local_after_email == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
		echo "	</select>\n";
		if ($input_toggle_style_switch) {
			echo "		<span class='slider'></span>\n";
			echo "	</span>\n";
		}
		echo "<br />\n";
		echo $text['description-voicemail_local_after_email'] . "\n";
		echo "</div>\n";
	}
	}

	//MWI account: gated by extension_advanced (its original permission), not
	//voicemail_edit, so it sits outside the voicemail_edit block above.
	if (permission_exists('extension_advanced')) {
			echo "<div class='label'>\n";
			echo "    " . $text['label-mwi_account'] . "\n";
			echo "</div>\n";
			echo "<div class='field'>\n";
			echo "    <input class='formfld' type='text' name='mwi_account' maxlength='255' value=\"" . escape($mwi_account ?? '') . "\">\n";
			echo "<br />\n";
			echo $text['description-mwi_account'] . "\n";
			echo "</div>\n";
	}
	extension_section_close();
}

if ($devices_section_visible) {

	extension_section_open('sec-devices');
		echo "	<div class='label'>" . $text['label-devices'] . "</div>\n";
		echo "<div class='field prov-field narrow'>\n";
		echo "	<input type='hidden' name='device_line_uuid' id='device_line_uuid' value=''>\n";

		//lines already assigned to this extension. shown as a compact list rather than
		//a form row: the values are fixed and each line only carries a delete link.
		if ($action == 'update' && is_array($device_lines) && @sizeof($device_lines) != 0) {
			echo "	<table class='prov-list'>\n";
			echo "		<tr class='list-header'>\n";
			echo "			<th><span class='prov-head'>" . $text['label-line'] . "</span></th>\n";
			echo "			<th>" . $text['label-device_address'] . "</th>\n";
			echo "			<th>" . $text['label-device_template'] . "</th>\n";
			echo "			<th class='shrink'>&nbsp;</th>\n";
			echo "		</tr>\n";
			foreach ($device_lines as $row) {
				$device_address = format_device_address($row['device_address']);
				echo "		<tr>\n";
				echo "			<td>" . escape($row['line_number']) . "</td>\n";
				echo "			<td><a href='" . PROJECT_PATH . "/app/devices/device_edit.php?id=" . escape($row['device_uuid']) . "'>" . escape($device_address) . "</a></td>\n";
				echo "			<td>" . escape($row['device_template']) . "&nbsp;</td>\n";
				echo "			<td>\n";
				echo "				<a href='#' onclick=\"if (confirm('" . $text['confirm-delete'] . "')) { document.getElementById('delete_type').value = 'device_line'; document.getElementById('delete_uuid').value = '" . escape($row['device_line_uuid']) . "'; document.getElementById('frm').submit(); }\" alt='" . $text['button-delete'] . "'>$v_link_label_delete</a>\n";
				echo "			</td>\n";
				echo "		</tr>\n";
			}
			echo "	</table>\n";
		}

		//one row per line slot. each control carries its own label so the pair stays
		//readable when the row wraps onto a second line at narrow card widths.
		for ($d = 0; $d <= 4; $d++) {
			echo "	<div class='prov-row'>\n";

			echo "		<span class='prov-item prov-line'><span class='prov-lab'>" . $text['label-line'] . "</span>\n";
			echo "			<select id='line_number' name='devices[" . $d . "][line_number]' class='formfld' onchange=\"" . escape($onchange ?? '') . "\">\n";
			echo "				<option value=''></option>\n";
			for ($n = 1; $n <= 99; $n++) {
				echo "				<option value='" . escape($n) . "'>" . escape($n) . "</option>\n";
			}
			echo "			</select>\n";
			echo "		</span>\n";

			echo "		<span class='prov-item prov-addr'><span class='prov-lab'>" . $text['label-device_address'] . "</span>\n";
			echo "			<span class='prov-inline'>\n";
?>
			<script>
				var Objs;

				function changeToInput_device_address_<?php echo $d; ?>(obj) {
					tb = document.createElement('INPUT');
					tb.type = 'text';
					tb.name = obj.name;
					tb.className = 'formfld';
					tb.setAttribute('id', 'device_address_<?php echo $d; ?>');
					//match the select: a typed uuid must be fully visible, not clipped.
					tb.style.width = getComputedStyle(obj).width;
					tb.value = obj.options[obj.selectedIndex].value;
					document.getElementById('btn_select_to_input_device_address_<?php echo $d; ?>').style.display = 'none';
					tbb = document.createElement('INPUT');
					tbb.setAttribute('class', 'btn');
					tbb.setAttribute('style', 'margin-left: 4px;');
					tbb.type = 'button';
					tbb.value = $("<div />").html('&#9665;').text();
					tbb.objs = [obj, tb, tbb];
					tbb.onclick = function() {
						replace_device_address_<?php echo $d; ?>(this.objs);
					}
					obj.parentNode.insertBefore(tb, obj);
					obj.parentNode.insertBefore(tbb, obj);
					obj.parentNode.removeChild(obj);
					replace_device_address_<?php echo $d; ?>(this.objs);
				}

				function replace_device_address_<?php echo $d; ?>(obj) {
					obj[2].parentNode.insertBefore(obj[0], obj[2]);
					obj[0].parentNode.removeChild(obj[1]);
					obj[0].parentNode.removeChild(obj[2]);
					document.getElementById('btn_select_to_input_device_address_<?php echo $d; ?>').style.display = 'inline';
				}
			</script>
<?php
			echo "				<select id='device_address_" . $d . "' name='devices[" . $d . "][device_address]' class='formfld' onchange=\"changeToInput_device_address_" . $d . "(this); this.style.visibility='hidden';\">\n";
			echo "					<option value=''></option>\n";
			if (is_array($devices) && @sizeof($devices) != 0) {
				foreach ($devices as $field) {
					if (!empty($field["device_address"])) {
						$selected = !empty($field_current_value) && $field_current_value == $field["device_address"] ? "selected='selected'" : null;
						echo "					<option value='" . escape($field["device_address"]) . "' " . $selected . ">" . escape(format_device_address($field["device_address"])) . (!empty($field['device_model']) || !empty($field['device_description']) ? " - " . escape($field['device_model']) . " " . escape($field['device_description']) : null) . "</option>\n";
					}
				}
			}
			if (permission_exists('device_address_uuid') && ($limit_devices === null || $total_devices < $limit_devices)) {
				echo "					<option disabled='disabled'></option>\n";
				echo "					<option value='UUID'>" . $text['label-generate'] . "</option>\n";
			}
			echo "				</select>\n";
			echo "				<input type='button' id='btn_select_to_input_device_address_" . $d . "' class='btn' alt='" . $text['button-back'] . "' onclick=\"changeToInput_device_address_" . $d . "(document.getElementById('device_address_" . $d . "')); this.style.visibility='hidden';\" value='&#9665;'>\n";
			echo "			</span>\n";
			echo "		</span>\n";

			echo "		<span class='prov-item prov-tmpl'><span class='prov-lab'>" . $text['label-device_template'] . "</span>\n";
			$device = new device;
			$template_dir = $device->get_template_dir();
			echo "			<select id='device_template' name='devices[" . $d . "][device_template]' class='formfld searchable_select' style='min-width: " . $device_template_min_width . ";'>\n";
			echo "				<option value=''></option>\n";
			if (is_dir($template_dir) && is_array($device_vendors)) {
				foreach ($device_vendors as $row) {
					echo "				<optgroup label='" . escape(ucwords($row["name"])) . "'>\n";
					if (is_dir($template_dir . '/' . $row["name"])) {
						$templates = scandir($template_dir . '/' . $row["name"]);
						foreach ($templates as $dir) {
							if (!empty($dir) && $dir != "." && $dir != ".." && $dir[0] != '.' && !empty($template_dir) && is_dir($template_dir . '/' . $row["name"] . '/' . $dir)) {
								$selected = !empty($device_template) && $device_template == $row["name"] . "/" . $dir ? "selected='selected'" : null;
								echo "					<option value='" . escape($row["name"]) . "/" . escape($dir) . "' " . $selected . ">" . escape($row["name"]) . "/" . escape($dir) . "</option>\n";
							}
						}
					}
					echo "				</optgroup>\n";
				}
			}
			echo "			</select>\n";
			echo "		</span>\n";

			if (is_array($device_lines) && @sizeof($device_lines) != 0) {
				echo "		<span class='prov-item prov-add'>\n";
				echo button::create(['type' => 'submit', 'label' => $text['button-add'], 'icon' => $settings->get('theme', 'button_icon_add')]);
				echo "		</span>\n";
			}

			echo "	</div>\n";

			break; //show one empty row whether adding or editing
		}

		echo $text['description-provisioning'] . "\n";
		echo "</div>\n";
	extension_section_close();
}

if ($security_section_visible) {
	extension_section_open('sec-security');
	if (permission_exists("extension_max_registrations")) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-max_registrations'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='max_registrations' maxlength='255' value=\"" . escape($max_registrations ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-max_registrations'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists("extension_limit")) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-limit_max'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='limit_max' maxlength='255' value=\"" . escape($limit_max ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-limit_max'] . "\n";
		echo "</div>\n";

		echo "<div class='label'>\n";
		echo "    " . $text['label-limit_destination'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='limit_destination' maxlength='255' value=\"" . escape($limit_destination ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-limit_destination'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('extension_advanced')) {
		echo "	<div class='label'>\n";
		echo "    " . $text['label-auth_acl'] . "\n";
		echo "	</div>\n";
		echo "	<div class='field'>\n";
		echo " 	  <input class='formfld' type='text' name='auth_acl' maxlength='255' value=\"" . escape($auth_acl ?? '') . "\">\n";
		echo " 	  <br />\n";
		echo "		" . $text['description-auth_acl'] . "\n";
		echo "	</div>\n";
	}

	if (permission_exists('extension_advanced') && permission_exists('extension_cidr')) {
		echo "	<div class='label'>\n";
		echo "    " . $text['label-cidr'] . "\n";
		echo "	</div>\n";
		echo "	<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='cidr' maxlength='255' value=\"" . escape($cidr ?? '') . "\">\n";
		echo "		<br />\n";
		echo "		" . $text['description-cidr'] . "\n";
		echo "	</div>\n";
	}

	extension_section_close();
}

if (permission_exists('extension_advanced')) {
	extension_section_open('sec-sip');
	echo "<div class='label'>\n";
	echo "    " . $text['label-sip_force_contact'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <select class='formfld' name='sip_force_contact'>\n";
	echo "    <option value=''></option>\n";
	switch ($sip_force_contact ?? null) {
		case "NDLB-connectile-dysfunction":
			$selected[1] = "selected='selected'";
			break;
		case "NDLB-connectile-dysfunction-2.0":
			$selected[2] = "selected='selected'";
			break;
		case "NDLB-tls-connectile-dysfunction":
			$selected[3] = "selected='selected'";
			break;
	}
	echo "    <option value='NDLB-connectile-dysfunction' " . ($selected[1] ?? '') . ">" . $text['label-rewrite_contact_ip_and_port'] . "</option>\n";
	echo "    <option value='NDLB-connectile-dysfunction-2.0' " . ($selected[2] ?? '') . ">" . $text['label-rewrite_contact_ip_and_port_2'] . "</option>\n";
	echo "    <option value='NDLB-tls-connectile-dysfunction' " . ($selected[3] ?? '') . ">" . $text['label-rewrite_tls_contact_port'] . "</option>\n";
	unset($selected);
	echo "    </select>\n";
	echo "<br />\n";
	echo $text['description-sip_force_contact'] . "\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "    " . $text['label-sip_force_expires'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <input class='formfld' type='number' name='sip_force_expires' maxlength='255' min='1' step='1' value=\"" . escape($sip_force_expires ?? '') . "\">\n";
	echo "<br />\n";
	echo $text['description-sip_force_expires'] . "\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "    " . $text['label-sip_bypass_media'] . "\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "    <select class='formfld' name='sip_bypass_media'>\n";
	echo "    <option value=''></option>\n";
	switch ($sip_bypass_media ?? null) {
		case "bypass-media":
			$selected[1] = "selected='selected'";
			break;
		case "bypass-media-after-bridge":
			$selected[2] = "selected='selected'";
			break;
		case "proxy-media":
			$selected[3] = "selected='selected'";
			break;
	}
	echo "    <option value='bypass-media' " . ($selected[1] ?? '') . ">" . $text['label-bypass_media'] . "</option>\n";
	echo "    <option value='bypass-media-after-bridge'" . ($selected[2] ?? '') . ">" . $text['label-bypass_media_after_bridge'] . "</option>\n";
	echo "    <option value='proxy-media'" . ($selected[3] ?? '') . ">" . $text['label-proxy_media'] . "</option>\n";
	unset($selected);
	echo "    </select>\n";
	echo "<br />\n";
	echo $text['description-sip_bypass_media'] . "\n";
	echo "</div>\n";

	if (permission_exists('extension_absolute_codec_string')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-absolute_codec_string'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='absolute_codec_string' maxlength='255' value=\"" . escape($absolute_codec_string ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-absolute_codec_string'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('extension_force_ping')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-force_ping'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		if ($input_toggle_style_switch) {
			echo "	<span class='switch'>\n";
		}
		echo "	<select class='formfld' id='force_ping' name='force_ping'>\n";
		echo "		<option value='true' " . ($force_ping == true ? "selected='selected'" : null) . ">" . $text['option-true'] . "</option>\n";
		echo "		<option value='false' " . ($force_ping == false ? "selected='selected'" : null) . ">" . $text['option-false'] . "</option>\n";
		echo "	</select>\n";
		if ($input_toggle_style_switch) {
			echo "		<span class='slider'></span>\n";
			echo "	</span>\n";
		}
		echo "<br />\n";
		echo $text['description-force_ping'] . "\n";
		echo "</div>\n";
	}

	extension_section_close();
}

if ($advanced_section_visible) {
	extension_section_open('sec-advanced');
	if (permission_exists('extension_nibble_account')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-nibble_account'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='nibble_account' maxlength='255' value=\"" . escape($nibble_account ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-nibble_account'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('extension_dial_string')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-dial_string'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='dial_string' maxlength='4096' value=\"" . escape($dial_string ?? '') . "\">\n";
		echo "<br />\n";
		echo $text['description-dial_string'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('extension_domain')) {
		echo "<div class='label'>\n";
		echo "	" . $text['label-domain'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <select class='formfld' name='domain_uuid'>\n";
		foreach ($_SESSION['domains'] as $row) {
			if ($row['domain_uuid'] == $domain_uuid) {
				echo "    <option value='" . escape($row['domain_uuid']) . "' selected='selected'>" . escape($row['domain_name']) . "</option>\n";
			} else {
				echo "    <option value='" . escape($row['domain_uuid']) . "'>" . escape($row['domain_name']) . "</option>\n";
			}
		}
		echo "    </select>\n";
		echo "<br />\n";
		echo $text['description-domain_name'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists("extension_user_context")) {
		echo "<div class='label required'>\n";
		echo "    " . $text['label-user_context'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='user_context' maxlength='255' value=\"" . escape($user_context ?? '') . "\" required='required'>\n";
		echo "<br />\n";
		echo $text['description-user_context'] . "\n";
		echo "</div>\n";
	}

	if (permission_exists('extension_accountcode')) {
		echo "<div class='label'>\n";
		echo "    " . $text['label-accountcode'] . "\n";
		echo "</div>\n";
		echo "<div class='field'>\n";
		echo "    <input class='formfld' type='text' name='accountcode' id='accountcode' maxlength='255' value='" . escape($accountcode) . "'>\n";
		echo "    <br />\n";
		echo "    " . $text['description-accountcode'] . "\n";
		echo "</div>\n";
	}

	extension_section_close();
}


echo "</div>\n";

//repeat the primary actions at the end of the long form
if (permission_exists('extension_add') || permission_exists('extension_edit')) {
	echo "<div class='extension-form-actions-bottom'>\n";
	echo button::create(['type' => 'button', 'label' => $text['button-back'], 'icon' => $settings->get('theme', 'button_icon_back'), 'link' => 'extensions.php' . ($query_string ? '?' . $query_string : '')]);
	echo button::create(['type' => 'button', 'label' => $text['button-save'], 'icon' => $settings->get('theme', 'button_icon_save'), 'onclick' => 'submit_form();']);
	echo "</div>\n";
}

if (!empty($order_by)) {
	echo "<input type='hidden' name='order_by' value='" . $order_by . "'>\n";
	echo "<input type='hidden' name='order' value='" . $order . "'>\n";
}
if (isset($page) && is_numeric($page)) {
	echo "<input type='hidden' name='page' value='" . $page . "'>\n";
}
if ($action == "update") {
	echo "<input type='hidden' name='extension_uuid' value='" . escape($extension_uuid) . "'>\n";
	echo "<input type='hidden' name='id' id='id' value='" . escape($extension_uuid) . "'>";
	if (!permission_exists('extension_domain')) {
		echo "<input type='hidden' name='domain_uuid' id='domain_uuid' value='" . $domain_uuid . "'>";
	}
	echo "<input type='hidden' name='delete_type' id='delete_type' value=''>";
	echo "<input type='hidden' name='delete_uuid' id='delete_uuid' value=''>";
}
echo "<input type='hidden' name='search' id='search' value=\"" . escape($search ?? '') . "\" />\n";
echo "<input type='hidden' name='" . $token['name'] . "' value='" . $token['hash'] . "'>\n";

echo "</form>";
echo "<script>\n";

//hide password fields before submit
echo "	function submit_form() {\n";
echo "		hide_password_fields();\n";
echo "		var form = $('form#frm')[0];\n";
echo "		//tabs layout only. a required field inside a hidden panel cannot receive\n";
echo "		//focus, so the browser refuses to submit and shows nothing at all - the\n";
echo "		//user clicks Save and the page just sits there. open the panel holding the\n";
echo "		//first invalid control first, so the message appears beside that field.\n";
echo "		//single pass by design: re-entering here would loop between panels, and\n";
echo "		//falling back to native form.submit() would skip validation altogether.\n";
echo "		if (typeof extension_tab_select === 'function' && typeof form.checkValidity === 'function' && !form.checkValidity()) {\n";
echo "			var bad = form.querySelector(':invalid');\n";
echo "			var panel = (bad && bad.closest) ? bad.closest('.extension-tab-panel') : null;\n";
echo "			if (panel !== null && !panel.classList.contains('is-active')) {\n";
echo "				extension_tab_select(panel.id);\n";
echo "				if (typeof form.requestSubmit === 'function') { form.requestSubmit(); return; }\n";
echo "			}\n";
echo "		}\n";
echo "		$('form#frm').submit();\n";
echo "	}\n";

//hide the 'Line' column header when the card is too narrow to show it on one line.
//the text is measured rather than compared against a fixed breakpoint: label-line is
//9px wide in ko-kr and 59px in pl-pl, so any hard coded width would be wrong for some
//language. the span is hidden, never the th, so table-layout:fixed keeps all four
//columns - and the values under them - exactly where they are.
echo "	function extension_fit_line_header() {\n";
echo "		var th = document.querySelector(\"#sec-devices .prov-list tr.list-header th:nth-child(1)\");\n";
echo "		if (!th) { return; }\n";
echo "		var span = th.querySelector('.prov-head');\n";
echo "		if (!span) { return; }\n";
echo "		//a label that does not fit wraps onto two lines. compare its height when\n";
echo "		//laid out normally against its height forced onto one line - if they differ it\n";
echo "		//was wrapping. this is exact where comparing widths is not: clientWidth rounds\n";
echo "		//to a whole pixel, so a cell that fits and one that does not can report the same\n";
echo "		//number (measured: both 39px at card widths 355 and 356).\n";
echo "		span.classList.remove('no-fit');\n";
echo "		var ws = span.style.whiteSpace;\n";
echo "		var wrapped = Math.ceil(span.getBoundingClientRect().height);\n";
echo "		span.style.whiteSpace = 'nowrap';\n";
echo "		var oneline = Math.ceil(span.getBoundingClientRect().height);\n";
echo "		span.style.whiteSpace = ws;\n";
echo "		if (wrapped > oneline + 1) { span.classList.add('no-fit'); }\n";
echo "	}\n";
echo "	window.addEventListener('load', function () {\n";
echo "		extension_fit_line_header();\n";
echo "		//re-run once fonts and the searchable select have settled, then on resize\n";
echo "		setTimeout(extension_fit_line_header, 250);\n";
echo "		var t = null;\n";
echo "		window.addEventListener('resize', function () {\n";
echo "			clearTimeout(t); t = setTimeout(extension_fit_line_header, 120);\n";
echo "		});\n";
echo "	});\n";
echo "</script>\n";

//include the footer
require_once "resources/footer.php";

?>
