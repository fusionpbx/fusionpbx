<?php
/*
	FusionPBX
	Version: MPL 1.1
*/

require_once dirname(__DIR__, 2) . "/resources/require.php";
require_once "resources/check_auth.php";

$can_view = if_group("superadmin") || permission_exists('ai_call_control_view') || permission_exists('call_dashboard_view') || permission_exists('call_active_view');
if (!$can_view) {
	echo "access denied";
	exit;
}
$can_manage = if_group("superadmin") || permission_exists('ai_call_control_manage');
$can_hangup = $can_manage || permission_exists('ai_call_control_hangup') || permission_exists('call_active_hangup');

$helper_path = '/usr/local/sbin/sip-to-ai-control';
$default_prompt_path = '/opt/sip-to-ai/agent_prompt.yaml';
$grok_runtime_path = '/opt/sip-to-ai/grok_runtime.json';
$tabs = ['overview', 'campaigns', 'settings', 'routes', 'quality', 'transcripts', 'prompt', 'logs'];
$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, $tabs, true)) {
	$tab = 'overview';
}

function ai_cc_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function ai_cc_control(array $args, $stdin = null) {
	global $helper_path;
	if (!function_exists('proc_open')) {
		return ['ok' => false, 'code' => 127, 'stdout' => '', 'stderr' => 'proc_open is not available'];
	}

	$cmd = 'sudo -n '.escapeshellarg($helper_path);
	foreach ($args as $arg) {
		$cmd .= ' '.escapeshellarg($arg);
	}

	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];
	$process = proc_open($cmd, $descriptors, $pipes);
	if (!is_resource($process)) {
		return ['ok' => false, 'code' => 127, 'stdout' => '', 'stderr' => 'unable to start helper'];
	}
	if ($stdin !== null) {
		fwrite($pipes[0], $stdin);
	}
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($process);

	return ['ok' => $code === 0, 'code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

function ai_cc_json(array $args, $fallback = []) {
	$result = ai_cc_control($args);
	if (!$result['ok']) {
		return $fallback;
	}
	$data = json_decode($result['stdout'], true);
	return is_array($data) ? $data : $fallback;
}

function ai_cc_redirect($tab) {
	header('Location: ai_call_control.php?tab='.urlencode($tab));
	exit;
}

function ai_cc_bytes($bytes) {
	$bytes = (int) $bytes;
	if ($bytes < 1024) return $bytes.' B';
	if ($bytes < 1048576) return number_format($bytes / 1024, 1).' KB';
	return number_format($bytes / 1048576, 1).' MB';
}

function ai_cc_datetime($epoch) {
	$epoch = (int) $epoch;
	return $epoch > 0 ? date('Y-m-d H:i:s', $epoch) : '';
}

function ai_cc_elapsed($created_epoch) {
	$seconds = time() - (int) $created_epoch;
	if ($seconds < 0) $seconds = 0;
	return sprintf('%02d:%02d:%02d', floor($seconds / 3600), floor(($seconds % 3600) / 60), $seconds % 60);
}

function ai_cc_event_socket() {
	$event_socket = event_socket::create();
	return $event_socket->is_connected() ? $event_socket : null;
}

function ai_cc_channels() {
	$event_socket = ai_cc_event_socket();
	if ($event_socket === null) {
		return [[], 'FreeSWITCH event socket is not connected'];
	}
	$json = trim(event_socket::api('show channels as json'));
	$results = json_decode($json, true);
	if (!is_array($results)) {
		return [[], 'Unable to parse FreeSWITCH channel list'];
	}
	return [$results['rows'] ?? [], null];
}

function ai_cc_routes($host, $port) {
	global $database;
	$target = '%'.$host.':'.$port.'%';
	$sql = "select d.dialplan_uuid, d.dialplan_name, d.dialplan_number, d.dialplan_context, d.dialplan_enabled, d.dialplan_order, ";
	$sql .= "dd.dialplan_detail_tag, dd.dialplan_detail_type, dd.dialplan_detail_data, dd.dialplan_detail_order ";
	$sql .= "from v_dialplans d ";
	$sql .= "join v_dialplan_details dd on d.dialplan_uuid = dd.dialplan_uuid ";
	$sql .= "where d.dialplan_uuid in (select dialplan_uuid from v_dialplan_details where dialplan_detail_data ilike :target) ";
	$sql .= "or d.dialplan_name ~* :route_name ";
	$sql .= "order by d.dialplan_order, d.dialplan_name, dd.dialplan_detail_order";
	$parameters['target'] = $target;
	$parameters['route_name'] = '(^|_)ai($|_)|grok|sip-to-ai';
	$rows = $database->select($sql, $parameters, 'all');
	return is_array($rows) ? $rows : [];
}

function ai_cc_route_numbers(array $routes) {
	$numbers = [];
	foreach ($routes as $route) {
		$data = $route['dialplan_detail_data'] ?? '';
		$type = $route['dialplan_detail_type'] ?? '';
		if ($type === 'bridge' && preg_match('#sofia/[^/]+/([^@]+)@#', $data, $matches)) {
			$numbers[] = $matches[1];
		}
		if ($type === 'transfer' && preg_match('/^([0-9*#+]+)/', $data, $matches)) {
			$numbers[] = $matches[1];
		}
		if (($route['dialplan_detail_tag'] ?? '') === 'condition' && ($route['dialplan_detail_type'] ?? '') === 'destination_number') {
			if (preg_match('/^\^?([0-9*#+]+)\$?$/', $data, $matches)) {
				$numbers[] = $matches[1];
			}
			if (preg_match_all('/[0-9]{6,}/', $data, $matches)) {
				foreach ($matches[0] as $match) {
					$numbers[] = $match;
				}
			}
		}
	}
	$numbers[] = '23410001';
	return array_values(array_unique(array_filter($numbers)));
}

function ai_cc_is_ai_channel(array $row, $host, $port, array $route_numbers) {
	$haystack = strtolower(implode(' ', array_map(function ($value) {
		return is_scalar($value) ? (string) $value : '';
	}, $row)));
	if (strpos($haystack, strtolower($host.':'.$port)) !== false || strpos($haystack, 'sip-to-ai') !== false) {
		return true;
	}
	foreach (['dest', 'presence_id', 'name', 'application_data'] as $field) {
		$value = (string) ($row[$field] ?? '');
		foreach ($route_numbers as $number) {
			if ($number !== '' && strpos($value, $number) !== false) {
				return true;
			}
		}
	}
	return false;
}

function ai_cc_unique_channels(array $channels) {
	$unique = [];
	foreach ($channels as $row) {
		$uuid = (string) ($row['uuid'] ?? '');
		$other = (string) ($row['bridge_uuid'] ?? ($row['other_leg_unique_id'] ?? ''));
		if ($uuid !== '' && $other !== '') {
			$pair = [$uuid, $other];
			sort($pair, SORT_STRING);
			$key = implode(':', $pair);
		}
		else {
			$key = implode(':', [
				$row['created_epoch'] ?? '',
				$row['cid_num'] ?? '',
				$row['dest'] ?? '',
				$row['callstate'] ?? '',
			]);
		}
		if (!isset($unique[$key])) {
			$unique[$key] = $row;
		}
	}
	return array_values($unique);
}

function ai_cc_group_routes(array $routes) {
	$grouped = [];
	foreach ($routes as $route) {
		$uuid = $route['dialplan_uuid'];
		if (!isset($grouped[$uuid])) {
			$grouped[$uuid] = [
				'uuid' => $uuid,
				'name' => $route['dialplan_name'],
				'context' => $route['dialplan_context'],
				'enabled' => $route['dialplan_enabled'],
				'order' => $route['dialplan_order'],
				'details' => [],
			];
		}
		$grouped[$uuid]['details'][] = $route;
	}
	return $grouped;
}

function ai_cc_outreach_available() {
	global $database;
	return (string) $database->select("select to_regclass('public.v_ai_outreach_campaigns')", [], 'column') !== '';
}

function ai_cc_clean_phone($value) {
	return preg_replace('/[^0-9+*#]/', '', (string) $value);
}

function ai_cc_int_range($value, $min, $max, $default) {
	$value = (int) $value;
	if ($value < $min || $value > $max) {
		return $default;
	}
	return $value;
}

function ai_cc_time_value($value, $default) {
	$value = trim((string) $value);
	return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $value) ? $value : $default;
}

function ai_cc_outreach_campaigns() {
	global $database, $domain_uuid;
	$sql = "select c.*, ";
	$sql .= "(select count(*) from v_ai_outreach_leads l where l.campaign_uuid = c.campaign_uuid) as lead_count, ";
	$sql .= "(select count(*) from v_ai_outreach_leads l where l.campaign_uuid = c.campaign_uuid and l.lead_status = 'completed') as completed_count, ";
	$sql .= "(select count(*) from v_ai_outreach_attempts a where a.campaign_uuid = c.campaign_uuid and a.attempt_status in ('dialing','calling')) as active_count ";
	$sql .= "from v_ai_outreach_campaigns c where c.domain_uuid = :domain_uuid order by c.insert_date desc nulls last, c.campaign_name";
	$rows = $database->select($sql, ['domain_uuid' => $domain_uuid], 'all');
	return is_array($rows) ? $rows : [];
}

function ai_cc_outreach_campaign($campaign_uuid) {
	global $database, $domain_uuid;
	if (!is_uuid($campaign_uuid)) {
		return null;
	}
	$sql = "select * from v_ai_outreach_campaigns where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid";
	$row = $database->select($sql, ['domain_uuid' => $domain_uuid, 'campaign_uuid' => $campaign_uuid], 'row');
	return is_array($row) ? $row : null;
}

function ai_cc_outreach_leads($campaign_uuid, $limit = 200) {
	global $database, $domain_uuid;
	if (!is_uuid($campaign_uuid)) {
		return [];
	}
	$sql = "select * from v_ai_outreach_leads where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid order by insert_date desc nulls last limit ".(int) $limit;
	$rows = $database->select($sql, ['domain_uuid' => $domain_uuid, 'campaign_uuid' => $campaign_uuid], 'all');
	return is_array($rows) ? $rows : [];
}

function ai_cc_outreach_attempts($campaign_uuid, $limit = 100) {
	global $database, $domain_uuid;
	if (!is_uuid($campaign_uuid)) {
		return [];
	}
	$sql = "select a.*, l.lead_name from v_ai_outreach_attempts a left join v_ai_outreach_leads l on l.lead_uuid = a.lead_uuid ";
	$sql .= "where a.domain_uuid = :domain_uuid and a.campaign_uuid = :campaign_uuid order by a.started_at desc nulls last limit ".(int) $limit;
	$rows = $database->select($sql, ['domain_uuid' => $domain_uuid, 'campaign_uuid' => $campaign_uuid], 'all');
	return is_array($rows) ? $rows : [];
}

function ai_cc_outreach_status_counts($campaign_uuid) {
	global $database, $domain_uuid;
	if (!is_uuid($campaign_uuid)) {
		return [];
	}
	$sql = "select lead_status, count(*) as count from v_ai_outreach_leads where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid group by lead_status order by lead_status";
	$rows = $database->select($sql, ['domain_uuid' => $domain_uuid, 'campaign_uuid' => $campaign_uuid], 'all');
	$counts = [];
	if (is_array($rows)) {
		foreach ($rows as $row) {
			$counts[$row['lead_status'] ?: 'unknown'] = (int) $row['count'];
		}
	}
	return $counts;
}

function ai_cc_outreach_insert_lead($campaign_uuid, array $lead) {
	global $database, $domain_uuid, $user_uuid;
	if (!is_uuid($campaign_uuid)) {
		throw new Exception('Invalid campaign');
	}
	$phone = ai_cc_clean_phone($lead['phone_number'] ?? '');
	if (!preg_match('/^[0-9+*#]{6,20}$/', $phone)) {
		throw new Exception('Invalid phone number');
	}
	$exists = (int) $database->select(
		"select count(*) from v_ai_outreach_leads where campaign_uuid = :campaign_uuid and phone_number = :phone_number",
		['campaign_uuid' => $campaign_uuid, 'phone_number' => $phone],
		'column'
	);
	if ($exists > 0) {
		return false;
	}
	$sql = "insert into v_ai_outreach_leads (lead_uuid, campaign_uuid, domain_uuid, lead_name, phone_number, company, email, notes, lead_status, next_attempt_at, insert_date, insert_user) ";
	$sql .= "values (:lead_uuid, :campaign_uuid, :domain_uuid, :lead_name, :phone_number, :company, :email, :notes, 'queued', now(), now(), :insert_user)";
	$database->execute($sql, [
		'lead_uuid' => uuid(),
		'campaign_uuid' => $campaign_uuid,
		'domain_uuid' => $domain_uuid,
		'lead_name' => trim((string) ($lead['lead_name'] ?? '')),
		'phone_number' => $phone,
		'company' => trim((string) ($lead['company'] ?? '')),
		'email' => trim((string) ($lead['email'] ?? '')),
		'notes' => trim((string) ($lead['notes'] ?? '')),
		'insert_user' => $user_uuid,
	]);
	return true;
}

