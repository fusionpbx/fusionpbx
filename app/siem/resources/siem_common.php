<?php

	function siem_can_view() {
		return permission_exists('siem_view') || if_group('superadmin');
	}

	function siem_can_edit() {
		return permission_exists('siem_edit') || if_group('superadmin');
	}

	function siem_deny() {
		echo "access denied";
		exit;
	}

	function siem_valid_name($value) {
		return is_string($value) && preg_match('/^[a-z0-9._-]{1,32}$/', $value) === 1;
	}

	function siem_valid_user($value) {
		return is_string($value) && preg_match('/^[A-Za-z0-9._@+-]{1,128}$/', $value) === 1;
	}

	function siem_valid_host($value) {
		if (!is_string($value) || preg_match('/^[A-Za-z0-9.-]{1,253}$/', $value) !== 1) {
			return false;
		}
		if ($value[0] === '.' || str_ends_with($value, '.') || str_contains($value, '..')) {
			return false;
		}
		if ($value[0] === '-' || str_ends_with($value, '-')) {
			return false;
		}
		if (filter_var($value, FILTER_VALIDATE_IP)) {
			return true;
		}
		return $value === 'localhost' || str_contains($value, '.');
	}

	function siem_host_label($host) {
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			$public = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
			return $public ? 'external' : 'private';
		}
		return 'external name';
	}

	function siem_valid_port($value) {
		if (!is_string($value) && !is_int($value)) {
			return false;
		}
		if (is_string($value) && preg_match('/^[0-9]{1,5}$/', $value) !== 1) {
			return false;
		}
		$port = (int) $value;
		return $port >= 1 && $port <= 65535;
	}

	function siem_skip_apps($value) {
		if (!is_string($value)) {
			return null;
		}
		$skip = [];
		foreach (explode(',', $value) as $part) {
			$part = trim($part);
			if ($part === '') {
				continue;
			}
			if (preg_match('/^[a-z0-9_]{1,64}$/', $part) !== 1) {
				return null;
			}
			if (!in_array($part, $skip, true)) {
				$skip[] = $part;
			}
			if (count($skip) > 400) {
				return null;
			}
		}
		return implode(',', $skip);
	}

	function siem_is_phone_template($directory) {
		$path = $directory.'/app_config.php';
		if (!is_file($path)) {
			return false;
		}
		$handle = fopen($path, 'rb');
		if ($handle === false) {
			return false;
		}
		$head = fread($handle, 2048);
		fclose($handle);
		return is_string($head) && preg_match("/\\['category'\\]\\s*=\\s*['\"]Vendor['\"]/", $head) === 1;
	}

	function siem_app_groups() {
		$apps = [];
		$provisioning = [];
		$root = dirname(__DIR__, 3);
		foreach (['app', 'core'] as $side) {
			$dir = $root.'/'.$side;
			if (!is_dir($dir)) {
				continue;
			}
			$entries = scandir($dir);
			if (!is_array($entries)) {
				continue;
			}
			foreach ($entries as $entry) {
				if (preg_match('/^[a-z0-9_]{1,64}$/', $entry) !== 1 || !is_dir($dir.'/'.$entry)) {
					continue;
				}
				if ($side === 'app' && siem_is_phone_template($dir.'/'.$entry)) {
					$provisioning[$entry] = true;
				} else {
					$apps[$entry] = true;
				}
			}
		}
		$app_list = array_keys($apps);
		$provisioning_list = array_keys($provisioning);
		sort($app_list);
		sort($provisioning_list);
		return ['apps' => $app_list, 'provisioning' => $provisioning_list];
	}

	function siem_skip_from_checks($posted, $catalog, $provisioning, $include_provisioning) {
		if (!is_array($catalog) || !is_array($provisioning)) {
			return null;
		}
		$universe = array_values(array_unique(array_merge($catalog, $provisioning)));
		if (count($universe) === 0 || count($universe) > 400) {
			return null;
		}
		if (!is_array($posted)) {
			$posted = [];
		}
		$include = [];
		foreach ($posted as $name) {
			if (is_string($name) && in_array($name, $catalog, true)) {
				$include[$name] = true;
			}
		}
		if ($include_provisioning) {
			foreach ($provisioning as $name) {
				$include[$name] = true;
			}
		}
		$skip = [];
		foreach ($universe as $name) {
			if (!isset($include[$name])) {
				$skip[] = $name;
			}
		}
		return implode(',', $skip);
	}

	function siem_account_catalog($saved) {
		global $database;
		$names = [];
		$rows = $database->select(
			"select distinct username from v_users where username ~ '^[A-Za-z0-9._@+-]{1,128}$' order by username",
			null,
			'all'
		);
		if (is_array($rows)) {
			foreach ($rows as $row) {
				$username = $row['username'] ?? '';
				if (siem_valid_user($username)) {
					$names[$username] = true;
				}
				if (count($names) >= 500) {
					break;
				}
			}
		}
		if (is_string($saved)) {
			foreach (explode(',', $saved) as $part) {
				$part = trim($part);
				if (siem_valid_user($part)) {
					$names[$part] = true;
				}
			}
		}
		$list = array_keys($names);
		sort($list);
		return $list;
	}

	function siem_accounts_from_checks($posted, $catalog) {
		if (!is_array($catalog) || count($catalog) > 500) {
			return null;
		}
		if (!is_array($posted)) {
			$posted = [];
		}
		$chosen = [];
		foreach ($posted as $name) {
			if (is_string($name) && in_array($name, $catalog, true)) {
				$chosen[$name] = true;
			}
		}
		$list = array_keys($chosen);
		sort($list);
		if (count($list) > 500) {
			return null;
		}
		return implode(',', $list);
	}

	function siem_bool($value) {
		return $value === 'true' || $value === 'on' || $value === '1';
	}

	function siem_is_true($value) {
		return $value === true || $value === 't' || $value === 'true' || $value === 1 || $value === '1';
	}

	function siem_range($value, $min, $max, $fallback) {
		if (is_string($value) && preg_match('/^[0-9]{1,6}$/', $value) === 1) {
			$number = (int) $value;
			if ($number >= $min && $number <= $max) {
				return $number;
			}
		}
		return $fallback;
	}

	function siem_queue($kind, $log_name, $detail, $username = null, $source_ip = null) {
		global $database;
		if ($kind !== 'test' && $kind !== 'config') {
			return 'fail';
		}
		$count = $database->select("select count(*) as total from v_siem_queue where kind in ('test', 'config')", null, 'row');
		if ((int) ($count['total'] ?? 0) >= 20) {
			return 'fail';
		}
		if ($kind === 'test') {
			if (!siem_valid_name($log_name)) {
				return 'fail';
			}
			$pending = $database->select(
				"select count(*) as total from v_siem_queue where kind = 'test' and siem_log_name = :siem_log_name",
				['siem_log_name' => $log_name],
				'row'
			);
			if ((int) ($pending['total'] ?? 0) > 0) {
				return 'ok';
			}
			$detail = 'test';
			$username = null;
			$source_ip = null;
		} else {
			$log_name = null;
			if (!is_string($detail) || preg_match('/^[A-Za-z0-9 ._-]{1,80}$/', $detail) !== 1) {
				return 'fail';
			}
			if (!siem_valid_user($username)) {
				$username = 'unknown';
			}
			if (!is_string($source_ip) || !filter_var($source_ip, FILTER_VALIDATE_IP)) {
				$source_ip = null;
			}
		}
		$saved = $database->execute(
			"insert into v_siem_queue (siem_queue_uuid, kind, siem_log_name, username, source_ip, detail, insert_date) ".
			"values (:siem_queue_uuid, :kind, :siem_log_name, :username, :source_ip, :detail, now())",
			[
				'siem_queue_uuid' => uuid(),
				'kind' => $kind,
				'siem_log_name' => $log_name,
				'username' => $username,
				'source_ip' => $source_ip,
				'detail' => $detail,
			]
		);
		return $saved === false ? 'fail' : 'ok';
	}

	function siem_audit($action, $name, $host = '', $port = '') {
		$username = $_SESSION['username'] ?? '';
		if (!siem_valid_user($username)) {
			$username = 'unknown';
		}
		$detail = $action.' '.$name;
		if ($host !== '' && siem_valid_host($host) && siem_valid_port((string) $port)) {
			$detail .= ' syslog '.$host.':'.$port;
		}
		if (strlen($detail) > 80 || preg_match('/^[A-Za-z0-9 ._-]{1,80}$/', $detail) !== 1) {
			$detail = preg_match('/^(create|update|disable|enable)$/', $action) === 1 ? $action.' log' : 'update log';
		}
		$ip = $_SERVER['REMOTE_ADDR'] ?? '';
		return siem_queue('config', null, $detail, $username, is_string($ip) ? $ip : null);
	}

	function siem_email_list($value) {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		if ($value === '') {
			return '';
		}
		$parts = preg_split('/\s*,\s*/', $value);
		if (!is_array($parts) || count($parts) > 5) {
			return null;
		}
		$out = [];
		foreach ($parts as $part) {
			if (preg_match('/^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,253}$/', $part) !== 1 || strlen($part) > 254) {
				return null;
			}
			$out[] = $part;
		}
		$joined = implode(',', $out);
		if (strlen($joined) > 1300 || preg_match('/^[A-Za-z0-9._%+@,-]{3,1300}$/', $joined) !== 1) {
			return null;
		}
		return $joined;
	}

	function siem_alert_number($value, $min, $max) {
		$number = siem_range($value, $min, $max, -1);
		return $number < $min ? null : $number;
	}

	function siem_alert_audit_detail($flags, $download, $view, $export, $call, $call_count, $email_on, $telegram_on) {
		$detail = 'update '.$flags
			.' d'.$download['count'].'-'.$download['window'].'-'.$download['quiet']
			.' v'.$view['count'].'-'.$view['window'].'-'.$view['quiet']
			.' e'.$export['count'].'-'.$export['window'].'-'.$export['quiet']
			.' c'.$call['rate'].'-'.$call['window'].'-'.$call['quiet']
			.' n'.$call_count['count'].'-'.$call_count['minutes'].'-'.$call_count['quiet']
			.' m'.($email_on ? '1' : '0')
			.' g'.($telegram_on ? '1' : '0');
		if (strlen($detail) > 80 || preg_match('/^[A-Za-z0-9 ._-]{1,80}$/', $detail) !== 1) {
			$detail = 'update alerts';
		}
		return $detail;
	}

?>
