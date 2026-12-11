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
*/

//class auto loader
	if (!class_exists('auto_loader')) {
		require_once __DIR__ . "/classes/auto_loader.php";
		$autoload = new auto_loader();
	}

//load config file
	global $config;
	$config = config::load();

//config.conf file not found re-direct the request to the install
	if ($config->is_empty()) {
		header("Location: /core/install/install.php");
		exit;
	}

//compatibility settings - planned to deprecate
	global $conf, $db_type, $db_host, $db_port, $db_name, $db_username, $db_password;
	$conf = $config->configuration();
	$db_type = $config->get('database.0.type');
	$db_host = $config->get('database.0.host');
	$db_port = $config->get('database.0.port');
	$db_name = $config->get('database.0.name');
	$db_username = $config->get('database.0.username');
	$db_password = $config->get('database.0.password');

//set the error reporting
	$error_reporting_scope = $config->get('error.reporting', 'user');
	switch ($error_reporting_scope) {
	case 'user':
		error_reporting(E_ALL ^ E_NOTICE ^ E_WARNING ^ E_DEPRECATED);
		//do not display errors to the browser in production (prevents information disclosure)
		ini_set('display_errors', '0');
		break;
	case 'dev':
		error_reporting(E_ALL ^ E_NOTICE);
		ini_set('display_errors', '1');
		break;
	case 'all':
		error_reporting(E_ALL);
		ini_set('display_errors', '1');
		break;
	default:
		error_reporting(E_ALL ^ E_NOTICE ^ E_WARNING ^ E_DEPRECATED);
		ini_set('display_errors', '0');
	}

//set runtime ini settings
	$max_input_vars = $config->get('php.max_input_vars', '15000');
	ini_set('max_input_vars', $max_input_vars);

//debug info
	//echo "Include Path: ".get_include_path()."\n";
	//echo "Document Root: ".dirname(__DIR__, 1)."\n";
	//echo "Project Root: ".dirname(__DIR__, 1)."\n";

//include global functions
	require_once __DIR__ . "/functions.php";

//connect to the database
	global $database;
	$database = database::new(['config' => $config]);

//security headers
	if (!defined('STDIN') && session_status() === PHP_SESSION_NONE) {
		header("Content-Security-Policy: frame-ancestors 'self' ".$config->get('security.header.content_security_policy.frame_ancestors').";");
		header("X-Content-Type-Options: nosniff");
		header("Referrer-Policy: strict-origin-when-cross-origin");
	}

//start the session if not using the command line
	global $no_session;
	if (!defined('STDIN') && empty($no_session) && session_status() === PHP_SESSION_NONE) {
		ini_set('session.cookie_httponly', !isset($conf['session.cookie_httponly']) ? 'true' : (!empty($config->get('session.cookie_httponly')) ? 'true' : 'false'));
		ini_set('session.cookie_secure', !isset($conf['session.cookie_secure']) ? 'true' : (!empty($config->get('session.cookie_secure')) ? 'true' : 'false'));
		ini_set('session.cookie_samesite', $config->get('session.cookie_samesite', 'Lax'));
		session_start();
	}

//get the domain_name and the domain_uuid
	if (empty($_SESSION['domain_uuid'])) {
		//get the domain from the url
		$domain_name = $_SERVER["HTTP_HOST"] ?? '';

		//remote port number from the domain name
		$domain_array = explode(":", $domain_name);
		if (count($domain_array) > 1) {
			$domain_name = $domain_array[0];
		}

		//get the domain_uuid from the database
		$sql = "select domain_uuid, domain_name from v_domains \n";
		$sql .= "where lower(domain_name) = lower(:domain_name) \n";
		$parameters['domain_name'] = $domain_name;
		$row = $database->select($sql, $parameters, 'row');
		$domain_uuid = '';
		if (is_array($row) && sizeof($row) != 0) {
			$domain_uuid = $row['domain_uuid'];
			if (session_status() === PHP_SESSION_ACTIVE) {
				$_SESSION['domain_uuid'] = $domain_uuid;
				//store the domain name proven to exist in v_domains rather than the host supplied by the client
				$_SESSION['domain_name'] = $row['domain_name'];
			}
		}
		unset($parameters, $row);
	}

//load settings
	global $settings;
	$settings = new settings(['database' => $database, 'domain_uuid' => $_SESSION['domain_uuid'] ?? $domain_uuid, 'user_uuid' => $_SESSION['user_uuid'] ?? '']);

//check if the cidr range is valid
	global $no_cidr;
	if (!defined('STDIN') && empty($no_cidr)) {
		require_once __DIR__ . '/cidr.php';
	}

//include switch functions when available
	if (file_exists(__DIR__ . '/switch.php')) {
		require_once __DIR__ . '/switch.php';
	}

//change the domain
	if (!empty($_GET["domain_uuid"]) && is_uuid($_GET["domain_uuid"]) && !empty($_GET["domain_change"]) && $_GET["domain_change"] == "true" && permission_exists('domain_select')) {

		//include domains
			if (file_exists(dirname(__DIR__, 1)."/app/domains/app_config.php") && !permission_exists('domain_all')) {
				include_once "app/domains/domains.php";
			}

		//get the requested domain uuid
			$domain_uuid = $_GET["domain_uuid"];

		//get the domain details
			$sql = "select * from v_domains ";
			$sql .= "order by domain_name asc ";
			$domains = $database->select($sql, null, 'all');
			if (!empty($domains)) {
				foreach($domains as $row) {
					$_SESSION['domains'][$row['domain_uuid']] = $row;
				}
			}
			unset($sql, $domains);

		//validate the domain change - the domain must exist in v_domains
			if (empty($_SESSION['domains'][$domain_uuid]['domain_name'])) {
				die("invalid domain");
			}

		//a user without domain_all is limited to their own domain and the domains below it
		//in the parent child tree, the relationship comes from the domains view defined in
		//core/domains/resources/database/views/domains.php
			if (!permission_exists('domain_all') && !empty($_SESSION['user']['domain_uuid'])) {
				$domain_change_allowed = false;
				$sql = "select count(*) from view_domains ";
				$sql .= "where domain_uuid = :domain_uuid ";
				$sql .= "and :user_domain_uuid = any(domain_uuid_path) ";
				$parameters['domain_uuid'] = $domain_uuid;
				$parameters['user_domain_uuid'] = $_SESSION['user']['domain_uuid'];
				if ((int) $database->select($sql, $parameters, 'column') > 0) {
					$domain_change_allowed = true;
				}
				unset($sql, $parameters);

				//when the view has not been created yet only the user's own domain is allowed
				if (!$domain_change_allowed && $_SESSION['user']['domain_uuid'] === $domain_uuid) {
					$domain_change_allowed = true;
				}

				if (!$domain_change_allowed) {
					die("invalid domain");
				}
			}

		//update the domain session variables from the domain proven to exist
			$_SESSION["previous_domain_uuid"] = $_SESSION['domain_uuid'];
			$_SESSION['domain_uuid'] = $domain_uuid;
			$_SESSION["domain_name"] = $_SESSION['domains'][$domain_uuid]['domain_name'];
			$_SESSION["context"] = $_SESSION["domain_name"];

		//clear the extension array so that it is regenerated for the selected domain
			unset($_SESSION['extension_array']);

		//set the setting arrays
			$domain = new domains();
			$domain->set();
	}