function ai_cc_route_allowed($dialplan_uuid) {
	global $database;
	if (!is_uuid($dialplan_uuid)) return false;
	$sql = "select count(*) from v_dialplans d left join v_dialplan_details dd on d.dialplan_uuid = dd.dialplan_uuid ";
	$sql .= "where d.dialplan_uuid = :dialplan_uuid and (d.dialplan_name ~* :route_name or dd.dialplan_detail_data ilike :target)";
	$parameters['dialplan_uuid'] = $dialplan_uuid;
	$parameters['route_name'] = '(^|_)ai($|_)|grok|sip-to-ai';
	$parameters['target'] = '%127.0.0.1:6060%';
	return (int) $database->select($sql, $parameters, 'column') > 0;
}

function ai_cc_reloadxml() {
	if (ai_cc_event_socket() !== null) {
		event_socket::api('reloadxml');
	}
}

function ai_cc_insert_dialplan($name, $context, $order, array $details) {
	global $database, $domain_uuid, $user_uuid;
	$dialplan_uuid = uuid();
	$sql = "insert into v_dialplans (domain_uuid, dialplan_uuid, dialplan_context, dialplan_name, dialplan_number, dialplan_destination, dialplan_continue, dialplan_order, dialplan_enabled, dialplan_description, insert_date, insert_user) ";
	$sql .= "values (:domain_uuid, :dialplan_uuid, :dialplan_context, :dialplan_name, :dialplan_number, false, false, :dialplan_order, true, :dialplan_description, now(), :insert_user)";
	$parameters = [
		'domain_uuid' => $domain_uuid,
		'dialplan_uuid' => $dialplan_uuid,
		'dialplan_context' => $context,
		'dialplan_name' => $name,
		'dialplan_number' => '',
		'dialplan_order' => $order,
		'dialplan_description' => 'Created by AI Call Control',
		'insert_user' => $user_uuid,
	];
	$database->execute($sql, $parameters);

	$order_index = 5;
	foreach ($details as $detail) {
		$sql = "insert into v_dialplan_details (domain_uuid, dialplan_uuid, dialplan_detail_uuid, dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data, dialplan_detail_break, dialplan_detail_inline, dialplan_detail_group, dialplan_detail_order, dialplan_detail_enabled, insert_date, insert_user) ";
		$sql .= "values (:domain_uuid, :dialplan_uuid, :dialplan_detail_uuid, :tag, :type, :data, :break, :inline, 0, :detail_order, true, now(), :insert_user)";
		$parameters = [
			'domain_uuid' => $domain_uuid,
			'dialplan_uuid' => $dialplan_uuid,
			'dialplan_detail_uuid' => uuid(),
			'tag' => $detail['tag'],
			'type' => $detail['type'],
			'data' => $detail['data'],
			'break' => $detail['break'] ?? '',
			'inline' => $detail['inline'] ?? '',
			'detail_order' => $detail['order'] ?? $order_index,
			'insert_user' => $user_uuid,
		];
		$database->execute($sql, $parameters);
		$order_index += 5;
	}
	ai_cc_reloadxml();
	return $dialplan_uuid;
}

function ai_cc_create_route($type, $number, $target, $host, $port) {
	global $domain_uuid, $domain_name;
	$number_digits = preg_replace('/[^0-9]/', '', $number);
	if ($type === 'extension') {
		if (!preg_match('/^[0-9]{2,12}$/', $number_digits)) {
			throw new Exception('Extension must be 2-12 digits');
		}
		return ai_cc_insert_dialplan('ai_ext_'.$number_digits, $domain_name, 100, [
			['tag' => 'condition', 'type' => 'destination_number', 'data' => '^'.$number_digits.'$', 'order' => 5],
			['tag' => 'action', 'type' => 'bridge', 'data' => 'sofia/internal/23410001@'.$host.':'.$port, 'order' => 10],
		]);
	}

	if ($type === 'inbound') {
		if (strlen($number_digits) < 6 || strlen($number_digits) > 15) {
			throw new Exception('Inbound number must be 6-15 digits');
		}
		$base = preg_replace('/^880/', '', $number_digits);
		$base = preg_replace('/^0/', '', $base);
		$target = preg_replace('/[^0-9]/', '', $target);
		if (!preg_match('/^[0-9]{2,12}$/', $target)) {
			throw new Exception('Target extension must be 2-12 digits');
		}
		return ai_cc_insert_dialplan('inbound_'.$base.'_ai', 'public', 101, [
			['tag' => 'condition', 'type' => 'destination_number', 'data' => '^(?:\+?880)?0?'.$base.'$', 'order' => 5],
			['tag' => 'action', 'type' => 'set', 'data' => 'domain_name='.$domain_name, 'order' => 10],
			['tag' => 'action', 'type' => 'set', 'data' => 'domain_uuid='.$domain_uuid, 'order' => 15],
			['tag' => 'action', 'type' => 'transfer', 'data' => $target.' XML '.$domain_name, 'order' => 20],
		]);
	}
	throw new Exception('Invalid route type');
}

function ai_cc_input($label, $key, array $config, $type = 'text') {
	$value = ai_cc_escape($config[$key] ?? '');
	echo "<tr><td class='vncellreq'>".ai_cc_escape($label)."</td><td class='vtable'><input class='formfld' type='".ai_cc_escape($type)."' name='settings[".ai_cc_escape($key)."]' value='".$value."'></td></tr>\n";
}

function ai_cc_select($label, $key, array $config, array $options) {
	$current = (string) ($config[$key] ?? '');
	echo "<tr><td class='vncellreq'>".ai_cc_escape($label)."</td><td class='vtable'><select class='formfld' name='settings[".ai_cc_escape($key)."]'>\n";
	foreach ($options as $value => $text) {
		$selected = $current === (string) $value ? " selected" : "";
		echo "<option value='".ai_cc_escape($value)."'".$selected.">".ai_cc_escape($text)."</option>\n";
	}
	echo "</select></td></tr>\n";
}

function ai_cc_secret($label, $key, array $secrets) {
	$configured = !empty($secrets[$key]['configured']);
	$placeholder = $configured ? 'Configured - leave blank to keep' : 'Paste key to set';
	echo "<tr><td class='vncell'>".ai_cc_escape($label)."</td><td class='vtable'><input class='formfld' type='password' name='settings[".ai_cc_escape($key)."]' value='' placeholder='".ai_cc_escape($placeholder)."' autocomplete='new-password'></td></tr>\n";
}

function ai_cc_grok_runtime_defaults(array $config) {
	$collection_ids = [];
	if (!empty($config['GROK_COLLECTION_IDS'])) {
		$collection_ids = array_values(array_filter(array_map('trim', explode(',', $config['GROK_COLLECTION_IDS']))));
	}
	return [
		'model' => $config['GROK_MODEL'] ?? 'grok-voice-think-fast-2.0',
		'voice' => $config['GROK_VOICE'] ?? 'eve',
		'language_hint' => 'bn',
		'keyterms' => [
			'টিপসই',
			'Tipsoi',
			'HRM',
			'এইচআরএম',
			'বায়োমেট্রিক',
			'অ্যাটেনডেন্স',
			'ফিঙ্গারপ্রিন্ট',
			'রোস্টার',
			'ওভারটাইম',
			'Inovace Technologies',
		],
		'speaking_speed' => 1.2,
		'pronunciation_replacements' => [],
		'vad_threshold' => 0.85,
		'prefix_padding_ms' => 333,
		'silence_duration_ms' => 700,
		'idle_timeout_ms' => 5000,
		'collection_ids' => $collection_ids,
		'file_search_max_results' => (int) ($config['GROK_FILE_SEARCH_MAX_RESULTS'] ?? 10),
		'transcription_model' => 'grok-transcribe',
		'resumption_enabled' => true,
		'audio_price_per_minute' => 0.08,
		'text_price_per_event' => 0.004,
	];
}

function ai_cc_load_grok_runtime(array $config) {
	global $grok_runtime_path;
	$defaults = ai_cc_grok_runtime_defaults($config);
	if (!is_readable($grok_runtime_path)) {
		return $defaults;
	}
	$decoded = json_decode((string) file_get_contents($grok_runtime_path), true);
	if (!is_array($decoded)) {
		return $defaults;
	}
	return array_replace($defaults, $decoded);
}

function ai_cc_utf8_length($value) {
	if (function_exists('mb_strlen')) {
		return mb_strlen((string) $value, 'UTF-8');
	}
	return preg_match_all('/./us', (string) $value, $matches);
}

function ai_cc_lines($value, $max_items, $max_length, $label, $identifier_only = false) {
	$items = preg_split('/[\r\n,]+/u', (string) $value);
	$clean = [];
	foreach ($items as $item) {
		$item = trim($item);
		if ($item === '') continue;
		if (ai_cc_utf8_length($item) > $max_length) {
			throw new Exception($label.' entries must be '.$max_length.' characters or fewer');
		}
		if (preg_match('/[\x00-\x1F\x7F]/u', $item)) {
			throw new Exception($label.' contains a control character');
		}
		if ($identifier_only && !preg_match('/^[A-Za-z0-9._:@+\-]+$/', $item)) {
			throw new Exception($label.' contains an invalid identifier');
		}
		if (!in_array($item, $clean, true)) {
			$clean[] = $item;
		}
	}
	if (count($clean) > $max_items) {
		throw new Exception($label.' supports at most '.$max_items.' entries');
	}
	return $clean;
}

function ai_cc_pronunciation_replacements($value) {
	$replacements = [];
	$lines = preg_split('/[\r\n]+/u', (string) $value);
	foreach ($lines as $line) {
		$line = trim($line);
		if ($line === '') continue;
		if (strpos($line, '=>') === false) {
			throw new Exception('Pronunciation entries must use: phrase => spoken text');
		}
		list($phrase, $spoken) = array_map('trim', explode('=>', $line, 2));
		if ($phrase === '' || $spoken === '') {
			throw new Exception('Pronunciation phrase and spoken text are required');
		}
		if (ai_cc_utf8_length($phrase) > 100 || ai_cc_utf8_length($spoken) > 100) {
			throw new Exception('Pronunciation entries must be 100 characters or fewer');
		}
		if (preg_match('/[\x00-\x1F\x7F]/u', $phrase.$spoken)) {
			throw new Exception('Pronunciation entries contain a control character');
		}
		$replacements[$phrase] = $spoken;
	}
	if (count($replacements) > 100) {
		throw new Exception('Pronunciation supports at most 100 entries');
	}
	return $replacements;
}

function ai_cc_number($value, $label, $min, $max, $integer = false) {
	if (!is_numeric($value)) {
		throw new Exception($label.' must be a number');
	}
	$number = $integer ? (int) $value : (float) $value;
	if ($number < $min || $number > $max) {
		throw new Exception($label.' must be between '.$min.' and '.$max);
	}
	return $number;
}

