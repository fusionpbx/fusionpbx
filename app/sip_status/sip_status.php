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
	James Rose <james.o.rose@gmail.com>
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!(permission_exists('system_status_sofia_status') || permission_exists('system_status_sofia_status_profile'))) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//create event socket
	$event_socket = event_socket::create();
	if (!$event_socket->is_connected()) {
		message::add($text['error-event-socket'], 'negative', 5000);
	}

//get the gateways
	$sql = "select g.domain_uuid, g.gateway, g.gateway_uuid, d.domain_name ";
	$sql .= "from v_gateways as g left ";
	$sql .= "outer join v_domains as d on d.domain_uuid = g.domain_uuid";
	$gateways = $database->select($sql, null, 'all');
	unset($sql);

//get the sip profiles
	$hostname = gethostname();

	$sql = "select sip_profile_uuid, sip_profile_name from v_sip_profiles ";
	$sql .= "where sip_profile_enabled = true ";
	if (!empty($hostname)) {
		$sql .= "and (sip_profile_hostname = :sip_profile_hostname ";
		$sql .= "or sip_profile_hostname = '' ";
		$sql .= "or sip_profile_hostname is null) ";
		$parameters['sip_profile_hostname'] = $hostname;
	}
	$sql .= "order by sip_profile_name asc ";
	$rows = $database->select($sql, $parameters ?? null, 'all');
	if (!empty($rows)) {
		foreach ($rows as $row) {
			$sip_profiles[$row['sip_profile_name']] = $row['sip_profile_uuid'];
		}
	}
	unset($sql, $parameters, $rows, $row);

//get status
	try {
		$cmd = "api sofia xmlstatus";
		$xml_response = trim($event_socket->request($cmd));
		if ($xml_response) {
			//read the xml string into an xml object
			$xml = new SimpleXMLElement($xml_response, LIBXML_NONET);

			//sort the SIP profiles alphabetically
			//turn into array
			$profiles_array = array();
			foreach($xml->profile as $profile) {
				$profiles_array[] = $profile;
			}

			//sort the array
			/**
			 * Compares two XML elements based on their names and sorts them in a natural order.
			 *
			 * @param object $a The first XML element to compare.
			 * @param object $b The second XML element to compare.
			 *
			 * @return int A negative integer, zero, or a positive integer if $a's name is less than, equal to, or greater than $b's name respectively.
			 */
			function sort_xml($a, $b) {
				return strnatcmp($a->name, $b->name);
			}
			usort($profiles_array, 'sort_xml');

			//convert array back to SimpleXMLElement
			$xml_string = "<?xml version='1.0'?><profiles>";
			foreach ($profiles_array as $node) {
				$xml_string .= $node->saveXML();
			}
			$xml_string .= "</profiles>";

			//read the xml string into a new xml object
			$xml = simplexml_load_string($xml_string, 'SimpleXMLElement', LIBXML_NONET);
		}
	}
	catch(Exception $e) {
		$message = $e->getMessage();
		message::add($message, 'negative', 5000);
	}
	try {
		$cmd = "api sofia xmlstatus gateway";
		$xml_response = trim($event_socket->request($cmd));
		if ($xml_response) {
			$xml_gateways = new SimpleXMLElement($xml_response, LIBXML_NONET);
		}
	}
	catch(Exception $e) {
		$message = $e->getMessage();
		message::add($message, 'negative', 5000);
	}

//define registration object
	$registration = new registrations;
	$registration->show = 'all';

//create token
	$object = new token;
	$token = $object->create(dirname($_SERVER['PHP_SELF']) . '/cmd.php');

//include the header
	$document['title'] = $text['title-sip_status'];
	require_once "resources/header.php";

