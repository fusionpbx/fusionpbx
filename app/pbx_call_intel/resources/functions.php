<?php
// Shared helpers for pbx_call_intel pages. All DB access uses bound parameters.

const PCI_DATA_ROOT = '/var/lib/pbx_call_intel';

function pci_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function pci_uuid() {
	$d = random_bytes(16);
	$d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
	$d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
	return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

function pci_is_uuid($v) { return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1; }

function pci_audit($database, $domain_uuid, $action, $object, $detail = []) {
	$actor = $_SESSION['username'] ?? 'unknown';
	$database->execute(
		"insert into v_pbx_ci_audit (uuid, domain_uuid, actor, action, object, detail) values (:u, :d, :a, :ac, :o, cast(:det as jsonb))",
		['u' => pci_uuid(), 'd' => $domain_uuid, 'a' => $actor, 'ac' => $action, 'o' => $object, 'det' => json_encode($detail)]
	);
}

function pci_settings($database, $domain_uuid) {
	$row = $database->select("select * from v_pbx_ci_settings where domain_uuid = :d", ['d' => $domain_uuid], 'row');
	if (empty($row)) {
		$database->execute("insert into v_pbx_ci_settings (uuid, domain_uuid) values (:u, :d) on conflict (domain_uuid) do nothing", ['u' => pci_uuid(), 'd' => $domain_uuid]);
		$row = $database->select("select * from v_pbx_ci_settings where domain_uuid = :d", ['d' => $domain_uuid], 'row');
	}
	return $row;
}

function pci_default_questionnaire() {
	return [
		'name' => 'Default call quality',
		'questions' => [
			['id' => 'greeting', 'text' => 'Did the agent greet the customer and identify themselves and the company?', 'type' => 'yes_no', 'weight' => 1,
				'guidance' => 'Yes if the agent greets the caller AND states their own name and the company name near the start of the live conversation. A greeting from an automated attendant or IVR does not count. No if the name or the company is missing.'],
			['id' => 'need', 'text' => 'Did the agent identify the customer need or reason for the call?', 'type' => 'yes_no', 'weight' => 2,
				'guidance' => 'Yes if the agent asks about, or clearly restates, what the caller needs and the call then addresses that need. No if the agent never finds out why the customer called or works on the wrong problem.'],
			['id' => 'understanding', 'text' => 'Did the agent show understanding of the issue and non-interruptive assistance?', 'type' => 'scale_1_5', 'weight' => 1.5,
				'guidance' => '1 = dismissive, rushed or interrupts the customer. 2 = minimal acknowledgement, scripted. 3 = polite and standard, listens without much warmth. 4 = names the customer\'s concern and reassures them. 5 = consistently patient, reflects what the customer said and follows through on it.'],
			['id' => 'resolution', 'text' => 'Was the issue resolved or a clear next step agreed?', 'type' => 'yes_no', 'weight' => 3,
				'guidance' => 'Yes if the problem is fixed on the call, or the agent states a concrete next step with an owner or a time (for example a ticket, a callback or a transfer that is confirmed). No if the call ends with the issue open and nothing agreed.'],
			['id' => 'closing', 'text' => 'Did the agent summarise and close the call politely?', 'type' => 'yes_no', 'weight' => 1,
				'guidance' => 'Yes if the agent recaps what was done or agreed, asks if anything else is needed, and ends courteously (thanks, goodbye). No if the call just stops or ends abruptly.'],
		],
	];
}

function pci_seed_questionnaire($database, $domain_uuid) {
	$n = $database->select("select count(*) from v_pbx_ci_questionnaires where domain_uuid = :d", ['d' => $domain_uuid], 'column');
	if ((int)$n === 0) {
		$q = pci_default_questionnaire();
		$database->execute("insert into v_pbx_ci_questionnaires (uuid, domain_uuid, name, definition) values (:u, :d, :n, cast(:j as jsonb))",
			['u' => pci_uuid(), 'd' => $domain_uuid, 'n' => $q['name'], 'j' => json_encode($q)]);
	}
}

function pci_nav($active) {
	$tabs = [
		'calls.php' => ['Calls', 'pbx_call_intel_view'],
		'review.php' => ['Review', 'pbx_call_intel_view'],
		'reports.php' => ['Reports', 'pbx_call_intel_view'],
		'alerts.php' => ['Alerts', 'pbx_call_intel_view'],
		'settings.php' => ['Settings', 'pbx_call_intel_settings_edit'],
		'questionnaire.php' => ['Questionnaire', 'pbx_call_intel_view'],
		'voice_profiles.php' => ['Voice profiles', 'pbx_call_intel_voice_profile_view'],
		'audit.php' => ['Audit', 'pbx_call_intel_audit_view'],
	];
	$out = '<nav class="ci-nav" aria-label="Call Intelligence">';
	foreach ($tabs as $file => [$label, $perm]) {
		if (!permission_exists($perm)) continue;
		$out .= '<a href="' . pci_h($file) . '"' . ($file === $active ? ' class="ci-active" aria-current="page"' : '') . '>' . pci_h($label) . '</a>';
	}
	return $out . '</nav>';
}

function pci_fmt_time($s) { $s = (int)$s; return sprintf('%d:%02d', intdiv($s, 60), $s % 60); }

// One scoped stylesheet (resources/pca.css, every class prefixed .ci-). Versioned by mtime so a deploy is picked up at once.
function pci_css() {
	$f = __DIR__ . '/pca.css';
	return '<link rel="stylesheet" href="resources/pca.css?v=' . (is_file($f) ? (int)filemtime($f) : 0) . '">';
}

// Page frame: grey canvas, title, tab nav. Close with pci_page_close().
function pci_page_open($active, $title, $sub = '') {
	return pci_css() . '<div class="ci-page"><div class="ci-head"><h1>' . pci_h($title) . '</h1>' . ($sub !== '' ? '<div class="ci-sub">' . $sub . '</div>' : '') . '</div>' . pci_nav($active);
}
function pci_page_close() { return '</div>'; }

/** card with an H2 header; $body is trusted HTML (already escaped by the caller). $cls e.g. 'ci-c4' */
function pci_card($title, $body, $cls = 'ci-c12', $actions = '') {
	return '<section class="ci-card ' . pci_h($cls) . '"><div class="ci-card-h"><h2>' . pci_h($title) . '</h2>' . $actions . '</div><div class="ci-card-b">' . $body . '</div></section>';
}
function pci_kv($label, $valueHtml) { return '<div class="ci-kvi"><div class="ci-k">' . pci_h($label) . '</div><div class="ci-v">' . $valueHtml . '</div></div>'; }
function pci_tag($text, $cls = '', $title = '') { return '<span class="ci-tag' . ($cls !== '' ? ' ' . pci_h($cls) : '') . '"' . ($title !== '' ? ' title="' . pci_h($title) . '"' : '') . '>' . pci_h($text) . '</span>'; }

// "90" or "1:30" -> seconds; null when empty/invalid
function pci_parse_dur($v) {
	$v = trim((string)$v);
	if ($v === '') return null;
	if (preg_match('/^(\d+):([0-5]?\d)$/', $v, $m)) return (int)$m[1] * 60 + (int)$m[2];
	return ctype_digit($v) ? (int)$v : null;
}

function pci_grade_badge($grade, $cls = '') {
	if ($grade === null || $grade === '') return '<span class="ci-muted">&ndash;</span>';
	$g = in_array($grade, ['A', 'B', 'C', 'D', 'F'], true) ? $grade : 'F';
	return '<span class="ci-grade ci-grade-' . $g . ($cls !== '' ? ' ' . pci_h($cls) : '') . '" title="Grade ' . $g . '">' . pci_h($grade) . '</span>';
}

// ---- IVR prompts before the first agent word (same rules as worker/dsp.py ivr_prefix_flags) ----
function pci_ivr_phrase($text) {
	return preg_match('/thanks? you for calling|thanks for calling|\bpress (?:one|two|three|four|five|six|seven|eight|nine|zero|star|pound|\d)\b|\bpressed\b|\btransferred\b|hold music|please hold|\bwelcome to\b|main menu|enter the extension|\bfor [a-z ]{1,40},? press\b/i', str_replace('-', ' ', (string)$text)) === 1;
}
function pci_is_bracket($w) { $t = trim((string)($w['w'] ?? '')); return $t !== '' && $t[0] === '[' && substr($t, -1) === ']'; }
/** $words: transcript words; $roles: per word 'agent'/'customer'/'ivr'/null. -> bool per word: contiguous IVR-phrase sentences before the first agent word,
 *  whatever the speaker cluster. Sentences end on . ? ! or a gap over 1.5 s. No agent word -> nothing flagged. */
function pci_ivr_flags($words, $roles) {
	$n = count($words); $out = array_fill(0, $n, false);
	$first = null;
	for ($i = 0; $i < $n; $i++) { if (($roles[$i] ?? null) === 'agent' && !pci_is_bracket($words[$i])) { $first = $i; break; } }
	if ($first === null) return $out;
	$sents = []; $cur = [];
	for ($i = 0; $i < $first; $i++) {
		if ($cur) { $l = $words[end($cur)]; if ((float)($words[$i]['s'] ?? 0) - (float)($l['e'] ?? $l['s'] ?? 0) > 1.5) { $sents[] = $cur; $cur = []; } }
		$cur[] = $i;
		if (preg_match('/[.?!]+["\')\]]*$/', trim((string)($words[$i]['w'] ?? '')))) { $sents[] = $cur; $cur = []; }
	}
	if ($cur) $sents[] = $cur;
	$hit = [];
	foreach ($sents as $k => $sn) { $t = ''; foreach ($sn as $i) $t .= ' ' . ($words[$i]['w'] ?? ''); if (pci_ivr_phrase($t)) $hit[] = $k; }
	if (!$hit) return $out;
	$last = end($hit);
	while ($last + 1 < count($sents)) { $all = true; foreach ($sents[$last + 1] as $i) { if (!pci_is_bracket($words[$i])) { $all = false; break; } } if (!$all) break; $last++; }
	for ($k = $hit[0]; $k <= $last; $k++) foreach ($sents[$k] as $i) $out[$i] = true;
	return $out;
}

const PCI_GRADE_NOTE = 'Score = weighted average of the applicable questions (weights are set in the Questionnaire); N/A questions drop out. Grade A 90-100, B 80-89, C 70-79, D 60-69, F under 60.';