function ai_cc_grok_runtime_from_post(array $input) {
	$model = trim((string) ($input['model'] ?? ''));
	$voice = trim((string) ($input['voice'] ?? ''));
	$language_hint = trim((string) ($input['language_hint'] ?? ''));
	$transcription_model = trim((string) ($input['transcription_model'] ?? ''));
	if (!preg_match('/^[A-Za-z0-9._:@+\-]{1,200}$/', $model)) {
		throw new Exception('Grok model is invalid');
	}
	if (!preg_match('/^[A-Za-z0-9._:@+\-]{1,200}$/', $voice)) {
		throw new Exception('Grok voice is invalid');
	}
	if ($language_hint !== '' && !preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $language_hint)) {
		throw new Exception('Language hint must be a BCP-47 code such as bn or en-US');
	}
	if (!preg_match('/^[A-Za-z0-9._:@+\-]{1,200}$/', $transcription_model)) {
		throw new Exception('Transcription model is invalid');
	}
	$idle_raw = trim((string) ($input['idle_timeout_ms'] ?? ''));
	$idle_timeout_ms = null;
	if ($idle_raw !== '' && $idle_raw !== '0') {
		$idle_timeout_ms = ai_cc_number($idle_raw, 'Follow-up silence', 1000, 600000, true);
	}
	return [
		'model' => $model,
		'voice' => $voice,
		'language_hint' => $language_hint,
		'keyterms' => ai_cc_lines($input['keyterms'] ?? '', 100, 50, 'Keyterms'),
		'speaking_speed' => ai_cc_number($input['speaking_speed'] ?? '', 'Speaking speed', 0.7, 1.5),
		'pronunciation_replacements' => ai_cc_pronunciation_replacements($input['pronunciation_replacements'] ?? ''),
		'vad_threshold' => ai_cc_number($input['vad_threshold'] ?? '', 'VAD threshold', 0.1, 0.9),
		'prefix_padding_ms' => ai_cc_number($input['prefix_padding_ms'] ?? '', 'Prefix padding', 0, 10000, true),
		'silence_duration_ms' => ai_cc_number($input['silence_duration_ms'] ?? '', 'Silence duration', 0, 10000, true),
		'idle_timeout_ms' => $idle_timeout_ms,
		'collection_ids' => ai_cc_lines($input['collection_ids'] ?? '', 20, 200, 'Collection IDs', true),
		'file_search_max_results' => ai_cc_number($input['file_search_max_results'] ?? '', 'File search results', 1, 50, true),
		'transcription_model' => $transcription_model,
		'resumption_enabled' => !empty($input['resumption_enabled']),
		'audio_price_per_minute' => ai_cc_number($input['audio_price_per_minute'] ?? '', 'Audio estimate rate', 0, 100),
		'text_price_per_event' => ai_cc_number($input['text_price_per_event'] ?? '', 'Text estimate rate', 0, 10),
	];
}

function ai_cc_save_grok_runtime(array $settings) {
	global $grok_runtime_path;
	$parent = dirname($grok_runtime_path);
	if (!is_dir($parent) || !is_writable($parent)) {
		throw new Exception('Grok runtime directory is not writable');
	}
	$json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($json === false) {
		throw new Exception('Unable to encode Grok runtime settings');
	}
	if (is_file($grok_runtime_path)) {
		$backup = $grok_runtime_path.'.'.date('YmdHis').'.bak';
		if (!copy($grok_runtime_path, $backup)) {
			throw new Exception('Unable to back up current Grok runtime settings');
		}
	}
	$temp = tempnam($parent, '.grok_runtime.');
	if ($temp === false) {
		throw new Exception('Unable to create Grok runtime temporary file');
	}
	try {
		if (file_put_contents($temp, $json."\n", LOCK_EX) === false) {
			throw new Exception('Unable to write Grok runtime settings');
		}
		chmod($temp, 0644);
		if (!rename($temp, $grok_runtime_path)) {
			throw new Exception('Unable to activate Grok runtime settings');
		}
	}
	finally {
		if (is_file($temp)) {
			@unlink($temp);
		}
	}
}

$token = new token;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (!$token->validate($_SERVER['PHP_SELF'])) {
		message::add('Invalid token', 'negative');
		ai_cc_redirect($tab);
	}
	$action = $_POST['action'] ?? '';
	try {
		if ($action === 'hangup' && $can_hangup) {
			$uuid = $_POST['uuid'] ?? '';
			if (!is_uuid($uuid)) throw new Exception('Invalid call UUID');
			if (ai_cc_event_socket() === null) throw new Exception('FreeSWITCH event socket is not connected');
			event_socket::async('uuid_kill '.$uuid);
			message::add('AI call hangup sent', 'positive');
		}
		else if ($action === 'save_prompt' && $can_manage) {
			$result = ai_cc_control(['save-prompt'], $_POST['prompt'] ?? '');
			message::add($result['ok'] ? 'Prompt saved' : trim($result['stderr'] ?: $result['stdout']), $result['ok'] ? 'positive' : 'negative');
		}
		else if ($action === 'restore_prompt' && $can_manage) {
			$result = ai_cc_control(['restore-prompt', trim($_POST['backup'] ?? '')]);
			message::add($result['ok'] ? 'Prompt restored' : trim($result['stderr'] ?: $result['stdout']), $result['ok'] ? 'positive' : 'negative');
		}
		else if ($action === 'save_grok_runtime' && $can_manage) {
			$runtime_input = is_array($_POST['grok'] ?? null) ? $_POST['grok'] : [];
			$runtime_settings = ai_cc_grok_runtime_from_post($runtime_input);
			ai_cc_save_grok_runtime($runtime_settings);
			message::add('Live Grok speech settings saved. New calls use them immediately; no restart required.', 'positive');
		}
		else if ($action === 'save_settings' && $can_manage) {
			$settings = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
			$result = ai_cc_control(['save-env'], json_encode($settings));
			message::add($result['ok'] ? trim($result['stdout']) : trim($result['stderr'] ?: $result['stdout']), $result['ok'] ? 'positive' : 'negative');
			if ($result['ok'] && !empty($_POST['restart_after_save'])) {
				$restart = ai_cc_control(['restart']);
				message::add($restart['ok'] ? 'sip-to-ai restarted' : trim($restart['stderr'] ?: $restart['stdout']), $restart['ok'] ? 'positive' : 'negative');
			}
		}
		else if ($action === 'restore_env' && $can_manage) {
			$result = ai_cc_control(['restore-env', trim($_POST['backup'] ?? '')]);
			message::add($result['ok'] ? 'Environment restored' : trim($result['stderr'] ?: $result['stdout']), $result['ok'] ? 'positive' : 'negative');
			if ($result['ok'] && !empty($_POST['restart_after_restore'])) {
				ai_cc_control(['restart']);
			}
		}
		else if (in_array($action, ['start', 'stop', 'restart'], true) && $can_manage) {
			$result = ai_cc_control([$action]);
			message::add($result['ok'] ? 'sip-to-ai '.$action.' requested' : trim($result['stderr'] ?: $result['stdout']), $result['ok'] ? 'positive' : 'negative');
		}
		else if ($action === 'route_add' && $can_manage) {
			$status = ai_cc_json(['status-json']);
			$config = $status['config'] ?? [];
			$host = $config['SIP_DOMAIN'] ?? $config['SIP_HOST'] ?? '127.0.0.1';
			$port = $config['SIP_PORT'] ?? '6060';
			ai_cc_create_route($_POST['route_type'] ?? '', $_POST['route_number'] ?? '', $_POST['route_target'] ?? '102', $host, $port);
			message::add('AI route created and XML reloaded', 'positive');
		}
		else if ($action === 'route_toggle' && $can_manage) {
			$dialplan_uuid = $_POST['dialplan_uuid'] ?? '';
			if (!ai_cc_route_allowed($dialplan_uuid)) throw new Exception('Route is not managed by AI Call Control');
			$enabled = !empty($_POST['enabled']) ? 'true' : 'false';
			$sql = "update v_dialplans set dialplan_enabled = :enabled, update_date = now(), update_user = :update_user where dialplan_uuid = :dialplan_uuid";
			$parameters['enabled'] = $enabled;
			$parameters['update_user'] = $user_uuid;
			$parameters['dialplan_uuid'] = $dialplan_uuid;
			$database->execute($sql, $parameters);
			ai_cc_reloadxml();
			message::add('Route updated and XML reloaded', 'positive');
		}
		else if ($action === 'campaign_save' && $can_manage) {
			if (!ai_cc_outreach_available()) throw new Exception('AI outreach schema is not installed');
			$campaign_uuid = $_POST['campaign_uuid'] ?? '';
			$name = trim((string) ($_POST['campaign_name'] ?? ''));
			if ($name === '') throw new Exception('Campaign name is required');
			$ai_route = preg_replace('/[^0-9]/', '', (string) ($_POST['ai_route'] ?? '102'));
			if (!preg_match('/^[0-9]{2,12}$/', $ai_route)) throw new Exception('AI route must be 2-12 digits');
			$values = [
				'campaign_name' => $name,
				'ai_route' => $ai_route,
				'caller_id_name' => trim((string) ($_POST['caller_id_name'] ?? 'Tipsoi AI')),
				'caller_id_number' => ai_cc_clean_phone($_POST['caller_id_number'] ?? ''),
				'max_concurrent' => ai_cc_int_range($_POST['max_concurrent'] ?? 1, 1, 25, 1),
				'max_attempts' => ai_cc_int_range($_POST['max_attempts'] ?? 2, 1, 10, 2),
				'retry_delay_minutes' => ai_cc_int_range($_POST['retry_delay_minutes'] ?? 60, 1, 10080, 60),
				'call_timeout_seconds' => ai_cc_int_range($_POST['call_timeout_seconds'] ?? 90, 20, 900, 90),
				'call_window_start' => ai_cc_time_value($_POST['call_window_start'] ?? '09:00', '09:00'),
				'call_window_end' => ai_cc_time_value($_POST['call_window_end'] ?? '18:00', '18:00'),
				'transfer_extension' => preg_replace('/[^0-9]/', '', (string) ($_POST['transfer_extension'] ?? '101')),
				'prompt_override' => trim((string) ($_POST['prompt_override'] ?? '')),
				'notes' => trim((string) ($_POST['notes'] ?? '')),
			];
			if (is_uuid($campaign_uuid) && ai_cc_outreach_campaign($campaign_uuid)) {
				$sql = "update v_ai_outreach_campaigns set campaign_name = :campaign_name, ai_route = :ai_route, caller_id_name = :caller_id_name, caller_id_number = :caller_id_number, max_concurrent = :max_concurrent, max_attempts = :max_attempts, retry_delay_minutes = :retry_delay_minutes, call_timeout_seconds = :call_timeout_seconds, call_window_start = :call_window_start, call_window_end = :call_window_end, transfer_extension = :transfer_extension, prompt_override = :prompt_override, notes = :notes, update_date = now(), update_user = :update_user where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid";
				$values['update_user'] = $user_uuid;
				$values['domain_uuid'] = $domain_uuid;
				$values['campaign_uuid'] = $campaign_uuid;
				$database->execute($sql, $values);
				message::add('Campaign updated', 'positive');
			}
			else {
				$campaign_uuid = uuid();
				$sql = "insert into v_ai_outreach_campaigns (campaign_uuid, domain_uuid, campaign_name, campaign_status, ai_route, caller_id_name, caller_id_number, max_concurrent, max_attempts, retry_delay_minutes, call_timeout_seconds, call_window_start, call_window_end, transfer_extension, prompt_override, notes, insert_date, insert_user) ";
				$sql .= "values (:campaign_uuid, :domain_uuid, :campaign_name, 'paused', :ai_route, :caller_id_name, :caller_id_number, :max_concurrent, :max_attempts, :retry_delay_minutes, :call_timeout_seconds, :call_window_start, :call_window_end, :transfer_extension, :prompt_override, :notes, now(), :insert_user)";
				$values['campaign_uuid'] = $campaign_uuid;
				$values['domain_uuid'] = $domain_uuid;
				$values['insert_user'] = $user_uuid;
				$database->execute($sql, $values);
				message::add('Campaign created', 'positive');
			}
			header('Location: ai_call_control.php?tab=campaigns&campaign_uuid='.urlencode($campaign_uuid));
			exit;
		}
		else if ($action === 'campaign_status' && $can_manage) {
			if (!ai_cc_outreach_available()) throw new Exception('AI outreach schema is not installed');
			$campaign_uuid = $_POST['campaign_uuid'] ?? '';
			if (!ai_cc_outreach_campaign($campaign_uuid)) throw new Exception('Campaign not found');
			$status = $_POST['campaign_status'] ?? 'paused';
			if (!in_array($status, ['running', 'paused', 'stopped', 'completed'], true)) throw new Exception('Invalid campaign status');
			$sql = "update v_ai_outreach_campaigns set campaign_status = :campaign_status, update_date = now(), update_user = :update_user where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid";
			$database->execute($sql, [
				'campaign_status' => $status,
				'update_user' => $user_uuid,
				'domain_uuid' => $domain_uuid,
				'campaign_uuid' => $campaign_uuid,
			]);
			message::add('Campaign status updated', 'positive');
			header('Location: ai_call_control.php?tab=campaigns&campaign_uuid='.urlencode($campaign_uuid));
			exit;
		}
		else if ($action === 'campaign_retry_now' && $can_manage) {
			if (!ai_cc_outreach_available()) throw new Exception('AI outreach schema is not installed');
			$campaign_uuid = $_POST['campaign_uuid'] ?? '';
			$campaign = ai_cc_outreach_campaign($campaign_uuid);
			if (!$campaign) throw new Exception('Campaign not found');
			$sql = "update v_ai_outreach_leads set lead_status = 'queued', next_attempt_at = now(), attempt_count = least(coalesce(attempt_count, 0), :max_attempts - 1), update_date = now(), update_user = :update_user ";
			$sql .= "where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid and lead_status in ('no_answer','busy','failed')";
			$database->execute($sql, [
				'update_user' => $user_uuid,
				'domain_uuid' => $domain_uuid,
				'campaign_uuid' => $campaign_uuid,
				'max_attempts' => max(1, (int) ($campaign['max_attempts'] ?? 1)),
			]);
			$database->execute(
				"update v_ai_outreach_campaigns set campaign_status = 'running', last_worker_message = 'manual retry queued', last_worker_at = now(), update_date = now(), update_user = :update_user where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid",
				['update_user' => $user_uuid, 'domain_uuid' => $domain_uuid, 'campaign_uuid' => $campaign_uuid]
			);
			message::add('No-answer and failed leads queued for retry', 'positive');
			header('Location: ai_call_control.php?tab=campaigns&campaign_uuid='.urlencode($campaign_uuid));
			exit;
		}
		else if ($action === 'lead_add' && $can_manage) {
			if (!ai_cc_outreach_available()) throw new Exception('AI outreach schema is not installed');
			$campaign_uuid = $_POST['campaign_uuid'] ?? '';
			if (!ai_cc_outreach_campaign($campaign_uuid)) throw new Exception('Campaign not found');
			$added = ai_cc_outreach_insert_lead($campaign_uuid, [
				'phone_number' => $_POST['phone_number'] ?? '',
				'lead_name' => $_POST['lead_name'] ?? '',
				'company' => $_POST['company'] ?? '',
				'email' => $_POST['email'] ?? '',
				'notes' => $_POST['lead_notes'] ?? '',
			]);
			message::add($added ? 'Lead added' : 'Lead already exists in this campaign', $added ? 'positive' : 'negative');
			header('Location: ai_call_control.php?tab=campaigns&campaign_uuid='.urlencode($campaign_uuid));
			exit;
		}
		else if ($action === 'lead_upload' && $can_manage) {
			if (!ai_cc_outreach_available()) throw new Exception('AI outreach schema is not installed');
			$campaign_uuid = $_POST['campaign_uuid'] ?? '';
			if (!ai_cc_outreach_campaign($campaign_uuid)) throw new Exception('Campaign not found');
			if (empty($_FILES['lead_file']['tmp_name']) || !is_uploaded_file($_FILES['lead_file']['tmp_name'])) throw new Exception('CSV file is required');
			$handle = fopen($_FILES['lead_file']['tmp_name'], 'r');
			if (!$handle) throw new Exception('Unable to read CSV');
			$added = 0; $skipped = 0; $header = null;
			while (($row = fgetcsv($handle)) !== false) {
				if (count($row) === 1 && trim((string) $row[0]) === '') continue;
				if ($header === null) {
					$lower = array_map(function ($v) { return strtolower(trim((string) $v)); }, $row);
					if (in_array('phone', $lower, true) || in_array('phone_number', $lower, true) || in_array('number', $lower, true)) {
						$header = $lower;
						continue;
					}
					$header = [];
				}
				$get = function ($names, $index) use ($row, $header) {
					foreach ((array) $names as $name) {
						$pos = array_search($name, $header, true);
						if ($pos !== false) return $row[$pos] ?? '';
					}
					return $row[$index] ?? '';
				};
				try {
					$ok = ai_cc_outreach_insert_lead($campaign_uuid, [
						'phone_number' => $get(['phone', 'phone_number', 'number', 'mobile'], 0),
						'lead_name' => $get(['name', 'lead_name'], 1),
						'company' => $get(['company', 'organization'], 2),
						'email' => $get(['email'], 3),
						'notes' => $get(['notes', 'note'], 4),
					]);
					$ok ? $added++ : $skipped++;
				}
				catch (Exception $e) {
					$skipped++;
				}
			}
			fclose($handle);
			message::add('CSV upload complete: '.$added.' added, '.$skipped.' skipped', 'positive');
			header('Location: ai_call_control.php?tab=campaigns&campaign_uuid='.urlencode($campaign_uuid));
			exit;
		}
		else if ($action === 'lead_status' && $can_manage) {
			if (!ai_cc_outreach_available()) throw new Exception('AI outreach schema is not installed');
			$campaign_uuid = $_POST['campaign_uuid'] ?? '';
			$lead_uuid = $_POST['lead_uuid'] ?? '';
			if (!ai_cc_outreach_campaign($campaign_uuid) || !is_uuid($lead_uuid)) throw new Exception('Lead not found');
			$status = $_POST['lead_status'] ?? 'queued';
			if (!in_array($status, ['queued', 'paused', 'dnc'], true)) throw new Exception('Invalid lead status');
			$lead = $database->select("select * from v_ai_outreach_leads where domain_uuid = :domain_uuid and campaign_uuid = :campaign_uuid and lead_uuid = :lead_uuid", ['domain_uuid' => $domain_uuid, 'campaign_uuid' => $campaign_uuid, 'lead_uuid' => $lead_uuid], 'row');
			if (!is_array($lead)) throw new Exception('Lead not found');
			if ($status === 'dnc') {
				$exists = (int) $database->select("select count(*) from v_ai_outreach_blocklist where domain_uuid = :domain_uuid and phone_number = :phone_number", ['domain_uuid' => $domain_uuid, 'phone_number' => $lead['phone_number']], 'column');
				if ($exists === 0) {
					$database->execute("insert into v_ai_outreach_blocklist (block_uuid, domain_uuid, phone_number, reason, insert_date, insert_user) values (:block_uuid, :domain_uuid, :phone_number, :reason, now(), :insert_user)", ['block_uuid' => uuid(), 'domain_uuid' => $domain_uuid, 'phone_number' => $lead['phone_number'], 'reason' => 'Marked DNC from campaign UI', 'insert_user' => $user_uuid]);
				}
			}
			$database->execute("update v_ai_outreach_leads set lead_status = :lead_status, update_date = now(), update_user = :update_user where domain_uuid = :domain_uuid and lead_uuid = :lead_uuid", ['lead_status' => $status, 'update_user' => $user_uuid, 'domain_uuid' => $domain_uuid, 'lead_uuid' => $lead_uuid]);
			message::add('Lead updated', 'positive');
			header('Location: ai_call_control.php?tab=campaigns&campaign_uuid='.urlencode($campaign_uuid));
			exit;
		}
		else if ($action === 'originate_test' && $can_manage) {
			$agent = preg_replace('/[^0-9]/', '', $_POST['agent_extension'] ?? '');
			$route = preg_replace('/[^0-9]/', '', $_POST['ai_route'] ?? '102');
			if (!preg_match('/^[0-9]{2,12}$/', $agent) || !preg_match('/^[0-9]{2,12}$/', $route)) {
				throw new Exception('Invalid test call extension');
			}
			if (ai_cc_event_socket() === null) throw new Exception('FreeSWITCH event socket is not connected');
			$cmd = "bgapi originate {origination_caller_id_name=AI Test,origination_caller_id_number=".$route."}user/".$agent."@".$_SESSION['domain_name']." ".$route." XML ".$_SESSION['domain_name'];
			event_socket::api($cmd);
			message::add('Test call originated to extension '.$agent, 'positive');
		}
		else {
			message::add('Action not allowed', 'negative');
		}
	}
	catch (Exception $e) {
		message::add($e->getMessage(), 'negative');
	}
	ai_cc_redirect($_POST['tab'] ?? $tab);
}

