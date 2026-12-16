<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/svg.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_review = permission_exists('pbx_call_intel_review');

	// ---- Ack / Close / Reopen (POST, CSRF token, audit row)
	if (!empty($_POST)) {
		$token = new token;
		$back = 'alerts.php' . (!empty($_POST['back']) && is_string($_POST['back']) && preg_match('/^[A-Za-z0-9_=&%.+-]*$/', $_POST['back']) ? '?' . $_POST['back'] : '');
		if (!$can_review) { message::add('Not allowed', 'negative'); header('Location: ' . $back); exit; }
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: ' . $back); exit; }
		$map = ['ack' => 'ack', 'close' => 'closed', 'reopen' => 'new'];
		$act = $_POST['act'] ?? ''; $aid = $_POST['alert'] ?? '';
		if (isset($map[$act]) && pci_is_uuid($aid)) {
			$old = $database->select("select state, call_uuid, rule from v_pbx_ci_alerts where uuid = :u and domain_uuid = :d", ['u' => $aid, 'd' => $domain_uuid], 'row');
			if (!empty($old)) {
				$database->execute("update v_pbx_ci_alerts set state = :s, updated_at = now() where uuid = :u and domain_uuid = :d", ['s' => $map[$act], 'u' => $aid, 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'alert_' . $act, 'v_pbx_ci_alerts:' . $aid, ['from' => $old['state'], 'to' => $map[$act], 'call' => $old['call_uuid'], 'rule' => $old['rule']]);
				message::add('Alert updated');
			}
		}
		header('Location: ' . $back); exit;
	}

	$gs = function ($k) { return (isset($_GET[$k]) && is_string($_GET[$k])) ? trim($_GET[$k]) : ''; };
	$vd = function ($v) { return (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $v : ''; };
	$state = in_array($gs('state'), ['open', 'new', 'ack', 'closed', 'all'], true) ? $gs('state') : 'open';
	$sev = in_array($gs('sev'), ['high', 'medium', 'low'], true) ? $gs('sev') : '';
	$from = $vd($gs('from')); $to = $vd($gs('to'));
	$page = (ctype_digit($gs('page')) && (int)$gs('page') > 0) ? (int)$gs('page') : 1;
	$per = 50;

	// only done, external calls of at least 60 s ever carry an alert
	$sql = "from v_pbx_ci_alerts a join v_pbx_ci_calls c on c.uuid = a.call_uuid
		left join lateral (select total_score, grade from v_pbx_ci_scores where call_uuid = c.uuid order by insert_date desc limit 1) s on true
		left join lateral (select effective_caller_id_name nm from v_extensions where domain_uuid = c.domain_uuid and extension = c.agent_extension limit 1) e on true
		where a.domain_uuid = :d and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	$p = ['d' => $domain_uuid];
	if ($state === 'open') $sql .= " and a.state in ('new', 'ack')";
	elseif ($state !== 'all') { $sql .= " and a.state = :st"; $p['st'] = $state; }
	if ($sev !== '') { $sql .= " and a.severity = :sev"; $p['sev'] = $sev; }
	if ($from !== '') { $sql .= " and c.start_stamp >= cast(:from as date)"; $p['from'] = $from; }
	if ($to !== '') { $sql .= " and c.start_stamp < cast(:to as date) + 1"; $p['to'] = $to; }
	$total = (int)$database->select("select count(*) " . $sql, $p, 'column');
	$pages = max(1, (int)ceil($total / $per));
	if ($page > $pages) $page = $pages;
	$rows = $database->select("select a.uuid, a.rule, a.severity, a.state, a.detail, a.call_uuid, c.start_stamp, c.agent_extension, e.nm, s.total_score, s.grade " . $sql
		. " order by (a.state = 'closed'), case a.severity when 'high' then 0 when 'medium' then 1 else 2 end, c.start_stamp desc limit $per offset " . (($page - 1) * $per), $p, 'all');
	if (!is_array($rows)) $rows = [];
	$counts = $database->select("select a.state, count(*) n from v_pbx_ci_alerts a join v_pbx_ci_calls c on c.uuid = a.call_uuid
		where a.domain_uuid = :d and c.status = 'done' and c.duration_s >= 60 and not c.internal group by 1", ['d' => $domain_uuid], 'all');
	$cnt = ['new' => 0, 'ack' => 0, 'closed' => 0];
	foreach ((is_array($counts) ? $counts : []) as $r) $cnt[$r['state']] = (int)$r['n'];

	$base = ['state' => $state, 'sev' => $sev, 'from' => $from, 'to' => $to];
	$qs = function ($over = []) use ($base) { return http_build_query(array_filter(array_merge($base, $over), function ($v) { return $v !== '' && $v !== null; })); };
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$rule_label = ['low_score' => 'Low score (grade F)', 'unresolved_negative' => 'Unresolved and unhappy customer', 'alert_category' => 'Alert category', 'negative_customer' => 'Very negative customer'];
	$opt = function ($v, $label, $cur) { return '<option value="' . pci_h($v) . '"' . ((string)$v === (string)$cur ? ' selected' : '') . '>' . pci_h($label) . '</option>'; };

	$document['title'] = 'Call Intelligence - alerts';
	require_once "resources/header.php";
	echo pci_page_open('alerts.php', 'Alerts', '<span>' . $cnt['new'] . ' new</span><span>' . $cnt['ack'] . ' acknowledged</span><span>' . $cnt['closed'] . ' closed</span>');

	ob_start(); ?>
<form method="get" class="ci-filters">
	<label class="ci-field"><span>State</span><select class="ci-select" name="state"><?php echo $opt('open', 'Open (new + acknowledged)', $state) . $opt('new', 'New', $state) . $opt('ack', 'Acknowledged', $state) . $opt('closed', 'Closed', $state) . $opt('all', 'All', $state); ?></select></label>
	<label class="ci-field"><span>Severity</span><select class="ci-select" name="sev"><?php echo $opt('', 'Any', $sev) . $opt('high', 'High', $sev) . $opt('medium', 'Medium', $sev) . $opt('low', 'Low', $sev); ?></select></label>
	<label class="ci-field"><span>Call from</span><input class="ci-input" type="date" name="from" value="<?php echo pci_h($from); ?>"></label>
	<label class="ci-field"><span>Call to</span><input class="ci-input" type="date" name="to" value="<?php echo pci_h($to); ?>"></label>
	<div class="ci-actions"><input type="submit" class="ci-btn ci-btn-primary" value="Filter"><a class="ci-btn" href="alerts.php">Clear</a></div>
</form>
<?php
	echo pci_card('Filters', ob_get_clean(), 'ci-c12');
	echo '<div class="ci-gap"></div>';

	ob_start(); ?>
<div class="ci-tablewrap"><table class="ci-table" id="ci-alerts">
<thead><tr><th>Call time</th><th>Severity</th><th>Rule</th><th>Agent</th><th>Grade / score</th><th>State</th><th>Call</th><?php if ($can_review) echo '<th>Actions</th>'; ?></tr></thead><tbody>
<?php foreach ($rows as $r) {
	$d = json_decode((string)$r['detail'], true); if (!is_array($d)) $d = [];
	$extra = '';
	if ($r['rule'] === 'alert_category' && !empty($d['categories'])) $extra = implode(', ', array_map(function ($c) { return ($c['name'] ?? '') . ' (' . (int)($c['matches'] ?? 0) . ')'; }, $d['categories']));
	elseif (isset($d['customer_sentiment'])) $extra = 'customer sentiment ' . svg_n($d['customer_sentiment'], 1) . ' (-5..+5)';
	$g = $r['total_score'] === null ? '' : ($r['grade'] ?: svg_grade_for($r['total_score']));
	$who = trim((string)$r['nm']) !== '' ? $r['nm'] . ' (' . $r['agent_extension'] . ')' : (string)$r['agent_extension'];
	$sv = in_array($r['severity'], ['high', 'medium', 'low'], true) ? $r['severity'] : 'medium';
	$stl = ['new' => 'New', 'ack' => 'Acknowledged', 'closed' => 'Closed'][$r['state']] ?? (string)$r['state']; ?>
<tr>
	<td class="ci-nw"><?php echo pci_h(substr((string)$r['start_stamp'], 0, 16)); ?></td>
	<td><span class="ci-sev ci-sev-<?php echo pci_h($sv); ?>"><?php echo pci_h(ucfirst($sv)); ?></span></td>
	<td><?php echo pci_h($rule_label[$r['rule']] ?? $r['rule']); ?><?php if ($extra !== '') echo '<div class="ci-muted ci-small">' . pci_h($extra) . '</div>'; ?></td>
	<td><?php echo pci_h($who); ?></td>
	<td class="ci-nw"><?php if ($g !== '') echo pci_grade_badge($g) . ' <span class="ci-muted">' . pci_h(svg_n($r['total_score'], 1)) . '</span>'; else echo '<span class="ci-muted">&ndash;</span>'; ?></td>
	<td><?php echo pci_tag($stl); ?></td>
	<td><a href="call.php?id=<?php echo pci_h(urlencode($r['call_uuid'])); ?>">Open call</a></td>
<?php if ($can_review) { ?>
	<td class="ci-nw"><?php
		$acts = $r['state'] === 'new' ? ['ack' => 'Ack', 'close' => 'Close'] : ($r['state'] === 'ack' ? ['close' => 'Close', 'reopen' => 'Reopen'] : ['reopen' => 'Reopen']);
		foreach ($acts as $k => $lab) echo '<form method="post" class="ci-rowact"><input type="hidden" name="' . pci_h($token['name']) . '" value="' . pci_h($token['hash']) . '"><input type="hidden" name="alert" value="' . pci_h($r['uuid']) . '">'
			. '<input type="hidden" name="act" value="' . $k . '"><input type="hidden" name="back" value="' . pci_h($qs(['page' => $page > 1 ? $page : ''])) . '"><input type="submit" class="ci-btn ci-btn-sm" value="' . $lab . '"></form>';
	?></td>
<?php } ?>
</tr>
<?php } if (!$rows) echo '<tr><td colspan="' . ($can_review ? 8 : 7) . '" class="ci-empty">No alerts match.</td></tr>'; ?>
</tbody></table></div>
<div class="ci-pager">
<?php if ($page > 1) echo '<a href="alerts.php?' . pci_h($qs(['page' => $page - 1])) . '">&laquo; Prev</a>'; ?>
<span>Page <?php echo (int)$page; ?> of <?php echo (int)$pages; ?> (<?php echo (int)$total; ?> alerts)</span>
<?php if ($page < $pages) echo '<a href="alerts.php?' . pci_h($qs(['page' => $page + 1])) . '">Next &raquo;</a>'; ?>
</div>
<p class="ci-muted ci-small" style="padding:0 20px 14px">Alerts cover done, external calls of at least 60 s. Rules: grade F; unresolved with customer sentiment &le; -0.4; a matched alert category (Escalation, Complaint, Cancellation); customer sentiment &le; -0.6 (scale -5..+5).</p>
<?php
	echo pci_card('Alerts', ob_get_clean(), 'ci-c12 ci-flat');
	echo pci_page_close();
	require_once "resources/footer.php";