//show the content
	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-sip_status']."</b></div>\n";
	echo "	<div class='actions'>\n";
	if (permission_exists('sip_status_flush_cache')) {
		echo button::create(['type'=>'button','label'=>$text['button-flush_cache'],'icon'=>'eraser','collapse'=>'hide-xs','link'=>'cmd.php?action=cache-flush&'.$token['name'].'='.$token['hash']]);
	}
	if (permission_exists('sip_status_command')) {
		echo button::create(['type'=>'button','label'=>$text['button-reload_acl'],'icon'=>'shield-alt','collapse'=>'hide-xs','link'=>'cmd.php?action=reloadacl&'.$token['name'].'='.$token['hash']]);
		echo button::create(['type'=>'button','label'=>$text['button-reload_xml'],'icon'=>'code','collapse'=>'hide-xs','link'=>'cmd.php?action=reloadxml&'.$token['name'].'='.$token['hash']]);
	}
	echo button::create(['type'=>'button','label'=>$text['button-refresh'],'icon'=>$settings->get('theme', 'button_icon_refresh'),'collapse'=>'hide-xs','style'=>'margin-left: 15px;','link'=>'sip_status.php']);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

	echo $text['description-sip_status']."\n";
	echo "<br /><br />\n";

	if (permission_exists('system_status_sofia_status')) {
		echo "<b><a href='javascript:void(0);' onclick=\"ui_effects.slide_toggle('sofia_status');\">".$text['title-sofia-status']."</a></b>\n";
		echo "<br />\n";

		echo "<div id='sofia_status' style='margin-top: 20px; margin-bottom: 40px;'>";

		echo "<div class='card'>\n";
		echo "<table class='list'>\n";
		echo "<tr class='list-header'>\n";
		echo "	<th>".$text['label-name']."</th>\n";
		echo "	<th>".$text['label-type']."</th>\n";
		echo "	<th class='hide-sm-dn'>".$text['label-data']."</th>\n";
		echo "	<th>".$text['label-state']."</th>\n";
		echo "	<th class='center'>".$text['label-action']."</th>\n";
		echo "</tr>\n";

		//profiles
			if (!empty($xml) && $xml->profile) {
				foreach ($xml->profile as $row) {
					unset($list_row_url);
					$profile_name = (string) $row->name;
					$list_row_url = is_uuid($sip_profiles[$profile_name] ?? '') && permission_exists('sip_profile_edit') ? PROJECT_PATH."/app/sip_profiles/sip_profile_edit.php?id=".$sip_profiles[$profile_name] : null;
					echo "<tr class='list-row' href='".$list_row_url."'>\n";
					echo "	<td>";
					if ($list_row_url) {
						echo "<a href='".$list_row_url."'>".escape($profile_name)."</a>";
					}
					else {
						echo escape($profile_name);
					}
					echo "	</td>\n";
					echo "	<td>".($row->type == 'profile' ? $text['label-profile'] : escape($row->type))."</td>\n";
					echo "	<td class='hide-sm-dn'>".escape($row->data)."</td>\n";
					echo "	<td class='no-wrap'>".escape($row->state)."</td>\n";
					echo "	<td>&nbsp;</td>\n";
					echo "</tr>\n";
				}
			}

		//gateways
			if (!empty($xml_gateways) && $xml_gateways->gateway) {
				foreach ($xml_gateways->gateway as $row) {
					unset($gateway_uuid, $gateway_name, $gateway_domain_name, $list_row_url);

					if (is_array($gateways) && @sizeof($gateways) != 0) {
						foreach($gateways as $field) {
							if ($field["gateway_uuid"] == strtolower($row->name)) {
								$gateway_uuid = $field["gateway_uuid"];
								$gateway_name = $field["gateway"];
								$gateway_domain_name = $field["domain_name"];
								break;
							}
						}
					}
					$list_row_url = !empty($gateway_domain_name) && $_SESSION["domain_name"] == $gateway_domain_name ? PROJECT_PATH."/app/gateways/gateway_edit.php?id=".strtolower(escape($row->name)) : null;
					echo "<tr class='list-row' href='".$list_row_url."'>\n";
					echo "	<td>";
					if (!empty($gateway_domain_name) && $_SESSION["domain_name"] == $gateway_domain_name) {
						echo "<a class='hide-sm-dn' href='".$list_row_url."'>".escape($gateway_name)."@".escape($gateway_domain_name)."</a>";
						echo "<a class='hide-md-up' href='".$list_row_url."'>".escape($gateway_name)."@...</a>";
					}
					else if (empty($gateway_domain_name)) {
						echo !empty($gateway_name) ? escape($gateway_name) : escape($row->name);
					}
					else {
						echo escape($gateway_name."@".$gateway_domain_name);
					}
					echo "	</td>\n";
					echo "	<td>".$text['label-gateway']."</td>\n";
					echo "	<td class='hide-sm-dn'>".escape($row->to)."</td>\n";
					echo "	<td class='no-wrap'>".escape($row->state)."</td>\n";
					echo "	<td class='center no-link'>";
					echo button::create(['type'=>'button','class'=>'link','label'=>$text['button-stop'],'link'=>"cmd.php?profile=".urlencode($row->profile)."&gateway=".urlencode((!empty($gateway_uuid) ? $gateway_uuid : $row->name))."&action=killgw&".$token['name'].'='.$token['hash']]);
					echo "	</td>\n";
					echo "</tr>\n";
				}
			}

		//aliases
			if (!empty($xml) && $xml->alias) {
				foreach ($xml->alias as $row) {
					echo "<tr class='list-row'>\n";
					echo "	<td>".escape($row->name)."</td>\n";
					echo "	<td>".escape($row->type)."</td>\n";
					echo "	<td class='hide-sm-dn'>".escape($row->data)."</td>\n";
					echo "	<td class='no-wrap'>".escape($row->state)."</td>\n";
					echo "	<td>&nbsp;</td>\n";
					echo "</tr>\n";
				}
			}

		echo "</table>\n";
		echo "</div>\n";
		echo "</div>\n";
		unset($gateways, $xml, $xml_gateways);
	}

