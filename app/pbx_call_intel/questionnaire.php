<?php
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";
	require_once __DIR__ . "/resources/functions.php";

	if (!permission_exists('pbx_call_intel_view')) { echo "access denied"; exit; }

	$database = database::new();
	$domain_uuid = $_SESSION['domain_uuid'];
	$can_edit = permission_exists('pbx_call_intel_questionnaire_edit');
	pci_seed_questionnaire($database, $domain_uuid);
	$err = '';
	$err_uuid = '';
	$posted = [];      // rows as typed, shown again when validation fails

	if (!empty($_POST) && $can_edit) {
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) { message::add('Invalid token', 'negative'); header('Location: questionnaire.php'); exit; }
		$qid = $_POST['uuid'] ?? '';
		$str = function ($k) { $v = $_POST[$k] ?? []; return is_array($v) ? array_map(function ($x) { return is_scalar($x) ? (string)$x : ''; }, array_values($v)) : []; };
		$ids = $str('q_id'); $texts = $str('q_text'); $types = $str('q_type'); $weights = $str('q_weight'); $guides = $str('q_guidance');
		$qname = trim(is_scalar($_POST['name'] ?? null) ? (string)$_POST['name'] : '');
		$questions = []; $seen = [];
		foreach ($ids as $i => $idv) {
			$rowp = ['id' => trim($idv), 'text' => trim($texts[$i] ?? ''), 'type' => $types[$i] ?? 'yes_no', 'weight' => trim($weights[$i] ?? ''), 'guidance' => trim($guides[$i] ?? '')];
			$posted[] = $rowp;
			if ($err !== '') continue;
			$n = $i + 1;
			if ($rowp['id'] === '' || !preg_match('/^[a-z0-9_]+$/', $rowp['id'])) { $err = "Question $n: the id is required and may only contain a-z, 0-9 and _"; continue; }
			if (isset($seen[$rowp['id']])) { $err = "Question $n: duplicate id \"" . $rowp['id'] . "\""; continue; }
			$seen[$rowp['id']] = true;
			if ($rowp['text'] === '') { $err = "Question $n (" . $rowp['id'] . "): the question text is required"; continue; }
			if (!in_array($rowp['type'], ['yes_no', 'scale_1_5'], true)) { $err = "Question $n (" . $rowp['id'] . "): type must be yes_no or scale_1_5"; continue; }
			if (!is_numeric($rowp['weight']) || (float)$rowp['weight'] <= 0) { $err = "Question $n (" . $rowp['id'] . "): weight must be a number greater than 0"; continue; }
			$w = (float)$rowp['weight']; $w = ($w == floor($w) && $w < 1000000) ? (int)$w : $w;
			$item = ['id' => $rowp['id'], 'text' => $rowp['text'], 'type' => $rowp['type'], 'weight' => $w];
			if ($rowp['guidance'] !== '') $item['guidance'] = mb_substr($rowp['guidance'], 0, 2000);
			$questions[] = $item;
		}
		if (!pci_is_uuid($qid)) { $err = 'Invalid id'; }
		elseif ($err === '' && !$questions) { $err = 'Add at least one question'; }
		elseif ($err === '' && $qname === '') { $err = 'The questionnaire needs a name'; }
		if ($err === '') {
			$def = ['name' => mb_substr($qname, 0, 120), 'questions' => $questions];
			$database->execute("update v_pbx_ci_questionnaires set definition = cast(:j as jsonb), name = :n, update_date = now() where uuid = :u and domain_uuid = :d",
				['j' => json_encode($def, JSON_UNESCAPED_UNICODE), 'n' => $def['name'], 'u' => $qid, 'd' => $domain_uuid]);
			pci_audit($database, $domain_uuid, 'questionnaire_update', $qid, ['questions' => count($questions), 'weights' => array_column($questions, 'weight', 'id'), 'guidance' => count(array_filter($questions, function ($x) { return isset($x['guidance']); }))]);
			message::add('Updated');
			header('Location: questionnaire.php'); exit;
		}
		$err_uuid = $qid;
	}

	$qs = $database->select("select uuid, name, definition from v_pbx_ci_questionnaires where domain_uuid = :d order by insert_date", ['d' => $domain_uuid], 'all');
	if (!is_array($qs)) $qs = [];
	$object = new token; $token = $object->create($_SERVER['PHP_SELF']);

	$qrow = function ($r, $dis) {
		$t = $r['type'] ?? 'yes_no';
		$del = $dis === '' ? '<button type="button" class="ci-btn ci-btn-sm ci-btn-danger ci-qdel" title="Remove this question">Remove</button>' : '';
		return '<div class="ci-qitem">'
			. '<div class="ci-qitem-h"><span class="ci-qnum"></span>' . $del . '</div>'
			. '<div class="ci-qgrid">'
				. '<div class="ci-qfield ci-qfield-full"><label>Question</label><textarea class="ci-textarea" name="q_text[]" rows="2" required' . $dis . '>' . pci_h($r['text'] ?? '') . '</textarea></div>'
				. '<div class="ci-qfield"><label>Id (a-z, 0-9, _)</label><input class="ci-input" type="text" name="q_id[]" value="' . pci_h($r['id'] ?? '') . '" pattern="[a-z0-9_]+" required' . $dis . '></div>'
				. '<div class="ci-qfield"><label>Answer type</label><select class="ci-select" name="q_type[]"' . $dis . '>'
					. '<option value="yes_no"' . ($t === 'yes_no' ? ' selected' : '') . '>Yes / No (0 or 100)</option>'
					. '<option value="scale_1_5"' . ($t === 'scale_1_5' ? ' selected' : '') . '>Scale 1&ndash;5 (1 = worst, 5 = best)</option></select></div>'
				. '<div class="ci-qfield"><label>Weight</label><input class="ci-input" type="number" min="0.1" step="0.5" name="q_weight[]" value="' . pci_h($r['weight'] ?? 1) . '" required' . $dis . '><div class="ci-hint">Weight 1 is normal. Weight 3 counts three times as much.</div></div>'
				. '<div class="ci-qfield ci-qfield-full"><label>Guidance for the scorer (optional)</label><textarea class="ci-textarea" name="q_guidance[]" rows="3" placeholder="What should the scorer look for to award a Yes / a high score?"' . $dis . '>' . pci_h($r['guidance'] ?? '') . '</textarea></div>'
			. '</div>'
			. '</div>';
	};

	$document['title'] = 'Call Intelligence - questionnaire';
	require_once "resources/header.php";
