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
	Portions created by the Initial Developer are Copyright (C) 2018 - 2026
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

/**
 * call_recordings class
 */
class call_recordings {

	/**
	 * declare constant variables
	 */
	const app_name = 'follow_me';
	const app_uuid = 'b1b70f85-6b42-429b-8c5a-60c8b02b7d14';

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
	 * Username set in the constructor. This can be passed in through the $settings_array associative array or set in
	 * the session global array
	 *
	 * @var string
	 */
	private $username;

	/**
	 * Domain UUID set in the constructor. This can be passed in through the $settings_array associative array or set
	 * in the session global array
	 *
	 * @var string
	 */
	private $domain_uuid;

	/**
	 * Domain name set in the constructor. This can be passed in through the $settings_array associative array or set
	 * in the session global array
	 *
	 * @var string
	 */
	private $domain_name;

	/**
	 * declare the variables
	 */
	private $name;
	private $table;
	private $description_field;
	private $location;
	public $recording_uuid;
	public $binary;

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

		//assign the variables
		$this->name              = 'call_recording';
		$this->table             = 'call_recordings';
		$this->description_field = 'call_recording_description';
		$this->location          = 'call_recordings.php';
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
		if (permission_exists($this->name . '_delete')) {

			//add multi-lingual support
			$language = new text;
			$text     = $language->get();

			//validate the token
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				message::add($text['message-invalid_token'], 'negative');
				header('Location: ' . $this->location);
				exit;
			}

