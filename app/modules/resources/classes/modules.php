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

//define the modules class
class modules {

	/**
	 * declare constant variables
	 */
	const app_name = 'modules';
	const app_uuid = '5eb9cba1-8cb6-5d21-e36a-775475f16b5e';

	/**
	 * declare public variables
	 */
	public $dir;
	public $esl;
	public $modules;
	public $msg;

	/**
	 * Set in the constructor. Must be a database object and cannot be null.
	 *
	 * @var database Database Object
	 */
	private $database;

	/**
	 * Settings object set in the constructor. Must be a settings object and cannot be null.
	 *
	 * @var settings Settings Object
	 */
	private $settings;

	/**
	 * User UUID set in the constructor. This can be passed in through the $settings_array associative array or set in
	 * the session global array
	 *
	 * @var string
	 */
	private $user_uuid;

	/**
	 * Domain UUID set in the constructor. This can be passed in through the $settings_array associative array or set
	 * in the session global array
	 *
	 * @var string
	 */
	private $domain_uuid;

	/**
	 * declare private variables
	 */
	private $permission_prefix;
	private $list_page;
	private $table;
	private $uuid_prefix;
	private $toggle_field;
	private $toggle_values;
	private $active_modules;

	/**
	 * Initializes the object with setting array.
	 *
	 * @param array $setting_array An array containing settings for domain, user, and database connections. Defaults to
	 *                             an empty array.
	 *
	 * @return void
	 */
	public function __construct(array $setting_array = []) {
		//set domain and user UUIDs
		$this->domain_uuid = $setting_array['domain_uuid'] ?? $_SESSION['domain_uuid'] ?? '';
		$this->user_uuid   = $setting_array['user_uuid'] ?? $_SESSION['user_uuid'] ?? '';

		//set objects
		$this->database = $setting_array['database'] ?? database::new();
		$this->settings = $setting_array['settings'] ?? new settings(['database' => $this->database, 'domain_uuid' => $this->domain_uuid, 'user_uuid' => $this->user_uuid]);
		$this->esl      = event_socket::create();

		//assign private variables
		$this->permission_prefix = 'module_';
		$this->list_page         = 'modules.php';
		$this->table             = 'modules';
		$this->uuid_prefix       = 'module_';
		$this->toggle_field      = 'module_enabled';
		$this->toggle_values     = ['true', 'false'];

		//get the list of active modules
		$json                 = $this->esl->request("api show modules as json");
		$this->active_modules = json_decode($json, true);
	}