$token = $token->create($_SERVER['PHP_SELF']);
$status = ai_cc_json(['status-json'], ['service' => [], 'config' => [], 'prompt' => ['path' => $default_prompt_path], 'secrets' => []]);
$config = $status['config'] ?? [];
$grok_runtime = ai_cc_load_grok_runtime($config);
$service = $status['service'] ?? [];
$secrets = $status['secrets'] ?? [];
$prompt_meta = $status['prompt'] ?? ['path' => $default_prompt_path];
$sip_listener = $status['sip_listener'] ?? [];
$prompt_path = $prompt_meta['path'] ?? $default_prompt_path;
$prompt_text = is_readable($prompt_path) ? file_get_contents($prompt_path) : '';
$host = $config['SIP_DOMAIN'] ?? $config['SIP_HOST'] ?? '127.0.0.1';
$port = $config['SIP_PORT'] ?? '6060';
$routes = ai_cc_routes($host, $port);
$route_groups = ai_cc_group_routes($routes);
$route_numbers = ai_cc_route_numbers($routes);
list($channels, $channel_error) = ai_cc_channels();
$ai_channels = [];
foreach ($channels as $row) {
	if (ai_cc_is_ai_channel($row, $host, $port, $route_numbers)) {
		$ai_channels[] = $row;
	}
}
$ai_call_rows = ai_cc_unique_channels($ai_channels);
$prompt_backups = $can_manage ? (ai_cc_json(['prompt-backups'], ['backups' => []])['backups'] ?? []) : [];
$env_backups = $can_manage ? (ai_cc_json(['env-backups'], ['backups' => []])['backups'] ?? []) : [];
$events = ai_cc_json(['events-json', '800'], ['quality' => [], 'calls' => [], 'transcripts' => [], 'events' => [], 'tools' => [], 'sessions' => [], 'usage' => []]);
$outreach_available = ai_cc_outreach_available();
$outreach_campaigns = $outreach_available ? ai_cc_outreach_campaigns() : [];
$selected_campaign_uuid = $_GET['campaign_uuid'] ?? '';
$selected_campaign = $outreach_available ? ai_cc_outreach_campaign($selected_campaign_uuid) : null;
if ($selected_campaign === null && count($outreach_campaigns) > 0) {
	$selected_campaign = $outreach_campaigns[0];
	$selected_campaign_uuid = $selected_campaign['campaign_uuid'];
}
$selected_leads = ($outreach_available && $selected_campaign) ? ai_cc_outreach_leads($selected_campaign_uuid) : [];
$selected_attempts = ($outreach_available && $selected_campaign) ? ai_cc_outreach_attempts($selected_campaign_uuid) : [];
$selected_counts = ($outreach_available && $selected_campaign) ? ai_cc_outreach_status_counts($selected_campaign_uuid) : [];
$journal = ai_cc_control(['journal', '120']);
$log_text = $journal['ok'] ? $journal['stdout'] : trim($journal['stderr'] ?: $journal['stdout']);

$language = new text;
$text = $language->get();
$document['title'] = 'AI Call Control';
require_once dirname(__DIR__, 2) . "/resources/header.php";
?>

