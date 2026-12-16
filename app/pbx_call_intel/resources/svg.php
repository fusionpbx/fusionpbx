<?php
// Server-rendered SVG helpers for pbx_call_intel. No CDN, no JS library. Every dynamic value is escaped (pci_h / numeric casts).
// Tooltips are <title> children. Charts scale with the card (viewBox, width:100%). Elements with data-seek="<seconds>" and
// svg.ci-seekchart are wired by the inline JS on the call page. Classes are .ci- prefixed and styled by resources/pca.css.

if (!function_exists('pci_h')) { require_once __DIR__ . '/functions.php'; }

const CI_AX = '#5f6b7a';      // axis text
const CI_AXT = '#414d5c';     // axis titles
const CI_GRID = '#e9ebed';    // gridlines
const CI_LINE = '#aab7b8';    // axis lines

function svg_color($c, $fallback = '#888888') {
	if (!is_string($c)) return $fallback;
	return (preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) || preg_match('/^hsl\(\d{1,3},\s?\d{1,3}%,\s?\d{1,3}%\)$/', $c)) ? $c : $fallback;
}
function svg_n($v, $d = 2) { $t = number_format((float)$v, $d, '.', ''); return strpos($t, '.') !== false ? rtrim(rtrim($t, '0'), '.') : $t; }

function svg_grade_color($g) { return ['A' => '#1d8102', 'B' => '#6aa84f', 'C' => '#f2c230', 'D' => '#f08a24', 'F' => '#d13212'][$g] ?? '#8d99a8'; }
function svg_grade_for($score) {
	if ($score === null || $score === '') return '';
	$s = round((float)$score, 1);
	return $s >= 90 ? 'A' : ($s >= 80 ? 'B' : ($s >= 70 ? 'C' : ($s >= 60 ? 'D' : 'F')));
}

// speaker colours: agent purple, customer amber, IVR red, any other speaker olive / orange / magenta
function ci_role_color($role, $i = 0) {
	if ($role === 'agent') return 'hsl(272,100%,50%)';
	if ($role === 'customer') return 'hsl(45,100%,50%)';
	if ($role === 'ivr') return 'hsl(354,50%,50%)';
	$o = ['hsl(75,60%,40%)', 'hsl(28,100%,50%)', 'hsl(320,100%,45%)'];
	return $o[((int)$i) % 3];
}

// red (-1) - grey (0) - green (+1)
function svg_sent_color($s) {
	$s = max(-1.0, min(1.0, (float)$s));
	$g = [150, 150, 150]; $t = $s < 0 ? [217, 54, 62] : [46, 157, 79]; $k = abs($s);
	return sprintf('#%02x%02x%02x', $g[0] + ($t[0] - $g[0]) * $k, $g[1] + ($t[1] - $g[1]) * $k, $g[2] + ($t[2] - $g[2]) * $k);
}
// 0..100 -> red - amber - green
function svg_pct_color($p) {
	$p = max(0.0, min(100.0, (float)$p)) / 100.0;
	$stops = [[209, 50, 18], [242, 194, 48], [29, 129, 2]];
	$i = $p < 0.5 ? 0 : 1; $k = ($p - $i * 0.5) * 2;
	$a = $stops[$i]; $b = $stops[$i + 1];
	return sprintf('#%02x%02x%02x', $a[0] + ($b[0] - $a[0]) * $k, $a[1] + ($b[1] - $a[1]) * $k, $a[2] + ($b[2] - $a[2]) * $k);
}