			//delete multiple records
			if (is_array($records) && @sizeof($records) != 0) {
				//build the delete array
				$x = 0;
				foreach ($records as $record) {
					//add to the array
					if (!empty($record['checked']) && $record['checked'] == 'true' && is_uuid($record['uuid'])) {
						//get the information to delete
						$sql = "select call_recording_name, call_recording_path ";
						$sql .= "from view_call_recordings ";
						$sql .= "where call_recording_uuid = :call_recording_uuid ";
						if (!permission_exists('call_recording_all')) {
							$sql .= "and domain_uuid = :domain_uuid ";
							$parameters['domain_uuid'] = $this->domain_uuid;
						}
						$parameters['call_recording_uuid'] = $record['uuid'];
						$field = $this->database->select($sql, $parameters, 'row');
						if (is_array($field) && @sizeof($field) != 0) {
							//delete the file on the file system
							if (file_exists($field['call_recording_path'] . '/' . $field['call_recording_name'])) {
								unlink($field['call_recording_path'] . '/' . $field['call_recording_name']);
							}

							//build call recording delete array
							$array['xml_cdr'][$x]['xml_cdr_uuid'] = $record['uuid'];
							$array['xml_cdr'][$x]['record_path'] = null;
							$array['xml_cdr'][$x]['record_name'] = null;
							$array['xml_cdr'][$x]['record_length'] = null;

							//increment the id
							$x++;
						}
						unset($sql, $parameters, $field);
					}
				}

				//delete the checked rows
				if (is_array($array) && @sizeof($array) != 0) {

					//add temporary permissions
					$p = permissions::new();
					$p->add('xml_cdr_edit', 'temp');

					//remove record_path, record_name and record_length
					$this->database->app_name = 'xml_cdr';
					$this->database->app_uuid = '4a085c51-7635-ff03-f67b-86e834422848';
					$this->database->save($array, false);
					$message = $this->database->message;
					unset($array);

					//remove the temporary permissions
					$p->delete('xml_cdr_edit', 'temp');

					//set message
					message::add($text['message-delete']);

				}
				unset($records);
			}
		}
	}

	/**
	 * Add transcript to the xml_cdr_transcripts queue
	 *
	 * @param array $params contain domain_uuid, xml_cdr_uuid and call_direction, transcript_json, transcribe_summary
	 *
	 * @return void
	 */
	public function transcribe_queue($params) {
		//set the global variables
		global $database;

		//get the settings for this domain
		$settings = new settings(['database' => $database, 'domain_uuid' => $params['domain_uuid']]);

		//set the domain_uuid
		$domain_uuid = $params['domain_uuid'];

		//define the array
		$array = [];

		//define the variable(s)
		$call_summary = '';

		//summarize the transcript
		if ($settings->get('language_model', 'enabled') && $settings->get('call_recordings', 'summary_enabled') && !empty($params['transcribe_message'])) {
			//get the transcribed text
			$transcribe_text = transcribe::conversation_format($params['transcribe_message'], 'text');

			//get the summary language model prompt
			$default_prompt = "Summarize this conversation with Key Points, Action Items if any, and Sentiment. Use names when they are provided. Keep the summary professional. Return text without markdown.";
			$prompt = $this->settings->get('call_recordings', 'summary_model_prompt', $default_prompt);

			//combine the prompt with the call transcript
			$request_data['prompt'] = $prompt . "```\n".$transcribe_text."\n```";

			//get the summary language model name
			$request_model = $this->settings->get('call_recordings', 'summary_model_name', 'ministral-3:8b');

			//load the language model and get the call summary
			$language_model = new language_model();
			$params['transcript_summary'] = $language_model->request($request_model, $request_data);

			//get the summary from the params
			$transcript_summary = $params['transcript_summary'] ?? '';

			//format the call recording transcript summary
			require_once "resources/classes/parsedown.php";
			$parsedown = new Parsedown();
			$parsedown->setSafeMode(true);
			$parsedown->setMarkupEscaped(true);
			$call_summary = str_replace('###', '', $transcript_summary);
			$call_summary = str_replace('&amp;', '&', $parsedown->text($call_summary));
		}

		//prepare the array with the transcript details
		$array['xml_cdr_transcripts'][0]['xml_cdr_transcript_uuid'] = $params['xml_cdr_uuid'];
		$array['xml_cdr_transcripts'][0]['domain_uuid'] = $params['domain_uuid'];
		$array['xml_cdr_transcripts'][0]['xml_cdr_uuid'] = $params['xml_cdr_uuid'];
		$array['xml_cdr_transcripts'][0]['transcript_json'] = $params['transcribe_message'];
		$array['xml_cdr_transcripts'][0]['transcript_summary'] = $params['transcript_summary'] ?? '';

		//add temporary permissions
		$p = permissions::new();
		$p->add('xml_cdr_transcript_add', 'temp');
		$p->add('xml_cdr_transcript_edit', 'temp');

		//save the call recording transcript
		$result = $this->database->save($array, false);
		unset($array);

		//remove the temporary permissions
		$p->delete('xml_cdr_transcript_add', 'temp');
		$p->delete('xml_cdr_transcript_edit', 'temp');

		//get the email settings
		$email_address = $settings->get('call_recordings', 'email_address');
		$email_template = $settings->get('call_recordings', 'email_template');

		//set default language - need to have a way to set the language
		if (!empty($settings->get('domain', 'language'))) {
			$template_language = $settings->get('domain', 'language');
		}
		else {
			$template_language = 'en-us';
		}

		//set the time zone
		$time_zone = $settings->get('domain','time_zone', date_default_timezone_get());

		//set the variables
		$hostname = system('hostname');
		$email_queue_uuid = uuid();
		$email_from = $settings->get('email', 'smtp_from');
		if (isset($record_name)) {
			$email_attachment_type = substr($record_name, -3);
		}

		//send the email
		if (isset($email_address) && !empty($params['transcribe_message'])) {
			//format the transcription variables for text and html
			$transcribe_html = transcribe::conversation_format($params['transcribe_message'], 'html');

			//get the call details
			$sql = "SELECT ";
			$sql .= " domain_name, ";
			$sql .= " caller_id_name, ";
			$sql .= " caller_id_number, ";
			$sql .= " caller_destination, ";
			$sql .= " destination_number, ";
			$sql .= " to_char(timezone(:time_zone, start_stamp), 'DD Mon YYYY') as start_date, \n";
			$sql .= " to_char(timezone(:time_zone, start_stamp), 'HH12:MI:SS am') as start_time, \n";
			$sql .= " to_char(timezone(:time_zone, end_stamp), 'DD Mon YYYY') as end_date, \n";
			$sql .= " to_char(timezone(:time_zone, end_stamp), 'HH12:MI:SS am') as end_time, \n";
			$sql .= " duration ";
			$sql .= "FROM v_xml_cdr ";
			$sql .= "WHERE domain_uuid = :domain_uuid ";
			$sql .= "AND xml_cdr_uuid = :xml_cdr_uuid ";
			$parameters['domain_uuid'] = $params['domain_uuid'];
			$parameters['xml_cdr_uuid'] = $params['xml_cdr_uuid'];
			$parameters['time_zone'] = $time_zone;
			$row = $this->database->select($sql, $parameters, 'row');
			$domain_name = $row["domain_name"];
			$caller_id_name = $row["caller_id_name"];
			$caller_id_number = $row["caller_id_number"];
			$caller_destination = $row["caller_destination"];
			$destination_number = $row["destination_number"];
			$start_date = $row["start_date"];
			$start_time = $row["start_time"];
			$end_date = $row["end_date"];
			$end_time = $row["end_time"];
			$time = $row["time"];
			$duration = $row["duration"];
			unset($parameters);

			//get the email template
			$sql = "SELECT * FROM v_email_templates ";
			$sql .= "WHERE (domain_uuid = :domain_uuid or domain_uuid is null) ";
			$sql .= "AND template_language = :template_language ";
			$sql .= "AND template_category = 'call_recordings' ";
			$sql .= "AND template_subcategory = 'transcription' ";
			$sql .= "AND template_enabled = 'true' ";
			$sql .= "ORDER BY domain_uuid DESC ";
			$parameters['domain_uuid'] = $domain_uuid;
			$parameters['template_language'] = $template_language;
			$row = $this->database->select($sql, $parameters, 'row');
			$email_subject = $row["template_subject"];
			$email_body = $row["template_body"];
			unset($parameters);

			//replace variables in email subject
			$email_subject = str_replace('${domain_name}', $domain_name, $email_subject);
			$email_subject = str_replace('${email_address}', $email_address, $email_subject);
			$email_subject = str_replace('${caller_id_name}', $caller_id_name, $email_subject);
			$email_subject = str_replace('${caller_id_number}', $caller_id_number, $email_subject);
			$email_subject = str_replace('${caller_destination}', $caller_destination, $email_subject);
			$email_subject = str_replace('${destination_number}', $destination_number, $email_subject);
			$email_subject = str_replace('${start_date}', $start_date, $email_subject);
			$email_subject = str_replace('${start_time}', $start_time, $email_subject);
			$email_subject = str_replace('${end_date}', $end_date, $email_subject);
			$email_subject = str_replace('${end_time}', $end_time, $email_subject);
			$email_subject = str_replace('${duration}', $duration, $email_subject);
			$email_subject = str_replace('${length}', $duration, $email_subject);
			$email_subject = str_replace('${time}', $start_time, $email_subject);

			//replace variables in email body
			$email_body = str_replace('${domain_name}', $domain_name, $email_body);
			$email_body = str_replace('${email_address}', $email_address, $email_body);
			$email_body = str_replace('${caller_id_name}', $caller_id_name, $email_body);
			$email_body = str_replace('${caller_id_number}', $caller_id_number, $email_body);
			$email_body = str_replace('${caller_destination}', $caller_destination, $email_body);
			$email_body = str_replace('${destination_number}', $destination_number, $email_body);
			$email_body = str_replace('${start_date}', $start_date, $email_body);
			$email_body = str_replace('${start_time}', $start_time, $email_body);
			$email_body = str_replace('${end_date}', $end_date, $email_body);
			$email_body = str_replace('${end_time}', $end_time, $email_body);
			$email_body = str_replace('${time}', $start_time, $email_body);
			$email_body = str_replace('${duration}', $duration, $email_body);
			$email_body = str_replace('${length}', $duration, $email_body);
			$email_body = str_replace('${summary}', $call_summary, $email_body);
			$email_body = str_replace('${transcript}', $transcribe_html, $email_body);

			//send email with the email_queue
			$array['email_queue'][0]['email_queue_uuid'] = $email_queue_uuid;
			$array['email_queue'][0]['domain_uuid'] = $domain_uuid;
			$array['email_queue'][0]['hostname'] = $hostname;
			$array['email_queue'][0]['email_date'] = 'now()';
			$array['email_queue'][0]['email_from'] = $email_from;
			$array['email_queue'][0]['email_to'] = $email_address;
			$array['email_queue'][0]['email_subject'] = $email_subject;
			$array['email_queue'][0]['email_body'] = $email_body;
			$array['email_queue'][0]['email_status'] = 'waiting';
			$array['email_queue'][0]['email_uuid'] = null;
			$array['email_queue'][0]['email_action_after'] = null;

			//unset the variables
			unset($email_address, $email_subject, $email_body);
			unset($domain_name, $account_code);

			//add the attachment
			// if (is_array($attachments) && @sizeof($attachments) != 0) {
			// 	//build the attachment array
			// 	$array['email_queue_attachments'][0]['email_queue_attachment_uuid'] = uuid();
			// 	$array['email_queue_attachments'][0]['email_queue_uuid'] = $email_queue_uuid;
			// 	$array['email_queue_attachments'][0]['domain_uuid'] = $domain_uuid;
			// 	$array['email_queue_attachments'][0]['email_attachment_type'] = $email_attachment_type;
			// 	$array['email_queue_attachments'][0]['email_attachment_path'] = $record_path;
			// 	$array['email_queue_attachments'][0]['email_attachment_name'] = $record_name;
			// 	$array['email_queue_attachments'][0]['email_attachment_base64'] = null;

			// 	//unset the variables
			// 	unset($email_attachment_type, $record_path, $record_name);
			// }

			//add temporary permissions
			$p = permissions::new();
			$p->add('email_queue_add', 'temp');
			$p->add('email_queue_edit', 'temp');

			//save the call recording transcript
			$result = $this->database->save($array, false);
			unset($array);

			//remove the temporary permissions
			$p->delete('email_queue_add', 'temp');
			$p->delete('email_queue_edit', 'temp');
		} // isset($email_address)
	}

	/**
	 * Add one or more call recordings to the transcribe queue.
	 *
	 * @param array $records An array of records to transcribe.
	 *
	 * @return void
	 */
	public function transcribe($records) {
		if (permission_exists($this->name . '_view')) {
			//add multi-lingual support
			$language = new text;
			$text = $language->get();

			//validate the token
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				message::add($text['message-invalid_token'], 'negative');
				header('Location: ' . $this->location);
				exit;
			}

			//add the settings object
			$transcribe_enabled = $this->settings->get('transcribe', 'enabled', false);
			$transcribe_engine  = $this->settings->get('transcribe', 'engine', '');

			//transcribe multiple recordings
			if ($transcribe_enabled && !empty($transcribe_engine) && is_array($records) && @sizeof($records) != 0) {

				//build the array
				$x = 0;
				foreach ($records as $record) {
					//add to the array
					if (!empty($record['checked']) && $record['checked'] == 'true' && is_uuid($record['uuid'])) {

						//get the call recording file name and path
						$sql = "select call_recording_name, call_recording_path, call_direction ";
						$sql .= "from view_call_recordings ";
						$sql .= "where call_recording_uuid = :call_recording_uuid ";
						$sql .= "and call_recording_transcription is null ";
						if (!permission_exists('call_recording_all')) {
							$sql .= "and domain_uuid = :domain_uuid ";
							$parameters['domain_uuid'] = $this->domain_uuid;
						}
						$parameters['call_recording_uuid'] = $record['uuid'];
						$field = $this->database->select($sql, $parameters, 'row');
						if (
							is_array($field) &&
							@sizeof($field) != 0 &&
							file_exists($field['call_recording_path'] . '/' . $field['call_recording_name'])
						) {
							//prepare the parameters
							$params['domain_uuid'] = $this->domain_uuid;
							$params['xml_cdr_uuid'] = $record['uuid'];
							$params['call_direction'] = $field['call_direction'];

							//add the recording to the transcribe queue
							$array['transcribe_queue'][$x]['transcribe_queue_uuid'] = $record['uuid'];
							$array['transcribe_queue'][$x]['domain_uuid'] = $this->domain_uuid;
							$array['transcribe_queue'][$x]['hostname'] = gethostname();
							$array['transcribe_queue'][$x]['transcribe_status'] = 'pending';
							$array['transcribe_queue'][$x]['transcribe_app_class'] = 'call_recordings';
							$array['transcribe_queue'][$x]['transcribe_app_method'] = 'transcribe_queue';
							$array['transcribe_queue'][$x]['transcribe_app_params'] = json_encode($params);
							$array['transcribe_queue'][$x]['transcribe_audio_path'] = $field['call_recording_path'];
							$array['transcribe_queue'][$x]['transcribe_audio_name'] = $field['call_recording_name'];

							//increment the id
							$x++;
						}
						unset($sql, $parameters, $field);

					}
				}

				//update the checked rows
				if (is_array($array) && @sizeof($array) != 0) {

					//add temporary permissions
					$p = permissions::new();
					$p->add('transcribe_queue_add', 'temp');

					//remove record_path, record_name and record_length
					$this->database->app_name = 'xml_cdr';
					$this->database->app_uuid = '4a085c51-7635-ff03-f67b-86e834422848';
					$this->database->save($array, false);
					unset($array);

					//remove the temporary permissions
					$p->delete('transcribe_queue_add', 'temp');

					//set message
					message::add($text['message-added_to_queue']);

				}
				unset($records);
			}
		}
	}

	/**
	 * Downloads one or multiple call recordings.
	 *
	 * @param array $records An optional array of recording UUIDs to download. If null, the method will attempt to download a single recording based on the current object's recording_uuid property.
	 *
	 * @return void
	 */
	public function download($records = null) {
		if (permission_exists('call_recording_play') || permission_exists('call_recording_download')) {

			//get the settings
			$record_name  = $this->settings->get('call_recordings', 'record_name', '');
			$storage_type = $this->settings->get('call_recordings', 'storage_type', '');
			$time_zone    = $this->settings->get('domain', 'time_zone', '');

			//set the time zone
			if (!empty($time_zone)) {
				$time_zone = $time_zone;
			} else {
				$time_zone = date_default_timezone_get();
			}

			//single recording
			if (empty($records) || !is_array($records) || @sizeof($records) == 0) {

				//get call recording from database
				if (is_uuid($this->recording_uuid)) {
					$sql = "select ";
					$sql .= "domain_uuid, ";
					$sql .= "call_recording_uuid, ";
					$sql .= "caller_id_name, ";
					$sql .= "caller_id_number, ";
					$sql .= "caller_destination, ";
					$sql .= "destination_number, ";
					$sql .= "call_recording_name, ";
					$sql .= "call_recording_path, ";
					$sql .= "call_recording_transcription, ";
					$sql .= "call_recording_length, ";
					$sql .= "call_recording_date, ";
					$sql .= "call_direction, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'YYYY') AS call_recording_year, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'Month') AS call_recording_month_name, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'MM') AS call_recording_month_number, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'DD') AS call_recording_day, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'HH24MISS') AS call_recording_time, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'DD Mon YYYY') as call_recording_date_formatted, ";
					$sql .= "TO_CHAR(timezone(:time_zone, call_recording_date), 'HH12:MI:SS am') as call_recording_time_formatted ";
					if (!empty($storage_type) && $storage_type == 'base64' && !empty($row['call_recording_base64'])) {
						$sql .= ", call_recording_base64 ";
					}
					$sql .= "from view_call_recordings ";
					$sql .= "where call_recording_uuid = :call_recording_uuid ";
					if (!permission_exists('call_recording_all')) {
						$sql .= "and domain_uuid = :domain_uuid ";
						$parameters['domain_uuid'] = $this->domain_uuid;
					}
					$parameters['call_recording_uuid'] = $this->recording_uuid;
					$parameters['time_zone'] = $time_zone;
					$row = $this->database->select($sql, $parameters, 'row');
					if (is_array($row) && @sizeof($row) != 0) {
						$call_recording_uuid = $row['call_recording_uuid'];
						$caller_id_name = $row['caller_id_name'];
						$caller_id_number = $row['caller_id_number'];
						$caller_destination = $row['caller_destination'];
						$destination_number = $row['destination_number'];
						$call_recording_name = $row['call_recording_name'];
						$call_recording_path = $row['call_recording_path'];
						$call_recording_date = $row['call_recording_date'];
						$call_direction = $row['call_direction'];
						$call_recording_year = $row['call_recording_year'];
						$call_recording_month_name = $row['call_recording_month_name'];
						$call_recording_month_number = $row['call_recording_month_number'];
						$call_recording_day = $row['call_recording_day'];
						$call_recording_time = $row['call_recording_time'];
						$call_recording_date_formatted = $row['call_recording_date_formatted'];
						$call_recording_time_formatted = $row['call_recording_time_formatted'];
						$call_recording_base64 = $row['call_recording_base64'];
						if (!empty($storage_type) && $storage_type == 'base64' && !empty($row['call_recording_base64'])) {
							file_put_contents($call_recording_path . '/' . $call_recording_name, base64_decode($row['call_recording_base64']));
						}
					}
					unset($sql, $parameters, $row);
				}

				//build full path
				$full_recording_path = $call_recording_path . '/' . $call_recording_name;

				//created custom name
				$call_recording_name_download = $call_recording_name;
				if (!empty($record_name)) {
					$call_recording_name_download = str_replace('${uuid}', $call_recording_uuid, $record_name);
					$call_recording_name_download = str_replace('${caller_id_name}', $caller_id_name, $call_recording_name_download);
					$call_recording_name_download = str_replace('${caller_id_number}', $caller_id_number, $call_recording_name_download);
					$call_recording_name_download = str_replace('${caller_destination}', $caller_destination, $call_recording_name_download);
					$call_recording_name_download = str_replace('${destination_number}', $destination_number, $call_recording_name_download);
					$call_recording_name_download = str_replace('${date}', $call_recording_date, $call_recording_name_download);
					$call_recording_name_download = str_replace('${call_direction}', $call_direction, $call_recording_name_download);
					$call_recording_name_download = str_replace('${year}', $call_recording_year, $call_recording_name_download);
					$call_recording_name_download = str_replace('${month_name}', $call_recording_month_name, $call_recording_name_download);
					$call_recording_name_download = str_replace('${month_number}', $call_recording_month_number, $call_recording_name_download);
					$call_recording_name_download = str_replace('${day}', $call_recording_day, $call_recording_name_download);
					$call_recording_name_download = str_replace('${time}', $call_recording_time, $call_recording_name_download);
				}

				//download the file
				if ($full_recording_path != '/' && file_exists($full_recording_path)) {
					ob_clean();
					$fd = fopen($full_recording_path, "rb");
					if ($this->binary) {
						header("Content-Type: application/force-download");
						header("Content-Type: application/octet-stream");
						header("Content-Type: application/download");
						header("Content-Description: File Transfer");
					} else {
						$file_ext = pathinfo($call_recording_name, PATHINFO_EXTENSION);
						switch ($file_ext) {
							case "wav" :
								header("Content-Type: audio/x-wav");
								break;
							case "mp3" :
								header("Content-Type: audio/mpeg");
								break;
							case "ogg" :
								header("Content-Type: audio/ogg");
								break;
						}
					}
					$call_recording_name_download = preg_replace('#[^a-zA-Z0-9_\-\.]#', '', $call_recording_name_download);
					header('Content-Disposition: attachment; filename="' . $call_recording_name_download . '"');
					header("Cache-Control: no-cache, must-revalidate"); // HTTP/1.1
					header("Expires: Sat, 26 Jul 1997 05:00:00 GMT"); // Date in the past
					if ($this->binary) {
						header("Content-Length: " . filesize($full_recording_path));
					}
					ob_clean();

					//content-range
					if (isset($_SERVER['HTTP_RANGE']) && !$this->binary) {
						$this->range_download($full_recording_path);
					}

					fpassthru($fd);
				}

				//if base64, remove temp recording file
				if (!empty($storage_type) && $storage_type == 'base64' && !empty($call_recording_base64)) {
					@unlink($full_recording_path);
				}

			} else { //multiple recordings

				//add multi-lingual support
				$language = new text;
				$text = $language->get();

				//validate the token
				$token = new token;
				if (!$token->validate($_SERVER['PHP_SELF'])) {
					message::add($text['message-invalid_token'], 'negative');
					header('Location: ' . $this->location);
					exit;
				}

				//drop unchecked records
				foreach ($records as $i => $record) {
					if (!empty($record['checked']) && $record['checked'] == 'true' && is_uuid($record['uuid'])) {
						$uuids[] = $record['uuid'];
					}
				}
				unset($records, $record);

				//get data for recordings
				if (!empty($uuids) && is_array($uuids) && @sizeof($uuids) != 0) {
					$sql = "select ";
					$sql .= "r.domain_uuid, ";
					$sql .= "r.call_recording_uuid, ";
					$sql .= "r.caller_id_name, ";
					$sql .= "r.caller_id_number, ";
					$sql .= "r.caller_destination, ";
					$sql .= "r.destination_number, ";
					$sql .= "r.call_recording_name, ";
					$sql .= "r.call_recording_path, ";
					$sql .= "r.call_recording_transcription, ";
					$sql .= "r.call_recording_length, ";
					$sql .= "r.call_recording_date, ";
					$sql .= "r.call_direction, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'YYYY') AS call_recording_year, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'Month') AS call_recording_month_name, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'MM') AS call_recording_month_number, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'DD') AS call_recording_day, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'HH24MISS') AS call_recording_time, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'DD Mon YYYY') as call_recording_date_formatted, ";
					$sql .= "TO_CHAR(timezone(:time_zone, r.call_recording_date), 'HH12:MI:SS am') as call_recording_time_formatted, ";
					$sql .= "e.extension, e.effective_caller_id_name as extension_name, ";
					$sql .= "c.read_codec, c.write_codec, c.waitsec as wait, c.pdd_ms, c.rtp_audio_in_mos, ";
					$sql .= "c.status, c.hangup_cause, c.billsec, c.missed_call ";
					if (!empty($storage_type) && $storage_type == 'base64') {
						$sql .= ", r.call_recording_base64 ";
					}
					$sql .= "from view_call_recordings as r ";
					$sql .= "left join v_xml_cdr as c on c.xml_cdr_uuid = r.call_recording_uuid ";
					$sql .= "left join v_extensions as e on e.extension_uuid = c.extension_uuid ";
					$uuid_placeholders = [];
					foreach ($uuids as $call_recording_uuid_index => $call_recording_uuid_value) {
						$uuid_placeholders[] = ':call_recording_uuid_' . $call_recording_uuid_index;
						$parameters['call_recording_uuid_' . $call_recording_uuid_index] = $call_recording_uuid_value;
					}
					$sql .= "where r.call_recording_uuid in (" . implode(',', $uuid_placeholders) . ") ";
					if (!permission_exists('call_recording_all')) {
						$sql .= "and r.domain_uuid = :domain_uuid ";
						$parameters['domain_uuid'] = $this->domain_uuid;
					}
					$parameters['time_zone'] = $time_zone;
					$rows = $this->database->select($sql, $parameters, 'all');
					if (!empty($rows) && is_array($rows) && @sizeof($rows) != 0) {
						foreach ($rows as $row) {
							$call_recording_uuid = $row['call_recording_uuid'];
							$caller_id_name = $row['caller_id_name'];
							$caller_id_number = $row['caller_id_number'];
							$caller_destination = $row['caller_destination'];
							$destination_number = $row['destination_number'];
							$call_recording_name = $row['call_recording_name'];
							$call_recording_path = $row['call_recording_path'];
							$call_recording_date = $row['call_recording_date'];
							$call_direction = $row['call_direction'];
							$call_recording_year = $row['call_recording_year'];
							$call_recording_month_name = $row['call_recording_month_name'];
							$call_recording_month_number = $row['call_recording_month_number'];
							$call_recording_day = $row['call_recording_day'];
							$call_recording_time = $row['call_recording_time'];
							$call_recording_date_formatted = $row['call_recording_date_formatted'];
							$call_recording_time_formatted = $row['call_recording_time_formatted'];
							if (!empty($storage_type) && $storage_type == 'base64' && !empty($row['call_recording_base64'])) {
								file_put_contents($call_recording_path . '/' . $call_recording_name, base64_decode($row['call_recording_base64']));
							}

							if (file_exists($call_recording_path . '/' . $call_recording_name)) {
								//set the recording file name as it will be stored in the zip file
								$recording_file_name = $call_recording_name;

								//add the original file to the array - use original file name
								if (empty($record_name)) {
									$full_recording_paths[] = $call_recording_path . '/' . $call_recording_name;
								}

								//created the custom name using the record_name as a template
								if (!empty($record_name)) {
									$call_recording_name_download = str_replace('${uuid}', $call_recording_uuid, $record_name);
									$call_recording_name_download = str_replace('${caller_id_name}', $caller_id_name, $call_recording_name_download);
									$call_recording_name_download = str_replace('${caller_id_number}', $caller_id_number, $call_recording_name_download);
									$call_recording_name_download = str_replace('${caller_destination}', $caller_destination, $call_recording_name_download);
									$call_recording_name_download = str_replace('${destination_number}', $destination_number, $call_recording_name_download);
									$call_recording_name_download = str_replace('${date}', $call_recording_date, $call_recording_name_download);
									$call_recording_name_download = str_replace('${call_direction}', $call_direction, $call_recording_name_download);
									$call_recording_name_download = str_replace('${year}', $call_recording_year, $call_recording_name_download);
									$call_recording_name_download = str_replace('${month_name}', $call_recording_month_name, $call_recording_name_download);
									$call_recording_name_download = str_replace('${month_number}', $call_recording_month_number, $call_recording_name_download);
									$call_recording_name_download = str_replace('${day}', $call_recording_day, $call_recording_name_download);
									$call_recording_name_download = str_replace('${time}', $call_recording_time, $call_recording_name_download);

									//sanitize the download file name. sanitize the download file name. Keep only Unicode letters, digits, and safe punctuation
									$call_recording_name_download = preg_replace('/[^\p{L}\p{N}_\-\.]/u', '', $call_recording_name_download);

									//sanitize the download file name Collapse runs of dots (prevents ".." traversal)
									$call_recording_name_download = preg_replace('/\.{2,}/', '.', $call_recording_name_download);

									//sanitize the download file name Strip leading/trailing dots (hidden-file & traversal edge cases)
									$call_recording_name_download = trim($call_recording_name_download, '.');

									//create a symbolic link with custom name.
									$command = 'ln -s ' . escapeshellarg($call_recording_path . '/' . $call_recording_name) . ' ' . escapeshellarg($call_recording_path . '/' . $call_recording_name_download);
									system($command);

									//build the array for all the call recording with the new file name
									$full_recording_paths[] = $call_recording_path . '/' . $call_recording_name_download;

									//set the recording file name as it will be stored in the zip file
									$recording_file_name = $call_recording_name_download;
								}

								//determine the call status
								$status = $row['status'];
								if (empty($status)) {
									//define an array of failed hangup causes
									$failed_array = array(
										"CALL_REJECTED",
										"CHAN_NOT_IMPLEMENTED",
										"DESTINATION_OUT_OF_ORDER",
										"EXCHANGE_ROUTING_ERROR",
										"INCOMPATIBLE_DESTINATION",
										"INVALID_NUMBER_FORMAT",
										"MANDATORY_IE_MISSING",
										"NETWORK_OUT_OF_ORDER",
										"NORMAL_TEMPORARY_FAILURE",
										"NORMAL_UNSPECIFIED",
										"NO_ROUTE_DESTINATION",
										"RECOVERY_ON_TIMER_EXPIRE",
										"REQUESTED_CHAN_UNAVAIL",
										"SUBSCRIBER_ABSENT",
										"SYSTEM_SHUTDOWN",
										"UNALLOCATED_NUMBER"
									);

									//determine the call status
									if ($row['billsec'] > 0) { $status = 'answered'; }
									if ($row['hangup_cause'] == 'NO_ANSWER') { $status = 'no_answer'; }
									if ($row['missed_call']) { $status = 'missed'; }
									if (substr($row['destination_number'], 0, 3) == '*99') { $status = 'voicemail'; }
									if ($row['hangup_cause'] == 'ORIGINATOR_CANCEL') { $status = 'cancelled'; }
									if ($row['hangup_cause'] == 'USER_BUSY') { $status = 'busy'; }
									if (in_array($row['hangup_cause'], $failed_array)) { $status = 'failed'; }
								}

								//set the status label
								$status_label = !empty($text['label-'.$status]) ? $text['label-'.$status] : ucwords(str_replace('_', ' ', $status));

								//collect the row data for the html list
								$html_rows[] = array(
									'extension' => trim((string)($row['extension'] ?? '') . ' ' . (string)($row['extension_name'] ?? '')),
									'caller_id_name' => (string)($row['caller_id_name'] ?? ''),
									'caller_id_number' => (string)($row['caller_id_number'] ?? ''),
									'caller_destination' => (string)($row['caller_destination'] ?? ''),
									'destination_number' => (string)($row['destination_number'] ?? ''),
									'recording_file_name' => $recording_file_name,
									'date' => (string)($row['call_recording_date_formatted'] ?? ''),
									'time' => (string)($row['call_recording_time_formatted'] ?? ''),
									'codecs' => trim((string)($row['read_codec'] ?? '') . ' / ' . (string)($row['write_codec'] ?? ''), ' /'),
									'wait' => !empty($row['wait']) && $row['wait'] >= 0 ? gmdate("i:s", $row['wait']) : '',
									'pdd' => !empty($row['pdd_ms']) && is_numeric($row['pdd_ms']) ? number_format($row['pdd_ms']/1000, 2) : '',
									'mos' => !empty($row['rtp_audio_in_mos']) && is_numeric($row['rtp_audio_in_mos']) ? (string)$row['rtp_audio_in_mos'] : '',
									'duration' => gmdate("G:i:s", (int)($row['call_recording_length'] ?? 0)),
									'status' => $status_label,
								);
							}

						}
					}
					unset($sql, $rows, $row);
				}

				//compress the recordings
				if (!empty($full_recording_paths) && is_array($full_recording_paths) && @sizeof($full_recording_paths) != 0) {
					header("Content-Type: application/x-zip");
					header("Content-Description: File Transfer");
					header('Content-Disposition: attachment; filename="call_recordings.zip"');
					header("Cache-Control: no-cache, must-revalidate"); // HTTP/1.1
					header("Expires: Sat, 26 Jul 1997 05:00:00 GMT"); // Date in the past
					//escape each path to prevent command injection
					$zip_paths = array_map('escapeshellarg', $full_recording_paths);

					//generate the searchable html list of the recordings
					$html_content = $this->recording_list_html($html_rows ?? [], $text);

					//write the html list to a temporary file and add it to the zip
					$html_temp = null;
					$html_dir = sys_get_temp_dir() . '/call_recordings_' . uniqid();
					if (!empty($html_content) && @mkdir($html_dir, 0700, true) && file_put_contents($html_dir . '/call_recordings.html', $html_content) !== false) {
						$html_temp = $html_dir . '/call_recordings.html';
						$zip_paths[] = escapeshellarg($html_temp);
					}

					passthru('zip -qj - ' . implode(' ', $zip_paths));

					//remove the temporary html file
					if (!empty($html_temp)) {
						@unlink($html_temp);
						@rmdir($html_dir);
					}
				}

				//if base64, remove temp recording file
				if (!empty($storage_type) && $storage_type == 'base64' && !empty($row['call_recording_base64'])) {
					foreach ($full_recording_paths as $full_recording_path) {
						@unlink($full_recording_path);
					}
				}

				//remove the symbolic links to the custom file names
				if (!empty($record_name)) {
					foreach ($full_recording_paths as $full_recording_path) {
						@unlink($full_recording_path);
					}
				}

				//end the script
				exit;

			}

		}

	} //method

	/**
	 * Generate a searchable html page listing the call recordings to be included in the zip download.
	 *
	 * @param array $rows An array of prepared recording rows.
	 * @param array $text An array of multi-lingual text.
	 *
	 * @return string
	 */
	private function recording_list_html(array $rows, array $text = []) {
		//set the column headers, use the language text when available
		$labels = array(
			'extension' => !empty($text['label-extension']) ? $text['label-extension'] : 'Extension',
			'caller_id_name' => !empty($text['label-caller_id_name']) ? $text['label-caller_id_name'] : 'Caller Name',
			'caller_id_number' => !empty($text['label-caller_id_number']) ? $text['label-caller_id_number'] : 'Caller Number',
			'caller_destination' => !empty($text['label-caller_destination']) ? $text['label-caller_destination'] : 'Caller Destination',
			'destination_number' => !empty($text['label-destination']) ? $text['label-destination'] : 'Destination',
			'recording' => !empty($text['label-recording']) ? $text['label-recording'] : 'Recording',
			'date' => !empty($text['label-date']) ? $text['label-date'] : 'Date',
			'time' => !empty($text['label-time']) ? $text['label-time'] : 'Time',
			'codecs' => !empty($text['label-codecs']) ? $text['label-codecs'] : 'Codecs',
			'wait' => !empty($text['label-wait']) ? $text['label-wait'] : 'Wait',
			'pdd' => !empty($text['label-pdd']) ? $text['label-pdd'] : 'PDD',
			'mos' => !empty($text['label-mos']) ? $text['label-mos'] : 'MOS',
			'duration' => !empty($text['label-duration']) ? $text['label-duration'] : 'Duration',
			'status' => !empty($text['label-status']) ? $text['label-status'] : 'Status',
		);

		//set the page title
		$title = !empty($text['title-call_recordings']) ? $text['title-call_recordings'] : 'Call Recordings';

		//build the table header
		$header_html = '';
		foreach ($labels as $label) {
			$header_html .= "				<th onclick='sortTable(this.cellIndex);'>".htmlspecialchars($label, ENT_QUOTES, 'UTF-8')."</th>\n";
		}

		//build the table rows
		$rows_html = '';
		foreach ($rows as $row) {
			$rows_html .= "			<tr>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['extension'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['caller_id_name'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['caller_id_number'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['caller_destination'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['destination_number'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td class='center'><audio controls preload='none' src=\"".htmlspecialchars(rawurlencode((string)($row['recording_file_name'] ?? '')), ENT_QUOTES, 'UTF-8')."\"></audio></td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['date'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['time'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['codecs'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td class='right'>".htmlspecialchars((string)($row['wait'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td class='right'>".htmlspecialchars((string)($row['pdd'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td class='center'>".htmlspecialchars((string)($row['mos'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td class='center'>".htmlspecialchars((string)($row['duration'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "				<td>".htmlspecialchars((string)($row['status'] ?? ''), ENT_QUOTES, 'UTF-8')."</td>\n";
			$rows_html .= "			</tr>\n";
		}

		//build the css
		$style = <<<'CSS'
		body { font-family: Arial, Helvetica, sans-serif; margin: 20px; color: #333; }
		h1 { font-size: 20px; margin: 0 0 5px 0; }
		.note { color: #666; font-size: 12px; margin: 0 0 15px 0; }
		#search { width: 300px; max-width: 100%; padding: 6px 8px; margin: 0 0 5px 0; border: 1px solid #ccc; border-radius: 3px; box-sizing: border-box; }
		#count { font-size: 12px; color: #666; margin-bottom: 10px; }
		table { border-collapse: collapse; width: 100%; font-size: 13px; }
		th, td { border: 1px solid #ddd; padding: 6px 8px; text-align: left; }
		th { background: #f0f0f0; cursor: pointer; white-space: nowrap; user-select: none; }
		tbody tr:nth-child(even) { background: #fafafa; }
		td.center { text-align: center; }
		td.right { text-align: right; }
		audio { height: 30px; max-width: 240px; }
CSS;

		//build the javascript
		$script = <<<'JS'
	<script>
		function filterList() {
			var filter = document.getElementById('search').value.toLowerCase();
			var rows = document.getElementById('cdr').tBodies[0].rows;
			var shown = 0;
			for (var i = 0; i < rows.length; i++) {
				if (rows[i].textContent.toLowerCase().indexOf(filter) !== -1) {
					rows[i].style.display = '';
					shown++;
				}
				else {
					rows[i].style.display = 'none';
				}
			}
			document.getElementById('count').textContent = shown + ' of ' + rows.length + ' recordings';
		}
		var sort_column = -1;
		var sort_direction = 1;
		function sortTable(column) {
			var tbody = document.getElementById('cdr').tBodies[0];
			var rows = Array.prototype.slice.call(tbody.rows);
			sort_direction = (sort_column === column) ? -sort_direction : 1;
			sort_column = column;
			rows.sort(function(a, b) {
				var x = a.cells[column].textContent.trim();
				var y = b.cells[column].textContent.trim();
				var nx = parseFloat(x);
				var ny = parseFloat(y);
				if (x !== '' && y !== '' && !isNaN(nx) && !isNaN(ny)) { return (nx - ny) * sort_direction; }
				return x.localeCompare(y) * sort_direction;
			});
			for (var i = 0; i < rows.length; i++) { tbody.appendChild(rows[i]); }
		}
	</script>
JS;

		//escape the title
		$title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

		//build the page
		$html = "";
		$html .= "<!DOCTYPE html>\n";
		$html .= "<html lang='en'>\n";
		$html .= "<head>\n";
		$html .= "	<meta charset='utf-8'>\n";
		$html .= "	<meta name='viewport' content='width=device-width, initial-scale=1'>\n";
		$html .= "	<title>".$title."</title>\n";
		$html .= "	<style>\n".$style."\n	</style>\n";
		$html .= "</head>\n";
		$html .= "<body onload='filterList();'>\n";
		$html .= "	<h1>".$title."</h1>\n";
		$html .= "	<p class='note'>Note: extract all files from the zip archive to the same folder before opening this page so the recordings can be played.</p>\n";
		$html .= "	<input type='text' id='search' placeholder='Search...' onkeyup='filterList();'>\n";
		$html .= "	<div id='count'></div>\n";
		$html .= "	<table id='cdr'>\n";
		$html .= "		<thead>\n";
		$html .= "		<tr>\n".$header_html."</tr>\n";
		$html .= "		</thead>\n";
		$html .= "		<tbody>\n".$rows_html."</tbody>\n";
		$html .= "	</table>\n";
		$html .= $script."\n";
		$html .= "</body>\n";
		$html .= "</html>\n";

		return $html;
	}

	/*
	 * range download method (helps safari play audio sources)
	 */
	private function range_download($file) {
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
		header("Accept-Ranges: 0-" . $length);
		// header('Accept-Ranges: bytes');
		// multipart/byteranges
		// http://www.w3.org/Protocols/rfc2616/rfc2616-sec19.html#sec19.2
		if (isset($_SERVER['HTTP_RANGE'])) {

			$c_start = $start;
			$c_end   = $end;
			//reject a malformed range header, only a single byte range of digits is used below
			if (!preg_match('/^bytes=(\d+-\d*|-\d+)$/i', (string) $_SERVER['HTTP_RANGE'])) {
				header('HTTP/1.1 416 Requested Range Not Satisfiable');
				header("Content-Range: bytes $start-$end/$size");
				exit;
			}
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
			// And make sure to get the end byte if specified
			if ($range[0] == '-') {
				// The n-number of the last bytes is requested
				$c_start = $size - substr($range, 1);
			} else {
				$range   = explode('-', $range);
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
		while (!feof($fp) && ($p = ftell($fp)) <= $end) {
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

	/**
	 * Called by the maintenance service to clean out old call recordings
	 *
	 * @param settings $settings
	 *
	 * @return void
	 */
	public static function filesystem_maintenance(settings $settings): void {
		//get the database connection object
		$database = $settings->database();

		//get an associative array of domain_uuid => domain_names
		$domains = maintenance::get_domains($database);

		//loop over each domain
		foreach ($domains as $domain_uuid => $domain_name) {
			//get the settings for this domain
			$domain_settings = new settings(['database' => $database, 'domain_uuid' => $domain_uuid]);

			//get the recording location for this domain
			$call_recording_location = $domain_settings->get('switch', 'recordings', '/var/lib/freeswitch/recordings');

			//get the retention days for this domain
			$retention_days = $domain_settings->get('call_recordings', 'filesystem_retention_days', '');

			//ensure retention days are not empty
			if (!empty($retention_days) && is_numeric($retention_days)) {
				$retention_days = intval($retention_days);

				//get list of mp3 and wav files
				$mp3_files = glob("$call_recording_location/$domain_name/archive/*/*/*/*.mp3");
				$wav_files = glob("$call_recording_location/$domain_name/archive/*/*/*/*.wav");

				//combine to single array
				$domain_call_recording_files = array_merge($mp3_files, $wav_files);

				//loop over each call recording mp3 or wav file
				foreach ($domain_call_recording_files as $file) {

					//use the maintenance service class helper function to get the modified date and see if it is older
					if (maintenance_service::days_since_modified($file) > $retention_days) {
						//remove the file when it is older
						if (unlink($file)) {
							//log success
							maintenance_service::log_write(self::class, "Removed $file from call_recordings older than $retention_days days", $domain_uuid);
						} else {
							//log failure
							maintenance_service::log_write(self::class, "Unable to remove $file", $domain_uuid, maintenance_service::LOG_ERROR);
						}
					} else {
						//file is not older - do nothing
					}
				}
			} else {
				//report the retention days is not set correctly
				maintenance_service::log_write(self::class, "Retention days not set or not a valid number", $domain_uuid, maintenance_service::LOG_ERROR);
			}
		}
	}

} //class