	/**
	 * Get additional information about a specific module
	 *
	 * Retrieves and formats information about a module.
	 *
	 * @param string $name The name of the module to retrieve information for.
	 *
	 * @return array An array containing the formatted module information.
	 */
	public function info($name) {
		$module_label                  = substr($name, 4);
		$module_label                  = ucwords(str_replace("_", " ", $module_label));
		$mod['module_label']           = $module_label;
		$mod['module_name']            = $name;
		$mod['module_order']           = '800';
		$mod['module_enabled']         = false;
		$mod['module_default_enabled'] = false;
		$mod['module_description']     = '';
		switch ($name) {
			case "mod_alsa":
				$mod['module_label']           = 'ALSA';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'ALSA channel driver.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_amqp":
				$mod['module_label']           = 'AMQP';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'AMQP interface for message queue events.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_amr":
				$mod['module_label']           = 'AMR';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'AMR codec.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_amrwb":
				$mod['module_label']           = 'AMR WB';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'AMR-WB codec.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_av":
				$mod['module_label']           = 'AV';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Supports libav and RTMP streams.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_avmd":
				$mod['module_label']           = 'AVMD';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Advanced voicemail beep detection.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_blacklist":
				$mod['module_label']           = 'Blacklist';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Blacklist.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_b64":
				$mod['module_label']           = 'B64';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'B64 Codec.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_basic":
				$mod['module_label']           = 'Basic';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Basic language bindings.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_bcg729":
				$mod['module_label']           = 'BCG729';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'G729 Open Source Codec.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_bert":
				$mod['module_label']           = 'BERT';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'BERT (bit error rate testing) applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_bv":
				$mod['module_label']           = 'BV';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'BroadVoice16 and BroadVoice32 audio codecs.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_cdr_csv":
				$mod['module_label']           = 'CDR CSV';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'CSV call detail record handler.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_cdr_pg_csv":
				$mod['module_label']           = 'CDR PG CSV';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'PostgreSQL CSV call detail record handler.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_cdr_sqlite":
				$mod['module_label']           = 'CDR SQLite';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'SQLite call detail record handler.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_callcenter":
				$mod['module_label']           = 'Call Center';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Call queuing with agents and tiers for call centers.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_cepstral":
				$mod['module_label']           = 'Cepstral';
				$mod['module_category']        = 'Speech Recognition / Text to Speech';
				$mod['module_description']     = 'Text to Speech engine.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_cidlookup":
				$mod['module_label']           = 'CID Lookup';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Lookup caller id info.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_cluechoo":
				$mod['module_label']           = 'Cluechoo';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'A framework demo module.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_codec2":
				$mod['module_label']           = 'Codec2';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'Codec 2 open source low bitrate codec.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_commands":
				$mod['module_label']           = 'Commands';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'API interface commands.';
				$mod['module_order']           = 100;
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_conference":
				$mod['module_label']           = 'Conference';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Conference room module.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_console":
				$mod['module_label']           = 'Console';
				$mod['module_category']        = 'Loggers';
				$mod['module_description']     = 'Send logs to the console.';
				$mod['module_order']           = 400;
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_curl":
				$mod['module_label']           = 'CURL';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Allows scripts to make HTTP requests and return responses in plain text or JSON.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_cv":
				$mod['module_label']           = 'CV';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Computer vision applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_db":
				$mod['module_label']           = 'DB';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Database key / value storage functionality, dialing and limit backend.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_dialplan_asterisk":
				$mod['module_label']           = 'Dialplan Asterisk';
				$mod['module_category']        = 'Dialplan Interfaces';
				$mod['module_description']     = 'Allows Asterisk dialplans.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_dialplan_directory":
				$mod['module_label']           = 'Dialplan Directory';
				$mod['module_category']        = 'Dialplan Interfaces';
				$mod['module_description']     = 'Directory based dialplan.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_dialplan_xml":
				$mod['module_label']           = 'Dialplan XML';
				$mod['module_category']        = 'Dialplan Interfaces';
				$mod['module_description']     = 'Provides dialplan functionality in XML.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_directory":
				$mod['module_label']           = 'Directory';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Dial by name directory.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_distributor":
				$mod['module_label']           = 'Distributor';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Round robin call distribution.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_dptools":
				$mod['module_label']           = 'Dialplan Plan Tools';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Provides a number of apps and utilities for the dialplan.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_easyroute":
				$mod['module_label']           = 'Easyroute';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Route calls using easy route configurations.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_enum":
				$mod['module_label']           = 'ENUM';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Route PSTN numbers over internet according to ENUM servers, such as e164.org.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_erlang_event":
				$mod['module_label']           = 'Erlang Event';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'Send events via Erlang.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_esf":
				$mod['module_label']           = 'ESF';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Holds the multi cast paging application for SIP.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_esl":
				$mod['module_label']           = 'ESL';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'ESL client interface for outbound socket connections.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_event_multicast":
				$mod['module_label']           = 'Event Multicast';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'Send events via multicast.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_event_socket":
				$mod['module_label']           = 'Event Socket';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'Sends events via a single socket.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_event_test":
				$mod['module_label']           = 'Event Test';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'Event test applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_expr":
				$mod['module_label']           = 'Expr';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Expression evaluation library.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_fail2ban":
				$mod['module_label']           = 'Fail2ban';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'Block malicious IPs based on events (fail2ban).';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_fifo":
				$mod['module_label']           = 'FIFO';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'FIFO provides custom call queues including call park.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_flite":
				$mod['module_label']           = 'Flite';
				$mod['module_category']        = 'Speech Recognition / Text to Speech';
				$mod['module_description']     = 'Text to Speech engine.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_format_cdr":
				$mod['module_label']           = 'Format CDR';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'CDR format applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_fsk":
				$mod['module_label']           = 'FSK';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'FSK detection and generation (caller ID over FSK).';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_fsv":
				$mod['module_label']           = 'FSV';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Video application (Recording and playback).';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_g723_1":
				$mod['module_label']           = 'G.723.1';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'G.723.1 codec.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_g729":
				$mod['module_label']           = 'G.729';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'G729 codec supports passthrough mode';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_graylog2":
				$mod['module_label']           = 'Graylog2';
				$mod['module_category']        = 'Loggers';
				$mod['module_description']     = 'Send logs to a Graylog2 server.';
				$mod['module_order']           = 400;
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_h26x":
				$mod['module_label']           = 'H26x';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'Video codecs';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_h323":
				$mod['module_label']           = 'H323';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'H.323 channel driver.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_hash":
				$mod['module_label']           = 'Hash';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Resource limitation.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_hiredis":
				$mod['module_label']           = 'Hiredis';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Hiredis client library for Redis.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_httapi":
				$mod['module_label']           = 'HT-TAPI';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'HT-TAPI Hypertext Telephony API';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_http_cache":
				$mod['module_label']           = 'HTTP Cache';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'HTTP GET with caching';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_ilbc":
				$mod['module_label']           = 'iLBC';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'iLBC codec.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_imagick":
				$mod['module_label']           = 'Imagick';
				$mod['module_category']        = 'Formats';
				$mod['module_description']     = 'ImageMagick image rendering.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_java":
				$mod['module_label']           = 'Java';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Java scripting.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_json_cdr":
				$mod['module_label']           = 'JSON CDR';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'JSON call detail record handler.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_ladspa":
				$mod['module_label']           = 'Ladspa';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Auto-tune calls.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_lcr":
				$mod['module_label']           = 'LCR';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Least cost routing.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_ldap":
				$mod['module_label']           = 'LDAP';
				$mod['module_category']        = 'Directories';
				$mod['module_description']     = 'LDAP directory interface.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_limit":
				$mod['module_label']           = 'Limit';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Limit concurrent calls and resources.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_local_stream":
				$mod['module_label']           = 'Local Stream';
				$mod['module_category']        = 'Streams / Files';
				$mod['module_description']     = 'For local streams (play all the files in a directory).';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_logfile":
				$mod['module_label']           = 'Log File';
				$mod['module_category']        = 'Loggers';
				$mod['module_description']     = 'Send logs to the local file system.';
				$mod['module_order']           = 400;
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_loopback":
				$mod['module_label']           = 'Loopback';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'A loopback channel driver to make an outbound call as an inbound call.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_lua":
				$mod['module_label']           = 'Lua';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Lua script.';
				$mod['module_order']           = 200;
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_managed":
				$mod['module_label']           = 'Managed';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = '.NET managed code support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_mariadb":
				$mod['module_label']           = 'MariaDB';
				$mod['module_category']        = 'Databases';
				$mod['module_description']     = 'Client support for MariaDB / MySQL database.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_memcache":
				$mod['module_label']           = 'Memcached';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'API for memcached.';
				$mod['module_enabled']         = false;
				$mod['module_order']           = 150;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_mongo":
				$mod['module_label']           = 'Mongo';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'MongoDB API.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_native_file":
				$mod['module_label']           = 'Native File';
				$mod['module_category']        = 'File Format Interfaces';
				$mod['module_description']     = 'File interface for codec specific file formats.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_nibblebill":
				$mod['module_label']           = 'Nibblebill';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Billing module.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_odbc_cdr":
				$mod['module_label']           = 'ODBC CDR';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'ODBC call detail record handler.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_opal":
				$mod['module_label']           = 'OPAL';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'OPAL H.323 protocol implementation.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_openh264":
				$mod['module_label']           = 'OpenH264';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'OpenH264 video codec.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_opus":
				$mod['module_label']           = 'Opus';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'OPUS ultra-low delay audio codec';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_opusfile":
				$mod['module_label']           = 'Opusfile';
				$mod['module_category']        = 'Formats';
				$mod['module_description']     = 'Opus file format support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_osp":
				$mod['module_label']           = 'OSP';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Open Settlement Protocol for VoIP.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_park":
				$mod['module_label']           = 'Park';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Park Calls.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_perl":
				$mod['module_label']           = 'Perl';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Perl scripting.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_pgsql":
				$mod['module_label']           = 'PGSQL';
				$mod['module_category']        = 'Databases';
				$mod['module_description']     = 'Client support for PostgreSQL database.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_png":
				$mod['module_label']           = 'PNG';
				$mod['module_category']        = 'Formats';
				$mod['module_description']     = 'Image format Portable Network Graphics.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_pocketsphinx":
				$mod['module_label']           = 'PocketSphinx';
				$mod['module_category']        = 'Speech Recognition / Text to Speech';
				$mod['module_description']     = 'Speech Recognition.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_posix_timer":
				$mod['module_label']           = 'Posix Timer';
				$mod['module_category']        = 'Timers';
				$mod['module_description']     = 'POSIX timers.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_prefix":
				$mod['module_label']           = 'Prefix';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Prefix handling applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_python3":
				$mod['module_label']           = 'Python 3';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Python 3 scripting.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_random":
				$mod['module_label']           = 'Random';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Random string and number generation.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_redis":
				$mod['module_label']           = 'Redis';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Redis API for key/value storage.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_reference":
				$mod['module_label']           = 'Reference';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'Reference channel driver example.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_rtc":
				$mod['module_label']           = 'RTC';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Supports medias streaming for WebRTC and Verto.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_rtmp":
				$mod['module_label']           = 'RTMP';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Real Time Media Protocol';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_de":
				$mod['module_label']           = 'German';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'German sound files used for time, date, digits, etc.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_en":
				$mod['module_label']           = 'English';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'English sound files used for time, date, digits, etc.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_es":
				$mod['module_label']           = 'Spanish';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Spanish sound files used for time, date, digits, etc.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_es_ar":
				$mod['module_label']           = 'Spanish AR';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Spanish AR sound files used for time, date, digits, etc.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_fa":
				$mod['module_label']           = 'Farsi';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Farsi phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_say_fr":
				$mod['module_label']           = 'French';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play French phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_he":
				$mod['module_label']           = 'Hebrew';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Hebrew phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_hr":
				$mod['module_label']           = 'Croatian';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Croatian phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_say_hu":
				$mod['module_label']           = 'Hungarian';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Hungarian phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_it":
				$mod['module_label']           = 'Italian';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Italian phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_ja":
				$mod['module_label']           = 'Japanese';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Japanese phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_say_nl":
				$mod['module_label']           = 'Dutch';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Dutch phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_pl":
				$mod['module_label']           = 'Polish';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Polish phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_say_pt":
				$mod['module_label']           = 'Portuguese';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Portuguese phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_ru":
				$mod['module_label']           = 'Russian';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Russian phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_sv":
				$mod['module_label']           = 'Swedish';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Swedish phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_say_th":
				$mod['module_label']           = 'Thai';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Thai phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_say_zh":
				$mod['module_label']           = 'Chinese';
				$mod['module_category']        = 'Say';
				$mod['module_description']     = 'Play Chinese phrases using sound files for time, date, digits, and more.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_shell_stream":
				$mod['module_label']           = 'Shell Stream';
				$mod['module_category']        = 'Streams / Files';
				$mod['module_description']     = 'FFmpeg based file and stream interface.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_shout":
				$mod['module_label']           = 'Shout';
				$mod['module_category']        = 'Streams / Files';
				$mod['module_description']     = 'MP3 files and shoutcast streams.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_silk":
				$mod['module_label']           = 'SILK';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'SILK codec.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_signalwire":
				$mod['module_label']           = 'SignalWire';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'SignalWire applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_siren":
				$mod['module_label']           = 'Siren';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'Siren codec';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_skel":
				$mod['module_label']           = 'Skel';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Module framework demo.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_skel_codec":
				$mod['module_label']           = 'Skel Codec';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'Codec framework demo.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_skinny":
				$mod['module_label']           = 'Skinny';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'Cisco Skinny (SCCP) channel driver.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_smpp":
				$mod['module_label']           = 'SMPP';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'SMPP SMS gateway interface.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_sms":
				$mod['module_label']           = 'SMS';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Chat messages';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_snapshot":
				$mod['module_label']           = 'Snapshot';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Capture channel call state snapshots.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_sndfile":
				$mod['module_label']           = 'Sound File';
				$mod['module_category']        = 'File Format Interfaces';
				$mod['module_description']     = 'Multi-format file format transcoder (WAV, etc).';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_snmp":
				$mod['module_label']           = 'SNMP';
				$mod['module_category']        = 'Event Handlers';
				$mod['module_description']     = 'SNMP agent support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_sofia":
				$mod['module_label']           = 'Sofia';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'SIP module.';
				$mod['module_order']           = 300;
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_spandsp":
				$mod['module_label']           = 'SpanDSP';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'FAX provides fax send and receive.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_speex":
				$mod['module_label']           = 'Speex';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'Speex codec.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_spy":
				$mod['module_label']           = 'Spy';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Spy and barge applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_spidermonkey":
				$mod['module_label']           = 'SpiderMonkey';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'JavaScript support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_spidermonkey_core_db":
				$mod['module_label']           = 'SpiderMonkey Core DB';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Javascript support for SQLite.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_spidermonkey_curl":
				$mod['module_label']           = 'SpiderMonkey Curl';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Javascript curl support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_spidermonkey_socket":
				$mod['module_label']           = 'SpiderMonkey Socket';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Javascript socket support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_spidermonkey_teletone":
				$mod['module_label']           = 'SpiderMonkey Teletone';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'Javascript teletone support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_syslog":
				$mod['module_label']           = 'Syslog';
				$mod['module_category']        = 'Loggers';
				$mod['module_description']     = 'Send logs to a remote syslog server.';
				$mod['module_order']           = 400;
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_test":
				$mod['module_label']           = 'Test';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Test application.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_timerfd":
				$mod['module_label']           = 'Timerfd';
				$mod['module_category']        = 'Timers';
				$mod['module_description']     = 'Linux timerfd timers.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_tone_stream":
				$mod['module_label']           = 'Tone Stream';
				$mod['module_category']        = 'Streams / Files';
				$mod['module_description']     = 'Generate tone streams.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_tts_commandline":
				$mod['module_label']           = 'TTS Commandline';
				$mod['module_category']        = 'Speech Recognition / Text to Speech';
				$mod['module_description']     = 'Commandline text to speech engine.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_unimrcp":
				$mod['module_label']           = 'MRCP';
				$mod['module_category']        = 'Speech Recognition / Text to Speech';
				$mod['module_description']     = 'Media Resource Control Protocol.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_valet_parking":
				$mod['module_label']           = 'Valet Parking';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Call parking';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_v8":
				$mod['module_label']           = 'V8';
				$mod['module_category']        = 'Languages';
				$mod['module_description']     = 'V8 JavaScript engine.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_verto":
				$mod['module_label']           = 'Verto';
				$mod['module_category']        = 'Endpoints';
				$mod['module_description']     = 'Verto channel driver for WebRTC.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_video_filter":
				$mod['module_label']           = 'Video Filter';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Video filter applications.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_vlc":
				$mod['module_label']           = 'VLC';
				$mod['module_category']        = 'Formats';
				$mod['module_description']     = 'VLC media player file interface.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_vmd":
				$mod['module_label']           = 'VMD';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Visual voice mail detection.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_voicemail":
				$mod['module_label']           = 'Voicemail';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Full featured voicemail module.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_voicemail_ivr":
				$mod['module_label']           = 'Voicemail IVR';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'Voicemail IVR interface.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_translate":
				$mod['module_label']           = 'Translate';
				$mod['module_category']        = 'Applications';
				$mod['module_description']     = 'format numbers into a specified format.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_webm":
				$mod['module_label']           = 'WebM';
				$mod['module_category']        = 'Formats';
				$mod['module_description']     = 'WebM file format support.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_xml_cdr":
				$mod['module_label']           = 'XML CDR';
				$mod['module_category']        = 'XML Interfaces';
				$mod['module_description']     = 'XML based call detail record handler.';
				$mod['module_enabled']         = true;
				$mod['module_default_enabled'] = true;
				break;
			case "mod_xml_curl":
				$mod['module_label']           = 'XML Curl';
				$mod['module_category']        = 'XML Interfaces';
				$mod['module_description']     = 'Request XML config files dynamically.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_xml_ldap":
				$mod['module_label']           = 'XML LDAP';
				$mod['module_category']        = 'XML Interfaces';
				$mod['module_description']     = 'LDAP based XML gateway.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_xml_rpc":
				$mod['module_label']           = 'XML RPC';
				$mod['module_category']        = 'XML Interfaces';
				$mod['module_description']     = 'XML Remote Procedure Calls. Issue commands from your web application.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_xml_scgi":
				$mod['module_label']           = 'XML SCGI';
				$mod['module_category']        = 'XML Interfaces';
				$mod['module_description']     = 'SCGI XML Gateway.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			case "mod_yuv":
				$mod['module_label']           = 'YUV';
				$mod['module_category']        = 'Codecs';
				$mod['module_description']     = 'YUV color space conversion.';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
				break;
			default:
				$mod['module_category']        = 'Auto';
				$mod['module_enabled']         = false;
				$mod['module_default_enabled'] = false;
		}
		return $mod;
	}