// ---------- sentiment icons (small inline SVG) ----------
const CI_SENT_T = 0.5;   // on the -5..+5 scale: >= +0.5 positive, <= -0.5 negative, else neutral
function ci_sent_class($v) {
	if ($v === null || $v === '') return '';
	$v = (float)$v;
	return $v >= CI_SENT_T ? 'pos' : ($v <= -CI_SENT_T ? 'neg' : 'neu');
}
function ci_sent_icon($cls, $size = 16, $tip = '') {
	if (!in_array($cls, ['pos', 'neu', 'neg'], true)) return '';
	$col = ['pos' => '#1d8102', 'neu' => '#8d99a8', 'neg' => '#d13212'][$cls];
	$lab = ['pos' => 'Positive', 'neu' => 'Neutral', 'neg' => 'Negative'][$cls];
	$mouth = ['pos' => '<path d="M4.6 9.4Q8 13 11.4 9.4" fill="none" stroke="#fff" stroke-width="1.4" stroke-linecap="round"/>',
		'neu' => '<path d="M5 10.8H11" fill="none" stroke="#fff" stroke-width="1.4" stroke-linecap="round"/>',
		'neg' => '<path d="M4.6 11.8Q8 8.4 11.4 11.8" fill="none" stroke="#fff" stroke-width="1.4" stroke-linecap="round"/>'][$cls];
	$t = $tip !== '' ? $tip : $lab;
	return '<svg class="ci-ico ci-ico-' . $cls . '" xmlns="http://www.w3.org/2000/svg" width="' . (int)$size . '" height="' . (int)$size . '" viewBox="0 0 16 16" role="img" aria-label="' . pci_h($lab) . '">'
		. '<title>' . pci_h($t) . '</title><circle cx="8" cy="8" r="7.5" fill="' . $col . '"/><circle cx="5.6" cy="6.1" r="1.05" fill="#fff"/><circle cx="10.4" cy="6.1" r="1.05" fill="#fff"/>' . $mouth . '</svg>';
}
function ci_trend_arrow($trend, $size = 14) {
	$m = ['up' => ['#1d8102', 'M8 13V3M3.5 7.5L8 3l4.5 4.5', 'Trend: improving'], 'flat' => ['#8d99a8', 'M3 8H13M9 4l4 4-4 4', 'Trend: flat'], 'down' => ['#d13212', 'M8 3v10M3.5 8.5L8 13l4.5-4.5', 'Trend: worsening']];
	if (!isset($m[$trend])) return '';
	[$c, $d, $t] = $m[$trend];
	return '<svg class="ci-ico ci-trend ci-trend-' . pci_h($trend) . '" xmlns="http://www.w3.org/2000/svg" width="' . (int)$size . '" height="' . (int)$size . '" viewBox="0 0 16 16" role="img" aria-label="' . pci_h($t) . '"><title>' . pci_h($t)
		. '</title><path d="' . $d . '" fill="none" stroke="' . $c . '" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}
/** icon + optional number (-5..+5) + optional trend arrow, as one inline HTML unit */
function ci_sent_html($v, $trend = null, $num = true) {
	$cls = ci_sent_class($v);
	if ($cls === '') return '<span class="ci-muted">n/a</span>';
	$s = '<span class="ci-sent">' . ci_sent_icon($cls, 16, ucfirst(['pos' => 'positive', 'neu' => 'neutral', 'neg' => 'negative'][$cls]) . ' (' . sprintf('%+.1f', (float)$v) . ' on -5..+5)');
	if ($num) $s .= '<span class="ci-sent-n">' . pci_h(sprintf('%+.1f', (float)$v)) . '</span>';
	if ($trend) $s .= ci_trend_arrow($trend);
	return $s . '</span>';
}

// ---------- helpers ----------
function svg_open($w, $h, $label, $cls = '') {
	return '<svg xmlns="http://www.w3.org/2000/svg" class="ci-svg' . ($cls !== '' ? ' ' . pci_h($cls) : '') . '" role="img" aria-label="' . pci_h($label) . '" width="' . (int)$w . '" height="' . (int)$h
		. '" viewBox="0 0 ' . (int)$w . ' ' . (int)$h . '" style="width:100%;height:auto;display:block;font-family:inherit;font-size:11px;">';
}
function svg_txt($x, $y, $t, $anchor = 'middle', $fill = CI_AX, $extra = '') {
	return '<text x="' . svg_n($x) . '" y="' . svg_n($y) . '" text-anchor="' . $anchor . '" fill="' . $fill . '"' . $extra . '>' . pci_h($t) . '</text>';
}
function svg_ytitle($t, $x, $cy) { return $t === '' ? '' : '<text transform="rotate(-90 ' . svg_n($x) . ' ' . svg_n($cy) . ')" x="' . svg_n($x) . '" y="' . svg_n($cy) . '" text-anchor="middle" fill="' . CI_AXT . '" font-weight="600">' . pci_h($t) . '</text>'; }
function svg_xtitle($t, $cx, $y) { return $t === '' ? '' : svg_txt($cx, $y, $t, 'middle', CI_AXT, ' font-weight="600"'); }

/** nice tick values: returns [ticks, lo, hi, step] */
function svg_ticks($min, $max, $n = 5, $int = false) {
	$min = (float)$min; $max = (float)$max; if ($max <= $min) $max = $min + 1;
	$raw = ($max - $min) / max(1, $n); $mag = pow(10, floor(log10($raw))); $r = $raw / $mag;
	$step = ($r <= 1 ? 1 : ($r <= 2 ? 2 : ($r <= 5 ? 5 : 10))) * $mag;
	if ($int) $step = max(1, ceil($step));
	$lo = floor($min / $step + 1e-9) * $step; $hi = ceil($max / $step - 1e-9) * $step;
	$t = [];
	for ($v = $lo; $v <= $hi + $step / 1000; $v += $step) $t[] = round($v, 10);
	return [$t, $lo, $hi, $step];
}
function svg_label_step($labels, $slot) {
	$ml = 1; foreach ($labels as $l) $ml = max($ml, mb_strlen((string)$l));
	return max(1, (int)ceil(($ml * 6.0 + 8) / max(1.0, $slot)));
}

/** drill-down link wrapper for SVG elements: <a href><title>..</title>..</a> when $href is set, else a plain <g> (same shape either way) */
function svg_link_open($href, $tip) { return ($href ? '<a class="ci-link" href="' . pci_h($href) . '">' : '<g>') . '<title>' . pci_h($tip) . '</title>'; }
function svg_link_close($href) { return $href ? '</a>' : '</g>'; }

/** legend as HTML (wraps, sits above the chart). $items = [[name, colour, 'dash'|'box'|'line']] */
function svg_legend(array $items) {
	$s = '<div class="ci-legend">';
	foreach ($items as $it) {
		$c = svg_color($it[1] ?? '#888'); $k = $it[2] ?? 'box';
		$sw = $k === 'line' ? '<i class="ci-sw ci-sw-line" style="background:' . pci_h($c) . '"></i>' : ($k === 'dash' ? '<i class="ci-sw ci-sw-dash" style="border-top-color:' . pci_h($c) . '"></i>' : '<i class="ci-sw" style="background:' . pci_h($c) . '"></i>');
		$s .= '<span class="ci-leg">' . $sw . pci_h($it[0]) . '</span>';
	}
	return $s . '</div>';
}

/** Vertical bars. $data = [['label'=>, 'value'=>, 'color'=>, 'title'=>]]. $o: w,h,max,label,xtitle,ytitle,int(bool),dec */
function svg_bars(array $data, array $o = []) {
	$w = (int)($o['w'] ?? 420); $h = (int)($o['h'] ?? 230);
	$xt = $o['xtitle'] ?? ''; $yt = $o['ytitle'] ?? ''; $dec = (int)($o['dec'] ?? 0);
	$pl = 34 + ($yt !== '' ? 16 : 0); $pr = 10; $pt = 14; $pb = 26 + ($xt !== '' ? 18 : 0);
	$n = max(1, count($data)); $max = (float)($o['max'] ?? 0);
	if ($max <= 0) { foreach ($data as $d) $max = max($max, (float)($d['value'] ?? 0)); }
	[$ticks, , $hi] = svg_ticks(0, $max > 0 ? $max : 1, 4, !empty($o['int']));
	$pw = $w - $pl - $pr; $ph = $h - $pt - $pb; $bw = $pw / $n;
	$Y = function ($v) use ($pt, $ph, $hi) { return $pt + $ph * (1 - $v / $hi); };
	$s = svg_open($w, $h, $o['label'] ?? 'bar chart');
	foreach ($ticks as $t) {
		$y = $Y($t);
		$s .= '<line x1="' . $pl . '" y1="' . svg_n($y) . '" x2="' . ($w - $pr) . '" y2="' . svg_n($y) . '" stroke="' . ($t == 0 ? CI_LINE : CI_GRID) . '"/>' . svg_txt($pl - 6, $y + 4, svg_n($t, 2), 'end');
	}
	$labels = array_map(function ($d) { return $d['label'] ?? ''; }, array_values($data));
	$step = svg_label_step($labels, $bw);
	foreach (array_values($data) as $i => $d) {
		$v = max(0.0, (float)($d['value'] ?? 0)); $bh = $ph * min(1.0, $v / $hi);
		$cx = $pl + $bw * ($i + 0.5); $barw = max(2.0, min(56.0, $bw * 0.72));
		$tip = $d['title'] ?? (($d['label'] ?? '') . ': ' . svg_n($v, $dec));
		$href = $d['href'] ?? '';
		$s .= svg_link_open($href, $tip) . ($href ? '<rect x="' . svg_n($cx - $bw / 2) . '" y="' . $pt . '" width="' . svg_n($bw) . '" height="' . svg_n($ph) . '" fill="#fff" fill-opacity="0"/>' : '')
			. '<rect x="' . svg_n($cx - $barw / 2) . '" y="' . svg_n($pt + $ph - $bh) . '" width="' . svg_n($barw) . '" height="' . svg_n($bh)
			. '" rx="2" fill="' . pci_h(svg_color($d['color'] ?? '#0972d3')) . '"/>';
		$vl = svg_n($v, $dec);
		if ($v > 0 && strlen($vl) * 6.2 <= $bw + 2) $s .= svg_txt($cx, $pt + $ph - $bh - 4, $vl, 'middle', '#16191f');
		if ($i % $step === 0) $s .= svg_txt($cx, $pt + $ph + 15, $labels[$i]);
		$s .= svg_link_close($href);
	}
	$s .= svg_ytitle($yt, 11, $pt + $ph / 2) . svg_xtitle($xt, $pl + $pw / 2, $h - 5);
	return $s . '</svg>';
}

/** Line chart. $series = [['name'=>, 'color'=>, 'dash'=>bool, 'points'=>[null|number,...]]] aligned to $o['x'] labels.
 * $o: w,h,ymin,ymax,ystep,xtitle,ytitle,label,dec. Legend is separate (svg_legend). */
function svg_lines(array $series, array $o = []) {
	$w = (int)($o['w'] ?? 640); $h = (int)($o['h'] ?? 240);
	$xt = $o['xtitle'] ?? ''; $yt = $o['ytitle'] ?? ''; $dec = (int)($o['dec'] ?? 1);
	$pl = 38 + ($yt !== '' ? 16 : 0); $pr = 14; $pt = 12; $pb = 26 + ($xt !== '' ? 18 : 0);
	$xl = array_values($o['x'] ?? []); $n = max(1, count($xl));
	$ymin = (float)($o['ymin'] ?? 0); $ymax = (float)($o['ymax'] ?? 100); if ($ymax <= $ymin) $ymax = $ymin + 1;
	if (isset($o['ystep'])) { $ticks = []; for ($v = $ymin; $v <= $ymax + 1e-9; $v += (float)$o['ystep']) $ticks[] = round($v, 10); }
	else { [$ticks] = svg_ticks($ymin, $ymax, 5); }
	$pw = $w - $pl - $pr; $ph = $h - $pt - $pb; $slot = $pw / $n;
	$X = function ($i) use ($pl, $slot) { return $pl + $slot * ($i + 0.5); };
	$Y = function ($v) use ($ymin, $ymax, $pt, $ph) { return $pt + $ph * (1 - (min($ymax, max($ymin, (float)$v)) - $ymin) / ($ymax - $ymin)); };
	$s = svg_open($w, $h, $o['label'] ?? 'line chart');
	foreach ($ticks as $t) {
		$y = $Y($t);
		$s .= '<line x1="' . $pl . '" y1="' . svg_n($y) . '" x2="' . ($w - $pr) . '" y2="' . svg_n($y) . '" stroke="' . (abs($t) < 1e-9 && $ymin < 0 ? CI_LINE : CI_GRID) . '"/>' . svg_txt($pl - 6, $y + 4, svg_n($t, 2), 'end');
	}
	$s .= '<line x1="' . $pl . '" y1="' . ($pt + $ph) . '" x2="' . ($w - $pr) . '" y2="' . ($pt + $ph) . '" stroke="' . CI_LINE . '"/>';
	$step = svg_label_step($xl, $slot);
	foreach ($xl as $i => $lab) { if ($i % $step === 0) $s .= svg_txt($X($i), $pt + $ph + 15, $lab); }
	foreach ($series as $se) {
		$col = svg_color($se['color'] ?? '#0972d3'); $pts = array_values($se['points'] ?? []); $path = ''; $pen = false; $dots = '';
		foreach ($pts as $i => $v) {
			if ($v === null) { $pen = false; continue; }
			$path .= ($pen ? 'L' : 'M') . svg_n($X($i)) . ' ' . svg_n($Y($v)) . ' '; $pen = true;
			$hr = $se['hrefs'][$i] ?? '';
			$dots .= svg_link_open($hr, ($se['name'] ?? '') . ' ' . ($xl[$i] ?? '') . ': ' . svg_n($v, $dec))
				. ($hr ? '<circle cx="' . svg_n($X($i)) . '" cy="' . svg_n($Y($v)) . '" r="9" fill="#fff" fill-opacity="0"/>' : '')
				. '<circle cx="' . svg_n($X($i)) . '" cy="' . svg_n($Y($v)) . '" r="3.6" fill="#fff" stroke="' . pci_h($col) . '" stroke-width="2"/>' . svg_link_close($hr);
		}
		if ($path !== '') $s .= '<path d="' . pci_h(trim($path)) . '" fill="none" stroke="' . pci_h($col) . '" stroke-width="2.2" stroke-linejoin="round"' . (!empty($se['dash']) ? ' stroke-dasharray="5 3"' : '') . '/>';
		$s .= $dots;
	}
	$s .= svg_ytitle($yt, 11, $pt + $ph / 2) . svg_xtitle($xt, $pl + $pw / 2, $h - 5);
	return $s . '</svg>';
}

/** Horizontal bars. $data = [['label'=>, 'value'=>, 'color'=>, 'title'=>]]. $o: w,max,label,xtitle,int,dec,suffix */
function svg_hbars(array $data, array $o = []) {
	$w = (int)($o['w'] ?? 420); $xt = $o['xtitle'] ?? ''; $dec = (int)($o['dec'] ?? 0); $suf = $o['suffix'] ?? '';
	$n = max(1, count($data)); $rh = 24; $pt = 6; $pb = 24 + ($xt !== '' ? 18 : 0); $h = $pt + $n * $rh + $pb;
	$ml = 1; foreach ($data as $d) $ml = max($ml, mb_strlen((string)($d['label'] ?? '')));
	$lw = (int)min($w * 0.4, $ml * 5.9 + 10); $chars = max(4, (int)floor(($lw - 6) / 5.9));
	$pl = $lw + 6; $pr = 40; $pw = $w - $pl - $pr;
	$max = (float)($o['max'] ?? 0);
	if ($max <= 0) { foreach ($data as $d) $max = max($max, (float)($d['value'] ?? 0)); }
	[$ticks, , $hi] = svg_ticks(0, $max > 0 ? $max : 1, 4, !empty($o['int']));
	$X = function ($v) use ($pl, $pw, $hi) { return $pl + $pw * $v / $hi; };
	$s = svg_open($w, $h, $o['label'] ?? 'bar chart');
	foreach ($ticks as $t) {
		$x = $X($t);
		$s .= '<line x1="' . svg_n($x) . '" y1="' . $pt . '" x2="' . svg_n($x) . '" y2="' . ($pt + $n * $rh) . '" stroke="' . ($t == 0 ? CI_LINE : CI_GRID) . '"/>' . svg_txt($x, $pt + $n * $rh + 15, svg_n($t, 2) . $suf);
	}
	foreach (array_values($data) as $i => $d) {
		$v = max(0.0, (float)($d['value'] ?? 0)); $y = $pt + $i * $rh; $bw = $pw * min(1.0, $v / $hi);
		$full = (string)($d['label'] ?? '');
		$tip = $d['title'] ?? ($full . ': ' . svg_n($v, $dec) . $suf);
		$href = $d['href'] ?? '';
		$s .= svg_link_open($href, $tip) . ($href ? '<rect x="0" y="' . $y . '" width="' . $w . '" height="' . $rh . '" fill="#fff" fill-opacity="0"/>' : '') . svg_txt($lw, $y + $rh / 2 + 4, mb_strimwidth($full, 0, $chars, '…'), 'end', '#16191f')
			. '<rect x="' . $pl . '" y="' . svg_n($y + 4) . '" width="' . svg_n($bw) . '" height="' . ($rh - 8) . '" rx="2" fill="' . pci_h(svg_color($d['color'] ?? '#0972d3')) . '"/>'
			. svg_txt($pl + $bw + 5, $y + $rh / 2 + 4, svg_n($v, $dec) . $suf, 'start', '#16191f') . svg_link_close($href);
	}
	$s .= svg_xtitle($xt, $pl + $pw / 2, $h - 5);
	return $s . '</svg>';
}

/** 100% stacked horizontal bars, one per row. $rows = [['label'=>, 'segs'=>[['value'=>, 'color'=>, 'name'=>, 'tc'=>text colour]]]]. $o: w,label_w,xtitle,label */
function svg_stack(array $rows, array $o = []) {
	$w = (int)($o['w'] ?? 420); $xt = $o['xtitle'] ?? ''; $rh = (int)($o['row_h'] ?? 30); $bh = $rh - 8;
	$ml = 0; foreach ($rows as $r) $ml = max($ml, mb_strlen((string)($r['label'] ?? '')));
	$lw = isset($o['label_w']) ? (int)$o['label_w'] : (int)min($w * 0.34, $ml * 5.9 + 10); $chars = max(4, (int)floor(($lw - 6) / 5.9));
	$pl = $lw > 0 ? $lw + 6 : 8; $pr = 16; $pt = 4; $n = max(1, count($rows)); $pw = $w - $pl - $pr;
	$pb = 24 + ($xt !== '' ? 18 : 0); $h = $pt + $n * $rh + $pb;
	$s = svg_open($w, $h, $o['label'] ?? 'stacked bar');
	foreach ([0, 25, 50, 75, 100] as $t) {
		$x = $pl + $pw * $t / 100;
		$s .= '<line x1="' . svg_n($x) . '" y1="' . $pt . '" x2="' . svg_n($x) . '" y2="' . ($pt + $n * $rh) . '" stroke="' . ($t == 0 ? CI_LINE : CI_GRID) . '"/>' . svg_txt($x, $pt + $n * $rh + 15, $t . '%');
	}
	foreach (array_values($rows) as $i => $r) {
		$y = $pt + $i * $rh + 4; $tot = 0.0;
		foreach ($r['segs'] as $sg) $tot += max(0.0, (float)$sg['value']);
		$full = (string)($r['label'] ?? '');
		$href = $r['href'] ?? '';
		if ($lw > 0) $s .= svg_link_open($href, $full . ($href ? ' - click to filter by this agent' : '')) . svg_txt($lw, $y + $bh / 2 + 4, mb_strimwidth($full, 0, $chars, '…'), 'end', '#16191f') . svg_link_close($href);
		if ($tot <= 0) { $s .= svg_txt($pl + 4, $y + $bh / 2 + 4, 'no data', 'start'); continue; }
		$x = $pl;
		foreach ($r['segs'] as $sg) {
			$v = max(0.0, (float)$sg['value']); if ($v <= 0) continue;
			$p = 100.0 * $v / $tot; $sw = $pw * $p / 100;
			$tip = ($sg['name'] ?? '') . ': ' . svg_n($p, 1) . '%' . (isset($sg['unit']) ? ' (' . $sg['unit'] . ')' : '') . ($full !== '' ? ' - ' . $full : '');
			$s .= svg_link_open($href, $tip) . '<rect x="' . svg_n($x) . '" y="' . $y . '" width="' . svg_n($sw) . '" height="' . $bh . '" fill="' . pci_h(svg_color($sg['color'] ?? '#888')) . '" stroke="#fff" stroke-width="1"/>';
			if ($sw >= 34) $s .= svg_txt($x + $sw / 2, $y + $bh / 2 + 4, svg_n($p, 0) . '%', 'middle', svg_color($sg['tc'] ?? '#fff', '#fff'), ' font-weight="600"');
			$s .= svg_link_close($href); $x += $sw;
		}
	}
	$s .= svg_xtitle($xt, $pl + $pw / 2, $h - 5);
	return $s . '</svg>';
}

/** Loudness per second for several lanes on one shared time axis.
 * $lanes = [['name'=>'Agent','color'=>#,'db'=>[dB per step]]]; $dur seconds; $o: w, step, ints => [['t'=>,'by'=>,'s'=>]], nontalk_db (default -45)
 * Non-talk (all lanes quiet) = pale cyan band, interruptions = yellow markers; the svg is clickable to seek (JS on the call page). */
function svg_loudness(array $lanes, $dur, array $o = []) {
	$w = (int)($o['w'] ?? 1100); $step = max(0.1, (float)($o['step'] ?? 1)); $lh = 70; $gap = 24;
	$pl = 116; $pr = 14; $pt = 18; $nl = max(1, count($lanes)); $pb = 24 + 20;
	$n = 0; foreach ($lanes as $l) $n = max($n, count($l['db']));
	$dur = max((float)$dur, $n * $step, 1.0);
	$h = $pt + $nl * ($lh + $gap) - $gap + $pb; $pw = $w - $pl - $pr;
	$X = function ($t) use ($pl, $pw, $dur) { return $pl + $pw * min(1.0, max(0.0, $t / $dur)); };
	$s = svg_open($w, $h, $o['label'] ?? 'loudness over time', 'ci-seekchart');
	$s = substr($s, 0, -1) . ' data-dur="' . svg_n($dur, 2) . '" data-x0="' . $pl . '" data-x1="' . ($pl + $pw) . '">';
	$bottom = $pt + $nl * ($lh + $gap) - $gap;
	// non-talk runs
	$thr = (float)($o['nontalk_db'] ?? -45); $run = null; $nt = '';
	for ($i = 0; $i <= $n; $i++) {
		$quiet = $i < $n;
		if ($quiet) foreach ($lanes as $l) { if (isset($l['db'][$i]) && (float)$l['db'][$i] > $thr) { $quiet = false; break; } }
		if ($quiet && $run === null) $run = $i;
		if (!$quiet && $run !== null) {
			if (($i - $run) * $step >= 2.0) {
				$a = $run * $step; $b = $i * $step;
				$nt .= '<rect x="' . svg_n($X($a)) . '" y="' . $pt . '" width="' . svg_n(max(1.0, $X($b) - $X($a))) . '" height="' . ($bottom - $pt) . '" fill="#cfeef3"><title>'
					. pci_h('Non-talk ' . pci_fmt_time($a) . ' - ' . pci_fmt_time($b) . ' (' . svg_n($b - $a, 0) . ' s)') . '</title></rect>';
			}
			$run = null;
		}
	}
	$s .= $nt;
	// lanes
	$bin = max(1, (int)ceil($n / 700));
	foreach (array_values($lanes) as $li => $l) {
		$y0 = $pt + $li * ($lh + $gap); $col = svg_color($l['color'] ?? '#888');
		foreach ([-60, -30, 0] as $d) {
			$y = $y0 + $lh * (1 - ($d + 60) / 60);
			$s .= '<line x1="' . $pl . '" y1="' . svg_n($y) . '" x2="' . ($pl + $pw) . '" y2="' . svg_n($y) . '" stroke="' . ($d == -60 ? CI_LINE : CI_GRID) . '"/>' . svg_txt($pl - 6, $y + 4, (string)$d, 'end');
		}
		$s .= svg_txt(26, $y0 + $lh / 2 + 4, $l['name'] ?? '', 'start', '#16191f', ' font-weight="600"');
		$s .= '<rect x="14" y="' . svg_n($y0 + $lh / 2 - 3) . '" width="8" height="8" rx="1" fill="' . pci_h($col) . '"/>';
		for ($b = 0; $b < $n; $b += $bin) {
			$mx = -90.0;
			for ($k = $b; $k < min($n, $b + $bin); $k++) if (isset($l['db'][$k])) $mx = max($mx, (float)$l['db'][$k]);
			if ($mx <= -60) continue;
			$bh = $lh * (min(0.0, $mx) + 60) / 60;
			$bx = $X($b * $step); $bw = max(0.8, $X(min($n, $b + $bin) * $step) - $bx);
			$s .= '<rect x="' . svg_n($bx, 2) . '" y="' . svg_n($y0 + $lh - $bh) . '" width="' . svg_n($bw, 2) . '" height="' . svg_n($bh) . '" fill="' . pci_h($col) . '"><title>'
				. pci_h(($l['name'] ?? '') . ' ' . pci_fmt_time($b * $step) . ': ' . svg_n($mx, 0) . ' dB') . '</title></rect>';
		}
	}
	// interruptions
	foreach (($o['ints'] ?? []) as $it) {
		$t = (float)($it['t'] ?? 0); $x = $X($t); $iw = max(3.0, $X($t + (float)($it['s'] ?? 0)) - $x);
		$tip = 'Interruption by ' . ($it['by'] ?? '?') . ' at ' . pci_fmt_time($t) . ' (' . svg_n($it['s'] ?? 0, 1) . ' s)';
		$s .= '<g class="ci-int" data-seek="' . svg_n($t, 1) . '" style="cursor:pointer"><title>' . pci_h($tip) . '</title><rect x="' . svg_n($x - 0.5) . '" y="' . $pt . '" width="' . svg_n($iw) . '" height="' . ($bottom - $pt)
			. '" fill="#f2c230" fill-opacity=".55"/><path d="M' . svg_n($x - 4.5) . ' ' . ($pt - 12) . 'h' . svg_n($iw + 9) . 'l-' . svg_n(($iw + 9) / 2) . ' 11z" fill="#f2c230" stroke="#b38600" stroke-width=".8"/></g>';
	}
	// time axis
	$cand = [5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600]; $ts = 3600;
	foreach ($cand as $c) { if ($dur / $c <= 12) { $ts = $c; break; } }
	$s .= '<line x1="' . $pl . '" y1="' . $bottom . '" x2="' . ($pl + $pw) . '" y2="' . $bottom . '" stroke="' . CI_LINE . '"/>';
	for ($t = 0; $t <= $dur + 1e-6; $t += $ts) {
		$x = $X($t);
		$s .= '<line x1="' . svg_n($x) . '" y1="' . $bottom . '" x2="' . svg_n($x) . '" y2="' . ($bottom + 4) . '" stroke="' . CI_LINE . '"/>' . svg_txt($x, $bottom + 16, pci_fmt_time($t));
	}
	$s .= svg_xtitle('Time (mm:ss)', $pl + $pw / 2, $h - 4) . svg_ytitle('Loudness (dB)', 9, $pt + ($bottom - $pt) / 2);
	$s .= '<line class="ci-ph" x1="' . $pl . '" y1="' . ($pt - 2) . '" x2="' . $pl . '" y2="' . $bottom . '" stroke="#16191f" stroke-width="1.2" visibility="hidden" pointer-events="none"/>';
	return $s . '</svg>';
}

/** One horizontal strip of coloured segments over a time axis. $segs = [[start,end,#hex,title]]. $o: w,h,seek(bool),label. Segments seek on click when seek=true. */
function svg_strip(array $segs, $total, array $o = []) {
	$w = (int)($o['w'] ?? 800); $h = (int)($o['h'] ?? 22); $total = max(0.001, (float)$total);
	$s = svg_open($w, $h, $o['label'] ?? 'timeline');
	$s .= '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#8882"/>';
	foreach ($segs as $sg) {
		$a = max(0.0, (float)$sg[0]); $b = min($total, (float)$sg[1]); if ($b <= $a) continue;
		$x = $w * $a / $total; $ww = max(1.0, $w * ($b - $a) / $total);
		$s .= '<rect x="' . svg_n($x) . '" y="0" width="' . svg_n($ww) . '" height="' . $h . '" fill="' . pci_h(svg_color($sg[2] ?? '#888'))
			. '"' . (!empty($o['seek']) ? ' class="seek" data-seek="' . pci_h(svg_n($a, 1)) . '" style="cursor:pointer"' : '') . '>'
			. (isset($sg[3]) ? '<title>' . pci_h($sg[3]) . '</title>' : '') . '</rect>';
	}
	return $s . '</svg>';
}

/** Heat map. $rows/$cols = labels; matrix[rowIdx][colIdx] = 0..100 or null (n/a). $o: cell_w,cell_h,label_w,suffix,titles[r][c] */
function svg_heat(array $rows, array $cols, array $m, array $o = []) {
	$cw = (int)($o['cell_w'] ?? 96); $ch = (int)($o['cell_h'] ?? 30); $lw = (int)($o['label_w'] ?? 150); $hh = 26;
	$w = $lw + $cw * count($cols) + 4; $h = $hh + $ch * count($rows) + 4;
	$s = svg_open($w, $h, $o['label'] ?? 'heat map');
	foreach (array_values($cols) as $c => $lab) $s .= svg_txt($lw + $c * $cw + $cw / 2, 17, $lab, 'middle', CI_AXT, ' font-weight="600"');
	foreach (array_values($rows) as $r => $rl) {
		$y = $hh + $r * $ch;
		$rh = $o['row_hrefs'][$r] ?? '';
		$s .= svg_link_open($rh, $rl . ($rh ? ' - click to filter by this agent' : '')) . svg_txt($lw - 8, $y + $ch / 2 + 4, mb_strimwidth($rl, 0, 26, '…'), 'end', '#16191f', !empty($o['bold_rows'][$r]) ? ' font-weight="600"' : '') . svg_link_close($rh);
		foreach (array_values($cols) as $c => $cl) {
			$v = $m[$r][$c] ?? null;
			$x = $lw + $c * $cw; $extra = $o['titles'][$r][$c] ?? '';
			$full = $extra !== '' && $extra[0] === ':';       // a title starting with ":" replaces the default "value + extra" text
			if ($v === null) { $fill = '#f2f3f3'; $txt = 'n/a'; $tip = "$rl / $cl: " . ($full ? ltrim(substr($extra, 1)) : 'n/a'); $tc = CI_AX; }
			else { $fill = svg_pct_color($v); $txt = svg_n($v, 0) . ($o['suffix'] ?? ''); $tip = "$rl / $cl: " . ($full ? ltrim(substr($extra, 1)) : svg_n($v, 1) . ($o['suffix'] ?? '') . $extra); $tc = '#fff'; }
			$s .= '<g><title>' . pci_h($tip) . '</title><rect x="' . $x . '" y="' . $y . '" width="' . ($cw - 3) . '" height="' . ($ch - 3) . '" rx="3" fill="' . pci_h($fill) . '"/>'
				. svg_txt($x + ($cw - 3) / 2, $y + $ch / 2 + 3, $txt, 'middle', $tc, ' font-weight="600"') . '</g>';
		}
	}
	return $s . '</svg>';
}

/** Inline handler: elements with data-seek="<s>" and the loudness chart move the #player (and the transcript) there. */
function pci_seek_js() {
	return '<script>(function(){function seek(s){if(isNaN(s))return;var p=document.getElementById("player");if(p){p.currentTime=s;p.play();}'
		. 'if(window.ciShowAt)window.ciShowAt(s);}'
		. 'document.addEventListener("click",function(e){var t=e.target.closest&&e.target.closest("[data-seek]");'
		. 'if(t){e.preventDefault();seek(parseFloat(t.getAttribute("data-seek")));return;}'
		. 'var c=e.target.closest&&e.target.closest("svg.ci-seekchart");if(!c)return;var r=c.getBoundingClientRect(),vb=c.viewBox.baseVal;'
		. 'var x=(e.clientX-r.left)/r.width*vb.width,x0=+c.getAttribute("data-x0"),x1=+c.getAttribute("data-x1"),d=+c.getAttribute("data-dur");'
		. 'if(x<x0||x>x1)return;seek((x-x0)/(x1-x0)*d);});'
		. 'var p=document.getElementById("player");if(p){var ph=document.querySelectorAll("svg.ci-seekchart .ci-ph");p.addEventListener("timeupdate",function(){'
		. 'for(var i=0;i<ph.length;i++){var c=ph[i].ownerSVGElement,x0=+c.getAttribute("data-x0"),x1=+c.getAttribute("data-x1"),d=+c.getAttribute("data-dur");'
		. 'var x=x0+(x1-x0)*Math.min(1,p.currentTime/d);ph[i].setAttribute("x1",x);ph[i].setAttribute("x2",x);ph[i].setAttribute("visibility","visible");}});}'
		. '})();</script>';
}
