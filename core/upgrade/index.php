<?php
/*
	FusionPBX
	Version: MPL 1.1

	The contents of this file are subject to the Mozilla Public License Version
	1.1 (the "License"); you may not use this file except in compliance with
	the License. You may obtain a copy of the License at
	http://www.mozilla.org/MPL/

	Software distributed under the License is distributed on an "AS IS" basis,
	WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
	for the specific language governing rights and limitations under the
	License.

	The Original Code is FusionPBX

	The Initial Developer of the Original Code is
	Mark J Crane <markjcrane@fusionpbx.com>
	Portions created by the Initial Developer are Copyright (C) 2008-2026
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//set a timeout
	set_time_limit(15*60); //15 minutes

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check the permission
	if (
		!permission_exists('upgrade_source') &&
		!permission_exists('upgrade_schema') &&
		!permission_exists('upgrade_apps') &&
		!permission_exists('menu_restore') &&
		!permission_exists('group_edit')
		) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//set a default message_timeout
	$message_timeout = 4*1000;

//get the language
	$language = $settings->get('domain', 'language', 'en-us');

//find optional apps with repos
	$updateable_repos = git_find_repos(dirname(__DIR__, 2)."/app");
	if (!empty($updateable_repos) && is_array($updateable_repos) && @sizeof($updateable_repos) != 0) {
		foreach ($updateable_repos as $app_path => $repo) {
			//set the value
			$x = 0;

			//skip this application if the file doesn't exist
			if (!file_exists($app_path.'/app_config.php')) {
				continue;
			}

			//build the $apps array
			include $app_path.'/app_config.php';

			//skip this application if the name or uuid are empty
			if (empty($apps[$x]['name']) || empty($apps[$x]['uuid'])) { continue; }

			//build the updateable_repos array
			$updateable_repos[$app_path]['app'] = $repo[0];
			$updateable_repos[$app_path]['name'] = $apps[$x]['name'];
			$updateable_repos[$app_path]['uuid'] = $apps[$x]['uuid'];
			$updateable_repos[$app_path]['version'] = $apps[$x]['version'] ?? '';
			$updateable_repos[$app_path]['description'] = $apps[$x]['description'][$language] ?? '';

			//unset the values
			unset($apps, $updateable_repos[$app_path][0]);
		}
	}

//count upgradeable repos including + main repo
	$repos_count = 0;
	if (is_array($updateable_repos)) { $repos_count = @sizeof($updateable_repos); }
	$repos_count++;

//process the http post
	if (!empty($_POST) && @sizeof($_POST) > 0) {

		//validate the token
		$token = new token;
		if (!$token->validate($_SERVER['PHP_SELF'])) {
			message::add($text['message-invalid_token'],'negative');
			header('Location: '.PROJECT_PATH.'/core/upgrade/index.php');
			exit;
		}

		//get the action options: source, schema, app_defaults, menu_defaults, permissions
		$action = $_POST['action'] ?? null;

		//run source update
		if (!empty($action["upgrade_source"]) && permission_exists("upgrade_source") && !is_dir("/usr/share/examples/fusionpbx")) {

			$project_update_status = git_pull(dirname(__DIR__, 2));

			$_SESSION["response"]["upgrade_source"] = $project_update_status['message'];

			if (!empty($project_update_status['result'])) {
				message::add($text['message-upgrade_source'], null, $message_timeout);
			}
			else {
				message::add($text['message-upgrade_source_failed'], 'negative', $message_timeout);
			}

			global $autoload;
			if ($autoload !== null && $autoload instanceof auto_loader) {
				$autoload->reload_classes();
				$autoload->update_cache();
			}
		}

		//run optional app source updates
		if (!empty($action["optional_apps"]) && permission_exists("upgrade_source")) {

			$apps_updated = $apps_failed = 0;
			if (is_array($action["optional_apps"])) {
				foreach ($updateable_repos as $app_path => $app_details) {
					if (array_search(basename($app_path), $action["optional_apps"]) !== false) {
						$git_result = git_pull($app_path);
						if (!empty($git_result['result'])) {
							$apps_updated++;
						}
						else {
							$apps_failed++;
						}
						$_SESSION["response"]["optional_apps"][escape($app_details['name'])] = $git_result['message'];
					}
				}
			}

			if ($apps_updated != 0) { message::add($text['message-optional_apps_upgrade_source'], null, $message_timeout); }
			if ($apps_failed != 0) { message::add($text['message-optional_apps_upgrade_source_failed'], 'negative', $message_timeout); }

			//update the auto_loader cache just-in-case the source files have updated
			global $autoload;
			if ($autoload !== null && $autoload instanceof auto_loader) {
				$autoload->reload_classes();
				$autoload->update_cache();
			}

		}

		//load an array of the database schema and compare it with the active database
		if (!empty($action["upgrade_schema"]) && permission_exists("upgrade_schema")) {
			//update the database schema and types
			$schema = new schema(['database' => $database]);
			$_SESSION["response"]["schema"] = $schema->upgrade("html");
			message::add($text['message-upgrade_schema'], null, $message_timeout);
		}

		//process the apps defaults
		if (!empty($action["app_defaults"]) && permission_exists("upgrade_apps")) {
			//update the auto_loader cache just-in-case the source files have updated
			global $autoload;
			if ($autoload !== null && $autoload instanceof auto_loader) {
				$autoload->reload_classes();
				$autoload->update_cache();
			}

			$domain = new domains;
			$domain->upgrade();
			message::add($text['message-upgrade_apps'], null, $message_timeout);
		}

		//restore defaults of the selected menu
		if (!empty($action["menu_defaults"]) && permission_exists("menu_restore")) {
			global $autoload;
			if ($autoload !== null && $autoload instanceof auto_loader) {
				$autoload->reload_classes();
				$autoload->update_cache();
			}
			$sel_menu = is_string($_POST["sel_menu"] ?? null) ? explode('|', $_POST["sel_menu"]) : [];
			//only accept a uuid, it is used to delete and rebuild the menu
			$menu_uuid = is_uuid($sel_menu[0] ?? '') ? $sel_menu[0] : '';
			//only accept a language code, it is used to store the menu titles
			$menu_language = preg_match('/^[a-zA-Z0-9\-]{2,10}$/', $sel_menu[1] ?? '') ? $sel_menu[1] : '';
			$included = true;
			require_once("core/menu/menu_restore_default.php");
			unset($sel_menu);

			//unset the current session menu array
			unset($_SESSION['menu']['array']);

			//get the menu array and save it to the session
			$menu = new menu;
			$menu->menu_uuid = $settings->get('domain', 'menu');
			$_SESSION['menu']['array'] = $menu->menu_array();
			unset($menu);

			//set language
			$text = $language->get(null, '/core/upgrade');
			message::add($text['message-upgrade_menu'], null, $message_timeout);
		}

		//restore default permissions
		if (!empty($action["permission_defaults"]) && permission_exists("group_edit")) {
			global $autoload;
			if ($autoload !== null && $autoload instanceof auto_loader) {
				$autoload->reload_classes();
				$autoload->update_cache();
			}
			$included = true;
			require_once("core/groups/permissions_default.php");
			$text = $language->get(null, '/core/upgrade');
			message::add($text['message-upgrade_permissions'], null, $message_timeout);
		}

		//redirect the browser
		header("Location: ".PROJECT_PATH."/core/upgrade/index.php");
		exit;

	}

//process the http get (source preview)
	if (!empty($_GET['preview']) && is_string($_GET['preview'])) {
		//check the permission
		if (!permission_exists('upgrade_source')) {
			echo "access denied";
			exit;
		}
		//reject requests initiated from another site, this request runs git commands
		if (!token::same_origin()) {
			echo "access denied";
			exit;
		}
		$source_code = [];
		if (!empty($updateable_repos)) {
			foreach ($updateable_repos as $app_path => $app) {
				$repo_info = git_repo_info($app_path);
				if (empty($repo_info)) { continue; }
				$source_code[$app['app']] = $app_path;
			}
		}
		if ($_GET['preview'] == 'core') {
			$command = 'cd '.escapeshellarg($_SERVER['PROJECT_ROOT']).' && git fetch && git diff --name-only @ @{u}';
		}
		else if (array_key_exists($_GET['preview'], $source_code)) {
			$command = 'cd '.escapeshellarg($source_code[$_GET['preview']]).' && git fetch && git diff --name-only @ @{u}';
		}
		if (!empty($command)) {
			$response = explode(PHP_EOL, shell_exec($command));
			// simplify response
			if (!empty($response)) {
				foreach ($response as $l => $line) {
					if (empty($line)) { unset($response[$l]); }
					if (substr($line, 0, 8) == 'remote: ') { unset($response[$l]); }
					if (substr($line, 0, 8) == 'remote: ') { unset($response[$l]); }
					if (substr($line, 0, 19) == 'Unpacking objects: ') { unset($response[$l]); }
					if (substr($line, 0, 5) == 'From ') { unset($response[$l]); }
					if (substr($line, 0, 3) == '   ') { unset($response[$l]); }
				}
			}
			echo "<button type='button' class='btn btn-default' style='float: right;' onclick=\"ui_effects.fade_out('source_preview_layer', 200);\">".$text['button-close']."</button>\n";
			echo "<div class='title'>".$text['header-source_code_upgrade_preview']."</div>\n";
			echo "<br><br>\n";
			if (!empty($response) && is_array($response)) {
				echo str_replace('APP_NAME', (!empty($_GET['title']) ? "<strong>".htmlspecialchars($_GET['title'], ENT_QUOTES, 'UTF-8')."</strong>" : null), $text['description-source_code_changes_found']);
				echo "<br><br><br>\n";
				echo "<div class='file_paths'>\n";
				if (!empty($response) && is_array($response)) {
					foreach ($response as $l => $line) {
						$response[$l] = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
					}
					echo implode("<br>\n<hr style='margin: 3px 0;'>\n", $response);
				}
				echo "</div>\n";
			}
			else {
				echo str_replace('APP_NAME', (!empty($_GET['title']) ? "<strong>".htmlspecialchars($_GET['title'], ENT_QUOTES, 'UTF-8')."</strong>" : null), $text['description-source_code_no_changes_found']);
			}
			echo "<br><br>\n";
			echo "<center>\n";
			echo "	<button type='button' class='btn btn-default' style='margin-top: 15px;' onclick=\"ui_effects.fade_out('source_preview_layer', 200);\">".$text['button-close']."</button>\n";
			echo "</center>\n";
			exit;
		}
	}

//adjust color and initialize step counter
	$step = 1;
	$step_color = !empty($settings->get('theme', 'upgrade_step_color')) ? $settings->get('theme', 'upgrade_step_color') : color_adjust((!empty($settings->get('theme', 'form_table_label_background_color')) ? $settings->get('theme', 'form_table_label_background_color') : '#e5e9f0'), -0.1);
	$step_container_style = "width: 30px; height: 30px; border: 2px solid ".$step_color."; border-radius: 50%; float: left; text-align: center; vertical-align: middle;";
	$step_number_style = "font-size: 150%; font-weight: 600; color: ".$step_color.";";

//include the header and set the title
	$document['title'] = $text['title-upgrade'];
	require_once "resources/header.php";
	echo "<script language='JavaScript' type='text/javascript' src='".PROJECT_PATH."/resources/javascript/ui_effects.js.php'></script>\n";

//source preview layer
	echo "<div id='source_preview_layer' style='display: none;'>\n";
	echo "	<table cellpadding='0' cellspacing='0' border='0' width='100%' height='100%'>\n";
	echo "		<tr>\n";
	echo "			<td align='center' valign='middle'>\n";
	echo "				<span id='source_preview_container'></span>\n";
	echo "			</td>\n";
	echo "		</tr>\n";
	echo "	</table>\n";
	echo "</div>\n";

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//show the content
	echo "<form name='frm' id='frm' method='post'>\n";
	echo "	<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";

	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['header-upgrade']."</b></div>\n";
	echo "	<div class='actions'>\n";
	echo button::create(['type'=>'submit','label'=>$text['button-upgrade_execute'],'icon'=>$settings->get('theme', 'button_icon_save'),'id'=>'btn_save','collapse'=>'never']);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";
	echo $text['description-upgrade'];
	echo "<br /><br />";

	echo "<div class='card'>\n";
	if (permission_exists("upgrade_source") && !is_dir("/usr/share/examples/fusionpbx") && is_writeable(dirname(__DIR__, 2)."/.git")) {
		echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
		echo "<tr onclick=\"ui_effects.slide_toggle('tr_applications', 200);\">\n";
		echo "	<td width='30%' class='vncellreq' style='vertical-align: middle;'>\n";
		echo "		<div style='".$step_container_style."'><span style='".$step_number_style."'>".$step."</span></div>";
		echo "		<div class='mt-1'>".$text['label-upgrade_source']."</div>\n";
		echo "	</td>\n";
		echo "	<td width='70%' class='vtable' style='height: 50px; cursor: pointer;'>\n";
		echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
		echo "			<input type='checkbox'id='view_source_code_options' onclick=\"event.stopPropagation(); view_source_code_options_changed(this);\">\n";
		echo "			<span style='margin-left: 6px;' onclick=\"event.stopPropagation(); ui_effects.slide_toggle('tr_applications', 200);\">".$text['description-update_all_source_files']." (".$repos_count.")</span>\n";
		echo "		</div>\n";
		echo "	</td>\n";
		echo "</tr>\n";
		echo "</table>\n";

		echo "<div id='tr_applications' style='display: none;'>\n";

		echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
		echo "<tr onclick=\"if (document.getElementById('do_source')) { document.getElementById('do_source').checked = !document.getElementById('do_source').checked; if (document.getElementById('do_source').checked == false) { document.getElementById('view_source_code_options').checked = false; } }\">\n";
		echo "	<td width='30%' class='vncell' style='vertical-align: middle;'>\n";
		echo "		".$settings->get('theme', 'title', 'FusionPBX')."\n";
		echo "	</td>\n";
		echo "	<td width='70%' class='vtable' style='height: 50px; cursor: pointer;'>\n";
		echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
		echo "			<input type='checkbox' name='action[upgrade_source]' id='do_source' value='1' onclick=\"event.stopPropagation(); if (this.checked == false) { document.getElementById('view_source_code_options').checked = false; }\">\n";
		echo "			<span style='margin-left: 6px;'>".$text['description-upgrade_source']."</span>\n";
		echo "		</div>\n";
		//show current git version info
		chdir(dirname(__DIR__, 2));
		exec("git rev-parse --abbrev-ref HEAD 2>&1", $git_current_branch, $branch_return_value);
		$git_current_branch = $git_current_branch[0];
		exec("git log --pretty=format:'%H' -n 1 2>&1", $git_current_commit, $commit_return_value);
		$git_current_commit = $git_current_commit[0];

		if (!is_numeric($git_current_branch)) {
			echo "	<span style='font-weight: 600;'>".software::version()."</span>\n";
		}
		if ($branch_return_value == 0 && $commit_return_value == 0) {
			echo "	<a href='https://github.com/fusionpbx/fusionpbx/compare/".escape($git_current_commit)."...".escape($git_current_branch)."' target='_blank' title='".escape($git_current_commit)."' onclick=\"event.stopPropagation();\"><i>".escape($git_current_branch)."</i></a>";
			echo "&nbsp;&nbsp;<button type='button' class='btn btn-link btn-xs' onclick=\"event.stopPropagation(); source_preview('core',".htmlspecialchars(json_encode((string) $settings->get('theme', 'title', 'FusionPBX'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8').");\">".$text['button-preview']."</button>\n";
		}
		echo "	</td>\n";
		echo "</tr>\n";
		echo "</table>\n";

		if (!empty($updateable_repos) && is_array($updateable_repos)) {
			foreach ($updateable_repos as $app_path => $app) {
				$repo_info = git_repo_info($app_path);
				if (empty($repo_info)) { continue; }
				$pull_method = substr($repo_info['url'], 0, 4) == 'http' ? 'http' : 'ssh';
				echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
				echo "<tr onclick=\"if (document.getElementById('do_".$app['app']."')) { document.getElementById('do_".$app['app']."').checked = !document.getElementById('do_".$app['app']."').checked; if (document.getElementById('do_".$app['app']."').checked == false) { document.getElementById('view_source_code_options').checked = false; } }\">\n";
				echo "	<td width='30%' class='vncell' style='vertical-align: middle;'>\n";
				echo "		".escape($app['name'])."\n";
				echo "	</td>\n";
				echo "	<td width='70%' class='vtable' style='height: 50px; cursor: ".($pull_method == 'http' ? "pointer;'" : "help;' title=\"".$text['message-upgrade_manually'].": ".escape($repo_info['url'])."\"").">\n";
				echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
				if ($pull_method == 'http') {
					echo "		<input type='checkbox' name='action[optional_apps][]' class='do_optional_app' id='do_".$app['app']."' value='".$app['app']."' onclick=\"event.stopPropagation(); if (this.checked == false) { document.getElementById('view_source_code_options').checked = false; }\">\n";
				}
				else {
					echo "		<i class='fas fa-ban mr-3' style='opacity: 0.3; margin: 0 1px;'></i>\n";
				}
				echo "			<span style='margin-left: 6px;'>".escape($app['description'])."</span><br />\n";
				echo "		</div>\n";
				echo "		<span style='font-weight: 600;'>".escape($app['version'])."</span><i><a href='".escape(str_replace(['git@','.com:'],['https://','.com/'], $repo_info['url']))."/compare/".escape($repo_info['commit'])."...".escape($repo_info['branch'])." 'target='_blank' title='".escape($repo_info['commit'])."'><span style='margin-left: 6px;'>".escape($repo_info['branch'])."</span></i></a>\n";
				echo "		<span style='margin-left: 6px;'><button type='button' class='btn btn-link btn-xs' onclick=\"event.stopPropagation(); source_preview(".htmlspecialchars(json_encode((string) $app['app'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8').",".htmlspecialchars(json_encode((string) $app['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8').");\">".$text['button-preview']."</button></span>\n";
				echo "	</td>\n";
				echo "</tr>\n";
				echo "</table>\n";
			}
		}
		echo "</div>\n";

		$step++;
	}

	if (permission_exists("upgrade_schema")) {
		echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
		echo "<tr onclick=\"document.getElementById('do_schema').checked = !document.getElementById('do_schema').checked;\">\n";
		echo "	<td width='30%' class='vncellreq' style='vertical-align: middle;'>\n";
		echo "		<div style='".$step_container_style."'><span style='".$step_number_style."'>".$step."</span></div>";
		echo "		<div class='mt-1'>".$text['label-upgrade_schema']."</div>\n";
		echo "	</td>\n";
		echo "	<td width='70%' class='vtable' style='height: 50px; cursor: pointer;'>\n";
		echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
		echo "			<input type='checkbox' name='action[upgrade_schema]' id='do_schema' value='1' onclick=\"event.stopPropagation();\" style='margin: 0;'>\n";
		echo "			<span style='margin-left: 6px;'>".$text['description-upgrade_schema']."</span>\n";
		echo "		</div>\n";
		echo "	</td>\n";
		echo "</tr>\n";
		echo "</table>\n";
		$step++;
	}

	if (permission_exists("upgrade_apps")) {
		echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
		echo "<tr onclick=\"document.getElementById('do_apps').checked = !document.getElementById('do_apps').checked;\">\n";
		echo "	<td width='30%' class='vncellreq' style='vertical-align: middle;'>\n";
		echo "		<div style='".$step_container_style."'><span style='".$step_number_style."'>".$step."</span></div>";
		echo "		<div class='mt-1'>".$text['label-upgrade_apps']."</div>\n";
		echo "	</td>\n";
		echo "	<td width='70%' class='vtable' style='height: 50px; cursor: pointer;'>\n";
		echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
		echo "			<input type='checkbox' name='action[app_defaults]' id='do_apps' value='1' onclick=\"event.stopPropagation();\">\n";
		echo "			<span style='margin-left: 6px;'>".$text['description-upgrade_apps']."</span>\n";
		echo "		</div>\n";
		echo "	</td>\n";
		echo "</tr>\n";
		echo "</table>\n";
		$step++;
	}

	if (permission_exists("menu_restore")) {
		echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
		echo "<tr onclick=\"document.getElementById('do_menu').checked = !document.getElementById('do_menu').checked; ui_effects.fade_toggle('sel_menu', 200);\">\n";
		echo "	<td width='30%' class='vncellreq' style='vertical-align: middle;'>\n";
		echo "		<div style='".$step_container_style."'><span style='".$step_number_style."'>".$step."</span></div>";
		echo "		<div class='mt-1'>".$text['label-upgrade_menu']."</div>\n";
		echo "	</td>\n";
		echo "	<td width='70%' class='vtable' style='height: 50px; cursor: pointer;'>\n";
		echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
		echo "			<input type='checkbox' name='action[menu_defaults]' id='do_menu' value='1' onclick=\"event.stopPropagation(); ui_effects.fade_toggle('sel_menu', 200);\">";
		echo "			<select name='sel_menu' id='sel_menu' class='formfld' style='display: none; vertical-align: middle; margin-left: 5px;' onclick=\"event.stopPropagation();\">";
		$sql = "select * from v_menus order by menu_name asc;";
		$result = $database->select($sql, null, 'all');
		if (is_array($result) && sizeof($result) != 0) {
			foreach ($result as $row) {
				if ($row["menu_name"] == 'default') {
					echo "	<option selected value='".escape($row["menu_uuid"])."|".escape($row["menu_language"])."'>".escape($row["menu_name"])."</option>";
				}
				else {
					echo "	<option value='".escape($row["menu_uuid"])."|".escape($row["menu_language"])."'>".escape($row["menu_name"])."</option>";
				}
			}
		}
		unset ($sql, $result);
		echo "			</select>";
		echo "			<span style='margin-left: 6px;'>".$text['description-upgrade_menu']."</span>\n";
		echo "		</div>\n";
		echo "	</td>\n";
		echo "</tr>\n";
		echo "</table>\n";
		$step++;
	}

	if (permission_exists("group_edit")) {
		echo "<table width='100%' border='0' cellpadding='0' cellspacing='0'>\n";
		echo "<tr onclick=\"document.getElementById('do_permissions').checked = !document.getElementById('do_permissions').checked;\">\n";
		echo "	<td width='30%' class='vncellreq' style='vertical-align: middle;'>\n";
		echo "		<div style='".$step_container_style."'><span style='".$step_number_style."'>".$step."</span></div>";
		echo "		<div class='mt-1'>".$text['label-upgrade_permissions']."</div>\n";
		echo "	</td>\n";
		echo "	<td width='70%' class='vtable' style='height: 50px; cursor: pointer;'>\n";
		echo "		<div style='display: flex; align-items: center; margin-bottom: 3px;'>\n";
		echo "			<input type='checkbox' name='action[permission_defaults]' id='do_permissions' value='1' onclick=\"event.stopPropagation();\">\n";
		echo "			<span style='margin-left: 6px;'>".$text['description-upgrade_permissions']."</span>\n";
		echo "		</div>\n";
		echo "	</td>\n";
		echo "</tr>\n";
		echo "</table>\n";
		$step++;
	}
	echo "</div>\n";

	echo "</form>\n";

	echo "<br />";
	if (!empty($_SESSION["response"]) && is_array($_SESSION["response"])) {
		foreach($_SESSION["response"] as $part => $response){
			echo "<div class='card'>\n";
			echo "<b>".$text["label-results"]." - ".$text["label-{$part}"];
			echo "</b><br /><br />";
			$error_found = false;
			if ($part == "optional_apps") {
				foreach ($response as $app_name => $app_response) {
					echo "<strong>".$app_name."</strong><br>\n";
					$error_found = false;
					foreach ($app_response as $l => $response_line) {
						if (substr_count($response_line, 'error: ') != 0) {
							$error_found = true;
							$app_response[$l] = str_replace('error:', 'Error:', $response_line);
						}
					}
					if ($error_found) { $error_style = 'color: red;'; }
					echo "<pre".(!empty($error_style) ? " style='".$error_style."'" : null).">\n";
					foreach ($app_response as $response_line) {
						echo htmlspecialchars($response_line) . "\n";
					}
					echo "</pre>\n";
					unset($error_found, $error_style);
				}
			}
			else if (is_array($response)) {
				foreach ($response as $l => $response_line) {
					if (substr_count($response_line, 'error: ') != 0) {
						$error_found = true;
						$response[$l] = str_replace('error:', 'Error:', $response_line);
					}
				}
				if ($error_found) { $error_style = 'color: red;'; }
				echo "<pre".(!empty($error_style) ? " style='".$error_style."'" : null).">\n";
				echo htmlspecialchars(implode("\n", $response), ENT_QUOTES, 'UTF-8');
				echo "</pre>";
				unset($error_found, $error_style);
			}
			else {
				echo $response;
			}
			echo "</div>\n";
		}
		unset($_SESSION["response"]);
	}

//source preview script
	echo "<script>\n";
	echo "//checkbox handler for the source code options\n";
	echo "function view_source_code_options_changed(checkbox) {\n";
	echo "	if (!checkbox.checked) {\n";
	echo "		ui_helpers.set_element_checked('do_source', false);\n";
	echo "		ui_helpers.set_elements_checked('.do_optional_app', false);\n";
	echo "	}\n";
	echo "	else {\n";
	echo "		ui_effects.slide_down('tr_applications', 200);\n";
	echo "		ui_helpers.set_element_checked('do_source', true);\n";
	echo "		ui_helpers.set_elements_checked('.do_optional_app', true);\n";
	echo "	}\n";
	echo "}\n";
	echo "function source_preview(source, title) {\n";
	echo "	var url = ".json_encode((string) ($_SERVER['PHP_SELF'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT)." + '?preview=' + encodeURIComponent(source) + '&title=' + encodeURIComponent(title);\n";
	echo "	//fetch the preview and inject it into the layer\n";
	echo "	fetch(url, { cache: 'no-store' })\n";
	echo "		.then(function(response) { return response.text(); })\n";
	echo "		.then(function(response) {\n";
	echo "			var container = document.getElementById('source_preview_container');\n";
	echo "			var layer = document.getElementById('source_preview_layer');\n";
	echo "			if (container) { container.innerHTML = response; }\n";
	echo "			if (layer) { ui_effects.fade_in(layer, 400); }\n";
	echo "		})\n";
	echo "		.catch(function() {});\n";
	echo "}\n";
	echo "</script>\n";

//include the footer
	require_once "resources/footer.php";

?>