<style>
	.ai-tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 14px; }
	.ai-tabs a { border: 1px solid rgba(127,127,127,0.22); border-radius: 6px; padding: 8px 11px; text-decoration: none; }
	.ai-tabs a.active { font-weight: 700; background: rgba(31,139,76,0.12); }
	.ai-grid { display: grid; grid-template-columns: minmax(280px, .9fr) minmax(360px, 1.4fr); gap: 16px; align-items: start; }
	.ai-stack { display: grid; gap: 16px; }
	.ai-stat-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
	.ai-stat { border: 1px solid rgba(127,127,127,.18); border-radius: 6px; padding: 10px 12px; background: rgba(127,127,127,.04); min-height: 66px; }
	.ai-stat-label { font-size: 11px; text-transform: uppercase; opacity: .72; margin-bottom: 6px; }
	.ai-stat-value { font-weight: 600; word-break: break-word; }
	.ai-pill { display: inline-flex; align-items: center; border-radius: 999px; padding: 4px 10px; font-size: 12px; font-weight: 600; background: rgba(127,127,127,.12); }
	.ai-pill-ok { background: rgba(31,139,76,.16); color: #1f7a45; }
	.ai-pill-bad { background: rgba(194,57,52,.16); color: #a8322d; }
	.ai-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
	.ai-inline-form { display: inline-flex; gap: 8px; align-items: center; margin: 0; }
	.ai-muted { opacity: .72; }
	.ai-danger { color: #a8322d; }
	.ai-table-wrap { overflow-x: auto; }
	.ai-transcripts { width: 100%; table-layout: fixed; }
	.ai-transcripts th, .ai-transcripts td { vertical-align: top; white-space: normal !important; overflow-wrap: anywhere; }
	.ai-transcripts th:nth-child(1) { width: 155px; }
	.ai-transcripts th:nth-child(2) { width: 65px; }
	.ai-transcripts th:nth-child(3) { width: 190px; }
	.ai-transcript-text { white-space: pre-wrap; line-height: 1.6; }
	.ai-transcripts details { margin-top: 8px; }
	.ai-transcripts summary { cursor: pointer; }
	.ai-transcript-version { margin: 10px 0; padding-left: 10px; border-left: 2px solid #ddd; }
	.ai-prompt { width: 100%; min-height: 430px; font-family: Consolas, monospace; font-size: 13px; line-height: 1.45; resize: vertical; }
	.ai-log { white-space: pre-wrap; max-height: 560px; overflow: auto; font-family: Consolas, monospace; font-size: 12px; line-height: 1.45; background: rgba(0,0,0,.04); border-radius: 6px; padding: 12px; }
	.ai-refresh-toggle { display: inline-flex; align-items: center; gap: 6px; margin-left: 8px; font-size: 12px; white-space: nowrap; }
	.ai-settings-table td:first-child { width: 220px; }
	.ai-campaign-layout { display: grid; grid-template-columns: minmax(280px, 360px) 1fr; gap: 16px; align-items: start; }
	.ai-campaign-list a { display: block; padding: 10px 12px; border-bottom: 1px solid rgba(0,0,0,.08); text-decoration: none; }
	.ai-campaign-list a.active { background: rgba(0,0,0,.06); font-weight: 600; }
	.ai-campaign-form-grid { display: grid; grid-template-columns: repeat(2, minmax(180px, 1fr)); gap: 10px 14px; }
	.ai-campaign-form-grid label { display: block; font-weight: 600; margin-bottom: 4px; }
	.ai-campaign-form-grid .wide { grid-column: 1 / -1; }
	.ai-actions-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
	.ai-textarea-small { width: 100%; min-height: 110px; font-family: inherit; resize: vertical; }
	@media (max-width: 980px) { .ai-grid, .ai-campaign-layout { grid-template-columns: 1fr; } .ai-stat-grid, .ai-campaign-form-grid { grid-template-columns: 1fr; } }
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
	const toggle = document.getElementById('ai_auto_refresh');
	const note = document.getElementById('ai_refresh_note');
	const prompt = document.querySelector('textarea[name="prompt"]');
	let dirty = false;
	let focused = false;
	if (prompt) {
		prompt.addEventListener('input', function () { dirty = true; });
		prompt.addEventListener('focus', function () { focused = true; });
		prompt.addEventListener('blur', function () { focused = false; });
	}
	if (toggle) {
		toggle.checked = localStorage.getItem('ai_call_control_auto_refresh') === '1';
		const label = function () { if (note) note.textContent = toggle.checked ? 'refreshing every 8s' : 'manual refresh'; };
		toggle.addEventListener('change', function () { localStorage.setItem('ai_call_control_auto_refresh', toggle.checked ? '1' : '0'); label(); });
		label();
		setInterval(function () { if (toggle.checked && !dirty && !focused) window.location.reload(); }, 8000);
	}
});
</script>

<?php
echo "<div class='action_bar' id='action_bar'>\n";
echo "	<div class='heading'><b>AI Call Control</b><div class='count'>".count($ai_call_rows)."</div></div>\n";
echo "	<div class='actions'>\n";
echo button::create(['type'=>'button','label'=>'Refresh','icon'=>'sync-alt','link'=>'ai_call_control.php?tab='.urlencode($tab)]);
echo "	<label class='ai-refresh-toggle'><input type='checkbox' id='ai_auto_refresh'> Auto</label><span class='ai-muted' id='ai_refresh_note'>manual refresh</span>\n";
echo "	</div><div style='clear: both;'></div>\n";
echo "</div>\n";

echo "<div class='ai-tabs'>\n";
foreach ($tabs as $item) {
	$label = ucwords(str_replace('_', ' ', $item));
	$class = $tab === $item ? " class='active'" : "";
	echo "<a".$class." href='?tab=".urlencode($item)."'>".ai_cc_escape($label)."</a>\n";
}
echo "</div>\n";

if (!empty($status['error'])) {
	echo "<div class='alert alert-warning'>".ai_cc_escape($status['error'])."</div>\n";
}

$active = ($service['ActiveState'] ?? '') === 'active';
$listening = !empty($sip_listener['listening']);
$quality = $events['quality'] ?? [];
$usage = $events['usage'] ?? [];

if ($tab === 'overview') {
?>
<div class="ai-grid">
	<div class="ai-stack">
		<div class="card"><div class="card-header"><strong>Service</strong></div><div class="card-body">
			<p><span class="ai-pill <?php echo $active ? 'ai-pill-ok' : 'ai-pill-bad'; ?>"><?php echo ai_cc_escape($service['ActiveState'] ?? 'unknown'); ?></span></p>
			<div class="ai-stat-grid">
				<div class="ai-stat"><div class="ai-stat-label">Vendor</div><div class="ai-stat-value"><?php echo ai_cc_escape($config['AI_VENDOR'] ?? ''); ?></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Model</div><div class="ai-stat-value"><?php echo ai_cc_escape(($config['AI_VENDOR'] ?? '') === 'grok' ? ($grok_runtime['model'] ?? '') : ($config['OPENAI_MODEL'] ?? $config['GEMINI_MODEL'] ?? '')); ?></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Voice</div><div class="ai-stat-value"><?php echo ai_cc_escape(($config['AI_VENDOR'] ?? '') === 'grok' ? ($grok_runtime['voice'] ?? '') : ($config['GEMINI_VOICE'] ?? $config['OPENAI_VOICE'] ?? '')); ?></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Speech</div><div class="ai-stat-value"><?php echo ai_cc_escape(($grok_runtime['speaking_speed'] ?? 1.0).'x'); ?><br><span class="ai-muted"><?php echo ai_cc_escape($grok_runtime['language_hint'] ?? 'auto'); ?></span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Knowledge</div><div class="ai-stat-value"><?php echo ai_cc_escape(count($grok_runtime['collection_ids'] ?? [])); ?> collections<br><span class="ai-muted"><?php echo ai_cc_escape(count($grok_runtime['keyterms'] ?? [])); ?> keyterms</span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Conversation Resume</div><div class="ai-stat-value"><?php echo !empty($grok_runtime['resumption_enabled']) ? 'enabled' : 'disabled'; ?><br><span class="ai-muted"><?php echo ai_cc_escape($grok_runtime['transcription_model'] ?? 'grok-transcribe'); ?></span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Observed AI Latency</div><div class="ai-stat-value"><?php echo ai_cc_escape(($quality['average_response_latency_ms'] ?? 0).' ms'); ?><br><span class="ai-muted"><?php echo ai_cc_escape($quality['response_count'] ?? 0); ?> responses</span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Estimated Usage Cost</div><div class="ai-stat-value">$<?php echo ai_cc_escape(number_format((float) ($usage['estimated_cost_usd'] ?? 0), 4)); ?><br><span class="ai-muted"><?php echo ai_cc_escape(round((float) ($usage['total_audio_seconds'] ?? 0), 1)); ?> audio seconds</span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">SIP Listener</div><div class="ai-stat-value"><?php echo ai_cc_escape($host.':'.$port); ?><br><span class="ai-pill <?php echo $listening ? 'ai-pill-ok' : 'ai-pill-bad'; ?>"><?php echo $listening ? 'listening' : 'not listening'; ?></span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Active AI Calls</div><div class="ai-stat-value"><?php echo ai_cc_escape(count($ai_call_rows)); ?><br><span class="ai-muted"><?php echo ai_cc_escape(count($ai_channels)); ?> AI legs</span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">FreeSWITCH Calls</div><div class="ai-stat-value"><?php echo ai_cc_escape(count($channels)); ?></div></div>
				<div class="ai-stat"><div class="ai-stat-label">Prompt</div><div class="ai-stat-value"><?php echo ai_cc_escape(ai_cc_bytes($prompt_meta['bytes'] ?? strlen($prompt_text))); ?><br><span class="ai-muted"><?php echo ai_cc_escape(ai_cc_datetime($prompt_meta['mtime'] ?? 0)); ?></span></div></div>
				<div class="ai-stat"><div class="ai-stat-label">PID</div><div class="ai-stat-value"><?php echo ai_cc_escape($service['MainPID'] ?? ''); ?></div></div>
			</div>
			<?php if ($can_manage) { ?>
				<br><div class="ai-actions">
				<?php foreach (['restart' => 'Restart', 'start' => 'Start', 'stop' => 'Stop'] as $action => $label) { ?>
					<form method="post" class="ai-inline-form" <?php echo $action === 'stop' ? "onsubmit=\"return confirm('Stop sip-to-ai now? Active AI calls will fail.');\"" : ""; ?>>
						<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
						<input type="hidden" name="tab" value="overview"><input type="hidden" name="action" value="<?php echo ai_cc_escape($action); ?>">
						<button type="submit" class="btn btn-default"><?php echo ai_cc_escape($label); ?></button>
					</form>
				<?php } ?>
				</div>
			<?php } ?>
		</div></div>
	</div>
	<div class="ai-stack">
		<div class="card"><div class="card-header"><strong>Active AI Calls</strong></div><div class="card-body ai-table-wrap">
			<?php if (!empty($channel_error)) echo "<p class='ai-muted'>".ai_cc_escape($channel_error)."</p>"; ?>
			<table class="list"><tr class="list-header"><th>Time</th><th>Caller</th><th>Destination</th><th>Codec</th><th>State</th><?php if ($can_hangup) echo "<th>&nbsp;</th>"; ?></tr>
			<?php if (count($ai_call_rows) === 0) { ?>
				<tr class="list-row"><td colspan="<?php echo $can_hangup ? '6' : '5'; ?>" class="ai-muted">No active AI calls right now.</td></tr>
			<?php } foreach ($ai_call_rows as $row) { ?>
				<tr class="list-row">
					<td><?php echo ai_cc_escape(ai_cc_elapsed($row['created_epoch'] ?? time())); ?></td>
					<td><?php echo ai_cc_escape(trim(($row['cid_name'] ?? '').' '.($row['cid_num'] ?? ''))); ?></td>
					<td><?php echo ai_cc_escape($row['dest'] ?? ''); ?></td>
					<td><?php echo ai_cc_escape(($row['read_codec'] ?? '').':'.($row['read_rate'] ?? '').' / '.($row['write_codec'] ?? '').':'.($row['write_rate'] ?? '')); ?></td>
					<td><?php echo ai_cc_escape($row['callstate'] ?? ($row['state'] ?? '')); ?></td>
					<?php if ($can_hangup) { ?><td class="button right"><form method="post" class="ai-inline-form" onsubmit="return confirm('Hangup this AI call?');"><input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>"><input type="hidden" name="tab" value="overview"><input type="hidden" name="action" value="hangup"><input type="hidden" name="uuid" value="<?php echo ai_cc_escape($row['uuid'] ?? ''); ?>"><button type="submit" class="btn btn-default">Hangup</button></form></td><?php } ?>
				</tr>
			<?php } ?>
			</table>
		</div></div>
	</div>
</div>
<?php
}
elseif ($tab === 'campaigns') {
	$editing_new = ($_GET['new'] ?? '') === '1' || $selected_campaign === null;
	$form_campaign = $editing_new ? [
		'campaign_uuid' => '',
		'campaign_name' => '',
		'campaign_status' => 'paused',
		'ai_route' => '102',
		'caller_id_name' => 'Tipsoi AI',
		'caller_id_number' => '09638017171',
		'max_concurrent' => 1,
		'max_attempts' => 2,
		'retry_delay_minutes' => 60,
		'call_timeout_seconds' => 90,
		'call_window_start' => '09:00',
		'call_window_end' => '18:00',
		'transfer_extension' => '101',
		'prompt_override' => "You are a concise Bengali-speaking sales voice agent for Tipsoi HRM. Explain only relevant benefits: biometric attendance, mobile attendance, leave, shift, payroll, visitor and field-force tracking. Qualify the lead, answer briefly, and try to book a demo or collect a callback time. Keep every reply under 7 seconds.",
		'notes' => '',
	] : $selected_campaign;
?>
<?php if (!$outreach_available) { ?>
	<div class="card"><div class="card-header"><strong>AI Lead Outreach</strong></div><div class="card-body">
		<p class="ai-danger">AI outreach tables are not installed yet.</p>
		<p class="ai-muted">Run the bundled schema file on the PBX database, then refresh this page.</p>
	</div></div>
<?php } else { ?>
<div class="ai-campaign-layout">
	<div class="ai-stack">
		<div class="card"><div class="card-header"><strong>Campaigns</strong></div><div class="card-body ai-campaign-list" style="padding:0;">
			<a class="<?php echo $editing_new ? 'active' : ''; ?>" href="?tab=campaigns&new=1">+ New outreach campaign</a>
			<?php foreach ($outreach_campaigns as $campaign) { ?>
				<a class="<?php echo (!$editing_new && $selected_campaign_uuid === $campaign['campaign_uuid']) ? 'active' : ''; ?>" href="?tab=campaigns&campaign_uuid=<?php echo ai_cc_escape($campaign['campaign_uuid']); ?>">
					<?php echo ai_cc_escape($campaign['campaign_name']); ?><br>
					<span class="ai-muted"><?php echo ai_cc_escape($campaign['campaign_status']); ?> - <?php echo ai_cc_escape($campaign['lead_count']); ?> leads - <?php echo ai_cc_escape($campaign['active_count']); ?> active</span>
				</a>
			<?php } ?>
		</div></div>
		<?php if ($selected_campaign) { ?>
		<div class="card"><div class="card-header"><strong>Lead Status</strong></div><div class="card-body">
			<?php foreach (['queued', 'calling', 'completed', 'no_answer', 'failed', 'dnc'] as $key) { ?>
				<p><span class="ai-pill"><?php echo ai_cc_escape($key); ?></span> <?php echo ai_cc_escape($selected_counts[$key] ?? 0); ?></p>
			<?php } ?>
			<p class="ai-muted">Worker: <?php echo ai_cc_escape($selected_campaign['last_worker_message'] ?? ''); ?><br><?php echo ai_cc_escape($selected_campaign['last_worker_at'] ?? ''); ?></p>
		</div></div>
		<?php } ?>
	</div>
	<div class="ai-stack">
		<div class="card"><div class="card-header"><strong><?php echo $editing_new ? 'Create Campaign' : 'Campaign Settings'; ?></strong></div><div class="card-body">
			<form method="post">
				<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
				<input type="hidden" name="tab" value="campaigns"><input type="hidden" name="action" value="campaign_save">
				<input type="hidden" name="campaign_uuid" value="<?php echo ai_cc_escape($form_campaign['campaign_uuid'] ?? ''); ?>">
				<div class="ai-campaign-form-grid">
					<div><label>Campaign Name</label><input class="formfld" name="campaign_name" value="<?php echo ai_cc_escape($form_campaign['campaign_name'] ?? ''); ?>"></div>
					<div><label>AI Route</label><input class="formfld" name="ai_route" value="<?php echo ai_cc_escape($form_campaign['ai_route'] ?? '102'); ?>"></div>
					<div><label>Caller ID Name</label><input class="formfld" name="caller_id_name" value="<?php echo ai_cc_escape($form_campaign['caller_id_name'] ?? 'Tipsoi AI'); ?>"></div>
					<div><label>Caller ID Number</label><input class="formfld" name="caller_id_number" value="<?php echo ai_cc_escape($form_campaign['caller_id_number'] ?? '09638017171'); ?>"></div>
					<div><label>Max Concurrent</label><input class="formfld" type="number" min="1" max="25" name="max_concurrent" value="<?php echo ai_cc_escape($form_campaign['max_concurrent'] ?? 1); ?>"></div>
					<div><label>Max Attempts</label><input class="formfld" type="number" min="1" max="10" name="max_attempts" value="<?php echo ai_cc_escape($form_campaign['max_attempts'] ?? 2); ?>"></div>
					<div><label>Retry Delay Minutes</label><input class="formfld" type="number" min="1" name="retry_delay_minutes" value="<?php echo ai_cc_escape($form_campaign['retry_delay_minutes'] ?? 60); ?>"></div>
					<div><label>Call Timeout Seconds</label><input class="formfld" type="number" min="20" max="900" name="call_timeout_seconds" value="<?php echo ai_cc_escape($form_campaign['call_timeout_seconds'] ?? 90); ?>"></div>
					<div><label>Window Start</label><input class="formfld" type="time" name="call_window_start" value="<?php echo ai_cc_escape($form_campaign['call_window_start'] ?? '09:00'); ?>"></div>
					<div><label>Window End</label><input class="formfld" type="time" name="call_window_end" value="<?php echo ai_cc_escape($form_campaign['call_window_end'] ?? '18:00'); ?>"></div>
					<div><label>Outbound Source / Follow-up Extension</label><input class="formfld" name="transfer_extension" value="<?php echo ai_cc_escape($form_campaign['transfer_extension'] ?? '101'); ?>"></div>
					<div><label>Status</label><div><span class="ai-pill"><?php echo ai_cc_escape($form_campaign['campaign_status'] ?? 'paused'); ?></span></div></div>
					<div class="wide"><label>Campaign AI Instructions</label><textarea class="formfld ai-textarea-small" name="prompt_override"><?php echo ai_cc_escape($form_campaign['prompt_override'] ?? ''); ?></textarea></div>
					<div class="wide"><label>Internal Notes</label><textarea class="formfld ai-textarea-small" name="notes"><?php echo ai_cc_escape($form_campaign['notes'] ?? ''); ?></textarea></div>
				</div>
				<br><button type="submit" class="btn btn-default"><?php echo $editing_new ? 'Create Campaign' : 'Save Campaign'; ?></button>
			</form>
			<?php if ($selected_campaign && $can_manage) { ?>
				<br><div class="ai-actions-row">
					<?php foreach (['running' => 'Start', 'paused' => 'Pause', 'stopped' => 'Stop'] as $status_value => $label) { ?>
					<form method="post" class="ai-inline-form">
						<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
						<input type="hidden" name="tab" value="campaigns"><input type="hidden" name="action" value="campaign_status">
						<input type="hidden" name="campaign_uuid" value="<?php echo ai_cc_escape($selected_campaign_uuid); ?>">
						<input type="hidden" name="campaign_status" value="<?php echo ai_cc_escape($status_value); ?>">
						<button type="submit" class="btn btn-default"><?php echo ai_cc_escape($label); ?></button>
					</form>
					<?php } ?>
					<form method="post" class="ai-inline-form" onsubmit="return confirm('Queue no-answer and failed leads for retry now? Running campaigns may start calling immediately.');">
						<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
						<input type="hidden" name="tab" value="campaigns"><input type="hidden" name="action" value="campaign_retry_now">
						<input type="hidden" name="campaign_uuid" value="<?php echo ai_cc_escape($selected_campaign_uuid); ?>">
						<button type="submit" class="btn btn-default">Retry No Answer Now</button>
					</form>
				</div>
			<?php } ?>
		</div></div>
		<?php if ($selected_campaign) { ?>
		<div class="card"><div class="card-header"><strong>Add Leads</strong></div><div class="card-body">
			<div class="ai-grid">
				<form method="post">
					<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
					<input type="hidden" name="tab" value="campaigns"><input type="hidden" name="action" value="lead_add"><input type="hidden" name="campaign_uuid" value="<?php echo ai_cc_escape($selected_campaign_uuid); ?>">
					<table>
						<tr><td class="vncellreq">Phone</td><td class="vtable"><input class="formfld" name="phone_number"></td></tr>
						<tr><td class="vncell">Name</td><td class="vtable"><input class="formfld" name="lead_name"></td></tr>
						<tr><td class="vncell">Company</td><td class="vtable"><input class="formfld" name="company"></td></tr>
						<tr><td class="vncell">Email</td><td class="vtable"><input class="formfld" name="email"></td></tr>
						<tr><td class="vncell">Notes</td><td class="vtable"><textarea class="formfld" name="lead_notes"></textarea></td></tr>
					</table>
					<button type="submit" class="btn btn-default">Add Lead</button>
				</form>
				<form method="post" enctype="multipart/form-data">
					<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
					<input type="hidden" name="tab" value="campaigns"><input type="hidden" name="action" value="lead_upload"><input type="hidden" name="campaign_uuid" value="<?php echo ai_cc_escape($selected_campaign_uuid); ?>">
					<p class="ai-muted">CSV columns supported: phone, name, company, email, notes. If no header exists, the first column is phone.</p>
					<input class="formfld" type="file" name="lead_file" accept=".csv,text/csv"><br><br>
					<button type="submit" class="btn btn-default">Upload CSV</button>
				</form>
			</div>
		</div></div>
		<div class="card"><div class="card-header"><strong>Leads</strong></div><div class="card-body ai-table-wrap">
			<table class="list"><tr class="list-header"><th>Status</th><th>Phone</th><th>Name</th><th>Company</th><th>Attempts</th><th>Last</th><th>&nbsp;</th></tr>
			<?php foreach ($selected_leads as $lead) { ?>
				<tr class="list-row">
					<td><?php echo ai_cc_escape($lead['lead_status']); ?></td>
					<td><?php echo ai_cc_escape($lead['phone_number']); ?></td>
					<td><?php echo ai_cc_escape($lead['lead_name']); ?></td>
					<td><?php echo ai_cc_escape($lead['company']); ?></td>
					<td><?php echo ai_cc_escape($lead['attempt_count']); ?></td>
					<td><?php echo ai_cc_escape($lead['last_disposition']); ?></td>
					<td class="button right">
						<form method="post" class="ai-inline-form">
							<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
							<input type="hidden" name="tab" value="campaigns"><input type="hidden" name="action" value="lead_status">
							<input type="hidden" name="campaign_uuid" value="<?php echo ai_cc_escape($selected_campaign_uuid); ?>">
							<input type="hidden" name="lead_uuid" value="<?php echo ai_cc_escape($lead['lead_uuid']); ?>">
							<select class="formfld" name="lead_status"><option value="queued">queued</option><option value="paused">paused</option><option value="dnc">dnc</option></select>
							<button type="submit" class="btn btn-default">Set</button>
						</form>
					</td>
				</tr>
			<?php } if (count($selected_leads) === 0) { ?><tr class="list-row"><td colspan="7" class="ai-muted">No leads yet.</td></tr><?php } ?>
			</table>
		</div></div>
		<div class="card"><div class="card-header"><strong>Recent Attempts</strong></div><div class="card-body ai-table-wrap">
			<table class="list"><tr class="list-header"><th>Started</th><th>Status</th><th>Phone</th><th>Lead</th><th>Billsec</th><th>Hangup</th><th>Response</th></tr>
			<?php foreach ($selected_attempts as $attempt) { ?>
				<tr class="list-row">
					<td><?php echo ai_cc_escape($attempt['started_at']); ?></td>
					<td><?php echo ai_cc_escape($attempt['attempt_status']); ?></td>
					<td><?php echo ai_cc_escape($attempt['phone_number']); ?></td>
					<td><?php echo ai_cc_escape($attempt['lead_name']); ?></td>
					<td><?php echo ai_cc_escape($attempt['billsec']); ?></td>
					<td><?php echo ai_cc_escape($attempt['hangup_cause']); ?></td>
					<td><?php echo ai_cc_escape(substr((string) $attempt['originate_response'], 0, 140)); ?></td>
				</tr>
			<?php } if (count($selected_attempts) === 0) { ?><tr class="list-row"><td colspan="7" class="ai-muted">No call attempts yet.</td></tr><?php } ?>
			</table>
		</div></div>
		<?php } ?>
	</div>
</div>
<?php } ?>
<?php
}
elseif ($tab === 'settings') {
$active_vendor = strtolower((string) ($config['AI_VENDOR'] ?? ''));
$active_model = $active_vendor === 'grok' ? ($grok_runtime['model'] ?? '') : ($config['OPENAI_MODEL'] ?? $config['GEMINI_MODEL'] ?? '');
$active_voice = $active_vendor === 'grok' ? ($grok_runtime['voice'] ?? '') : ($config['OPENAI_VOICE'] ?? $config['GEMINI_VOICE'] ?? '');
$grok_replacement_lines = [];
foreach (($grok_runtime['pronunciation_replacements'] ?? []) as $phrase => $spoken) {
	$grok_replacement_lines[] = $phrase.' => '.$spoken;
}
?>
<div class="card"><div class="card-header"><strong>Active call AI</strong> <span class="ai-pill ai-pill-ok">new calls</span></div><div class="card-body">
	<p>Provider: <strong><?php echo ai_cc_escape($active_vendor ?: 'Unknown'); ?></strong> &nbsp; Model: <strong><?php echo ai_cc_escape($active_model ?: 'Not configured'); ?></strong> &nbsp; Voice: <strong><?php echo ai_cc_escape($active_voice ?: 'Default'); ?></strong></p>
	<?php if ($active_vendor === 'openai') { ?><p class="ai-muted">OpenAI uses its settings below. The Grok model and xAI Collection IDs are saved for Grok only and do not control OpenAI calls.</p><?php } ?>
</div></div>
<br>
<div class="card"><div class="card-header"><strong><?php echo $active_vendor === 'grok' ? 'Live Grok Speech' : 'Saved Grok settings'; ?></strong> <span class="ai-pill <?php echo $active_vendor === 'grok' ? 'ai-pill-ok' : ''; ?>"><?php echo $active_vendor === 'grok' ? 'active for new calls' : 'inactive'; ?></span></div><div class="card-body">
	<p class="ai-muted"><?php if ($active_vendor === 'grok') { ?>These values are loaded for every new Grok call from <?php echo ai_cc_escape($grok_runtime_path); ?>.<?php } else { ?>These Grok values are saved in <?php echo ai_cc_escape($grok_runtime_path); ?> and apply only when AI Vendor is set to Grok.<?php } ?> Saving them does not restart the service or interrupt an active call.</p>
	<form method="post">
		<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
		<input type="hidden" name="tab" value="settings"><input type="hidden" name="action" value="save_grok_runtime">
		<div class="ai-grid">
			<div class="ai-stack">
				<div class="card"><div class="card-header"><strong>Voice & Recognition</strong></div><div class="card-body"><table class="ai-settings-table">
					<tr><td class="vncellreq">Grok Model</td><td class="vtable"><input class="formfld" name="grok[model]" value="<?php echo ai_cc_escape($grok_runtime['model'] ?? ''); ?>"></td></tr>
					<tr><td class="vncellreq">Voice</td><td class="vtable"><input class="formfld" name="grok[voice]" value="<?php echo ai_cc_escape($grok_runtime['voice'] ?? ''); ?>"></td></tr>
					<tr><td class="vncellreq">Language Hint</td><td class="vtable"><input class="formfld" name="grok[language_hint]" value="<?php echo ai_cc_escape($grok_runtime['language_hint'] ?? 'bn'); ?>" placeholder="bn"></td></tr>
					<tr><td class="vncellreq">Transcription Model</td><td class="vtable"><input class="formfld" name="grok[transcription_model]" value="<?php echo ai_cc_escape($grok_runtime['transcription_model'] ?? 'grok-transcribe'); ?>"></td></tr>
					<tr><td class="vncellreq">Speaking Speed</td><td class="vtable"><input class="formfld" type="number" min="0.7" max="1.5" step="0.1" name="grok[speaking_speed]" value="<?php echo ai_cc_escape($grok_runtime['speaking_speed'] ?? 1.2); ?>"><br><span class="ai-muted">0.7x-1.5x; current target is 1.2x</span></td></tr>
					<tr><td class="vncell">Conversation Resume</td><td class="vtable"><label><input type="checkbox" name="grok[resumption_enabled]" value="1" <?php echo !empty($grok_runtime['resumption_enabled']) ? 'checked' : ''; ?>> Resume the same xAI conversation after a WebSocket reconnect</label></td></tr>
					<tr><td class="vncell">Keyterms</td><td class="vtable"><textarea class="formfld ai-textarea-small" rows="8" name="grok[keyterms]" placeholder="One term per line"><?php echo ai_cc_escape(implode("\n", $grok_runtime['keyterms'] ?? [])); ?></textarea><br><span class="ai-muted">Up to 100 terms, 50 characters each</span></td></tr>
					<tr><td class="vncell">Pronunciation</td><td class="vtable"><textarea class="formfld ai-textarea-small" rows="4" name="grok[pronunciation_replacements]" placeholder="Tipsoi => টিপসই"><?php echo ai_cc_escape(implode("\n", $grok_replacement_lines)); ?></textarea><br><span class="ai-muted">One rule per line: phrase =&gt; spoken text</span></td></tr>
				</table></div></div>
			</div>
			<div class="ai-stack">
				<div class="card"><div class="card-header"><strong>Turn Detection & Knowledge</strong></div><div class="card-body"><table class="ai-settings-table">
					<tr><td class="vncellreq">VAD Threshold</td><td class="vtable"><input class="formfld" type="number" min="0.1" max="0.9" step="0.05" name="grok[vad_threshold]" value="<?php echo ai_cc_escape($grok_runtime['vad_threshold'] ?? 0.85); ?>"></td></tr>
					<tr><td class="vncellreq">Prefix Padding ms</td><td class="vtable"><input class="formfld" type="number" min="0" max="10000" name="grok[prefix_padding_ms]" value="<?php echo ai_cc_escape($grok_runtime['prefix_padding_ms'] ?? 333); ?>"></td></tr>
					<tr><td class="vncellreq">Silence Duration ms</td><td class="vtable"><input class="formfld" type="number" min="0" max="10000" name="grok[silence_duration_ms]" value="<?php echo ai_cc_escape($grok_runtime['silence_duration_ms'] ?? 700); ?>"></td></tr>
					<tr><td class="vncell">Follow-up After Silence ms</td><td class="vtable"><input class="formfld" type="number" min="0" max="600000" step="1000" name="grok[idle_timeout_ms]" value="<?php echo ai_cc_escape($grok_runtime['idle_timeout_ms'] ?? 0); ?>"><br><span class="ai-muted">5000 = five seconds; 0 disables follow-up</span></td></tr>
					<tr><td class="vncell">Collection IDs</td><td class="vtable"><textarea class="formfld ai-textarea-small" rows="5" name="grok[collection_ids]" placeholder="One xAI collection ID per line"><?php echo ai_cc_escape(implode("\n", $grok_runtime['collection_ids'] ?? [])); ?></textarea></td></tr>
					<tr><td class="vncellreq">File Search Results</td><td class="vtable"><input class="formfld" type="number" min="1" max="50" name="grok[file_search_max_results]" value="<?php echo ai_cc_escape($grok_runtime['file_search_max_results'] ?? 10); ?>"></td></tr>
					<tr><td class="vncellreq">Audio Estimate $/min</td><td class="vtable"><input class="formfld" type="number" min="0" max="100" step="0.001" name="grok[audio_price_per_minute]" value="<?php echo ai_cc_escape($grok_runtime['audio_price_per_minute'] ?? 0.08); ?>"></td></tr>
					<tr><td class="vncellreq">Text Estimate $/event</td><td class="vtable"><input class="formfld" type="number" min="0" max="10" step="0.0001" name="grok[text_price_per_event]" value="<?php echo ai_cc_escape($grok_runtime['text_price_per_event'] ?? 0.004); ?>"><br><span class="ai-muted">Dashboard estimate only; update these rates when your xAI pricing changes.</span></td></tr>
					<tr><td class="vncell">Telephony Audio</td><td class="vtable"><strong>PCMU / 8000 Hz / 20 ms</strong><br><span class="ai-muted">Fixed for SIP compatibility</span></td></tr>
				</table></div></div>
			</div>
		</div>
		<?php if ($can_manage) { ?><br><button type="submit" class="btn btn-default">Save Live Grok Settings</button><?php } ?>
	</form>
</div></div>
<br>
<form method="post">
	<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
	<input type="hidden" name="tab" value="settings"><input type="hidden" name="action" value="save_settings">
	<div class="ai-grid">
		<div class="ai-stack">
			<div class="card"><div class="card-header"><strong>Core</strong></div><div class="card-body"><table class="ai-settings-table">
				<?php ai_cc_select('AI Vendor', 'AI_VENDOR', $config, ['grok' => 'Grok', 'openai' => 'OpenAI', 'deepgram' => 'Deepgram', 'gemini' => 'Gemini']); ?>
				<?php ai_cc_input('Prompt File', 'AGENT_PROMPT_FILE', $config); ?>
				<?php ai_cc_select('Log Level', 'LOG_LEVEL', $config, ['DEBUG' => 'DEBUG', 'INFO' => 'INFO', 'WARNING' => 'WARNING', 'ERROR' => 'ERROR', 'CRITICAL' => 'CRITICAL']); ?>
				<?php ai_cc_select('Log Format', 'LOG_FORMAT', $config, ['text' => 'text', 'json' => 'json']); ?>
			</table></div></div>
			<div class="card"><div class="card-header"><strong>Grok</strong></div><div class="card-body"><table class="ai-settings-table">
				<?php ai_cc_secret('xAI API Key', 'XAI_API_KEY', $secrets); ?>
				<?php ai_cc_input('Grok WS Endpoint', 'GROK_WS_ENDPOINT', $config); ?>
				<tr><td class="vncell">Live Speech</td><td class="vtable"><span class="ai-muted">Model, voice, speed, recognition, VAD and knowledge are managed above.</span></td></tr>
			</table></div></div>
			<div class="card"><div class="card-header"><strong>OpenAI</strong></div><div class="card-body"><table class="ai-settings-table">
				<?php ai_cc_secret('OpenAI API Key', 'OPENAI_API_KEY', $secrets); ?>
				<?php ai_cc_input('OpenAI Model', 'OPENAI_MODEL', $config); ?>
				<?php ai_cc_input('OpenAI Voice', 'OPENAI_VOICE', $config); ?>
				<?php ai_cc_input('OpenAI WS Endpoint', 'OPENAI_WS_ENDPOINT', $config); ?>
				<?php ai_cc_input('OpenAI Project', 'OPENAI_PROJECT', $config); ?>
				<?php ai_cc_input('OpenAI Organization', 'OPENAI_ORGANIZATION', $config); ?>
			</table></div></div>
		</div>
		<div class="ai-stack">
			<div class="card"><div class="card-header"><strong>Deepgram</strong></div><div class="card-body"><table class="ai-settings-table">
				<?php ai_cc_secret('Deepgram API Key', 'DEEPGRAM_API_KEY', $secrets); ?>
				<?php ai_cc_input('Listen Model', 'DEEPGRAM_LISTEN_MODEL', $config); ?>
				<?php ai_cc_input('Speak Model', 'DEEPGRAM_SPEAK_MODEL', $config); ?>
				<?php ai_cc_input('LLM Model', 'DEEPGRAM_LLM_MODEL', $config); ?>
			</table></div></div>
			<div class="card"><div class="card-header"><strong>Gemini</strong></div><div class="card-body"><table class="ai-settings-table">
				<?php ai_cc_secret('Gemini API Key', 'GEMINI_API_KEY', $secrets); ?>
				<?php ai_cc_input('Gemini Model', 'GEMINI_MODEL', $config); ?>
				<?php ai_cc_input('Gemini Voice', 'GEMINI_VOICE', $config); ?>
			</table></div></div>
			<div class="card"><div class="card-header"><strong>SIP, Buffers, Reconnect</strong></div><div class="card-body"><table class="ai-settings-table">
				<?php ai_cc_input('SIP Domain', 'SIP_DOMAIN', $config); ?>
				<?php ai_cc_select('SIP Transport', 'SIP_TRANSPORT_TYPE', $config, ['udp' => 'udp', 'tcp' => 'tcp']); ?>
				<?php ai_cc_input('SIP Port', 'SIP_PORT', $config, 'number'); ?>
				<?php ai_cc_input('Uplink Buffer Frames', 'UPLINK_BUF_FRAMES', $config, 'number'); ?>
				<?php ai_cc_input('Downlink Buffer Frames', 'DOWNLINK_BUF_FRAMES', $config, 'number'); ?>
				<?php ai_cc_input('Health Check Seconds', 'HEALTH_CHECK_INTERVAL_SEC', $config, 'number'); ?>
				<?php ai_cc_input('Reconnect Delay Seconds', 'RECONNECT_DELAY_SEC', $config, 'number'); ?>
				<?php ai_cc_input('Max Reconnect Attempts', 'MAX_RECONNECT_ATTEMPTS', $config, 'number'); ?>
				<?php ai_cc_input('AI Connect Timeout Seconds', 'AI_CONNECTION_TIMEOUT_SEC', $config, 'number'); ?>
			</table></div></div>
		</div>
	</div>
	<br>
	<label><input type="checkbox" name="restart_after_save" value="1" checked> Restart sip-to-ai after save</label>
	<br><br>
	<button type="submit" class="btn btn-default">Save Settings</button>
</form>
<?php if ($can_manage && count($env_backups) > 0) { ?>
	<br><div class="card"><div class="card-header"><strong>Environment Backup</strong></div><div class="card-body">
	<form method="post" class="ai-inline-form" onsubmit="return confirm('Restore this environment backup?');">
		<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
		<input type="hidden" name="tab" value="settings"><input type="hidden" name="action" value="restore_env">
		<select class="formfld" name="backup">
			<?php foreach ($env_backups as $backup) { ?><option value="<?php echo ai_cc_escape($backup['name']); ?>"><?php echo ai_cc_escape($backup['name'].' - '.ai_cc_datetime($backup['mtime']).' - '.ai_cc_bytes($backup['bytes'])); ?></option><?php } ?>
		</select>
		<label><input type="checkbox" name="restart_after_restore" value="1" checked> Restart</label>
		<button type="submit" class="btn btn-default">Restore Env Backup</button>
	</form>
	</div></div>
<?php } ?>
<?php
}
elseif ($tab === 'routes') {
?>
<div class="ai-grid">
	<div class="card"><div class="card-header"><strong>AI Routes</strong></div><div class="card-body ai-table-wrap">
		<table class="list"><tr class="list-header"><th>Name</th><th>Context</th><th>Enabled</th><th>Details</th><?php if ($can_manage) echo "<th>&nbsp;</th>"; ?></tr>
		<?php foreach ($route_groups as $route) { ?>
			<tr class="list-row">
				<td><?php echo ai_cc_escape($route['name']); ?></td><td><?php echo ai_cc_escape($route['context']); ?></td><td><?php echo !empty($route['enabled']) ? 'true' : 'false'; ?></td>
				<td><?php foreach ($route['details'] as $detail) echo ai_cc_escape(($detail['dialplan_detail_tag'] ?? '').' '.($detail['dialplan_detail_type'] ?? '').' '.$detail['dialplan_detail_data'])."<br>"; ?></td>
				<?php if ($can_manage) { ?><td class="button right"><form method="post" class="ai-inline-form"><input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>"><input type="hidden" name="tab" value="routes"><input type="hidden" name="action" value="route_toggle"><input type="hidden" name="dialplan_uuid" value="<?php echo ai_cc_escape($route['uuid']); ?>"><input type="hidden" name="enabled" value="<?php echo !empty($route['enabled']) ? '0' : '1'; ?>"><button type="submit" class="btn btn-default"><?php echo !empty($route['enabled']) ? 'Disable' : 'Enable'; ?></button></form></td><?php } ?>
			</tr>
		<?php } if (count($route_groups) === 0) { ?><tr class="list-row"><td colspan="<?php echo $can_manage ? '5' : '4'; ?>" class="ai-muted">No AI routes found.</td></tr><?php } ?>
		</table>
	</div></div>
	<?php if ($can_manage) { ?>
	<div class="ai-stack">
		<div class="card"><div class="card-header"><strong>Create AI Route</strong></div><div class="card-body">
			<form method="post">
				<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
				<input type="hidden" name="tab" value="routes"><input type="hidden" name="action" value="route_add">
				<table>
					<tr><td class="vncellreq">Type</td><td class="vtable"><select class="formfld" name="route_type"><option value="extension">Extension to AI</option><option value="inbound">Inbound DID to AI</option></select></td></tr>
					<tr><td class="vncellreq">Number</td><td class="vtable"><input class="formfld" name="route_number" placeholder="102 or 09638017171"></td></tr>
					<tr><td class="vncell">Inbound Target Extension</td><td class="vtable"><input class="formfld" name="route_target" value="102"></td></tr>
				</table><br><button type="submit" class="btn btn-default">Create Route</button>
			</form>
		</div></div>
		<div class="card"><div class="card-header"><strong>Test Call</strong></div><div class="card-body">
			<form method="post">
				<input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>">
				<input type="hidden" name="tab" value="routes"><input type="hidden" name="action" value="originate_test">
				<table>
					<tr><td class="vncellreq">Your Extension</td><td class="vtable"><input class="formfld" name="agent_extension" placeholder="101"></td></tr>
					<tr><td class="vncellreq">AI Route</td><td class="vtable"><input class="formfld" name="ai_route" value="102"></td></tr>
				</table><br><button type="submit" class="btn btn-default">Originate Test Call</button>
			</form>
		</div></div>
	</div>
	<?php } ?>
</div>
<?php
}
elseif ($tab === 'quality') {
?>
<div class="ai-stack">
	<div class="card"><div class="card-header"><strong>Call Quality Summary</strong></div><div class="card-body"><div class="ai-stat-grid">
		<?php foreach (['incoming_invites' => 'Invites', 'calls_removed' => 'Calls Removed', 'rtp_stops' => 'RTP Stops', 'audio_chunks' => 'Audio Chunk Events', 'barge_ins' => 'Barge-ins', 'response_count' => 'AI Responses', 'average_response_latency_ms' => 'Average AI Latency ms', 'tool_calls' => 'Tool Calls', 'tool_results' => 'Tool Results', 'sessions' => 'Conversations', 'resumed_sessions' => 'Resumes', 'warnings' => 'Warnings', 'errors' => 'Errors', 'last_active_count' => 'Last Active Count'] as $key => $label) { ?>
			<div class="ai-stat"><div class="ai-stat-label"><?php echo ai_cc_escape($label); ?></div><div class="ai-stat-value"><?php echo ai_cc_escape($quality[$key] ?? '0'); ?></div></div>
		<?php } ?>
	</div></div></div>
	<div class="card"><div class="card-header"><strong>Observed Usage & Cost Estimate</strong></div><div class="card-body"><div class="ai-stat-grid">
		<?php foreach (['input_audio_seconds' => 'Input Audio Seconds', 'output_audio_seconds' => 'Output Audio Seconds', 'text_events' => 'Text Events', 'estimated_cost_usd' => 'Estimated Cost USD'] as $key => $label) { ?>
			<div class="ai-stat"><div class="ai-stat-label"><?php echo ai_cc_escape($label); ?></div><div class="ai-stat-value"><?php echo ai_cc_escape($usage[$key] ?? '0'); ?></div></div>
		<?php } ?>
	</div><p class="ai-muted">Computed from completed-call usage summaries in the current journal window. It is an estimate, not an xAI invoice.</p></div></div>
	<div class="card"><div class="card-header"><strong>Recent Quality Events</strong></div><div class="card-body ai-table-wrap"><table class="list"><tr class="list-header"><th>Time</th><th>Type</th><th>Frames/Chunks</th><th>Bytes / Latency</th></tr>
		<?php foreach (($events['events'] ?? []) as $event) { ?><tr class="list-row"><td><?php echo ai_cc_escape($event['time'] ?? ''); ?></td><td><?php echo ai_cc_escape($event['type'] ?? ''); ?></td><td><?php echo ai_cc_escape(trim(($event['frames_received'] ?? '').' / '.($event['frames_sent'] ?? '').' '.($event['chunks'] ?? ''))); ?></td><td><?php echo ai_cc_escape(trim(($event['pcm16_bytes'] ?? '').' '.($event['ulaw_bytes'] ?? '').' '.(isset($event['latency_ms']) ? $event['latency_ms'].' ms' : ''))); ?></td></tr><?php } ?>
	</table></div></div>
	<div class="card"><div class="card-header"><strong>Recent xAI Conversations</strong></div><div class="card-body ai-table-wrap"><table class="list"><tr class="list-header"><th>Time</th><th>Conversation</th><th>Requested Model</th><th>Actual Model</th><th>Resumed</th></tr>
		<?php foreach (($events['sessions'] ?? []) as $session) { ?><tr class="list-row"><td><?php echo ai_cc_escape($session['time'] ?? ''); ?></td><td><?php echo ai_cc_escape($session['conversation_id'] ?? ''); ?></td><td><?php echo ai_cc_escape($session['requested_model'] ?? ''); ?></td><td><?php echo ai_cc_escape($session['actual_model'] ?? ''); ?></td><td><?php echo !empty($session['resumed']) ? 'yes' : 'no'; ?></td></tr><?php } ?>
	</table></div></div>
	<div class="card"><div class="card-header"><strong>Recent Tool Activity</strong></div><div class="card-body ai-table-wrap"><table class="list"><tr class="list-header"><th>Time</th><th>Type</th><th>Tool</th><th>Call ID</th><th>Conversation</th><th>OK</th></tr>
		<?php foreach (($events['tools'] ?? []) as $tool) { ?><tr class="list-row"><td><?php echo ai_cc_escape($tool['time'] ?? ''); ?></td><td><?php echo ai_cc_escape($tool['type'] ?? ''); ?></td><td><?php echo ai_cc_escape($tool['name'] ?? ''); ?></td><td><?php echo ai_cc_escape($tool['call_id'] ?? ''); ?></td><td><?php echo ai_cc_escape($tool['conversation_id'] ?? ''); ?></td><td><?php echo ($tool['ok'] ?? null) === null ? '' : (!empty($tool['ok']) ? 'yes' : 'no'); ?></td></tr><?php } ?>
	</table></div></div>
	<div class="card"><div class="card-header"><strong>Recent SIP-to-AI Calls</strong></div><div class="card-body ai-table-wrap"><table class="list"><tr class="list-header"><th>Call ID</th><th>From</th><th>Started</th><th>Ended</th></tr>
		<?php foreach (($events['calls'] ?? []) as $call) { ?><tr class="list-row"><td><?php echo ai_cc_escape($call['call_id'] ?? ''); ?></td><td><?php echo ai_cc_escape($call['from_uri'] ?? ''); ?></td><td><?php echo ai_cc_escape($call['started_at'] ?? ''); ?></td><td><?php echo ai_cc_escape($call['ended_at'] ?? ''); ?></td></tr><?php } ?>
	</table></div></div>
</div>
<?php
}
elseif ($tab === 'transcripts') {
$transcript_rows = $events['transcript_segments'] ?? $events['transcripts'] ?? [];
?>
<div class="card"><div class="card-header"><strong>Recent Transcripts</strong></div><div class="card-body ai-table-wrap">
	<p class="ai-muted">Showing the latest text from similar consecutive updates. Expand earlier versions to see the original entries. Text may still be revised.</p>
	<table class="list ai-transcripts"><tr class="list-header"><th>Updated</th><th>Role</th><th>Conversation</th><th>Text</th></tr>
	<?php foreach ($transcript_rows as $item) { $versions = $item['versions'] ?? []; ?>
	<tr class="list-row"><td><?php echo ai_cc_escape(str_replace('T', ' ', $item['time'] ?? '')); ?></td><td><?php echo ai_cc_escape($item['role'] ?? ''); ?></td><td><?php echo ai_cc_escape($item['conversation_id'] ?? ''); ?></td><td>
		<div class="ai-transcript-text"><?php echo ai_cc_escape($item['text'] ?? ''); ?></div>
		<?php if (count($versions) > 1) { ?><details><summary class="ai-muted"><?php echo count($versions) - 1; ?> earlier versions</summary>
		<?php foreach (array_slice($versions, 0, -1) as $version) { ?><div class="ai-transcript-version"><small class="ai-muted"><?php echo ai_cc_escape(str_replace('T', ' ', $version['time'] ?? '')); ?></small><div class="ai-transcript-text"><?php echo ai_cc_escape($version['text'] ?? ''); ?></div></div><?php } ?>
		</details><?php } ?>
	</td></tr><?php } ?>
	<?php if (count($transcript_rows) === 0) { ?><tr class="list-row"><td colspan="4" class="ai-muted">No recent transcripts found in the service logs.</td></tr><?php } ?>
	</table>
</div></div>
<?php
}
elseif ($tab === 'prompt') {
?>
<div class="card"><div class="card-header"><strong>Agent Prompt</strong></div><div class="card-body">
	<p class="ai-muted"><?php echo ai_cc_escape($prompt_path); ?></p>
	<form method="post"><input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>"><input type="hidden" name="tab" value="prompt"><input type="hidden" name="action" value="save_prompt">
		<textarea class="formfld ai-prompt" name="prompt" <?php echo $can_manage ? '' : 'readonly'; ?>><?php echo ai_cc_escape($prompt_text); ?></textarea>
		<?php if ($can_manage) { ?><br><br><button type="submit" class="btn btn-default">Save Prompt</button><?php } ?>
	</form>
	<?php if ($can_manage && count($prompt_backups) > 0) { ?><br><form method="post" class="ai-inline-form" onsubmit="return confirm('Restore this prompt backup? Current prompt will be backed up first.');"><input type="hidden" name="<?php echo ai_cc_escape($token['name']); ?>" value="<?php echo ai_cc_escape($token['hash']); ?>"><input type="hidden" name="tab" value="prompt"><input type="hidden" name="action" value="restore_prompt"><select class="formfld" name="backup"><?php foreach ($prompt_backups as $backup) { ?><option value="<?php echo ai_cc_escape($backup['name']); ?>"><?php echo ai_cc_escape($backup['name'].' - '.ai_cc_datetime($backup['mtime']).' - '.ai_cc_bytes($backup['bytes'])); ?></option><?php } ?></select><button type="submit" class="btn btn-default">Restore Backup</button></form><?php } ?>
</div></div>
<?php
}
else {
?>
<div class="card"><div class="card-header"><strong>Recent AI Logs</strong></div><div class="card-body"><div class="ai-log"><?php echo ai_cc_escape($log_text); ?></div></div></div>
<?php
}

require_once dirname(__DIR__, 2) . "/resources/footer.php";
?>