//sofia status profile
	if ($event_socket && permission_exists('system_status_sofia_status_profile')) {
		foreach ($sip_profiles as $sip_profile_name => $sip_profile_uuid) {
			//skip profiles with a name that cannot be safely passed to the event socket
			if (!preg_match('/^[a-zA-Z0-9_-]+$/u', (string) $sip_profile_name)) {
				continue;
			}
			$xml_response = trim($event_socket->request("api sofia xmlstatus profile ".$sip_profile_name));

			if ($xml_response == "Invalid Profile!") {
				$xml_response = "<error_msg>Invalid Profile!</error_msg>";
				$profile_state = 'stopped';
			}
			else {
				$profile_state = 'running';
			}
			$xml_response = str_replace("<profile-info>", "<profile_info>", $xml_response);
			$xml_response = str_replace("</profile-info>", "</profile_info>", $xml_response);
			try {
				$xml = new SimpleXMLElement($xml_response, LIBXML_NONET);
			}
			catch(Exception $e) {
				echo escape($e->getMessage());
			}

			echo "<div class='action_bar sub'>\n";
			echo "	<div class='heading'><b><a href='javascript:void(0);' onclick=\"ui_effects.slide_toggle('".escape($sip_profile_name)."');\">".$text['title-sofia-status-profile']." ".urlencode($sip_profile_name)."</a></b></div>\n";
			echo "	<div class='actions'>\n";
			echo button::create(['type'=>'button','label'=>$text['button-flush_registrations'],'icon'=>'eraser','collapse'=>'hide-xs','link'=>'cmd.php?profile='.urlencode($sip_profile_name).'&action=flush_inbound_reg&'.$token['name'].'='.$token['hash']]);
			echo button::create(['type'=>'button','label'=>$text['button-registrations'].' ('.$registration->count($sip_profile_name).')','icon'=>'phone-alt','collapse'=>'hide-xs','link'=>PROJECT_PATH.'/app/registrations/registrations.php?profile='.urlencode($sip_profile_name)]);
			if ($profile_state == 'stopped') {
				echo button::create(['type'=>'button','label'=>$text['button-start'],'icon'=>$settings->get('theme', 'button_icon_start'),'collapse'=>'hide-xs','link'=>'cmd.php?profile='.urlencode($sip_profile_name).'&action=start&'.$token['name'].'='.$token['hash']]);
			}
			if ($profile_state == 'running') {
				echo button::create(['type'=>'button','label'=>$text['button-stop'],'icon'=>$settings->get('theme', 'button_icon_stop'),'collapse'=>'hide-xs','link'=>'cmd.php?profile='.urlencode($sip_profile_name).'&action=stop&'.$token['name'].'='.$token['hash']]);
			}
			echo button::create(['type'=>'button','label'=>$text['button-restart'],'icon'=>$settings->get('theme', 'button_icon_reload'),'collapse'=>'hide-xs','link'=>'cmd.php?profile='.urlencode($sip_profile_name).'&action=restart&'.$token['name'].'='.$token['hash']]);
			echo button::create(['type'=>'button','label'=>$text['button-rescan'],'icon'=>$settings->get('theme', 'button_icon_search'),'collapse'=>'hide-xs','link'=>'cmd.php?profile='.urlencode($sip_profile_name).'&action=rescan&'.$token['name'].'='.$token['hash']]);
			echo "	</div>\n";
			echo "	<div style='clear: both;'></div>\n";
			echo "</div>\n";

			echo "<div id='".escape($sip_profile_name)."' style='display: none; margin-bottom: 30px;'>";

			echo "<div class='card'>\n";
			echo "<table width='100%' cellspacing='0' cellpadding='5'>\n";
			echo "<tr><th colspan='2' style='font-size: 1px; padding: 0;'>&nbsp;</th></tr>\n";

			foreach ($xml->profile_info as $row) {
				echo "	<tr><td class='vncell'>name</td><td class='vtable'>&nbsp; &nbsp;".escape($row->name)."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>domain-name</td><td class='vtable'>&nbsp; &nbsp;".escape($row->{'domain-name'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>auto-nat</td><td class='vtable'>&nbsp;".escape($row->{'auto-nat'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>db-name</td><td class='vtable'>&nbsp;".escape($row->{'db-name'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>pres-hosts</td><td class='vtable'>&nbsp;".escape($row->{'pres-hosts'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>dialplan</td><td class='vtable'>&nbsp;".escape($row->dialplan)."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>context</td><td class='vtable'>&nbsp;".escape($row->context)."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>challenge-realm</td><td class='vtable'>&nbsp;".escape($row->{'challenge-realm'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>rtp-ip</td><td class='vtable'>&nbsp;".escape($row->{'rtp-ip'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>ext-rtp-ip</td><td class='vtable'>&nbsp;".escape($row->{'ext-rtp-ip'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>sip-ip</td><td class='vtable'>&nbsp;".escape($row->{'sip-ip'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>ext-sip-ip</td><td class='vtable'>&nbsp;".escape($row->{'ext-sip-ip'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>url</td><td class='vtable'>&nbsp;".escape($row->url)."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>bind-url</td><td class='vtable'>&nbsp;".escape($row->{'bind-url'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>tls-url</td><td class='vtable'>&nbsp;".escape($row->{'tls-url'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>tls-bind-url</td><td class='vtable'>&nbsp;".escape($row->{'tls-bind-url'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>hold-music</td><td class='vtable'>&nbsp;".escape($row->{'hold-music'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>outbound-proxy</td><td class='vtable'>&nbsp;".escape($row->{'outbound-proxy'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>inbound-codecs</td><td class='vtable'>&nbsp;".escape($row->{'inbound-codecs'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>outbound-codecs</td><td class='vtable'>&nbsp;".escape($row->{'outbound-codecs'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>tel-event</td><td class='vtable'>&nbsp;".escape($row->{'tel-event'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>dtmf-mode</td><td class='vtable'>&nbsp;".escape($row->{'dtmf-mode'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>cng</td><td class='vtable'>&nbsp;".escape($row->cng)."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>session-to</td><td class='vtable'>&nbsp;".escape($row->{'session-to'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>max-dialog</td><td class='vtable'>&nbsp;".escape($row->{'max-dialog'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>nomedia</td><td class='vtable'>&nbsp;".escape($row->{'nomedia'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>late-neg</td><td class='vtable'>&nbsp;".escape($row->{'late-neg'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>proxy-media</td><td class='vtable'>&nbsp;".escape($row->{'proxy-media'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>aggressive-nat</td><td class='vtable'>&nbsp;".escape($row->{'aggressive-nat'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>stun-enabled</td><td class='vtable'>&nbsp;".escape($row->{'stun-enabled'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>stun-auto-disable</td><td class='vtable'>&nbsp;".escape($row->{'stun-auto-disable'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>user-agent-filter</td><td class='vtable'>&nbsp;".escape($row->{'user-agent-filter'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>max-registrations-per-extension</td><td class='vtable'>&nbsp;".escape($row->{'max-registrations-per-extension'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>calls-in</td><td class='vtable'>&nbsp;".escape($row->{'calls-in'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>calls-out</td><td class='vtable'>&nbsp;".escape($row->{'calls-out'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>failed-calls-in</td><td class='vtable'>&nbsp;".escape($row->{'failed-calls-in'})."&nbsp;</td></tr>\n";
				echo "	<tr><td class='vncell'>failed-calls-out</td><td class='vtable'>&nbsp;".escape($row->{'failed-calls-out'})."&nbsp;</td></tr>\n";
			}
			echo "</table>\n";
			echo "</div>";
			echo "</div>";
			unset($xml);
		}
	}

//status
	if ($event_socket->is_connected() && permission_exists('sip_status_switch_status')) {
		$response = $event_socket->request("api status");
		echo "<b><a href='javascript:void(0);' onclick=\"ui_effects.slide_toggle('status');\">".$text['title-status']."</a></b>\n";
		echo "<div id='status' style='margin-top: 20px; font-size: 9pt;'>";
		echo "<div class='card'>\n";
		echo "<pre style='margin-bottom: 0;'>";
		echo trim(escape($response));
		echo "</pre>\n";
		echo "</div>";
		echo "</div>";
	}

//include the footer
	require_once "resources/footer.php";