	//check to see if the module exists in the array

	/**
	 * Check if a module exists in the collection of modules.
	 *
	 * @param string $name The name of the module to check for existence.
	 *
	 * @return bool True if the module exists, false otherwise.
	 */
	public function exists($name) {
		//set the default
		$result = false;
		//look for the module
		foreach ($this->modules as $row) {
			if ($row['module_name'] == $name) {
				$result = true;
				break;
			}
		}
		//return the result
		return $result;
	}

	/**
	 * Check the status of the module
	 *
	 * @param string $name Module name to check for activity
	 *
	 * @return bool True if the module is active, false otherwise
	 */
	public function active($name) {
		foreach ($this->active_modules['rows'] as $row) {
			if ($row['ikey'] === $name) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sets a list of modules in the object property modules.
	 *
	 * @return void
	 */
	public function get_modules() {
		$sql           = "select * from v_modules ";
		$sql           .= "order by module_category,  module_label";
		$this->modules = $this->database->select($sql, null, 'all');
	}

	//add missing modules for more module info see http://wiki.freeswitch.com/wiki/Modules

	/**
	 * Synchronize modules with the database.
	 *
	 * Scans the module directory for new or updated modules and inserts them into
	 * the database. If a module is found, it is added to the database with its label,
	 * name, description, category, order, enabled status, and default enabled status.
	 *
	 * @return void
	 */
	public function synch() {
		if (false !== ($handle = opendir($this->dir ?? ''))) {

			//add multi-lingual support
			$language = new text;
			$text = $language->get();

			$modules_new  = '';
			$module_found = false;
			$x            = 0;
			while (false !== ($file = readdir($handle))) {
				if ($file != "." && $file != "..") {
					if (substr($file, -3) == ".so" || substr($file, -4) == ".dll") {
						if (substr($file, -3) == ".so") {
							$name = substr($file, 0, -3);
						}
						if (substr($file, -4) == ".dll") {
							$name = substr($file, 0, -4);
						}
						//skip files that do not resolve to a valid module name
						if (!preg_match('/^[0-9A-Za-z\-_.]+$/D', (string) $name)) {
							continue;
						}
						if (!$this->exists($name)) {
							//set module found to true
							$module_found = true;
							//get the module array
							$mod = $this->info($name);
							//append the module label
							$modules_new .= "<li>" . $mod['module_label'] . "</li>\n";
							//set the order
							$order = $mod['module_order'];
							//build insert array
							$array['modules'][$x]['module_uuid']            = uuid();
							$array['modules'][$x]['module_label']           = $mod['module_label'];
							$array['modules'][$x]['module_name']            = $mod['module_name'];
							$array['modules'][$x]['module_description']     = $mod['module_description'];
							$array['modules'][$x]['module_category']        = $mod['module_category'];
							$array['modules'][$x]['module_order']           = $order;
							$array['modules'][$x]['module_enabled']         = $mod['module_enabled'];
							$array['modules'][$x]['module_default_enabled'] = $mod['module_default_enabled'];
							$x++;
						}
					}
				}
			}
			if (!empty($array) && is_array($array) && @sizeof($array) != 0) {
				//grant temporary permissions
				$p = permissions::new();
				$p->add('module_add', 'temp');
				//execute insert
				$this->database->app_name = 'modules';
				$this->database->app_uuid = '5eb9cba1-8cb6-5d21-e36a-775475f16b5e';
				$this->database->save($array);
				unset($array);
				//revoke temporary permissions
				$p->delete('module_add', 'temp');
			}
			closedir($handle);
			if ($module_found) {
				$msg = "<strong>".$text['message-added_new_modules'].":</strong><br />\n";
				$msg .= "<div style='display: flex; justify-content: center;'>\n";
				$msg .= "	<ul style='text-align: left; margin: 0;'>\n";
				$msg .= $modules_new;
				$msg .= "	</ul>\n";
				$msg .= "</div>\n";
				$this->msg = $msg;
			}
		}
	}

	//save the modules.conf.xml file

	/**
	 * Composes the XML configuration for modules and saves it to modules.conf.xml file in the switch/autoload_configs
	 * directory configured in the global default settings.
	 */
	function xml() {
		//set the globals
		global $config, $domain_uuid;

		//compose xml
		$xml = "<configuration name=\"modules.conf\" description=\"Modules\">\n";
		$xml .= "	<modules>\n";

		$sql    = "select * from v_modules ";
		$sql    .= "order by module_order asc, ";
		$sql    .= "module_category asc ";
		$result = $this->database->select($sql, null, 'all');
		unset($sql);

		$prev_module_cat = '';
		if (is_array($result) && @sizeof($result) != 0) {
			foreach ($result as $row) {
				if ($prev_module_cat != $row['module_category']) {
					//remove the comment terminator to keep the generated xml valid
					$module_category = str_replace('--', '', (string) $row['module_category']);
					$xml .= "\n		<!-- " . xml::escape($module_category) . " -->\n";
				}
				if ($row['module_enabled']) {
					$xml .= "		<load module=\"" . xml::escape($row['module_name']) . "\"/>\n";
				}
				$prev_module_cat = $row['module_category'];
			}
		}
		unset($result, $row);

		$xml .= "\n";
		$xml .= "	</modules>\n";
		$xml .= "</configuration>";

		if (!empty($this->settings->get('switch', 'conf')) && is_writable($this->settings->get('switch', 'conf') . '/autoload_configs/modules.conf.xml')) {
			$fout = fopen($this->settings->get('switch', 'conf') . "/autoload_configs/modules.conf.xml", "w");
			fwrite($fout, $xml);
			unset($xml);
			fclose($fout);
		}

		//apply settings
		$_SESSION["reload_xml"] = true;
	}

	/**
	 * Initiates the starting process.
	 *
	 * @param mixed[] $records Data required for the starting process
	 *
	 * @see modules::control()
	 */
	public function start($records) {
		$this->control('start', $records);
	}

	/**
	 * Stops a module from the switch.
	 *
	 * @param mixed[] $records Data required for the termination process
	 *
	 * @see modules::control()
	 */
	public function stop($records) {
		$this->control('stop', $records);
	}

	/**
	 * Performs the specified control action on the checked modules.
	 *
	 * @param string  $action  The type of control to be performed ('start' or 'stop')
	 * @param mixed[] $records An array of records containing information about the modules to be controlled
	 */
	private function control($action, $records) {
		if (permission_exists($this->permission_prefix . 'edit')) {

			//set local variables
			switch ($action) {
				case 'start':
					$action           = 'load';
					$response_message = 'message-module_started';
					break;
				case 'stop':
					$action           = 'unload';
					$response_message = 'message-module_stopped';
					break;
				default:
					exit;
			}

			//add multi-lingual support
			$language = new text;
			$text     = $language->get();

			//validate the token
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				message::add($text['message-invalid_token'], 'negative');
				header('Location: ' . $this->list_page);
				exit;
			}

			//control the checked modules
			if (is_array($records) && @sizeof($records) != 0) {

				//filter out unchecked modules, build where clause for below
				foreach ($records as $record) {
					if (!empty($record['checked']) && $record['checked'] == 'true' && is_uuid($record['uuid'])) {
						$uuids[] = "'" . $record['uuid'] . "'";
					}
				}

				//get module details
				if (!empty($uuids) && is_array($uuids) && @sizeof($uuids) != 0) {
					$sql  = "select " . $this->uuid_prefix . "uuid as uuid, module_name as module, module_enabled as enabled from v_" . $this->table . " ";
					$sql  .= "where " . $this->uuid_prefix . "uuid in (" . implode(', ', $uuids) . ") ";
					$rows = $this->database->select($sql, $parameters ?? null, 'all');
					if (is_array($rows) && @sizeof($rows) != 0) {
						foreach ($rows as $row) {
							$modules[$row['uuid']]['name']    = $row['module'];
							$modules[$row['uuid']]['enabled'] = $row['enabled'];
						}
					}
					unset($sql, $parameters, $rows, $row);
				}

				if (is_array($modules) && @sizeof($modules) != 0) {
					//create the event socket connection
					$esl = event_socket::create();

					if ($esl->is_connected()) {
						//control modules
						foreach ($modules as $module_uuid => $module) {
							//validate the module name to prevent command injection into the switch
							if (!preg_match('/^[0-9A-Za-z\-_.]+$/D', (string) $module['name'])) {
								continue;
							}
							if ($module['enabled'] == 'true') {
								$responses[$module_uuid]['module']  = $module['name'];
								$responses[$module_uuid]['message'] = trim(event_socket::api($action . ' ' . $module['name']));
							} else {
								$responses[$module_uuid]['module']  = $module['name'];
								$responses[$module_uuid]['message'] = $text['label-disabled'];
							}
						}

						//set message
						$message = $text[$response_message];
						if (is_array($responses) && @sizeof($responses) != 0) {
							foreach ($responses as $response) {
								$message .= "<br><strong>" . $response['module'] . "</strong>: " . $response['message'];
							}
						}
						message::add($message, 'positive', 7000);
					}
				}
			}

		}
	}

	/**
	 * Deletes one or more records.
	 *
	 * @param array $records An array of record IDs to delete, where each ID is an associative array
	 *                       containing 'uuid' and 'checked' keys. The 'checked' value indicates
	 *                       whether the corresponding checkbox was checked for deletion.
	 *
	 * @return void No return value; this method modifies the database state and sets a message.
	 */
	public function delete($records) {
		if (permission_exists($this->permission_prefix . 'delete')) {

			//add multi-lingual support
			$language = new text;
			$text     = $language->get();

			//validate the token
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				message::add($text['message-invalid_token'], 'negative');
				header('Location: ' . $this->list_page);
				exit;
			}

			//delete the checked modules
			if (is_array($records) && @sizeof($records) != 0) {

				//filter out unchecked modules, build where clause for below
				foreach ($records as $record) {
					if (!empty($record['checked']) && $record['checked'] == 'true' && is_uuid($record['uuid'])) {
						$uuids[] = "'" . $record['uuid'] . "'";
					}
				}

				//get module details
				if (is_array($uuids) && @sizeof($uuids) != 0) {
					$sql  = "select " . $this->uuid_prefix . "uuid as uuid, module_name as module from v_" . $this->table . " ";
					$sql  .= "where " . $this->uuid_prefix . "uuid in (" . implode(', ', $uuids) . ") ";
					$rows = $this->database->select($sql, $parameters ?? null, 'all');
					if (is_array($rows) && @sizeof($rows) != 0) {
						foreach ($rows as $row) {
							$modules[$row['uuid']]['name'] = $row['module'];
						}
					}
					unset($sql, $parameters, $rows, $row);
				}

				//build the delete array
				if (is_array($modules) && @sizeof($modules) != 0) {
					$x = 0;
					foreach ($modules as $module_uuid => $module) {
						$array[$this->table][$x][$this->uuid_prefix . 'uuid'] = $module_uuid;
						$x++;
					}
				}

				//delete the checked rows
				if (is_array($array) && @sizeof($array) != 0) {

					//create the event socket connection
					$esl = event_socket::create();

					//stop modules
					if ($esl->is_connected()) {
						foreach ($modules as $module_uuid => $module) {
							//validate the module name to prevent command injection into the switch
							if (preg_match('/^[0-9A-Za-z\-_.]+$/D', (string) $module['name']) && $this->active($module['name'])) {
								$responses[$module_uuid]['module']  = $module['name'];
								$responses[$module_uuid]['message'] = trim(event_socket::api('unload ' . $module['name']));
							}
						}
					}

					//execute delete
					$this->database->delete($array);
					unset($array);

					//rewrite mod
					$this->xml();

					//set message
					$message = $text['message-delete'];
					if (!empty($responses) && is_array($responses) && @sizeof($responses) != 0) {
						foreach ($responses as $response) {
							$message .= "<br><strong>" . $response['module'] . "</strong>: " . $response['message'];
						}
					}
					message::add($message, 'alert', 7000);

				}
			}

		}
	}