?>
<?php echo pci_page_open('questionnaire.php', 'Questionnaire', 'Scoring questionnaire'); ?>
<?php if ($err !== '') echo '<div class="ci-err">' . pci_h($err) . '</div>'; ?>
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-h"><h2>How the score is calculated</h2></div><div class="ci-card-b ci-explain">
	<p>Every call is scored by an AI model that answers each question below from the transcript. The final score is a number from 0 to 100.</p>
	<div class="ci-help-grid">
		<div class="ci-help-step">
			<h3>1. Each question earns 0&ndash;100 points</h3>
			<table><tr><th>Answer type</th><th>Points</th></tr>
				<tr><td>Yes / No</td><td>Yes = 100, No = 0</td></tr>
				<tr><td>Scale 1&ndash;5</td><td>(answer &minus; 1) &divide; 4 &times; 100: 1 = 0, 2 = 25, 3 = 50, 4 = 75, 5 = 100</td></tr></table>
		</div>
		<div class="ci-help-step">
			<h3>2. Weights combine them</h3>
			<p class="ci-formula">Final score = sum(weight &times; points) &divide; sum(weights).</p>
			<p>A question that does not apply to the call (N/A) drops out of both sums. A higher weight means the question counts more: a question with weight 3 counts three times as much as a question with weight 1.</p>
		</div>
		<div class="ci-help-step">
			<h3>3. Letter grade</h3>
			<p>A = 90 or more, B = 80&ndash;89, C = 70&ndash;79, D = 60&ndash;69, F = below 60.</p>
		</div>
	</div>
	<div class="ci-help-grid2">
		<div>
			<h3>Guidance for the scorer</h3>
			<p>The optional guidance text is sent to the AI scorer together with the question. Use it to define what counts: what must be heard to award a <i>Yes</i>, or what each step of the 1&ndash;5 scale means. Clear guidance makes scores more consistent from call to call. Changes apply to calls scored after you save; already scored calls keep their score until they are re-scored.</p>
		</div>
		<div>
			<h3>Suggested anchors for a 1&ndash;5 question (for example understanding)</h3>
			<p>1 = dismissive, rushed or interrupts the customer &middot; 2 = minimal acknowledgement, scripted &middot; 3 = polite and standard, listens without much warmth &middot; 4 = names the customer's concern and reassures them &middot; 5 = consistently patient, reflects what the customer said and follows through on it.</p>
		</div>
	</div>
