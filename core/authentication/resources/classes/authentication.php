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

/**
 * authentication
 *
 */
class authentication {

	/**
	 * Declare Public variables
	 *
	 * @var mixed
	 */
	public $domain_uuid;
	public $user_uuid;
	public $domain_name;
	public $username;
	public $password;
	public $key;

	/**
	 * Declare Private variables
	 *
	 * @var mixed
	 */
	private $database;
	private $settings;

	/**
	 * Called when the object is created
	 */
	public function __construct(array $setting_array = []) {
		//set the config object
		$config = $setting_array['config'] ?? config::load();

		//set the database connection
		$this->database = $setting_array['database'] ?? database::new(['config' => $config]);

		//set the settings object
		$this->settings = $setting_array['settings'] ?? new settings(['database' => $this->database]);

		//intialize the object
		$this->user_uuid = null;
	}

	/**
	 * validate uses authentication plugins to check if a user is authorized to login
	 *
	 * @return array|false [plugin] => last plugin used to authenticate the user [authorized] => true or false
	 */
	public function validate() {

		//set default return array as null
		$result = null;

		//set default authorized to false
		$authorized = false;

		//use a login message when a login attempt fails
		$failed_login_message = null;

		//use the result of the method that failed when the authentication state is cleared
		$failed_result = null;

		//once an authentication method has identified the user, every following method
		//must be processed for that same user. the identity comes from the stored result
		//of the first method that authorized the login, never from the request. this
		//prevents a later method (for example a second factor) from being completed for
		//a different user than the one that passed the first method.
		$identity = $this->identity();
		if (!empty($identity)) {
			//remove the username and the domain name from the request so that no plugin
			//and get_domain() can point the session at a different user
			unset($_GET['username'], $_POST['username'], $_REQUEST['username']);
			unset($_GET['domain_name'], $_POST['domain_name'], $_REQUEST['domain_name']);

			//restore the session to the identity of the first method
			$_SESSION['username'] = $identity['username'];
			$_SESSION['user_uuid'] = $identity['user_uuid'];
			$_SESSION['contact_uuid'] = $identity['contact_uuid'] ?? null;
			$_SESSION['domain_uuid'] = $identity['domain_uuid'];
			$_SESSION['domain_name'] = $identity['domain_name'];

			//process the following methods for the identified user
			$this->domain_uuid = $identity['domain_uuid'];
			$this->domain_name = $identity['domain_name'];
			if (isset($this->username)) {
				$this->username = $identity['username'];
			}
		}

		//get the domain_name and domain_uuid
		if (!isset($this->domain_name) || !isset($this->domain_uuid)) {
			$this->get_domain();
		}

		//create a settings object to pass to plugins
		$this->settings = new settings(['database' => $this->database, 'domain_uuid' => $this->domain_uuid]);

		//set the default authentication method to the database
		$methods = $this->settings->get('authentication', 'methods', []);
		if (empty($methods) || !is_array($methods)) {
			$methods = ['database'];
		}

		//determine whether the "Login with Passkey" (passkey-only) flow is active
		//when active, the user signs in with a pre-registered passkey only (no password)
		$passkey_only = false;
		$now = time();
		$passkey_only_until = $_SESSION['authentication']['passkey_only_until'] ?? 0;
		if ($this->settings->get('login', 'passkey_enabled', false)
				&& ((isset($_REQUEST['passkey_login'])) || ($now < $passkey_only_until))) {
			$methods = ['passkey'];
			$_SESSION['authentication']['passkey_only_until'] = $now + 300;
			$passkey_only = true;
		} else {
			unset($_SESSION['authentication']['passkey_only_until']);
		}
		$_SESSION['authentication']['passkey_only'] = $passkey_only;
		$_SESSION['authentication']['methods'] = $methods;

		//check if contacts app exists
		$contacts_exists = file_exists(dirname(__DIR__, 4) . '/core/contacts/');

		// Check for remember me cookie
		$remember_me = new remember_me(['database' => $this->database, 'settings' => $this->settings]);
		$result = $remember_me->authenticate($contacts_exists);
		$remember_me_login = is_array($result);
		if ($remember_me_login) {
			$authorized = true;
			$name = 'remember_me';

			// Set the domain_uuid
			$this->domain_uuid = $result["domain_uuid"];

			// Set the user_uuid
			$this->user_uuid = $result["user_uuid"];

			// Save the result to the authentication plugin
			$_SESSION['authentication']['plugin'][$name] = $result;
		}

		// Skip authentication plugins if already authorized by remember me
		if (!$authorized) {
			//use the authentication plugins
			foreach ($_SESSION['authentication']['methods'] as $name) {
				//already processed the plugin move to the next plugin
				if (!empty($_SESSION['authentication']['plugin'][$name]['authorized']) && $_SESSION['authentication']['plugin'][$name]['authorized']) {
					continue;
				}

				//prepare variables
				$class_name = "plugin_" . $name;
				$base = __DIR__ . "/plugins";
				$plugin = $base . "/" . $name . ".php";

				//process the plugin
				if (file_exists($plugin)) {
					//run the plugin
					$object = new $class_name();
					$object->domain_name = $this->domain_name;
					$object->domain_uuid = $this->domain_uuid;
					if ($name == 'database' && isset($this->key)) {
						$object->key = $this->key;
					}

					//pass the submitted credentials to every authentication plugin
					if (isset($this->username)) {
						$object->username = $this->username;
						$object->password = $this->password;
					}
					//initialize the plugin send the authentication object and settings
					$array = $object->$name($this, $this->settings);

					//build a result array
					if (!empty($array) && is_array($array)) {
						$result['plugin'] = $array["plugin"];
						$result['domain_name'] = $array["domain_name"];
						$result['username'] = $array["username"];
						$result['user_uuid'] = $array["user_uuid"];
						$result['contact_uuid'] = $array["contact_uuid"];
						if ($contacts_exists) {
							$result["contact_organization"] = $array["contact_organization"] ?? '';
							$result["contact_name_given"] = $array["contact_name_given"] ?? '';
							$result["contact_name_family"] = $array["contact_name_family"] ?? '';
							$result["contact_image"] = $array["contact_image"] ?? '';
						}
						$result['domain_uuid'] = $array["domain_uuid"];
						$result['authorized'] = $array["authorized"];

						//set the domain_uuid
						$this->domain_uuid = $array["domain_uuid"];

						//set the user_uuid
						$this->user_uuid = $array["user_uuid"];

						//save the result to the authentication plugin
						$_SESSION['authentication']['plugin'][$name] = $result;
					}

					//plugin authorized false
					if (!$result['authorized']) {
						break;
					}
				}
			}

			//make sure all plugins are in the array
			if (!empty($_SESSION['authentication']['methods'])) {
				foreach ($_SESSION['authentication']['methods'] as $name) {
					if (!isset($_SESSION['authentication']['plugin'][$name]['authorized'])) {
						$_SESSION['authentication']['plugin'][$name]['plugin'] = $name;
						$_SESSION['authentication']['plugin'][$name]['domain_name'] = $_SESSION['domain_name'];
						$_SESSION['authentication']['plugin'][$name]['domain_uuid'] = $_SESSION['domain_uuid'];
						$_SESSION['authentication']['plugin'][$name]['username'] = $_SESSION['username'];
						$_SESSION['authentication']['plugin'][$name]['user_uuid'] = $_SESSION['user_uuid'];
						$_SESSION['authentication']['plugin'][$name]['user_email'] = $_SESSION['user_email'];
						$_SESSION['authentication']['plugin'][$name]['authorized'] = false;
					}
				}
			}

			//debug information
			// view_array($_SESSION['authentication'], false);

			//set authorized to false if any authentication method failed
			$authorized = false;
			$plugin_name = '';
			if (is_array($_SESSION['authentication']['plugin'])) {
				foreach ($_SESSION['authentication']['plugin'] as $row) {
					$plugin_name = $row['plugin'];
					if ($row["authorized"]) {
						$authorized = true;
					} else {
						$authorized = false;
						$failed_login_message = "Authentication plugin '$plugin_name' blocked login attempt";
						break;
					}
				}
			}
		}

		//the identity of the first method that authorized the login: from a previous
		//request or from the methods that ran above
		if (empty($identity)) {
			$identity = $this->identity();
		}

		//every authentication method must have authorized the same user
		if ($authorized && !$remember_me_login && !empty($identity)) {
			foreach ($_SESSION['authentication']['plugin'] as $row) {
				if (($row['user_uuid'] ?? null) !== $identity['user_uuid']) {
					$authorized = false;
					$failed_login_message = "Authentication methods returned different users";
					$failed_result = $row;
					unset($_SESSION['authentication']);
					break;
				}
			}
		}

		//user is authorized - get user settings, check user cidr
		if ($authorized) {
			//get the cidr restrictions from global, domain, and user default settings
			$this->settings = new settings(['database' => $this->database, 'domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid]);
			$cidr_list = $this->settings->get('domain', 'cidr', []);
			if (check_cidr($cidr_list, $_SERVER['REMOTE_ADDR'])) {
				// The user has passed all authentication for: global, domain, and cidr
				// But, may still be blocked by other methods. Check the other methods in the user settings
				// for any additional methods that are active on the user and not on the domain (ie. TOTP).
				$authenticators = array_diff($this->settings->get('authentication', 'methods', []), $_SESSION['authentication']['methods'] ?? []);
				if (!$passkey_only && !empty($authenticators) && !$remember_me_login) {
					foreach ($authenticators as $name) {
						// Assume the plugin will not authorize the user until it is processed and returns true
						$_SESSION['authentication']['plugin'][$name]['authorized'] = false;

						// Set the plugin filename
						$plugin = __DIR__ . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . $name . ".php";

						// Process the plugin if it exists
						if (file_exists($plugin)) {
							// File and class name do not match so adjust the class name
							$class_name = "plugin_" . $name;

							// Create the plugin object
							$object = new $class_name();

							// Set database plugin key if it exists
							if ($object instanceof plugin_database && isset($this->key)) {
								$object->key = $this->key;
							}

							// Set common object properties for plugins
							$object->domain_name = $this->domain_name;
							$object->domain_uuid = $this->domain_uuid;

							// Plugins are supposed to short-circuit so the script should exit here if user is not authorized
							$array = $object->{$name}($this, $this->settings);

							//save the plugin result in the authentication session
							if (!empty($array) && is_array($array) && isset($array['authorized'])) {
								$_SESSION['authentication']['plugin'][$name] = $array;

								//use the plugin result when the user is authorized, so the session can be created
								if (!empty($array['authorized'])) {
									$result = $array;
								}
							}
						}

						// Check the last called plugin for authorization status and if any plugin returns false then the user is not authorized
						$authorized = $authorized & ($_SESSION['authentication']['plugin'][$name]['authorized'] ?? false);

						// No need to continue checking if plugin failed, but we will log the plugin responsible for rejection
						if (!$authorized) {
							// Set the reason for the failed login attempt to be logged
							$failed_login_message = "Authentication plugin '$name' blocked login attempt";
							// Exit the foreach loop
							break;
						}
					}
				}

				//the session must be created for the user that the first authentication method
				//identified; reject a result that names a different user
				if ($authorized && !empty($identity) && !$remember_me_login && ($result['user_uuid'] ?? null) !== $identity['user_uuid']) {
					$authorized = false;
					$failed_login_message = "Authentication methods returned different users";
					$failed_result = $result;
					unset($_SESSION['authentication']);
				}

				// Check if they are still authorized after checking all user plugins then create the session
				if ($authorized) {
					// user passed all authentication mechanisms and is authorized to login
					self::create_user_session($result, $this->settings);

					//the "Login with Passkey" flow is complete - clear the marker so a fresh login starts clean
					unset($_SESSION['authentication']['passkey_only_until']);
					$_SESSION['authentication']['passkey_only'] = false;

					// Rotate token after successful remember me login and cidr check
					if ($remember_me_login) {
						$remember_me->rotate_token($result['remember_old_selector']);
						unset($result['remember_old_selector']);
					}

					// Create initial remember me token
					if (!empty($_SESSION['remember_me']) && $this->settings->get('login', 'remember_me', false) && !$remember_me_login) {
						[$remember_selector, $remember_validator] = $remember_me->issue_token();

						// Save token to the user log array
						$_SESSION['authentication']['plugin'][$name]['remember_selector'] = $remember_selector;
						$_SESSION['authentication']['plugin'][$name]['remember_validator'] = $remember_validator;
					}
				}
			} else {
				//user failed the cidr check - no longer authorized
				$authorized = false;
				$failed_login_message = "CIDR blocked login attempt";
				$_SESSION['authentication']['plugin'][$name]['authorized'] = false;
			}
		}

		//set a session variable to indicate whether or not we are authorized
		$_SESSION['authorized'] = $authorized;

		//log the attempt
		if (!($remember_me_login && $authorized)) {
			user_logs::add($_SESSION['authentication']['plugin'][$name] ?? $failed_result ?? [], $failed_login_message);
		}

		//return the result
		return $result ?? false;
	}

	/**
	 * Get the user identified by the first authentication method that authorized the login
	 *
	 * @return array|null result of the authentication method or null when no method authorized the user yet
	 */
	private function identity() {
		foreach ($_SESSION['authentication']['plugin'] ?? [] as $row) {
			if (!empty($row['authorized']) && is_uuid($row['user_uuid'] ?? '')) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Creates a valid user session in the superglobal $_SESSION.
	 * <p>The $result must be a validated user with the appropriate variables set.<br>
	 * The associative array
	 *
	 * @param array|bool $result   Associative array containing: domain_uuid, domain_name, user_uuid, username. Contact
	 *                             keys can be empty, but should still be present. They include: contact_uuid,
	 *                             contact_name_given, contact_name_family, contact_image.
	 * @param settings   $settings From the settings object
	 *
	 * @return void
	 * @global string    $conf
	 * @global database  $database
	 */
	public static function create_user_session($result = [], $settings = null): void {

		//use the database global
		global $database;

		// validate data
		if (empty($result)) {
			return;
		}

		// Required keys
		$required_keys = [
			'domain_uuid' => true,
			'domain_name' => true,
			'user_uuid' => true,
			'username' => true,
		];

		// Any missing required_fields are left in the $diff array.
		// When all keys are present the $diff array will be empty.
		$diff = array_diff_key($required_keys, $result);

		// All required keys must be present in the $result associative array
		if (!empty($diff)) {
			return;
		}

		// Domain and User UUIDs must be valid UUIDs
		if (!is_uuid($result['domain_uuid']) || !is_uuid($result['user_uuid'])) {
			return;
		}

		// If Contact UUID has a value it must be a valid UUID
		if (!empty($result['contact_uuid']) && !is_uuid($result['contact_uuid'])) {
			return;
		}

		// Set the project root directory
		$project_root = dirname(__DIR__, 4);

		// Prove the domain exists in the domains table and use the stored name
		// rather than the value supplied by the caller. Bail out when the domain
		// cannot be found so no session is ever created for an unknown domain.
		$domain_name = domains::find_name_by_uuid($result["domain_uuid"], $database);
		if ($domain_name === false) {
			return;
		}

		//
		// All data validated continue to create the session
		//

		// Set the session variables
		$_SESSION["domain_uuid"] = $result["domain_uuid"];
		$_SESSION["domain_name"] = $domain_name;
		$_SESSION["user_uuid"] = $result["user_uuid"];
		$_SESSION["context"] = $domain_name;

		// Build the session server array to validate the session
		global $conf;
		if (!isset($conf['session.validate'])) {
			$conf['session.validate'][] = 'HTTP_USER_AGENT';
		}
		foreach ($conf['session.validate'] as $name) {
			$server_array[$name] = $_SERVER[$name];
		}

		// Save the user hash to be used in check_auth
		$_SESSION["user_hash"] = hash('sha256', implode($server_array));

		// User session array
		$_SESSION["user"]["domain_uuid"] = $result["domain_uuid"];
		$_SESSION["user"]["domain_name"] = $domain_name;
		$_SESSION["user"]["user_uuid"] = $result["user_uuid"];
		$_SESSION["user"]["username"] = $result["username"];
		$_SESSION["user"]["contact_uuid"] = $result["contact_uuid"] ?? null; //contact_uuid is optional

		// Check for contacts
		if (file_exists($project_root . '/core/contacts/')) {
			$_SESSION["user"]["contact_organization"] = $result["contact_organization"] ?? null;
			$_SESSION["user"]["contact_name"] = trim(($result["contact_name_given"] ?? '') . ' ' . ($result["contact_name_family"] ?? ''));
			$_SESSION["user"]["contact_name_given"] = $result["contact_name_given"] ?? null;
			$_SESSION["user"]["contact_name_family"] = $result["contact_name_family"] ?? null;
			$_SESSION["user"]["contact_image"] = !empty($result["contact_image"]) && is_uuid($result["contact_image"]) ? $result["contact_image"] : null;
		}

		//empty the permissions
		if (isset($_SESSION['permissions'])) {
			unset($_SESSION['permissions']);
		}

		//get the groups assigned to the user
		$group = new groups($database, $result["domain_uuid"], $result["user_uuid"]);
		$group->session();

		//get the permissions assigned to the user through the assigned groups
		$permission = new permissions($database, $result["domain_uuid"], $result["user_uuid"]);
		$permission->session();

		//get the domains
		if (file_exists($project_root . '/app/domains/resources/domains.php') && !is_cli()) {
			require_once $project_root . '/app/domains/resources/domains.php';
		}

		//initialize the parameters array
		$parameters = [];

		//get the user settings
		$sql = "select * from v_user_settings ";
		$sql .= "where domain_uuid = :domain_uuid ";
		$sql .= "and user_uuid = :user_uuid ";
		$sql .= "and user_setting_enabled = true ";
		$parameters['domain_uuid'] = $result["domain_uuid"];
		$parameters['user_uuid'] = $result["user_uuid"];
		$user_settings = $database->select($sql, $parameters, 'all');

		//store user settings in the session when available
		if (is_array($user_settings)) {
			foreach ($user_settings as $row) {
				$name = $row['user_setting_name'];
				$category = $row['user_setting_category'];
				$subcategory = $row['user_setting_subcategory'];
				if (isset($row['user_setting_value']) && setting_category_allowed($category)) {
					if (empty($subcategory)) {
						//$$category[$name] = $row['domain_setting_value'];
						if ($name == "array") {
							$_SESSION[$category][] = $row['user_setting_value'];
						} else {
							$_SESSION[$category][$name] = $row['user_setting_value'];
						}
					} else {
						//$$category[$subcategory][$name] = $row['domain_setting_value'];
						if ($name == "array") {
							$_SESSION[$category][$subcategory][] = $row['user_setting_value'];
						} else {
							$_SESSION[$category][$subcategory][$name] = $row['user_setting_value'];
						}
					}
				}
			}
		}

		//get the extensions that are assigned to this user
		if (file_exists($project_root . '/app/extensions/app_config.php')) {
			if (isset($_SESSION["user"]) && is_uuid($_SESSION["user_uuid"]) && is_uuid($_SESSION["domain_uuid"]) && !isset($_SESSION['user']['extension'])) {
				//define the array
				$parameters = [];

				//initialize the array
				$_SESSION['user']['extension'] = [];

				//get the user extension list
				$sql = "select ";
				$sql .= " e.extension_uuid, ";
				$sql .= " e.extension, ";
				$sql .= " e.number_alias, ";
				$sql .= " e.user_context, ";
				$sql .= " e.outbound_caller_id_name, ";
				$sql .= " e.outbound_caller_id_number, ";
				$sql .= " e.description ";
				$sql .= "from ";
				$sql .= " v_extension_users as u, ";
				$sql .= " v_extensions as e ";
				$sql .= "where ";
				$sql .= " e.domain_uuid = :domain_uuid ";
				$sql .= " and e.extension_uuid = u.extension_uuid ";
				$sql .= " and u.user_uuid = :user_uuid ";
				$sql .= " and e.enabled = 'true' ";
				$sql .= "order by ";
				$sql .= "e.extension asc ";
				$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
				$parameters['user_uuid'] = $_SESSION['user_uuid'];
				$extensions = $database->select($sql, $parameters, 'all');
				if (!empty($extensions)) {
					foreach ($extensions as $x => $row) {
						//set the destination
						$destination = $row['extension'];
						if (!empty($row['number_alias'])) {
							$destination = $row['number_alias'];
						}

						//build the user array
						$_SESSION['user']['extension'][$x]['domain_name'] = $_SESSION["domain_name"];
						$_SESSION['user']['extension'][$x]['user'] = $row['extension'];
						$_SESSION['user']['extension'][$x]['number_alias'] = $row['number_alias'];
						$_SESSION['user']['extension'][$x]['destination'] = $destination;
						$_SESSION['user']['extension'][$x]['extension_uuid'] = $row['extension_uuid'];
						$_SESSION['user']['extension'][$x]['outbound_caller_id_name'] = $row['outbound_caller_id_name'];
						$_SESSION['user']['extension'][$x]['outbound_caller_id_number'] = $row['outbound_caller_id_number'];
						$_SESSION['user']['extension'][$x]['user_context'] = $row['user_context'];
						$_SESSION['user']['extension'][$x]['description'] = $row['description'];

						//set the context
						$_SESSION['user']['user_context'] = $row["user_context"];
						$_SESSION['user_context'] = $row["user_context"];
					}
				}
			}
		}

		//set the time zone
		if (!isset($_SESSION["time_zone"]["user"])) {
			$_SESSION["time_zone"]["user"] = null;
		}
		if (strlen($_SESSION["time_zone"]["user"] ?? '') === 0) {
			//set the domain time zone as the default time zone
			date_default_timezone_set($settings->get('domain', 'time_zone', 'UTC'));
		} else {
			//set the user defined time zone
			date_default_timezone_set($_SESSION["time_zone"]["user"]);
		}

		//regenerate the session on login
		session_regenerate_id(true);

		//add the username to the session - username session could be set so check_auth uses an authorized session variable instead
		$_SESSION['username'] = $_SESSION['user']["username"];
		return;
	}

	/**
	 *  get_domain used to get the domain name from the URL or username and then sets both domain_name and domain_uuid
	 */
	public function get_domain() {

		//get the domain from the url
		$this->domain_name = $_SERVER["HTTP_HOST"];

		//get the domain name from the http value
		if (!empty($_REQUEST["domain_name"])) {
			$this->domain_name = $_REQUEST["domain_name"];
		}

		//remote port number from the domain name
		$domain_array = explode(":", $this->domain_name);
		if (count($domain_array) > 1) {
			$this->domain_name = $domain_array[0];
		}

		//if the username
		if (!empty($_REQUEST["username"])) {
			$_SESSION['username'] = trim($_REQUEST["username"]);
		}

		//get the domain name from the username
		if (!empty($_SESSION['username']) && $this->settings->get('users', 'unique', '') != "global") {
			$username_array = explode("@", $_SESSION['username']);
			if (count($username_array) > 1) {
				//get the domain name
				$domain_name = $username_array[count($username_array) - 1];

				//check if the domain from the username exists
				$domain_exists = false;
				foreach ($_SESSION['domains'] as $row) {
					if (lower_case($row['domain_name']) == lower_case($domain_name)) {
						$this->domain_uuid = $row['domain_uuid'];
						//use the domain name from the database
						$domain_name = $row['domain_name'];
						$domain_exists = true;
						break;
					}
				}

				//if the domain exists then set domain_name and update the username
				if ($domain_exists) {
					$this->domain_name = $domain_name;
					$this->username = substr($_SESSION['username'], 0, -(strlen($domain_name) + 1));
					//$_SESSION['domain_name'] = $domain_name;
					$_SESSION['username'] = $this->username;
					$_SESSION['domain_uuid'] = $this->domain_uuid;
				}

				//unset the domain name variable
				unset($domain_name);
			}
		}

		//get the domain uuid and domain settings
		if (isset($this->domain_name) && !isset($this->domain_uuid)) {
			foreach ($_SESSION['domains'] as $row) {
				if (lower_case($row['domain_name']) == lower_case($this->domain_name)) {
					$this->domain_uuid = $row['domain_uuid'];
					$_SESSION['domain_uuid'] = $row['domain_uuid'];
					//use the domain name from the database
					$this->domain_name = $row['domain_name'];
					break;
				}
			}
		}

		//set the setting arrays
		$obj = new domains(['database' => $this->database]);
		$obj->set();

		//set the domain settings
		if (!empty($this->domain_name) && !empty($_SESSION["domain_uuid"])) {
			//prove the domain name exists in the domains table before storing it in the
			//session, the value can come from HTTP_HOST or a request parameter and must
			//never become the session domain name unvalidated. when the submitted value is
			//not a domain, derive the name from the domain uuid instead of storing it.
			$verified_domain_name = domains::find_name($this->domain_name, $this->database);
			if ($verified_domain_name === false) {
				//the submitted value is not a domain in the database - derive the name from the
				//domain uuid instead so the session name always matches the session domain uuid
				$verified_domain_name = domains::find_name_by_uuid($_SESSION["domain_uuid"], $this->database);
			}
			if ($verified_domain_name !== false) {
				$_SESSION['domain_name'] = $verified_domain_name;
			}
			$_SESSION['domain_parent_uuid'] = $_SESSION["domain_uuid"];
		}

		//set the domain name
		return $this->domain_name;
	}
}

/*
$auth = new authentication;
$auth->username = "user";
$auth->password = "password";
$auth->domain_name = "sip.fusionpbx.com";
$response = $auth->validate();
print_r($response);
*/
