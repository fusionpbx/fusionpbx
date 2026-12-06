<?php

//includes files
	require_once dirname(__DIR__, 4) . "/resources/require.php";

//check permissions
	require_once "resources/check_auth.php";
	if (permission_exists('call_dashboard_view') || permission_exists('xml_cdr_view')) {
		//access granted
	}
	else {
		echo "access denied";
		exit;
	}

//convert to a key
	$widget_key = str_replace(' ', '_', strtolower($widget_name));

//set date range for current month
	$start_of_month = date('Y-m-01 00:00:00');
	$end_of_month = date('Y-m-t 23:59:59');

//query call stats for current month
	$sql = "SELECT ";
	$sql .= "COUNT(*) AS total_calls, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'inbound') AS incoming, ";
	$sql .= "COUNT(*) FILTER(WHERE direction = 'outbound') AS outgoing, ";
	$sql .= "COUNT(*) FILTER(WHERE answer_stamp IS NOT NULL AND bridge_uuid IS NOT NULL) AS answered, ";
	$sql .= "COUNT(*) FILTER(WHERE hangup_cause = 'NORMAL_TEMPORARY_FAILURE' OR hangup_cause = 'CALL_REJECTED' OR status = 'failed') AS failed ";
	$sql .= "FROM v_xml_cdr ";
	$sql .= "WHERE domain_uuid = :domain_uuid ";
	$sql .= "AND start_stamp >= :start_stamp::timestamptz ";
	$sql .= "AND start_stamp <= :end_stamp::timestamptz ";
	$sql .= "AND (leg = 'a' OR leg IS NULL) ";
	$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	$parameters['start_stamp'] = $start_of_month;
	$parameters['end_stamp'] = $end_of_month;
	$row_stats = $database->select($sql, $parameters, 'row');
	unset($sql, $parameters);

	$total_calls = $row_stats['total_calls'] ?? 0;
	$incoming = $row_stats['incoming'] ?? 0;
	$outgoing = $row_stats['outgoing'] ?? 0;
	$answered = $row_stats['answered'] ?? 0;
	$failed = $row_stats['failed'] ?? 0;
	$answer_rate = ($total_calls > 0) ? round(($answered / $total_calls) * 100) : 0;
	$unanswered = $total_calls - $answered;

//build widget
	echo "<div class='hud_box'>\n";
	echo "<div class='hud_content' onclick=\"document.location.href='".PROJECT_PATH."/app/call_dashboard/call_dashboard.php'\" style='cursor:pointer;'>\n";
	echo "	<span class='hud_title'><a href='".PROJECT_PATH."/app/call_dashboard/call_dashboard.php'>Call Dashboard</a></span>\n";

	if (!isset($widget_chart_type) || $widget_chart_type == "doughnut") {
		?>
		<div class='hud_chart' style='width: 250px;'><canvas id='call_dashboard_widget_chart'></canvas></div>
		<script>
			const call_dashboard_widget_chart = new Chart(
				document.getElementById('call_dashboard_widget_chart').getContext('2d'),
				{
					type: 'doughnut',
					data: {
						labels: [
							'Answered: <?php echo $answered; ?>',
							'Unanswered: <?php echo $unanswered; ?>'
						],
						datasets: [{
							data: [<?php echo $answered; ?>, <?php echo $unanswered; ?>],
							backgroundColor: ['#03c04a', '#d4d4d4'],
							borderColor: '<?php echo $settings->get('theme', 'dashboard_chart_border_color'); ?>',
							borderWidth: '<?php echo $settings->get('theme', 'dashboard_chart_border_width'); ?>',
						}]
					},
					options: {
						plugins: {
							chart_number_cd: {
								text: '<?php echo $answer_rate; ?>'
							},
							legend: {
								display: true,
								position: 'right',
								labels: {
									usePointStyle: true,
									pointStyle: 'rect',
									color: '<?php echo $widget_label_text_color; ?>'
								}
							}
						}
					},
					plugins: [{
						id: 'chart_number_cd',
						beforeDraw(chart, args, options){
							const {ctx, chartArea: {top, right, bottom, left, width, height}} = chart;
							ctx.font = chart_text_size + ' ' + chart_text_font;
							ctx.textBaseline = 'middle';
							ctx.textAlign = 'center';
							ctx.fillStyle = '<?php echo $widget_number_text_color; ?>';
							ctx.fillText(options.text + '%', width / 2, top + (height / 2));
							ctx.save();
						}
					}]
				}
			);
		</script>
		<?php
	}
	if ($widget_chart_type == "number") {
		echo "	<span class='hud_stat'>".$answer_rate."%</span>";
	}
	echo "</div>\n";

	if ($widget_details_state != 'disabled') {
		echo "<div class='hud_details hud_box' id='hud_call_dashboard_details'>";
		echo "<table class='tr_hover' width='100%' cellpadding='0' cellspacing='0' border='0'>\n";
		echo "<tr>\n";
		echo "<th class='hud_heading' width='60%'>Metric</th>\n";
		echo "<th class='hud_heading' width='40%' style='text-align: center;'>Value</th>\n";
		echo "</tr>\n";

		$c = 0;
		$row_style["0"] = "row_style0";
		$row_style["1"] = "row_style1";

		$metrics = [
			'Total Calls' => number_format($total_calls),
			'Incoming' => number_format($incoming),
			'Outgoing' => number_format($outgoing),
			'Answered' => number_format($answered),
			'Failed' => number_format($failed),
			'Answer Rate' => $answer_rate.'%',
		];
		foreach ($metrics as $label => $value) {
			echo "<tr>\n";
			echo "<td class='".$row_style[$c]." hud_text'>".$label."</td>\n";
			echo "<td class='".$row_style[$c]." hud_text' style='text-align: center;'>".$value."</td>\n";
			echo "</tr>\n";
			$c = ($c) ? 0 : 1;
		}

		echo "</table>\n";
		echo "</div>";
		echo "<span class='hud_expander' onclick=\"$('#hud_call_dashboard_details').slideToggle('fast');\"><span class='fas fa-ellipsis-h'></span></span>\n";
	}
	echo "</div>\n";

?>
