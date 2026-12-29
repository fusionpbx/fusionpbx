<?php
/* $Id$ */
/*
	v_exec.php
	Copyright (C) 2008-2023 Mark J Crane
	All rights reserved.

	Redistribution and use in source and binary forms, with or without
	modification, are permitted provided that the following conditions are met:

	1. Redistributions of source code must retain the above copyright notice,
	   this list of conditions and the following disclaimer.

	2. Redistributions in binary form must reproduce the above copyright
	   notice, this list of conditions and the following disclaimer in the
	   documentation and/or other materials provided with the distribution.

	THIS SOFTWARE IS PROVIDED ``AS IS'' AND ANY EXPRESS OR IMPLIED WARRANTIES,
	INCLUDING, BUT NOT LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY
	AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE
	AUTHOR BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY,
	OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF
	SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS
	INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN
	CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
	ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED OF THE
	POSSIBILITY OF SUCH DAMAGE.
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!permission_exists('operator_panel_view')) {
		echo "access denied";
		exit;
	}

//authorized referrer
// 	if(stristr($_SERVER["HTTP_REFERER"], '/index.php') === false) {
// 		if(stristr($_SERVER["HTTP_REFERER"], '/index_inc.php') === false) {
// 			echo " access denied";
// 			exit;
// 		}
// 	}

//process the requests
if (count($_GET) > 0) {
	//set the variables
		$switch_cmd = trim($_GET["cmd"] ?? '');
		$action = trim($_GET["action"] ?? '');
		$data = trim($_GET["data"] ?? '');
		$direction = trim($_GET["direction"] ?? '');

	//validate the token (these commands change state on the switch)
		if (!empty($switch_cmd)) {
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				echo 'access denied';
				return;
			}

			//send a replacement token, the validated token is cleared the next time any token is created
			$token_next = $token->create($_SERVER['PHP_SELF']);
			header('Operator-Panel-Token: '.$token_next['name'].'='.$token_next['hash']);
		}

	//setup the event socket connection
		$esl = event_socket::create();

	//allow specific commands
		if (!empty($switch_cmd)) {
			$api_cmd = '';
			$uuid_pattern = '/[^-A-Fa-f0-9]/';
			$num_pattern = '/[^-A-Za-z0-9()*#]/';

			//require the permission for the requested command
			$cmd_permissions = [
				'originate' => 'operator_panel_originate',
				'uuid_record' => 'operator_panel_record',
				'uuid_transfer' => 'operator_panel_manage',
				'uuid_eavesdrop' => 'operator_panel_eavesdrop',
				'uuid_kill' => 'operator_panel_hangup',
			];
			if (!isset($cmd_permissions[$switch_cmd]) || !permission_exists($cmd_permissions[$switch_cmd])) {
				echo 'access denied';
				return;
			}

			//limit the commands to channels of the current domain, superadmin is exempt
				$domain_name = $_SESSION['domain_name'] ?? '';
				$channel_in_domain = function (string $uuid) use ($domain_name): bool {
					if (if_group('superadmin')) {
						return true;
					}
					if ($uuid === '' || !is_uuid($uuid)) {
						return false;
					}

					//get the domain of the channel from the switch
						$channel_domain = trim((string) event_socket::api('uuid_getvar ' . $uuid . ' domain_name'));
						if ($channel_domain === '' || $channel_domain === '_undef_' || stripos($channel_domain, '-ERR') !== false) {
							//fall back to the presence id which is user@domain
								$presence_id = str_replace('%40', '@', trim((string) event_socket::api('uuid_getvar ' . $uuid . ' presence_id')));
								$presence = explode('@', $presence_id);
								$channel_domain = $presence[1] ?? '';
						}

					//compare the domain, a channel without a known domain is not allowed
						return $channel_domain !== '' && $channel_domain === $domain_name;
				};

			if ($switch_cmd == 'originate') {
				$source = preg_replace($num_pattern,'',$_GET['source']);
				$destination = preg_replace($num_pattern,'',$_GET['destination']);
				$api_cmd = 'bgapi originate {sip_auto_answer=true,origination_caller_id_number=' . $source . ',sip_h_Call-Info=_undef_}user/' . $source . '@' . $_SESSION['domain_name'] . ' ' . $destination . ' XML ' . trim($_SESSION['user_context']);
			}
			else if ($switch_cmd == 'uuid_record') {
				$uuid = preg_replace($uuid_pattern,'',$_GET['uuid']);
				if (!$channel_in_domain($uuid)) {
					echo 'access denied';
					return;
				}
				$api_cmd = 'uuid_record ' . $uuid . ' start ' . $settings->get('switch', 'recordings') . '/' . $_SESSION['domain_name'] . '/archive/' . date('Y/M/d') . '/' . $uuid . '.wav';
			}
			else if ($switch_cmd == 'uuid_transfer') {
				$uuid = preg_replace($uuid_pattern,'',$_GET['uuid']);
				if (!$channel_in_domain($uuid)) {
					echo 'access denied';
					return;
				}
				$destination = preg_replace($num_pattern,'',$_GET['destination']);
				$api_cmd = 'uuid_transfer ' . $uuid . ' ' . $destination . ' XML ' . trim($_SESSION['user_context']);
			}
			else if ($switch_cmd == 'uuid_eavesdrop') {
				$chan_uuid = preg_replace($uuid_pattern,'',$_GET['chan_uuid']);
				if (!$channel_in_domain($chan_uuid)) {
					echo 'access denied';
					return;
				}
				$ext = preg_replace($num_pattern,'',$_GET['ext']);
				$destination = preg_replace($num_pattern,'',$_GET['destination']);

				$language = new text;
				$text = $language->get();

				$api_cmd = 'bgapi originate {origination_caller_id_name=' . $text['label-eavesdrop'] . ',origination_caller_id_number=' . $ext . '}user/' . $destination . '@' . $_SESSION['domain_name'] . ' &eavesdrop(' . $chan_uuid . ')';
			}
			else if ($switch_cmd == 'uuid_kill') {
				$call_id = preg_replace($uuid_pattern,'',$_GET['call_id']);
				if (!$channel_in_domain($call_id)) {
					echo 'access denied';
					return;
				}
				$api_cmd = 'uuid_kill ' . $call_id;
			}
			else {
				echo 'access denied';
				return;
			}

			//run the command
			$switch_result = event_socket::api($api_cmd);

			/*
			//record stop
			if ($action == "record") {
				if (trim($_GET["action2"]) == "stop") {
					$x=0;
					while (true) {
						if ($x > 0) {
							$dest_file = $settings->get('switch', 'recordings')."/archive/".date("Y")."/".date("M")."/".date("d")."/".$_GET["uuid"]."_".$x.".wav";
						}
						else {
							$dest_file = $settings->get('switch', 'recordings')."/archive/".date("Y")."/".date("M")."/".date("d")."/".$_GET["uuid"].".wav";
						}
						if (!file_exists($dest_file)) {
							rename($settings->get('switch', 'recordings')."/archive/".date("Y")."/".date("M")."/".date("d")."/".$_GET["uuid"].".wav", $dest_file);
							break;
						}
						$x++;
					}
				}
			}
			*/
		}
}

?>