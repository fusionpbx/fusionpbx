<?php

//includes files
	require_once  dirname(__DIR__, 4) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!(permission_exists('registration_domain') || permission_exists('registration_all'))) {
		return;
	}

//convert to a key
	$widget_key = str_replace(' ', '_', strtolower($widget_name));

//add multi-lingual support
	$language = new text;
	$text = $language->get($settings->get('domain', 'language', 'en-us'), dirname($widget_url));

//get the dashboard label
	$widget_label = $text['title-'.$widget_key] ?? $widget_name;

//prepare variables
	$widget_target = ($widget_target == 'new') ? '_blank' : '_self';
	$window_parameters = '';
	if (!empty($widget_width) && !empty($widget_height)) {
		$window_parameters .= "width=".$widget_width.",height=".$widget_height;
	}

//escape the window.open() parameters for safe use inside the double quoted onclick attribute
	$json_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
	$widget_url_js = htmlspecialchars(json_encode((string) $widget_url, $json_flags), ENT_QUOTES);
	$widget_target_js = htmlspecialchars(json_encode((string) $widget_target, $json_flags), ENT_QUOTES);
	$window_parameters_js = htmlspecialchars(json_encode((string) $window_parameters, $json_flags), ENT_QUOTES);

//channel count
	$esl = event_socket::create();

//registration count
	$active_registrations = 0;
	if ($esl->is_connected() && file_exists(dirname(__DIR__, 4)."/app/registrations/")) {
		$registration = new registrations;
		if (permission_exists("registration_all")) {
			$active_registrations = $registration->show = 'all';
		}
		$active_registrations = $registration->count();
	}

//get the total enabled extensions
	$sql = "select count(*) as count from v_extensions ";
	$sql .= "where enabled = 'true' ";
	$parameters = null;
	if (!permission_exists("registration_all")) {
		$sql .= "and domain_uuid = :domain_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
	}
	$sql .= "and extension_type = 'default'; ";
	$row = $database->select($sql, $parameters, 'row');
	$enabled_extensions = $row['count'];
	unset($sql, $row);

//calculate the inactive extensions
	$inactive_registrations = $enabled_extensions - $active_registrations;

//dashboard icon
	echo "<div class='hud_box'>\n";
	echo "	<div class='hud_content' ".(empty($widget_details_state) || $widget_details_state != "disabled" ? "onclick=\"ui_effects.slide_toggle('hud_icon_details', 200);\"" : null).">\n";
	echo "		<span class='hud_title'><a onclick=\"window.open(".$widget_url_js.", ".$widget_target_js.", ".$window_parameters_js.")\">".escape($widget_label)."</a></span>";
	echo "		<div style='position: relative; display: inline-block;'>\n";
	echo "			<span class='hud_stat' onclick=\"window.open(".$widget_url_js.", ".$widget_target_js.", ".$window_parameters_js.")\"><i class=\"fas ".escape($widget_icon)."\"></i></span>\n";
	echo "			<span style=\"background-color: ".escape(!empty($widget_number_background_color) ? $widget_number_background_color : '#5d5ce3')."; color: ".escape(!empty($widget_number_text_color) ? $widget_number_text_color : '#ffffff')."; font-size: 12px; font-weight: bold; text-align: center; position: absolute; top: 22px; left: 25px; padding: 2px 7px 1px 7px; border-radius: 10px; white-space: nowrap;\">".$active_registrations." / ".($active_registrations + $inactive_registrations)."</span>\n";
	echo "		</div>\n";
	echo "	</div>\n";
	if (empty($widget_details_state) || $widget_details_state != "disabled") {
		echo "	<div class='hud_details hud_box' id='hud_icon_details' style='padding: 20px; 10%; overflow: auto; ".(!empty($row['widget_detail_background_color']) ? "background: ".$row['widget_detail_background_color'].";" : null)."'>".str_replace("\r", '<br>', escape($widget_content_details))."</div>\n";
	}
	echo "	<span class='hud_expander' onclick=\"ui_effects.slide_toggle('hud_icon_details', 200);\"><span class='fas fa-ellipsis-h'></span></span>";
	echo "</div>\n";

?>