	/**
	 * Toggles the state of one or more records.
	 *
	 * @param array $records  An array of record IDs to delete, where each ID is an associative array
	 *                        containing 'uuid' and 'checked' keys. The 'checked' value indicates
	 *                        whether the corresponding checkbox was checked for deletion.
	 *
	 * @return void No return value; this method modifies the database state and sets a message.
	 */
	public function toggle($records) {
		if (permission_exists($this->permission_prefix . 'edit')) {

			//add multi-lingual support
			$language = new text;
			$text     = $language->get();

			//validate the token
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				message::add($text['message-invalid_token'], 'negative');
				header('Location: ' . $this->list_page);
				exit;
			}

			//toggle the checked records
			if (is_array($records) && @sizeof($records) != 0) {

				//get current toggle state
				foreach ($records as $x => $record) {
					if (!empty($record['checked']) && $record['checked'] == 'true' && is_uuid($record['uuid'])) {
						$uuids[] = "'" . $record['uuid'] . "'";
					}
				}
				if (is_array($uuids) && @sizeof($uuids) != 0) {
					$sql  = "select " . $this->uuid_prefix . "uuid as uuid, " . $this->toggle_field . " as state, module_name as name from v_" . $this->table . " ";
					$sql  .= "where " . $this->uuid_prefix . "uuid in (" . implode(', ', $uuids) . ") ";
					$rows = $this->database->select($sql, $parameters ?? null, 'all');
					if (is_array($rows) && @sizeof($rows) != 0) {
						foreach ($rows as $row) {
							$modules[$row['uuid']]['state'] = $row['state'];
							$modules[$row['uuid']]['name']  = $row['name'];
						}
					}
					unset($sql, $parameters, $rows, $row);
				}

				//build update array
				$x = 0;
				if (is_array($modules) && @sizeof($modules) != 0) {
					foreach ($modules as $uuid => $module) {
						$array[$this->table][$x][$this->uuid_prefix . 'uuid'] = $uuid;
						$array[$this->table][$x][$this->toggle_field]         = $module['state'] == $this->toggle_values[0] ? $this->toggle_values[1] : $this->toggle_values[0];
						$x++;
					}
				}

				//save the changes
				if (is_array($array) && @sizeof($array) != 0) {

					//save the array

					$this->database->save($array);
					unset($array);

					//create the event socket connection
					$esl = event_socket::create();

					//stop modules if active
					if ($esl->is_connected()) {
						foreach ($modules as $module_uuid => $module) {
							//validate the module name to prevent command injection into the switch
							if (preg_match('/^[0-9A-Za-z\-_.]+$/D', (string) $module['name']) && $this->active($module['name'])) {
								$cmd                                = 'unload ' . $module['name'];
								$responses[$module_uuid]['module']  = $module['name'];
								$responses[$module_uuid]['message'] = trim(event_socket::api($cmd));
							}
						}
					}

					//rewrite mod
					$this->xml();

					//set message
					$message = $text['message-toggle'];
					if (!empty($responses) && is_array($responses) && @sizeof($responses) != 0) {
						foreach ($responses as $response) {
							$message .= "<br><strong>" . $response['module'] . "</strong>: " . $response['message'];
						}
					}
					message::add($message, 'positive', 7000);

				}
				unset($records, $modules);
			}

		}
	} //method

} //class

/*
$mod = new modules;
$mod->dir = $this->settings->get('switch', 'mod');
echo $mod->dir."\n";
//get modules from the database
	$mod->get_modules();
//module exists
	if ($mod->exists("mod_lua")) {
		echo "exists true\n";
	}
	else {
		echo "exists false\n";
	}
//module active
	if ($mod->active("mod_lua")) {
		echo "active true\n";
	}
	else {
		echo "active false\n";
	}
//synch
	$mod->synch();
	echo $mod->msg;
//show module info
	$result = $mod->info("mod_lua");
	echo "<pre>\n";
	print_r($result);
	echo "</pre>\n";
//list modules
	//$result = $mod->modules
	//echo "<pre>\n";
	//print_r($result);
	//echo "</pre>\n";
*/
