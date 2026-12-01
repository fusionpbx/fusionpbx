<?php

/*
 * FusionPBX
 * Version: MPL 1.1
 *
 * The contents of this file are subject to the Mozilla Public License Version
 * 1.1 (the "License"); you may not use this file except in compliance with
 * the License. You may obtain a copy of the License at
 * http://www.mozilla.org/MPL/
 *
 * Software distributed under the License is distributed on an "AS IS" basis,
 * WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
 * for the specific language governing rights and limitations under the
 * License.
 *
 * The Original Code is FusionPBX
 *
 * The Initial Developer of the Original Code is
 * Mark J Crane <markjcrane@fusionpbx.com>
 * Portions created by the Initial Developer are Copyright (C) 2008-2026
 * the Initial Developer. All Rights Reserved.
 */

/**
 * Writes a row to v_database_transactions every time a call recording is
 * played or downloaded, so the access shows up in Advanced > Transactions.
 *
 * The file name must match the class name so the auto_loader can find it
 * without a cache rebuild.
 */
class recording_audit {

	/**
	 * When true the recording is not sent if the audit row cannot be written.
	 * Set to false to send the recording anyway and only write to syslog.
	 */
	const FAIL_CLOSED = true;

	/**
	 * Log a play or download of a call recording.
	 *
	 * @param database    $database    Database object used by the calling class
	 * @param string      $app_name    App the access came from: 'call_recordings' or 'xml_cdr'
	 * @param string      $app_uuid    UUID of that app from its app_config.php
	 * @param string      $type        'play' or 'download'
	 * @param string|null $domain_uuid Domain that owns the recording
	 * @param array       $record      Fields that identify the recording (uuid, name, path ...)
	 *
	 * @return bool True when the row was written
	 */
	public static function log(database $database, string $app_name, string $app_uuid, string $type, ?string $domain_uuid, array $record): bool {

		//who is asking
		$user_uuid = $_SESSION['user_uuid'] ?? null;
		if (!is_uuid($user_uuid)) {
			$user_uuid = null;
		}
		if (!is_uuid($domain_uuid)) {
			$domain_uuid = is_uuid($_SESSION['domain_uuid'] ?? null) ? $_SESSION['domain_uuid'] : null;
		}

		//build the details, values are strings so the transaction view can display them
		foreach ($record as $key => $value) {
			$record[$key] = (string) ($value ?? '');
		}
		$record['access_type'] = $type;
		$record['username'] = (string) ($_SESSION['username'] ?? '');
		$record['http_range'] = (string) ($_SERVER['HTTP_RANGE'] ?? '');
		$record['user_agent'] = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
		$transaction_new = json_encode([$app_name => [$record]], JSON_PRETTY_PRINT);
		$transaction_result = json_encode(['message' => 'OK', 'code' => '200'], JSON_PRETTY_PRINT);

		//insert the transaction
		$sql = "insert into v_database_transactions ";
		$sql .= "( ";
		$sql .= "database_transaction_uuid, ";
		$sql .= "domain_uuid, ";
		$sql .= "user_uuid, ";
		$sql .= "app_name, ";
		$sql .= "app_uuid, ";
		$sql .= "transaction_code, ";
		$sql .= "transaction_address, ";
		$sql .= "transaction_type, ";
		$sql .= "transaction_date, ";
		$sql .= "transaction_new, ";
		$sql .= "transaction_result ";
		$sql .= ") ";
		$sql .= "values ";
		$sql .= "( ";
		$sql .= ":database_transaction_uuid, ";
		$sql .= ":domain_uuid, ";
		$sql .= ":user_uuid, ";
		$sql .= ":app_name, ";
		$sql .= ":app_uuid, ";
		$sql .= "'200', ";
		$sql .= ":transaction_address, ";
		$sql .= ":transaction_type, ";
		$sql .= "now(), ";
		$sql .= ":transaction_new, ";
		$sql .= ":transaction_result ";
		$sql .= ") ";
		$parameters['database_transaction_uuid'] = uuid();
		$parameters['domain_uuid'] = $domain_uuid;
		$parameters['user_uuid'] = $user_uuid;
		$parameters['app_name'] = $app_name;
		$parameters['app_uuid'] = $app_uuid;
		$parameters['transaction_address'] = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
		$parameters['transaction_type'] = $type;
		$parameters['transaction_new'] = $transaction_new;
		$parameters['transaction_result'] = $transaction_result;
		$result = $database->execute($sql, $parameters);

		//written
		if ($result !== false) {
			return true;
		}

		//not written
		openlog('fusionpbx', LOG_PID, LOG_LOCAL0);
		syslog(LOG_ERR, "recording_audit: unable to log ".$type." of ".$app_name." recording by user ".($user_uuid ?? 'unknown').": ".($database->message['message'] ?? 'unknown error'));
		closelog();
		if (self::FAIL_CLOSED) {
			http_response_code(500);
			echo "unable to write the audit log, recording not sent";
			exit;
		}
		return false;
	}

}
