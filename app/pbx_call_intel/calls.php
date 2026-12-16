<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";
	require_once __DIR__ . "/resources/svg.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];

	//filters (validated, bound)
	$gs = function ($k) { return (isset($_GET[$k]) && is_string($_GET[$k])) ? trim($_GET[$k]) : ''; };
	$q = mb_substr($gs('q'), 0, 100);
	$vd = function ($v) { return (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $v : ''; };
	$from = $vd($gs('from'));
	$to = $vd($gs('to'));
	$agent = preg_replace('/[^0-9A-Za-z_*#+-]/', '', $gs('agent'));
	$grade = in_array($gs('grade'), ['A', 'B', 'C', 'D', 'F', 'none'], true) ? $gs('grade') : '';
	$resolved = in_array($gs('resolved'), ['yes', 'no', 'unclear'], true) ? $gs('resolved') : '';
	$cat = mb_substr($gs('cat'), 0, 100);
	$topicf = mb_substr($gs('topic'), 0, 200);
	$sentf = in_array($gs('sent'), ['pos', 'neu', 'neg'], true) ? $gs('sent') : '';
	$kind = in_array($gs('kind'), ['external', 'internal'], true) ? $gs('kind') : '';
	$min_dur = pci_parse_dur($gs('min_dur')); $max_dur = pci_parse_dur($gs('max_dur'));
	$min_score = is_numeric($gs('min_score')) ? (float)$gs('min_score') : null;
	$max_score = is_numeric($gs('max_score')) ? (float)$gs('max_score') : null;
	$page = (ctype_digit($gs('page')) && (int)$gs('page') > 0) ? (int)$gs('page') : 1;
	$per = 25;

	//sortable columns: key => [label, order-by expression]
	$cols = [
		'ts' => ['Timestamp', 'c.start_stamp'], 'agent' => ['Agent', 'lower(e.agent_name), c.agent_extension'], 'dir' => ['Direction', 'c.direction'],
		'dur' => ['Duration', 'c.duration_s'], 'grade' => ['Grade', 's.total_score'], 'res' => ['Resolved', 'i.resolved'], 'topic' => ['Topic', 'lower(i.topic)'],
		'summary' => ['Summary', null], 'sent' => ['Customer sentiment', 'q.customer_overall'], 'cats' => ['Categories', null], 'int' => ['Internal', 'c.internal'],
	];
	$sort = (isset($cols[$gs('sort')]) && $cols[$gs('sort')][1] !== null) ? $gs('sort') : 'ts';
	$dir = $gs('dir') === 'asc' ? 'asc' : 'desc';

	$sql = "select c.uuid, c.status, c.internal, c.start_stamp, c.duration_s, c.agent_extension, c.direction, s.total_score, s.grade, e.agent_name, tl.agent_label, tl.agent_label_source,
			i.summary, i.topic, i.resolved, q.customer_overall, q.trend,
			(select string_agg(cc.name, '|' order by cc.name) from v_pbx_ci_call_categories cc where cc.call_uuid = c.uuid) cats
		from v_pbx_ci_calls c
		left join lateral (select effective_caller_id_name agent_name from v_extensions where domain_uuid = c.domain_uuid and extension = c.agent_extension limit 1) e on true
		left join lateral (select agent_label, agent_label_source from v_pbx_ci_transcripts where call_uuid = c.uuid order by insert_date desc limit 1) tl on true
		left join lateral (select total_score, grade from v_pbx_ci_scores where call_uuid = c.uuid order by insert_date desc limit 1) s on true
		left join v_pbx_ci_insights i on i.call_uuid = c.uuid
		left join v_pbx_ci_sentiment_q q on q.call_uuid = c.uuid
		where c.domain_uuid = :d and c.duration_s >= 60 and c.status in ('done', 'internal')";
	$p = ['d' => $domain_uuid];
	if ($q !== '') {
		$like = '%' . addcslashes($q, '%_\\') . '%';
		$sql .= " and (coalesce(e.agent_name, '') ilike :q1 or coalesce(c.agent_extension, '') ilike :q2 or coalesce(i.topic, '') ilike :q3 or coalesce(i.summary, '') ilike :q4)";
		$p['q1'] = $p['q2'] = $p['q3'] = $p['q4'] = $like;
	}
	if ($from !== '') { $sql .= " and c.start_stamp >= cast(:from as date)"; $p['from'] = $from; }
	if ($to !== '') { $sql .= " and c.start_stamp < cast(:to as date) + 1"; $p['to'] = $to; }
	if ($agent !== '') { $sql .= " and c.agent_extension = :agent"; $p['agent'] = $agent; }
	if ($grade === 'none') $sql .= " and s.total_score is null";
	elseif ($grade !== '') {
		$sql .= " and s.total_score is not null and coalesce(s.grade, case when round(s.total_score, 1) >= 90 then 'A' when round(s.total_score, 1) >= 80 then 'B' when round(s.total_score, 1) >= 70 then 'C' when round(s.total_score, 1) >= 60 then 'D' else 'F' end) = :grade";
		$p['grade'] = $grade;
	}
	if ($resolved !== '') { $sql .= " and i.resolved = :res"; $p['res'] = $resolved; }
	if ($topicf !== '') { $sql .= " and lower(trim(i.topic)) = lower(trim(cast(:topic as text)))"; $p['topic'] = $topicf; }
	if ($cat !== '') { $sql .= " and exists (select 1 from v_pbx_ci_call_categories cx where cx.call_uuid = c.uuid and cx.name = :cat)"; $p['cat'] = $cat; }
	if ($sentf === 'pos') $sql .= " and q.customer_overall >= " . CI_SENT_T;
	if ($sentf === 'neg') $sql .= " and q.customer_overall <= " . -CI_SENT_T;
	if ($sentf === 'neu') $sql .= " and q.customer_overall > " . -CI_SENT_T . " and q.customer_overall < " . CI_SENT_T;
	if ($min_dur !== null) { $sql .= " and c.duration_s >= :mind"; $p['mind'] = $min_dur; }
	if ($max_dur !== null) { $sql .= " and c.duration_s <= :maxd"; $p['maxd'] = $max_dur; }
	if ($min_score !== null) { $sql .= " and s.total_score >= :minsc"; $p['minsc'] = $min_score; }
	if ($max_score !== null) { $sql .= " and s.total_score <= :maxsc"; $p['maxsc'] = $max_score; }
	if ($kind === 'internal') $sql .= " and c.internal";
	if ($kind === 'external') $sql .= " and not c.internal";
	$total = (int)$database->select("select count(*) from (" . $sql . ") q", $p, 'column');
	$pages = max(1, (int)ceil($total / $per));
	if ($page > $pages) $page = $pages;
	$sql .= " order by " . implode(', ', array_map(function ($x) use ($dir) { return trim($x) . ' ' . $dir . ' nulls last'; }, explode(',', $cols[$sort][1]))) . ", c.start_stamp desc limit $per offset " . (($page - 1) * $per);
	$rows = $database->select($sql, $p, 'all');
	if (!is_array($rows)) $rows = [];

	$base = ['q' => $q, 'from' => $from, 'to' => $to, 'agent' => $agent, 'grade' => $grade, 'resolved' => $resolved, 'cat' => $cat, 'topic' => $topicf, 'sent' => $sentf, 'kind' => $kind,
		'min_dur' => $gs('min_dur'), 'max_dur' => $gs('max_dur'), 'min_score' => $min_score, 'max_score' => $max_score];
	$qs = function ($over = []) use ($base, $sort, $dir) {
		$a = array_merge($base, ['sort' => $sort, 'dir' => $dir], $over);
		return 'calls.php?' . http_build_query(array_filter($a, function ($v) { return $v !== '' && $v !== null; }));
	};

	$agents = $database->select("select c.agent_extension ext, max(e.effective_caller_id_name) nm from v_pbx_ci_calls c
		left join v_extensions e on e.domain_uuid = c.domain_uuid and e.extension = c.agent_extension
		where c.domain_uuid = :d and c.agent_extension is not null group by 1 order by 1", ['d' => $domain_uuid], 'all');
	if (!is_array($agents)) $agents = [];
	$catnames = $database->select("select distinct name from v_pbx_ci_call_categories where domain_uuid = :d order by 1", ['d' => $domain_uuid], 'all');
	if (!is_array($catnames)) $catnames = [];

	$document['title'] = 'Call Intelligence';
	require_once "resources/header.php";
	$opt = function ($v, $label, $cur) { return '<option value="' . pci_h($v) . '"' . ((string)$v === (string)$cur ? ' selected' : '') . '>' . pci_h($label) . '</option>'; };
	echo pci_page_open('calls.php', 'Calls', '<span>' . pci_h($total) . ' call' . ($total === 1 ? '' : 's') . ' match</span>');

	// filter bar
	ob_start(); ?>
<form method="get" class="ci-filters">
	<label class="ci-field ci-f-wide"><span>Search (agent, topic, summary)</span><input class="ci-input" type="search" name="q" value="<?php echo pci_h($q); ?>" placeholder="Search calls"></label>
	<label class="ci-field"><span>From</span><input class="ci-input" type="date" name="from" value="<?php echo pci_h($from); ?>"></label>
	<label class="ci-field"><span>To</span><input class="ci-input" type="date" name="to" value="<?php echo pci_h($to); ?>"></label>
	<label class="ci-field"><span>Agent</span><select class="ci-select" name="agent"><?php echo $opt('', 'All agents', $agent);
		foreach ($agents as $a) echo $opt($a['ext'], trim((string)$a['nm']) !== '' ? $a['nm'] . ' (' . $a['ext'] . ')' : $a['ext'], $agent); ?></select></label>
	<label class="ci-field"><span>Grade</span><select class="ci-select" name="grade"><?php echo $opt('', 'Any grade', $grade);
		foreach (['A', 'B', 'C', 'D', 'F'] as $g) echo $opt($g, $g, $grade); echo $opt('none', 'Not scored', $grade); ?></select></label>
	<label class="ci-field"><span>Resolved</span><select class="ci-select" name="resolved"><?php echo $opt('', 'Any', $resolved) . $opt('yes', 'Yes', $resolved) . $opt('no', 'No', $resolved) . $opt('unclear', 'Unclear', $resolved); ?></select></label>
	<label class="ci-field"><span>Category</span><select class="ci-select" name="cat"><?php echo $opt('', 'Any category', $cat); foreach ($catnames as $c) echo $opt($c['name'], $c['name'], $cat); ?></select></label>
	<label class="ci-field"><span>Topic (exact)</span><input class="ci-input" type="text" name="topic" value="<?php echo pci_h($topicf); ?>" placeholder="any topic"></label>
	<label class="ci-field"><span>Customer sentiment</span><select class="ci-select" name="sent"><?php echo $opt('', 'Any', $sentf) . $opt('pos', 'Positive', $sentf) . $opt('neu', 'Neutral', $sentf) . $opt('neg', 'Negative', $sentf); ?></select></label>
	<label class="ci-field"><span>Calls</span><select class="ci-select" name="kind"><?php echo $opt('', 'All', $kind) . $opt('external', 'External', $kind) . $opt('internal', 'Internal', $kind); ?></select></label>
	<label class="ci-field"><span>Min duration (s or m:ss)</span><input class="ci-input" type="text" name="min_dur" value="<?php echo pci_h($gs('min_dur')); ?>" placeholder="0:00"></label>
	<label class="ci-field"><span>Max duration (s or m:ss)</span><input class="ci-input" type="text" name="max_dur" value="<?php echo pci_h($gs('max_dur')); ?>"></label>
	<label class="ci-field"><span>Min score</span><input class="ci-input" type="text" name="min_score" value="<?php echo pci_h($min_score ?? ''); ?>"></label>
	<label class="ci-field"><span>Max score</span><input class="ci-input" type="text" name="max_score" value="<?php echo pci_h($max_score ?? ''); ?>"></label>
	<input type="hidden" name="sort" value="<?php echo pci_h($sort); ?>"><input type="hidden" name="dir" value="<?php echo pci_h($dir); ?>">
	<div class="ci-actions"><input type="submit" class="ci-btn ci-btn-primary" value="Filter"><a class="ci-btn" href="calls.php">Clear</a></div>
</form>
<?php
	$chips = [];
	foreach (['from' => ['From', $from], 'to' => ['To', $to], 'agent' => ['Agent', $agent], 'grade' => ['Grade', $grade], 'resolved' => ['Resolved', $resolved], 'cat' => ['Category', $cat], 'topic' => ['Topic', $topicf],
		'sent' => ['Sentiment', ['pos' => 'Positive', 'neu' => 'Neutral', 'neg' => 'Negative'][$sentf] ?? ''], 'kind' => ['Calls', $kind]] as $ck => [$cl, $cv])
		if ($cv !== '') $chips[] = '<span class="ci-fchip">' . pci_h($cl) . ': <b>' . pci_h($cv) . '</b><a href="' . pci_h($qs([$ck => '', 'page' => 1])) . '" title="Remove this filter" aria-label="Remove filter ' . pci_h($cl) . '">&times;</a></span>';
	$chiphtml = $chips ? '<div class="ci-fchips"><span class="ci-muted">Active filters:</span>' . implode('', $chips) . '<a class="ci-fclear" href="calls.php">Clear all</a></div>' : '';
	echo pci_card('Filters', $chiphtml . ob_get_clean(), 'ci-c12');
	echo '<div class="ci-gap"></div>';

	// table card
	$menu = '<details class="ci-cols"><summary class="ci-btn ci-btn-sm">Columns</summary><div class="ci-cols-menu" id="ci-colmenu">';
	foreach ($cols as $k => $c) $menu .= '<label><input type="checkbox" data-col="' . pci_h($k) . '" checked> ' . pci_h($c[0]) . '</label>';
	$menu .= '</div></details>';

	ob_start(); ?>
<div class="ci-tablewrap"><table class="ci-table" id="ci-calls">
<thead><tr>
<?php foreach ($cols as $k => $c) {
	$num = in_array($k, ['dur'], true) ? ' ci-num' : '';
	if ($c[1] === null) { echo '<th data-col="' . pci_h($k) . '" class="' . trim($num) . '">' . pci_h($c[0]) . '</th>'; continue; }
	$nd = ($sort === $k && $dir === 'asc') ? 'desc' : ($sort === $k ? 'asc' : ($k === 'ts' ? 'desc' : 'asc'));
	$arrow = $sort === $k ? ($dir === 'asc' ? ' &#9650;' : ' &#9660;') : '';
	echo '<th data-col="' . pci_h($k) . '" class="' . trim($num . ($sort === $k ? ' ci-sorted' : '')) . '"' . ($sort === $k ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '')
		. '><a href="' . pci_h($qs(['sort' => $k, 'dir' => $nd, 'page' => 1])) . '">' . pci_h($c[0]) . $arrow . '</a></th>';
} ?>
</tr></thead><tbody>
<?php foreach ($rows as $r) {
	$g = $r['total_score'] === null ? '' : ($r['grade'] ?: svg_grade_for($r['total_score']));
	$ext = trim((string)$r['agent_extension']); $suffix = $ext !== '' ? ' (' . $ext . ')' : '';
	$who = trim((string)$r['agent_name']) !== '' ? $r['agent_name'] . $suffix : ($ext !== '' ? $ext : 'Agent');
	if (in_array((string)($r['agent_label_source'] ?? ''), ['spoken_known', 'neutral'], true) && trim((string)$r['agent_label']) !== '') $who = $r['agent_label'] . $suffix;
	elseif (trim((string)($r['agent_label'] ?? '')) !== '' && trim((string)$r['agent_name']) === '' && trim((string)$r['agent_label']) !== 'Agent') $who = $r['agent_label'] . $suffix;
	$internal = ($r['internal'] === true || $r['internal'] === 't');
	$link = 'call.php?id=' . urlencode($r['uuid']);
	$sum = trim((string)$r['summary']); ?>
<tr>
	<td data-col="ts" class="ci-nw"><a href="<?php echo pci_h($link); ?>"><?php echo pci_h(substr((string)$r['start_stamp'], 0, 16)); ?></a></td>
	<td data-col="agent"><?php echo pci_h($who); ?></td>
	<td data-col="dir"><?php echo pci_h(ucfirst((string)$r['direction'])); ?></td>
	<td data-col="dur" class="ci-num"><?php echo pci_h(pci_fmt_time($r['duration_s'])); ?></td>
	<td data-col="grade" class="ci-nw"><?php if ($g !== '') echo pci_grade_badge($g) . ' <span class="ci-muted">' . pci_h(svg_n($r['total_score'], 1)) . '</span>'; else echo '<span class="ci-muted" title="' . pci_h($r['status']) . '">&ndash;</span>'; ?></td>
	<td data-col="res"><?php echo in_array($r['resolved'], ['yes', 'no', 'unclear'], true) ? '<span class="ci-res ci-res-' . pci_h($r['resolved']) . '">' . pci_h(ucfirst($r['resolved'])) . '</span>' : '<span class="ci-muted">&ndash;</span>'; ?></td>
	<td data-col="topic"><?php echo pci_h($r['topic']); ?></td>
	<td data-col="summary" class="ci-sum" title="<?php echo pci_h($sum); ?>"><?php echo pci_h(mb_strimwidth($sum, 0, 90, '…')); ?></td>
	<td data-col="sent"><?php echo ci_sent_html($r['customer_overall'], $r['trend'], true); ?></td>
	<td data-col="cats"><?php if ($r['cats'] !== null && $r['cats'] !== '') foreach (explode('|', $r['cats']) as $cn) echo pci_tag($cn, 'ci-tag-cat'); ?></td>
	<td data-col="int"><?php echo $internal ? pci_tag('Internal') : ''; ?></td>
</tr>
<?php } if (!$rows) echo '<tr><td colspan="' . count($cols) . '" class="ci-empty">No calls match.</td></tr>'; ?>
</tbody></table></div>
<div class="ci-pager">
<?php if ($page > 1) echo '<a href="' . pci_h($qs(['page' => $page - 1])) . '">&laquo; Prev</a>'; ?>
<span>Page <?php echo (int)$page; ?> of <?php echo (int)$pages; ?> (<?php echo (int)$total; ?> calls)</span>
<?php if ($page < $pages) echo '<a href="' . pci_h($qs(['page' => $page + 1])) . '">Next &raquo;</a>'; ?>
</div>
<?php
	echo pci_card('Calls', ob_get_clean(), 'ci-c12 ci-flat', $menu);
	echo pci_page_close();
?>
<script>
(function () {   // column visibility, remembered in this browser
	var KEY = 'ci_calls_cols_v1', tbl = document.getElementById('ci-calls'), menu = document.getElementById('ci-colmenu');
	if (!tbl || !menu) return;
	var st = {}; try { st = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { st = {}; }
	function apply() {
		var boxes = menu.querySelectorAll('input[data-col]');
		for (var i = 0; i < boxes.length; i++) {
			var c = boxes[i].getAttribute('data-col'), on = st[c] !== false; boxes[i].checked = on;
			var cells = tbl.querySelectorAll('[data-col="' + c + '"]');
			for (var k = 0; k < cells.length; k++) cells[k].style.display = on ? '' : 'none';
		}
	}
	menu.addEventListener('change', function (e) {
		var c = e.target.getAttribute('data-col'); if (!c) return;
		st[c] = e.target.checked; try { localStorage.setItem(KEY, JSON.stringify(st)); } catch (x) {}
		apply();
	});
	apply();
})();
</script>
<?php require_once "resources/footer.php"; ?>
