<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/svg.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$own_domain = $_SESSION['domain_uuid'];

	//domain choice: only domains with call-intel settings; other domains only for users who may see all domains
	$domains = $database->select("select s.domain_uuid, d.domain_name from v_pbx_ci_settings s join v_domains d on d.domain_uuid = s.domain_uuid order by d.domain_name", [], 'all');
	if (!is_array($domains)) $domains = [];
	$allowed = [];
	foreach ($domains as $d) { if ($d['domain_uuid'] === $own_domain || permission_exists('domain_all')) $allowed[$d['domain_uuid']] = $d['domain_name']; }
	$domain_uuid = (isset($_REQUEST['domain']) && isset($allowed[$_REQUEST['domain']])) ? $_REQUEST['domain'] : $own_domain;

	//mark reviewed (POST, token protected, audited)
	$can_review = permission_exists('pbx_call_intel_review');
	if (!empty($_POST['mark_reviewed'])) {
		$token = new token;
		if (!$can_review) { message::add('Not allowed to mark calls reviewed', 'negative'); }
		elseif (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); }
		elseif (!pci_is_uuid($_POST['score'] ?? '')) { message::add('Invalid id', 'negative'); }
		else {
			$by = $_SESSION['username'] ?? 'unknown';
			$n = $database->select("select count(*) from v_pbx_ci_scores where uuid = :u and domain_uuid = :d and reviewed_at is null", ['u' => $_POST['score'], 'd' => $domain_uuid], 'column');
			if ((int)$n === 1) {
				$database->execute("update v_pbx_ci_scores set reviewed_at = now(), reviewed_by = :by, update_date = now() where uuid = :u and domain_uuid = :d and reviewed_at is null",
					['by' => $by, 'u' => $_POST['score'], 'd' => $domain_uuid]);
				pci_audit($database, $domain_uuid, 'score_reviewed', $_POST['score'], ['reviewed_by' => $by]);
				message::add('Marked reviewed');
			}
		}
	}

	//filters (validated, bound)
	$ok = function ($v) { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); };
	$to = (isset($_REQUEST['to']) && $ok($_REQUEST['to'])) ? $_REQUEST['to'] : date('Y-m-d');
	$from = (isset($_REQUEST['from']) && $ok($_REQUEST['from'])) ? $_REQUEST['from'] : date('Y-m-d', strtotime('-29 days'));
	if ($from > $to) { $x = $from; $from = $to; $to = $x; }
	$agent = (isset($_REQUEST['agent']) && is_string($_REQUEST['agent'])) ? preg_replace('/[^0-9A-Za-z_*#+-]/', '', $_REQUEST['agent']) : '';
	$grade = (isset($_REQUEST['grade']) && is_string($_REQUEST['grade']) && in_array($_REQUEST['grade'], ['A', 'B', 'C', 'D', 'F'], true)) ? $_REQUEST['grade'] : '';
	$cat = (isset($_REQUEST['cat']) && is_string($_REQUEST['cat'])) ? mb_substr(trim($_REQUEST['cat']), 0, 100) : '';
	$topic = (isset($_REQUEST['topic']) && is_string($_REQUEST['topic'])) ? mb_substr(trim($_REQUEST['topic']), 0, 200) : '';
	$sentf = (isset($_REQUEST['sent']) && is_string($_REQUEST['sent']) && in_array($_REQUEST['sent'], ['pos', 'neu', 'neg'], true)) ? $_REQUEST['sent'] : '';
	$resf = (isset($_REQUEST['resolved']) && is_string($_REQUEST['resolved']) && in_array($_REQUEST['resolved'], ['yes', 'no', 'unclear'], true)) ? $_REQUEST['resolved'] : '';
	$tq = (isset($_REQUEST['tq']) && is_string($_REQUEST['tq'])) ? mb_substr(trim($_REQUEST['tq']), 0, 100) : '';
	$topic_page = (isset($_REQUEST['topic_page']) && is_string($_REQUEST['topic_page']) && ctype_digit($_REQUEST['topic_page']) && (int)$_REQUEST['topic_page'] > 0) ? (int)$_REQUEST['topic_page'] : 1;
	$def_to = date('Y-m-d'); $def_from = date('Y-m-d', strtotime('-29 days'));
	$ext_only = true;   // internal calls never count in reports; only done calls of at least 60 s
	$span_days = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
	$bucket = (($_REQUEST['bucket'] ?? 'day') === 'week' || $span_days > 366) ? 'week' : 'day';

	$p = ['d' => $domain_uuid, 'f' => $from, 't' => $to];
	$w_ca = " c.domain_uuid = :d and c.start_stamp >= cast(:f as date) and c.start_stamp < cast(:t as date) + 1 and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	$w_sc = " s.domain_uuid = :d and s.call_start >= cast(:f as date) and s.call_start < cast(:t as date) + 1 and s.total_score is not null and c.status = 'done' and c.duration_s >= 60 and not c.internal";
	if ($agent !== '') { $w_sc .= " and s.agent_extension = :a"; $w_ca .= " and c.agent_extension = :a"; $p['a'] = $agent; }

	$grade_sql = "case when round(s.total_score, 1) >= 90 then 'A' when round(s.total_score, 1) >= 80 then 'B' when round(s.total_score, 1) >= 70 then 'C' when round(s.total_score, 1) >= 60 then 'D' else 'F' end";
	if ($grade !== '') { $w_sc .= " and ($grade_sql) = :g"; $p['g'] = $grade; }
	if ($cat !== '') { $w_sc .= " and exists (select 1 from v_pbx_ci_call_categories cx where cx.call_uuid = s.call_uuid and cx.name = :cat)"; $p['cat'] = $cat; }
	if ($topic !== '') { $w_sc .= " and lower(trim(i.topic)) = lower(trim(cast(:topic as text)))"; $p['topic'] = $topic; }
	if ($resf !== '') { $w_sc .= " and i.resolved = :res"; $p['res'] = $resf; }
	if ($sentf === 'pos') $w_sc .= " and q.customer_overall >= " . CI_SENT_T;
	if ($sentf === 'neg') $w_sc .= " and q.customer_overall <= " . -CI_SENT_T;
	if ($sentf === 'neu') $w_sc .= " and q.customer_overall > " . -CI_SENT_T . " and q.customer_overall < " . CI_SENT_T;
	$score_filtered = ($grade !== '' || $cat !== '' || $topic !== '' || $resf !== '' || $sentf !== '');

	// one row per scored call in range, with insights / sentiment / tone; every card reads from it so every filter applies everywhere
	$base = "select s.uuid score_uuid, s.call_uuid, s.call_start, coalesce(s.agent_extension, '') a, s.total_score, s.reviewed_at, c.internal, c.duration_s,
			$grade_sql g,
			i.resolved, i.topic, q.customer_overall, t.nontalk_pct, t.nontalk_s, t.interruptions_count, t.talk_agent_s, t.talk_customer_s
		from v_pbx_ci_scores s join v_pbx_ci_calls c on c.uuid = s.call_uuid
		left join v_pbx_ci_insights i on i.call_uuid = s.call_uuid
		left join v_pbx_ci_sentiment_q q on q.call_uuid = s.call_uuid
		left join lateral (select nontalk_pct, nontalk_s, interruptions_count, talk_agent_s, talk_customer_s from v_pbx_ci_tone where call_uuid = s.call_uuid order by insert_date desc limit 1) t on true
		where" . $w_sc;
	$all = function ($sql) use ($database, $p, $base) { $r = $database->select("with b as ($base) $sql", $p, 'all'); return is_array($r) ? $r : []; };
	$val = function ($sql) use ($database, $p, $base) { return $database->select("with b as ($base) $sql", $p, 'column'); };

	$names = [];
	$nm = $database->select("select extension, effective_caller_id_name nm from v_extensions where domain_uuid = :d", ['d' => $domain_uuid], 'all');
	if (is_array($nm)) foreach ($nm as $r) $names[(string)$r['extension']] = trim((string)$r['nm']);
	$alabel = function ($ext) use ($names) { $ext = (string)$ext; if ($ext === '') return '(unknown)'; return ($names[$ext] ?? '') !== '' ? $names[$ext] . ' (' . $ext . ')' : 'ext ' . $ext; };
	$pct = function ($v, $d = 0) { return $v === null ? 'n/a' : svg_n($v, $d) . '%'; };

	//drill-down URLs: every filter lives in the URL; $over replaces/removes (value '') filters; the topic page resets unless given
	$F = ['domain' => $domain_uuid, 'from' => $from, 'to' => $to, 'agent' => $agent, 'bucket' => $bucket, 'grade' => $grade, 'cat' => $cat, 'topic' => $topic, 'sent' => $sentf, 'resolved' => $resf, 'tq' => $tq];
	$url = function ($over = []) use ($F, $own_domain, $def_from, $def_to) {
		$a = array_merge($F, $over);
		if ($a['domain'] === $own_domain) $a['domain'] = '';
		if ($a['from'] === $def_from && $a['to'] === $def_to) { $a['from'] = ''; $a['to'] = ''; }
		if ($a['bucket'] === 'day') $a['bucket'] = '';
		return 'reports.php?' . http_build_query(array_filter($a, function ($v) { return $v !== '' && $v !== null; }));
	};
	$curl = function ($over = []) use ($F) {       // same filters on the calls list (external calls only, like every report)
		$a = array_merge($F, $over); unset($a['domain'], $a['bucket']); $a['kind'] = 'external'; unset($a['tq']);
		return 'calls.php?' . http_build_query(array_filter($a, function ($v) { return $v !== '' && $v !== null; }));
	};
	$day_url = function ($kd) use ($bucket, $url) {
		$to_d = $bucket === 'week' ? date('Y-m-d', strtotime($kd . ' +6 day')) : $kd;
		return $url(['from' => $kd, 'to' => $to_d, 'bucket' => 'day']);
	};

	//coverage and KPIs
	$pc = ['d' => $domain_uuid, 'f' => $from, 't' => $to]; if ($agent !== '') $pc['a'] = $agent;
	$recs = (int)$database->select("select count(*) from v_pbx_ci_calls c where $w_ca", $pc, 'column');
	$k = $all("select count(*) n, avg(total_score) av, count(*) filter (where resolved = 'yes') ry, count(*) filter (where resolved is not null) rn, avg(customer_overall) sent,
			avg(nontalk_pct) nt, avg(interruptions_count) intr from b");
	$k = $k[0] ?? ['n' => 0];
	$scored = (int)$k['n'];
	$cov = ($recs > 0 && !$score_filtered) ? 100.0 * $scored / $recs : null;
	$avg = $scored ? (float)$k['av'] : null;

	//buckets (zero-filled so the time axis is continuous)
	$fmt = $bucket === 'week' ? 'week' : 'day';
	$keys = [];
	$cur = strtotime($from);
	if ($bucket === 'week') $cur = strtotime('monday this week', $cur);
	for ($guard = 0; $cur <= strtotime($to) && $guard < 800; $guard++) { $keys[] = date('Y-m-d', $cur); $cur = strtotime('+' . ($bucket === 'week' ? 7 : 1) . ' day', $cur); }
	$cnt_by = []; $avg_by = [];
	foreach ($all("select to_char(date_trunc('$fmt', call_start), 'YYYY-MM-DD') k, count(*) n, avg(total_score) av from b group by 1") as $r) { $cnt_by[$r['k']] = (int)$r['n']; $avg_by[$r['k']] = (float)$r['av']; }
	$xl = array_map(function ($d) { return substr($d, 5); }, $keys);
	$unit = $bucket === 'week' ? 'week of' : '';

	//grade and sentiment distribution
	$gc = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'F' => 0];
	foreach ($all("select g, count(*) n from b group by 1") as $r) $gc[$r['g']] = (int)$r['n'];
	$grange = ['A' => '90-100', 'B' => '80-89.9', 'C' => '70-79.9', 'D' => '60-69.9', 'F' => 'below 60'];
	$gbars = []; foreach ($gc as $g => $n) $gbars[] = ['label' => $g, 'value' => $n, 'color' => svg_grade_color($g), 'title' => 'Grade ' . $g . ' (' . $grange[$g] . '): ' . $n . ' calls' . ($n > 0 ? ' - click to filter' : ''), 'href' => $n > 0 ? $url(['grade' => $g]) : ''];
	$sd = $all("select count(*) filter (where customer_overall >= " . CI_SENT_T . ") pos, count(*) filter (where customer_overall > " . -CI_SENT_T . " and customer_overall < " . CI_SENT_T . ") neu, count(*) filter (where customer_overall <= " . -CI_SENT_T . ") neg from b");
	$sd = $sd[0] ?? ['pos' => 0, 'neu' => 0, 'neg' => 0];
	$sbars = [];
	foreach ([['pos', 'Positive', '#1d8102'], ['neu', 'Neutral', '#8d99a8'], ['neg', 'Negative', '#d13212']] as [$sk, $sl, $sc]) {
		$sn = (int)$sd[$sk];
		$sbars[] = ['label' => $sl, 'value' => $sn, 'color' => $sc, 'title' => $sl . ': ' . $sn . ' calls' . ($sn > 0 ? ' - click to filter' : ''), 'href' => $sn > 0 ? $url(['sent' => $sk]) : ''];
	}

	//categories, topics
	$cbars = [];
	foreach ($all("select cc.name, count(distinct cc.call_uuid) n from v_pbx_ci_call_categories cc join b on b.call_uuid = cc.call_uuid group by 1 order by 2 desc, 1 limit 10") as $r)
		$cbars[] = ['label' => $r['name'], 'value' => (int)$r['n'], 'color' => '#0972d3', 'title' => $r['name'] . ': ' . $r['n'] . ' calls - click to filter', 'href' => $url(['cat' => $r['name']])];
	$tbars = [];
	$TPP = 10;
	$tq_sql = ''; $tq_p = $p;
	if ($tq !== '') { $tq_sql = " and trim(topic) ilike :tq escape '\\'"; $tq_p['tq'] = '%' . addcslashes($tq, '%_\\') . '%'; }
	$topic_total = (int)$database->select("with b as ($base) select count(distinct lower(trim(topic))) from b where topic is not null and trim(topic) <> ''" . $tq_sql, $tq_p, 'column');
	$topic_pages = max(1, (int)ceil($topic_total / $TPP));
	if ($topic_page > $topic_pages) $topic_page = $topic_pages;
	$trows = $database->select("with b as ($base) select min(trim(topic)) tp, count(*) n from b where topic is not null and trim(topic) <> ''" . $tq_sql . " group by lower(trim(topic)) order by 2 desc, 1 limit $TPP offset " . (($topic_page - 1) * $TPP), $tq_p, 'all');
	foreach (is_array($trows) ? $trows : [] as $r)
		$tbars[] = ['label' => $r['tp'], 'value' => (int)$r['n'], 'color' => '#688ae8', 'title' => $r['tp'] . ': ' . $r['n'] . ' calls - click to filter', 'href' => $url(['topic' => $r['tp'], 'tq' => ''])];

	//per agent: ranking
	$agents = $all("select a, count(*) n, avg(total_score) av,
			100.0 * count(*) filter (where total_score >= 80) / count(*) ab, 100.0 * count(*) filter (where total_score < 60) / count(*) f,
			avg(customer_overall) sent, count(*) filter (where resolved = 'yes') ry, count(*) filter (where resolved is not null) rn from b group by a");
	//Bayesian shrinkage toward the average in range: shrunk = (n*avg + k*avg_all) / (n + k), k = 10
	$K = 10; $MIN_CALLS = 10; $dom_avg = $avg ?? 0.0;
	foreach ($agents as &$ag) { $ag['shrunk'] = ((int)$ag['n'] * (float)$ag['av'] + $K * $dom_avg) / ((int)$ag['n'] + $K); }
	unset($ag);
	usort($agents, function ($x, $y) use ($MIN_CALLS) {
		$rx = (int)$x['n'] >= $MIN_CALLS; $ry = (int)$y['n'] >= $MIN_CALLS;
		if ($rx !== $ry) return $rx ? -1 : 1;
		return (float)$y['shrunk'] <=> (float)$x['shrunk'];
	});
	$agent_ids = array_map(function ($a) { return (string)$a['a']; }, $agents);

	//talk-time split by agent (seconds summed, shown as 100% bars)
	$trows = [];
	$tt = [];
	foreach ($all("select a, sum(talk_agent_s) ta, sum(talk_customer_s) tc, sum(nontalk_s) nt from b where talk_agent_s is not null and talk_customer_s is not null group by a") as $r) $tt[(string)$r['a']] = $r;
	foreach ($agent_ids as $a) {
		if (!isset($tt[$a])) continue; $r = $tt[$a];
		$trows[] = ['label' => $alabel($a), 'href' => $url(['agent' => $a]), 'segs' => [
			['value' => $r['ta'], 'color' => ci_role_color('agent'), 'name' => 'Agent talk', 'unit' => svg_n($r['ta'] / 60, 0) . ' min', 'tc' => '#fff'],
			['value' => $r['tc'], 'color' => ci_role_color('customer'), 'name' => 'Customer talk', 'unit' => svg_n($r['tc'] / 60, 0) . ' min', 'tc' => '#16191f'],
			['value' => $r['nt'], 'color' => '#cfeef3', 'name' => 'Non-talk', 'unit' => svg_n((float)$r['nt'] / 60, 0) . ' min', 'tc' => '#16191f']]];
	}

	//item heat map: average points (0-100) per agent x item; strong = at least 75 points (Yes, or 4-5 on a 1-5 scale); hit rate (>= 80) kept in the tooltip
	$irows = $all("select b.a, i.item_key k, count(*) n, count(*) filter (where i.applicable) app, avg(i.points) filter (where i.applicable) av,
			count(*) filter (where i.applicable and i.points >= 75) strong, count(*) filter (where i.applicable and i.points >= 80) hit
		from v_pbx_ci_score_items i join b on b.score_uuid = i.score_uuid group by 1, 2");
	$orows = $all("select i.item_key k, count(*) n, count(*) filter (where i.applicable) app, avg(i.points) filter (where i.applicable) av,
			count(*) filter (where i.applicable and i.points >= 75) strong, count(*) filter (where i.applicable and i.points >= 80) hit
		from v_pbx_ci_score_items i join b on b.score_uuid = i.score_uuid group by 1");
	$ikeys = []; $cells = []; $ocells = [];
	foreach ($irows as $r) { $ikeys[$r['k']] = true; $cells[(string)$r['a']][$r['k']] = $r; }
	foreach ($orows as $r) { $ikeys[$r['k']] = true; $ocells[$r['k']] = $r; }
	$order = ['greeting', 'need', 'understanding', 'resolution', 'closing'];
	$ikeys = array_keys($ikeys); usort($ikeys, function ($a, $b) use ($order) { $x = array_search($a, $order); $y = array_search($b, $order); return ($x === false ? 99 : $x) <=> ($y === false ? 99 : $y) ?: strcmp($a, $b); });
	$hm_tip = function ($c) {
		if (!$c) return '';
		$app = (int)$c['app'];
		return $app > 0 ? ': avg ' . svg_n($c['av'], 1) . ' pts from ' . $app . ' scored calls; ' . ((int)$c['n'] - $app) . ' N/A; strong: ' . svg_n(100.0 * (int)$c['strong'] / $app, 0)
			. '% (strong = Yes for yes_no, answer 4-5 for scale_1_5); hit rate at 80+ pts: ' . svg_n(100.0 * (int)$c['hit'] / $app, 0) . '%'
			: ': no scored calls; ' . (int)$c['n'] . ' N/A';
	};
	$heat = []; $htit = []; $hrefs = []; $hbold = [];
	foreach ($agent_ids as $ri => $a) {
		$hrefs[$ri] = $url(['agent' => $a]);
		foreach ($ikeys as $ci => $kk) {
			$c = $cells[$a][$kk] ?? null;
			$heat[$ri][$ci] = ($c && (int)$c['app'] > 0) ? (float)$c['av'] : null;
			$htit[$ri][$ci] = $hm_tip($c);
		}
	}
	$ri = count($agent_ids);       // overall row (all agents in the current filter)
	$hrefs[$ri] = ''; $hbold[$ri] = true;
	foreach ($ikeys as $ci => $kk) { $c = $ocells[$kk] ?? null; $heat[$ri][$ci] = ($c && (int)$c['app'] > 0) ? (float)$c['av'] : null; $htit[$ri][$ci] = $hm_tip($c); }
	$heat_rows = array_merge(array_map($alabel, $agent_ids), ['All agents (average)']);

	//low-score queue
	$queue = $all("select b.score_uuid, b.call_uuid, b.call_start, b.a, b.total_score, b.g,
			(select points from v_pbx_ci_score_items i where i.score_uuid = b.score_uuid and i.item_key = 'resolution' and i.applicable) res_pts
		from b where b.reviewed_at is null
			and (b.total_score < 60 or exists (select 1 from v_pbx_ci_score_items i where i.score_uuid = b.score_uuid and i.item_key = 'resolution' and i.applicable and i.points < 50))
		order by b.total_score asc limit 50");

	//agent list for the filter
	$fa = $database->select("select distinct agent_extension a from v_pbx_ci_scores where domain_uuid = :d and agent_extension is not null order by 1", ['d' => $domain_uuid], 'all');
	if (!is_array($fa)) $fa = [];

	$fcats = $database->select("select distinct name from v_pbx_ci_call_categories where domain_uuid = :d order by 1", ['d' => $domain_uuid], 'all');
	if (!is_array($fcats)) $fcats = [];

	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);
	$document['title'] = 'Call Intelligence - reports';
	require_once "resources/header.php";
	echo pci_page_open('reports.php', 'Reports', '<span>' . pci_h($from) . ' to ' . pci_h($to) . '</span><span>' . pci_h($scored) . ' calls scored of ' . pci_h($recs) . ' recordings (' . pci_h($pct($cov)) . ' coverage)</span>');

	// ---- filters
	ob_start(); ?>
<form method="get" class="ci-filters">
	<?php if (count($allowed) > 1) { ?><label class="ci-field"><span>Domain</span><select class="ci-select" name="domain"><?php foreach ($allowed as $u => $nmx) echo '<option value="' . pci_h($u) . '"' . ($u === $domain_uuid ? ' selected' : '') . '>' . pci_h($nmx) . '</option>'; ?></select></label><?php } ?>
	<label class="ci-field"><span>From</span><input class="ci-input" type="date" name="from" value="<?php echo pci_h($from); ?>"></label>
	<label class="ci-field"><span>To</span><input class="ci-input" type="date" name="to" value="<?php echo pci_h($to); ?>"></label>
	<label class="ci-field"><span>Agent</span><select class="ci-select" name="agent"><option value="">All agents</option><?php foreach ($fa as $r) echo '<option value="' . pci_h($r['a']) . '"' . ((string)$r['a'] === $agent ? ' selected' : '') . '>' . pci_h($alabel($r['a'])) . '</option>'; ?></select></label>
	<label class="ci-field"><span>Trend by</span><select class="ci-select" name="bucket"><option value="day"<?php echo $bucket === 'day' ? ' selected' : ''; ?>>Day</option><option value="week"<?php echo $bucket === 'week' ? ' selected' : ''; ?>>Week</option></select></label>
	<label class="ci-field"><span>Grade</span><select class="ci-select" name="grade"><option value="">Any</option><?php foreach (['A', 'B', 'C', 'D', 'F'] as $g) echo '<option' . ($g === $grade ? ' selected' : '') . '>' . $g . '</option>'; ?></select></label>
	<label class="ci-field"><span>Category</span><select class="ci-select" name="cat"><option value="">Any category</option><?php foreach ($fcats as $r) echo '<option value="' . pci_h($r['name']) . '"' . ($r['name'] === $cat ? ' selected' : '') . '>' . pci_h($r['name']) . '</option>'; ?></select></label>
	<label class="ci-field"><span>Topic (exact)</span><input class="ci-input" type="text" name="topic" value="<?php echo pci_h($topic); ?>" placeholder="any topic"></label>
	<label class="ci-field"><span>Customer sentiment</span><select class="ci-select" name="sent"><option value="">Any</option><?php foreach (['pos' => 'Positive', 'neu' => 'Neutral', 'neg' => 'Negative'] as $v => $l) echo '<option value="' . $v . '"' . ($v === $sentf ? ' selected' : '') . '>' . $l . '</option>'; ?></select></label>
	<label class="ci-field"><span>Resolved</span><select class="ci-select" name="resolved"><option value="">Any</option><?php foreach (['yes' => 'Yes', 'no' => 'No', 'unclear' => 'Unclear'] as $v => $l) echo '<option value="' . $v . '"' . ($v === $resf ? ' selected' : '') . '>' . $l . '</option>'; ?></select></label>
	<div class="ci-actions"><input type="submit" class="ci-btn ci-btn-primary" value="Apply"><a class="ci-btn" href="<?php echo pci_h($url(['from' => $def_from, 'to' => $def_to, 'agent' => '', 'grade' => '', 'cat' => '', 'topic' => '', 'tq' => '', 'sent' => '', 'resolved' => '', 'bucket' => 'day'])); ?>">Clear</a></div>
</form>
<?php
	$chips = [];
	$chip = function ($label, $val, $over) use (&$chips, $url) { $chips[] = '<span class="ci-fchip">' . pci_h($label) . ': <b>' . pci_h($val) . '</b><a href="' . pci_h($url($over)) . '" title="Remove this filter" aria-label="Remove filter ' . pci_h($label) . '">&times;</a></span>'; };
	if ($from !== $def_from || $to !== $def_to) $chip('Dates', $from === $to ? $from : $from . ' to ' . $to, ['from' => $def_from, 'to' => $def_to, 'bucket' => 'day']);
	if ($agent !== '') $chip('Agent', $alabel($agent), ['agent' => '']);
	if ($grade !== '') $chip('Grade', $grade, ['grade' => '']);
	if ($cat !== '') $chip('Category', $cat, ['cat' => '']);
	if ($topic !== '') $chip('Topic', $topic, ['topic' => '']);
	if ($sentf !== '') $chip('Sentiment', ['pos' => 'Positive', 'neu' => 'Neutral', 'neg' => 'Negative'][$sentf], ['sent' => '']);
	if ($resf !== '') $chip('Resolved', ucfirst($resf), ['resolved' => '']);
	$chiphtml = $chips ? '<div class="ci-fchips"><span class="ci-muted">Active filters:</span>' . implode('', $chips) . '<a class="ci-fclear" href="' . pci_h($url(['from' => $def_from, 'to' => $def_to, 'agent' => '', 'grade' => '', 'cat' => '', 'topic' => '', 'tq' => '', 'sent' => '', 'resolved' => '', 'bucket' => 'day'])) . '">Clear all</a></div>' : '';
	echo '<div class="ci-grid">' . pci_card('Filters', $chiphtml . ob_get_clean(), 'ci-c12') . '</div>';

	if ($scored === 0) {
		echo '<div class="ci-grid">' . pci_card('No data', '<p class="ci-muted">No scored calls in this range.</p>', 'ci-c12') . '</div>';
	} else {
		// ---- KPIs
		$kp = function ($label, $html, $note = '', $href = '') {
			$t = $href !== '' ? 'a' : 'div';
			return '<' . $t . ' class="ci-kpi' . ($href !== '' ? ' ci-kpi-link' : '') . '"' . ($href !== '' ? ' href="' . pci_h($href) . '"' : '') . '><div class="ci-k">' . pci_h($label) . '</div><div class="ci-big">' . $html . '</div>' . ($note !== '' ? '<div class="ci-note">' . $note . '</div>' : '') . '</' . $t . '>';
		};
		$sk = ci_sent_class($k['sent']);
		echo '<div class="ci-kpis">'
			. $kp('Calls analysed', pci_h($scored), ($cov === null ? 'in this filter, of ' . pci_h($recs) . ' recordings in range' : pci_h($pct($cov)) . ' of ' . pci_h($recs) . ' recordings'), $curl())
			. $kp('Average score', pci_h(svg_n($avg, 1)) . ' ' . pci_grade_badge(svg_grade_for($avg), 'ci-grade-lg'), 'open these calls', $curl())
			. $kp('Resolved', pci_h((int)$k['rn'] > 0 ? svg_n(100.0 * (int)$k['ry'] / (int)$k['rn'], 0) . '%' : 'n/a'), (int)$k['rn'] . ' calls with a verdict - show the resolved ones', $url(['resolved' => 'yes']))
			. $kp('Customer sentiment', ci_sent_html($k['sent'], null, true), 'average, -5 to +5' . ($sk !== '' ? ' - show ' . ['pos' => 'positive', 'neu' => 'neutral', 'neg' => 'negative'][$sk] . ' calls' : ''), $sk !== '' ? $url(['sent' => $sk]) : '')
			. $kp('Non-talk', pci_h($k['nt'] === null ? 'n/a' : svg_n($k['nt'], 1) . '%'), 'average share of the call')
			. $kp('Interruptions', pci_h($k['intr'] === null ? 'n/a' : svg_n($k['intr'], 1)), 'average per call')
			. '</div>';

		// ---- charts, 4/4/4
		$per = $bucket === 'week' ? 'week' : 'day';
		$cb = []; $ab = [];
		$ah = [];
		foreach ($keys as $i => $kd) {
			$cn = $cnt_by[$kd] ?? 0;
			$cb[] = ['label' => $xl[$i], 'value' => $cn, 'color' => '#0972d3', 'title' => ($unit !== '' ? $unit . ' ' : '') . $kd . ': ' . $cn . ' calls' . ($cn > 0 ? ' - click to filter' : ''), 'href' => $cn > 0 ? $day_url($kd) : ''];
			$ab[] = $avg_by[$kd] ?? null; $ah[] = $cn > 0 ? $day_url($kd) : '';
		}
		$c1 = pci_card('Calls per ' . $per, svg_bars($cb, ['w' => 380, 'h' => 250, 'xtitle' => ucfirst($per) . ' (MM-DD)', 'ytitle' => 'Calls', 'int' => true, 'label' => 'calls per ' . $per]), 'ci-c4');
		$c2 = pci_card('Average score per ' . $per, svg_legend([['Average score', '#0972d3', 'line']]) . svg_lines([['name' => 'Average score', 'color' => '#0972d3', 'points' => $ab, 'hrefs' => $ah]],
			['x' => $xl, 'w' => 380, 'h' => 232, 'ymin' => 0, 'ymax' => 100, 'ystep' => 20, 'xtitle' => ucfirst($per) . ' (MM-DD)', 'ytitle' => 'Score', 'label' => 'average score per ' . $per]), 'ci-c4');
		$c3 = pci_card('Grade distribution', svg_bars($gbars, ['w' => 380, 'h' => 250, 'xtitle' => 'Grade', 'ytitle' => 'Calls', 'int' => true, 'label' => 'grade distribution']) . '<p class="ci-muted ci-small">' . pci_h(PCI_GRADE_NOTE) . '</p>', 'ci-c4');
		echo '<div class="ci-grid">' . $c1 . $c2 . $c3 . '</div>';

		$c4 = pci_card('Sentiment distribution', svg_bars($sbars, ['w' => 380, 'h' => 250, 'xtitle' => 'Customer sentiment', 'ytitle' => 'Calls', 'int' => true, 'label' => 'sentiment distribution']), 'ci-c4');
		$c5 = pci_card('Top categories', $cbars ? svg_hbars($cbars, ['w' => 380, 'xtitle' => 'Calls', 'int' => true, 'label' => 'top categories']) : '<p class="ci-muted">No categories matched in this range.</p>', 'ci-c4');
		$tform = '<form method="get" style="display:flex;gap:6px;align-items:center;margin:0 0 8px">';
		foreach ($F as $fk => $fv) {
			if ($fk === 'tq' || $fv === '' || $fv === null) continue;
			$tform .= '<input type="hidden" name="' . pci_h($fk) . '" value="' . pci_h($fv) . '">';
		}
		$tform .= '<input class="ci-input" type="text" name="tq" maxlength="100" value="' . pci_h($tq) . '" placeholder="Filter topics..." style="flex:1;min-width:0">'
			. '<input type="submit" class="ci-btn" value="Search">'
			. ($tq !== '' ? '<a class="ci-btn" href="' . pci_h($url(['tq' => ''])) . '">Clear</a>' : '') . '</form>';
		$tpager = '';
		if ($topic_total > 0) {
			$tpager = '<div class="ci-pager" style="padding:8px 0 0;border:0;justify-content:space-between">'
				. ($topic_page > 1 ? '<a href="' . pci_h($url(['topic_page' => $topic_page - 1])) . '">&laquo; Prev</a>' : '<span></span>')
				. '<span>Page ' . (int)$topic_page . ' of ' . (int)$topic_pages . ' (' . (int)$topic_total . ' topic' . ($topic_total === 1 ? '' : 's') . ')</span>'
				. ($topic_page < $topic_pages ? '<a href="' . pci_h($url(['topic_page' => $topic_page + 1])) . '">Next &raquo;</a>' : '<span></span>') . '</div>';
		}
		$c6 = pci_card('Topics', $tform . ($tbars ? svg_hbars($tbars, ['w' => 380, 'xtitle' => 'Calls', 'int' => true, 'label' => 'topics']) : '<p class="ci-muted">' . ($tq !== '' ? 'No topics match &ldquo;' . pci_h($tq) . '&rdquo;.' : 'No topics yet.') . '</p>') . $tpager
			. '<p class="ci-muted ci-small">Topics are 1&ndash;2 word labels; the model reuses an existing topic when one fits. Click a topic to filter.</p>', 'ci-c4');
		echo '<div class="ci-grid">' . $c4 . $c5 . $c6 . '</div>';

		// ---- talk-time split
		$b = $trows ? svg_legend([['Agent', ci_role_color('agent')], ['Customer', ci_role_color('customer')], ['Non-talk', '#cfeef3']]) . svg_stack($trows, ['w' => 1100, 'xtitle' => 'Share of call time', 'label' => 'talk time by agent'])
			: '<p class="ci-muted">No stereo recordings in this range.</p>';
		echo '<div class="ci-grid">' . pci_card('Talk-time split by agent', $b, 'ci-c12') . '</div>';

		// ---- agent ranking
		ob_start(); ?>
<div class="ci-tablewrap"><table class="ci-table" id="agent-table"><thead><tr><th>Rank</th><th>Agent</th><th class="ci-num">Calls (n)</th><th class="ci-num">Raw avg</th><th class="ci-num">Shrunk score</th><th>Grade</th><th class="ci-num">A-B share</th><th class="ci-num">F share</th><th>Customer sentiment</th><th class="ci-num">Resolved</th></tr></thead><tbody>
<?php $rank = 0; foreach ($agents as $a) { $ranked = (int)$a['n'] >= $MIN_CALLS; if ($ranked) $rank++; ?>
<tr><td><?php echo $ranked ? pci_h($rank) : '<span class="ci-muted" title="needs at least ' . (int)$MIN_CALLS . ' scored calls">&ndash;</span>'; ?></td>
	<td><a class="ci-agent-link" href="<?php echo pci_h($url(['agent' => $a['a']])); ?>" title="Filter by this agent"><?php echo pci_h($alabel($a['a'])); ?></a></td><td class="ci-num"><?php echo pci_h($a['n']); ?></td>
	<td class="ci-num"><?php echo pci_h(svg_n($a['av'], 1)); ?></td><td class="ci-num"><b><?php echo pci_h(svg_n($a['shrunk'], 1)); ?></b></td>
	<td><?php echo pci_grade_badge(svg_grade_for($a['shrunk'])); ?></td>
	<td class="ci-num"><?php echo pci_h($pct($a['ab'])); ?></td><td class="ci-num"><?php echo pci_h($pct($a['f'])); ?></td>
	<td><?php echo ci_sent_html($a['sent'], null, true); ?></td>
	<td class="ci-num"><?php echo pci_h((int)$a['rn'] > 0 ? svg_n(100.0 * (int)$a['ry'] / (int)$a['rn'], 0) . '%' : 'n/a'); ?></td></tr>
<?php } ?></tbody></table></div>
<p class="ci-muted ci-small" style="padding:12px 20px 4px">Sorted by shrunk score = (n &times; avg + <?php echo (int)$K; ?> &times; average in range) / (n + <?php echo (int)$K; ?>); the average in range is <?php echo pci_h(svg_n($dom_avg, 1)); ?>. Agents are ranked only with at least <?php echo (int)$MIN_CALLS; ?> scored calls in range; others are listed without a rank.</p>
<?php
		echo '<div class="ci-grid">' . pci_card('Agent ranking', ob_get_clean(), 'ci-c12 ci-flat') . '</div>';

		// ---- heat map
		$b = $ikeys ? '<div class="ci-chart-scroll">' . svg_heat($heat_rows, $ikeys, $heat, ['suffix' => '', 'titles' => $htit, 'row_hrefs' => $hrefs, 'bold_rows' => $hbold, 'label_w' => 170, 'cell_w' => max(70, min(200, intdiv(1020 - 170, max(1, count($ikeys))))), 'cell_h' => 34, 'label' => 'agents by items heat map']) . '</div>'
			. '<p class="ci-muted ci-small">Average points (0-100) per agent and item, from the scored calls where the item applied (yes/no: Yes = 100, No = 0; 1-5 scale: 1 = 0, 2 = 25, 3 = 50, 4 = 75, 5 = 100). Red is low, green is high; N/A calls are left out. Hover a cell for the number of calls and the share of strong answers (Yes, or 4-5). The bottom row is the average over all agents in the current filter. Click an agent to filter.</p>' : '<p class="ci-muted">No item data.</p>';
		echo '<div class="ci-grid">' . pci_card('Average points by agent and item', $b, 'ci-c12') . '</div>';
	}

	// ---- low-score queue
	ob_start(); ?>
<p class="ci-muted ci-small" style="padding:12px 20px 0">Score below 60 or a resolution miss, not yet reviewed, lowest first.</p>
<div class="ci-tablewrap"><table class="ci-table" id="queue"><thead><tr><th>Call start</th><th>Agent</th><th class="ci-num">Score</th><th>Grade</th><th class="ci-num">Resolution</th><th></th><th></th></tr></thead><tbody>
<?php foreach ($queue as $r) { ?>
<tr><td class="ci-nw"><?php echo pci_h(substr((string)$r['call_start'], 0, 16)); ?></td><td><?php echo pci_h($alabel($r['a'])); ?></td><td class="ci-num"><?php echo pci_h(svg_n($r['total_score'], 1)); ?></td>
	<td><?php echo pci_grade_badge($r['g']); ?></td><td class="ci-num"><?php echo pci_h($r['res_pts'] === null ? 'n/a' : svg_n($r['res_pts'], 0)); ?></td>
	<td><a href="call.php?id=<?php echo pci_h(urlencode($r['call_uuid'])); ?>">Open</a></td>
	<td><?php if ($can_review) { ?><form method="post" style="margin:0"><input type="hidden" name="score" value="<?php echo pci_h($r['score_uuid']); ?>"><input type="hidden" name="domain" value="<?php echo pci_h($domain_uuid); ?>">
		<?php foreach ($F as $fk => $fv) if ($fk !== 'domain' && $fv !== '') echo '<input type="hidden" name="' . pci_h($fk) . '" value="' . pci_h($fv) . '">'; ?>
		<input type="hidden" name="<?php echo pci_h($token['name']); ?>" value="<?php echo pci_h($token['hash']); ?>">
		<input type="submit" name="mark_reviewed" class="ci-btn ci-btn-sm" value="Mark reviewed"></form><?php } ?></td></tr>
<?php } if (!$queue) echo '<tr><td colspan="7" class="ci-empty">Nothing to review.</td></tr>'; ?>
</tbody></table></div>
<?php
	echo '<div class="ci-grid">' . pci_card('Low-score queue', ob_get_clean(), 'ci-c12 ci-flat') . '</div>';
	echo pci_page_close();
	require_once "resources/footer.php";