</div></section></div>
<?php foreach ($qs as $q) {
	$def = json_decode($q['definition'], true);
	$rows = ($err_uuid === $q['uuid'] && $posted) ? $posted : (is_array($def['questions'] ?? null) ? $def['questions'] : []);
	$qname = ($err_uuid === $q['uuid'] && isset($_POST['name'])) ? (string)$_POST['name'] : (string)($def['name'] ?? $q['name']);
	$dis = $can_edit ? '' : ' disabled'; ?>
<form method="post" class="ci-qform">
<div class="ci-grid"><section class="ci-card ci-c12"><div class="ci-card-h"><h2>Scoring questionnaire</h2></div><div class="ci-card-b">
	<div class="ci-qname"><label for="q_name">Questionnaire name</label><input class="ci-input" id="q_name" type="text" name="name" value="<?php echo pci_h($qname); ?>" required<?php echo $dis; ?>></div>
	<div class="ci-qrows"><?php foreach ($rows as $r) if (is_array($r)) echo $qrow($r, $dis); ?></div>
	<template class="ci-qtpl"><?php echo $qrow(['id' => '', 'text' => '', 'type' => 'yes_no', 'weight' => 1, 'guidance' => ''], $dis); ?></template>
	<input type="hidden" name="uuid" value="<?php echo pci_h($q['uuid']); ?>">
	<input type="hidden" name="<?php echo pci_h($token['name']); ?>" value="<?php echo pci_h($token['hash']); ?>">
	<?php if ($can_edit) echo '<div class="ci-qactions"><button type="button" class="ci-btn ci-qadd">+ Add question</button><button type="submit" class="ci-btn ci-btn-primary">Save changes</button><p class="ci-muted ci-small ci-note">The id names the question in stored results; keep it stable once calls have been scored with it.</p></div>'; ?>
</div></section></div>
</form>
<?php } ?>
<?php echo pci_page_close(); ?>
<script>
(function () {
	function renumber(box) {
		if (!box) return;
		box.querySelectorAll('.ci-qitem').forEach(function (it, i) {
			var n = it.querySelector('.ci-qnum');
			if (n) n.textContent = 'Question ' + (i + 1);
		});
	}
	document.querySelectorAll('.ci-qrows').forEach(renumber);
	document.addEventListener('click', function (e) {
		var t = e.target;
		var del = t.closest ? t.closest('.ci-qdel') : null;
		if (del) {
			var r = del.closest('.ci-qitem');
			if (r) { var box = r.parentNode; box.removeChild(r); renumber(box); }
			return;
		}
		var add = t.closest ? t.closest('.ci-qadd') : null;
		if (add) {
			var f = add.closest('form'), tpl = f.querySelector('template.ci-qtpl'), box = f.querySelector('.ci-qrows');
			if (!tpl || !box) return;
			var d = document.createElement('div'); d.innerHTML = tpl.innerHTML.trim();
			var row = d.querySelector('.ci-qitem') || d.firstElementChild;
			box.appendChild(row); renumber(box);
			var ta = row.querySelector('.ci-textarea'); if (ta) ta.focus();
		}
	});
})();
</script>
<?php require_once "resources/footer.php"; ?>
