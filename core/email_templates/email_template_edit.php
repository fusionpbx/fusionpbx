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
 Portions created by the Initial Developer are Copyright (C) 2018-2025
 the Initial Developer. All Rights Reserved.
*/

//includes files
	require_once dirname(__DIR__, 2) . "/resources/require.php";
	require_once "resources/check_auth.php";

//check permissions
	if (!(permission_exists('email_template_add') || permission_exists('email_template_edit'))) {
		echo "access denied";
		exit;
	}

//add multi-lingual support
	$language = new text;
	$text = $language->get();

//action add or update
	if (!empty($_REQUEST["id"]) && is_uuid($_REQUEST["id"])) {
		$action = "update";
		$email_template_uuid = $_REQUEST["id"];
	}
	else {
		$action = "add";
	}

//set the defaults
	$template_language = '';
	$template_category = '';
	$template_subcategory = '';
	$template_subject = '';
	$template_body = '';
	$template_type = '';
	$template_description = '';

//get http post variables and set them to php variables
	if (!empty($_POST)) {
		$domain_uuid = is_string($_POST["domain_uuid"] ?? null) ? $_POST["domain_uuid"] : '';
		$template_language = is_string($_POST["template_language"] ?? null) ? $_POST["template_language"] : '';
		$template_category = is_string($_POST["template_category"] ?? null) ? $_POST["template_category"] : '';
		$template_subcategory = is_string($_POST["template_subcategory"] ?? null) ? $_POST["template_subcategory"] : '';
		$template_subject = is_string($_POST["template_subject"] ?? null) ? $_POST["template_subject"] : '';
		$template_body = is_string($_POST["template_body"] ?? null) ? $_POST["template_body"] : '';
		$template_type = is_string($_POST["template_type"] ?? null) ? $_POST["template_type"] : '';
		$template_enabled = is_string($_POST["template_enabled"] ?? null) ? $_POST["template_enabled"] : '';
		$template_description = is_string($_POST["template_description"] ?? null) ? $_POST["template_description"] : '';

		//the type is limited to the values used by the email templates
		if (!in_array($template_type, ['html', 'text'], true)) {
			$template_type = 'html';
		}

		//the enabled field is limited to a boolean value
		if (!in_array($template_enabled, ['true', 'false'], true)) {
			$template_enabled = 'true';
		}
	}

//verify the email template belongs to the current domain or is global
	if (!empty($_POST["email_template_uuid"]) && is_uuid($_POST["email_template_uuid"])) {
		$email_template_uuid = $_POST["email_template_uuid"];
	}
	if (!empty($email_template_uuid) && is_uuid($email_template_uuid) && !permission_exists('email_template_all')) {
		$sql = "select email_template_uuid from v_email_templates ";
		$sql .= "where (domain_uuid = :domain_uuid or domain_uuid is null) ";
		$sql .= "and email_template_uuid = :email_template_uuid ";
		$parameters['domain_uuid'] = $_SESSION['domain_uuid'];
		$parameters['email_template_uuid'] = $email_template_uuid;
		$row = $database->select($sql, $parameters, 'row');
		if (empty($row)) {
			echo "access denied";
			exit;
		}
		unset($sql, $parameters, $row);
	}

//process the user data and save it to the database
	if (!empty($_POST) && empty($_POST["persistformvar"])) {

		//get the uuid from the POST
			if ($action == "update") {
				$email_template_uuid = $_POST["email_template_uuid"];
			}

		//validate the token
			$token = new token;
			if (!$token->validate($_SERVER['PHP_SELF'])) {
				message::add($text['message-invalid_token'],'negative');
				header('Location: email_templates.php');
				exit;
			}

		//check for all required data
			$msg = '';
			if (empty($template_language)) { $msg .= $text['message-required']." ".$text['label-template_language']."<br>\n"; }
			if (empty($template_category)) { $msg .= $text['message-required']." ".$text['label-template_category']."<br>\n"; }
			if (empty($template_subject)) { $msg .= $text['message-required']." ".$text['label-template_subject']."<br>\n"; }
			if (empty($template_body)) { $msg .= $text['message-required']." ".$text['label-template_body']."<br>\n"; }
			if (!empty($msg) && empty($_POST["persistformvar"])) {
				require_once "resources/header.php";
				require_once "resources/persist_form_var.php";
				echo "<div align='center'>\n";
				echo "<table><tr><td>\n";
				echo $msg."<br />";
				echo "</td></tr></table>\n";
				persistformvar($_POST);
				echo "</div>\n";
				require_once "resources/footer.php";
				return;
			}

		//add the email_template_uuid
			if (empty($_POST["email_template_uuid"]) || !is_uuid($_POST["email_template_uuid"])) {
				$email_template_uuid = uuid();
			}

		//restrict the domain unless allowed to manage all domains
			if (!permission_exists('email_template_all') && !empty($domain_uuid) && $domain_uuid != $_SESSION['domain_uuid']) {
				$domain_uuid = $_SESSION['domain_uuid'];
			}

		//prepare the array
			$array['email_templates'][0]['domain_uuid'] = $domain_uuid;
			$array['email_templates'][0]['email_template_uuid'] = $email_template_uuid;
			$array['email_templates'][0]['template_language'] = $template_language;
			$array['email_templates'][0]['template_category'] = $template_category;
			$array['email_templates'][0]['template_subcategory'] = $template_subcategory;
			$array['email_templates'][0]['template_subject'] = $template_subject;
			$array['email_templates'][0]['template_body'] = $template_body;
			$array['email_templates'][0]['template_type'] = $template_type;
			$array['email_templates'][0]['template_enabled'] = $template_enabled;
			$array['email_templates'][0]['template_description'] = $template_description;

		//save to the data
			if (!empty($email_template_uuid)) {
				$database->uuid($email_template_uuid);
			}
			$database->save($array);

		//redirect the user
			if (isset($action)) {
				if ($action == "add") {
					message::add($text['message-add']);
				}
				if ($action == "update") {
					message::add($text['message-update']);
				}
				header('Location: email_template_edit.php?id='.escape($email_template_uuid));
				exit;
			}
	}

//pre-populate the form
	if (!empty($_GET) && empty($_POST["persistformvar"]) && is_uuid($_GET["id"] ?? '')) {
		$email_template_uuid = $_GET["id"];
		$sql = "select ";
		$sql .= "email_template_uuid, ";
		$sql .= "domain_uuid, ";
		$sql .= "template_language, ";
		$sql .= "template_category, ";
		$sql .= "template_subcategory, ";
		$sql .= "template_subject, ";
		$sql .= "template_body, ";
		$sql .= "template_type, ";
		$sql .= "template_enabled, ";
		$sql .= "template_description ";
		$sql .= "from v_email_templates ";
		$sql .= "where email_template_uuid = :email_template_uuid ";
		$parameters['email_template_uuid'] = $email_template_uuid;
		$row = $database->select($sql, $parameters, 'row');
		if (!empty($row)) {
			$domain_uuid = $row["domain_uuid"];
			$template_language = $row["template_language"];
			$template_category = $row["template_category"];
			$template_subcategory = $row["template_subcategory"];
			$template_subject = $row["template_subject"];
			$template_body = $row["template_body"];
			$template_type = $row["template_type"];
			$template_enabled = $row["template_enabled"];
			$template_description = $row["template_description"];
		}
		unset($sql, $parameters, $row);
	}

//load editor preferences/defaults
	$setting_size = !empty($settings->get('editor', 'font_size')) ? $settings->get('editor', 'font_size') : '12px';
	if (!preg_match('/^(\d+(\.\d+)?|auto)(px|pt|em|%)$/', (string) $setting_size)) {
		$setting_size = '12px';
	}
	$setting_theme = !empty($settings->get('editor', 'theme')) ? $settings->get('editor', 'theme') : 'cobalt';
	if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $setting_theme)) {
		$setting_theme = 'cobalt';
	}
	$setting_invisibles = filter_var($settings->get('editor', 'invisibles', 'false'), FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
	$setting_indenting = filter_var($settings->get('editor', 'indent_guides', 'false'), FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
	$setting_numbering = filter_var($settings->get('editor', 'line_numbers', 'true'), FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';

//set the defaults
	$template_enabled = $template_enabled ?? true;

//create token
	$object = new token;
	$token = $object->create($_SERVER['PHP_SELF']);

//include the header
	$document['title'] = $text['title-email_template'];
	require_once "resources/header.php";

//form sections -----------------------------------------------------------------
$email_template_form_sections = [
	['id' => 'sec-details', 'icon' => 'gear', 'title' => $text['title-email_template_details'] ?? 'Details', 'heading' => false],
	['id' => 'sec-body', 'icon' => 'code', 'title' => $text['title-email_template_editor'] ?? 'Editor', 'heading' => false],
	['id' => 'sec-preview', 'icon' => 'eye', 'title' => $text['title-email_template_preview'] ?? 'Preview', 'heading' => false],
];

//lookup by id, so a card can find its own heading from the registry above
$email_template_form_section_index = [];
foreach ($email_template_form_sections as $email_template_form_section) {
	$email_template_form_section_index[$email_template_form_section['id']] = $email_template_form_section;
}

//the tabs shown above the form. the tab bar and the tab panels are built from this list.
$email_template_form_tabs = [
	['id' => 'details', 'icon' => 'gear', 'title' => $text['title-email_template_details'] ?? 'Details'],
	['id' => 'editor', 'icon' => 'code', 'title' => $text['title-email_template_editor'] ?? 'Editor'],
];

//section helpers ---------------------------------------------------------------

//define the email template card open function
function email_template_section_open($id) {
	global $email_template_form_section_index;

	$section = $email_template_form_section_index[$id] ?? null;
	if ($section === null) {
		return;
	}

	echo "<div class='form_set card' id='" . escape($id) . "'>\n";
	//each card sits directly below its tab, whose label already names it, so a
	//card heading there would only repeat the tab. all cards suppress their
	//heading via 'heading' => false in the registry above.
	if ($section['heading'] ?? true) {
		echo "	<div class='heading'>\n";
		echo "		<span class='heading-label'><span class='fa-solid fa-'" . escape($section['icon']) . " fa-fw'></span><b>" . $section['title'] . "</b></span>\n";
		echo "	</div>\n";
	}
}

//define the email template card close function
function email_template_section_close() {
	echo "</div>\n";
}

//page styles. The responsive grid itself (.form_grid / .form_set / .label / .field)
//comes from the theme; this block only adds what the theme does not provide for a
//card heading, plus page-specific tweaks (anchors, nav bar, overflow).
$card_gap = $settings->get('theme', 'email_template_form_card_margin', '20px');

//define the CSS styles
	echo "<style>\n";
	//the grid track width. the theme defines this as div.form_grid (themes/default/
	//css.php), which out-specifies a plain .form_grid selector, so the element must be
	//part of the selector here or the rule is silently ignored.
	echo "	div.form_grid,\n";
	echo "	div.form_set {\n";
	echo "		box-sizing: border-box;\n";
	echo "		}\n";
	echo "	div.form_grid {\n";
	echo "		grid-template-columns: repeat(auto-fit, minmax(" . $settings->get('theme', 'email_template_form_column_min_width', '400px') . ", 1fr));\n";
	echo "		}\n";
	//on large displays raise the minimum track width so fewer, wider panels are used.
	echo "	@media screen and (min-width: " . $settings->get('theme', 'email_template_form_wide_breakpoint', '1850px') . ") {\n";
	echo "		div.form_grid {\n";
	echo "			grid-template-columns: repeat(auto-fit, minmax(" . $settings->get('theme', 'email_template_form_column_width_wide', '560px') . ", 1fr));\n";
	echo "			}\n";
	echo "		}\n";
	//card spacing mirrors core/contacts/contact_edit.php exactly: a 20px gutter between
	//cards on every side.
	echo "	div.card {\n";
	echo "		margin-bottom: " . $card_gap . ";\n";
	echo "		}\n";
	//xs: one panel per row.
	echo "	@media screen and (max-width: 600px) {\n";
	echo "		div.form_grid {\n";
	echo "			width: 100%;\n";
	echo "			grid-template-columns: 1fr;\n";
	echo "			}\n";
	echo "		div.form_set {\n";
	echo "			width: 100% !important;\n";
	echo "			padding: " . $card_gap . ";\n";
	echo "			grid-template-columns: minmax(90px, auto) minmax(120px, 1fr);\n";
	echo "			}\n";
	echo "		div.form_set > .label {\n";
	echo "			white-space: normal;\n";
	echo "			}\n";
	echo "		}\n";
	echo "	@media screen and (min-width: 601px) {\n";
	echo "		div.form_grid {\n";
	echo "			width: calc(100% + " . $card_gap . ");\n";
	echo "			}\n";
	echo "		div.form_set {\n";
	echo "			width: calc(100% - " . $card_gap . ");\n";
	echo "			padding: " . $card_gap . ";\n";
	echo "			}\n";
	echo "		}\n";
	//card headings inherit the page font size and family on purpose, to match
	//core/contacts/contact_edit.php.
	echo "	.form_set > .heading {\n";
	echo "		grid-column: 1 / -1;\n";
	echo "		font-weight: bold;\n";
	echo "		text-align: left;\n";
	echo "		}\n";
	//icon and category name share one line.
	echo "	.form_set > .heading .heading-label {\n";
	echo "		display: block;\n";
	echo "		white-space: nowrap;\n";
	echo "		overflow: hidden;\n";
	echo "		text-overflow: ellipsis;\n";
	echo "		}\n";
	//gap between the icon and the name.
	echo "	.form_set > .heading .heading-label b {\n";
	echo "		margin-left: 6px;\n";
	echo "		}\n";
	//long help text must wrap inside a narrow grid column rather than overflow it
	echo "	.form_set > .field {\n";
	echo "		min-width: 0;\n";
	echo "		word-wrap: break-word;\n";
	echo "		overflow-wrap: break-word;\n";
	echo "		}\n";
	//grid alignment.
	echo "	.form_set {\n";
	echo "		align-content: start;\n";
	echo "		align-items: stretch;\n";
	echo "		}\n";
	//inline controls sit flush with the top of the text line they share.
	echo "	.form_set > .field input,\n";
	echo "	.form_set > .field select,\n";
	echo "	.form_set > .field textarea,\n";
	echo "	.form_set > .field button,\n";
	echo "	.form_set > .field .switch {\n";
	echo "		vertical-align: top;\n";
	echo "		}\n";
	//form controls must never exceed the grid column they sit in.
	echo "	.form_set > .field input,\n";
	echo "	.form_set > .field select,\n";
	echo "	.form_set > .field textarea {\n";
	echo "		max-width: 100%;\n";
	echo "		box-sizing: border-box;\n";
	echo "		}\n";
	//the ACE editor fills its field cell.
	echo "	.form_set > .field textarea {\n";
	echo "		width: 100%;\n";
	echo "		}\n";
	//tab bar. follows the extension edit form_layout tabs color scheme: inactive
	//tabs carry no visible border (1px transparent keeps the box geometry stable)
	//and hover uses the form label background; the active tab takes the card
	//background and the field border color, minus the bottom border, so it reads
	//as joined to the panel below it.
	$tab_border_color = $settings->get('theme', 'form_table_field_border_color', '#e5e9f0');
	$tab_hover_background_color = $settings->get('theme', 'form_table_label_background_color', '#e5e9f0');
	$tab_active_background_color = $settings->get('theme', 'card_background_color', '#ffffff');
	//relative offset lifts the strip 1px above its layout position; the
	//panel below is untouched, so the active tab sits flush with the card top.
	echo "	.email_template-tabs {\n";
	echo "		display: flex;\n";
	echo "		flex-wrap: wrap;\n";
	echo "		gap: 4px;\n";
	echo "		padding: 4px 0 0 0;\n";
	echo "		position: relative;\n";
	echo "		top: -1px;\n";
	echo "		z-index: 2;\n";
	echo "		margin-bottom: -1px;\n";
	echo "		}\n";
	echo "	.email_template-tabs a.email_template-tab {\n";
	echo "		padding: 8px 16px;\n";
	echo "		border: 1px solid transparent;\n";
	echo "		border-radius: 4px 4px 0 0;\n";
	echo "		text-decoration: none;\n";
	echo "		white-space: nowrap;\n";
	echo "		background: transparent;\n";
	echo "		color: inherit;\n";
	echo "		position: relative;\n";
	echo "		top: 1px;\n";
	echo "		}\n";
	echo "	.email_template-tabs a.email_template-tab:hover {\n";
	echo "		background: " . $tab_hover_background_color . ";\n";
	echo "		}\n";
	echo "	.email_template-tabs a.email_template-tab.active {\n";
	echo "		border-bottom: none;\n";
	echo "		background: " . $tab_active_background_color . ";\n";
	echo "		border-color: " . $tab_border_color . ";\n";
	echo "		font-weight: bold;\n";
	echo "		cursor: default;\n";
	echo "		}\n";
	//editor and preview iframe
	echo "	div#editor {\n";
	echo "		clear: right;\n";
	echo "		text-align: left;\n";
	echo "		width: 100%;\n";
	echo "		height: 600px;\n";
	echo "		font-size: 12px;\n";
	echo "		}\n";
	echo "	#sec-preview {\n";
	echo "		display: flex;\n";
	echo "		flex-direction: column;\n";
	echo "		min-height: 500px;\n";
	echo "		}\n";
	echo "	#sec-preview > .field {\n";
	echo "		flex: 1;\n";
	echo "		display: flex;\n";
	echo "		flex-direction: column;\n";
	echo "		}\n";
	echo "	iframe#template_preview {\n";
	echo "		width: 100%;\n";
	echo "		flex: 1;\n";
	echo "		min-height: 400px;\n";
	echo "		border: 0;\n";
	echo "		background-color: #fff;\n";
	echo "		}\n";
	//editor toolbar. sits above the editor, floating right on wide screens; the
	//max-width plus overflow-x keeps it inside the card when the window is narrow.
	//the media query below turns it into a full-width, horizontally scrollable
	//strip on phones.
	echo "	div.editor_toolbar {\n";
	echo "		float: right;\n";
	echo "		padding-top: 5px;\n";
	echo "		max-width: 100%;\n";
	echo "		overflow-x: auto;\n";
	echo "		-webkit-overflow-scrolling: touch;\n";
	echo "		}\n";
	//the editor tab splits the screen in two: the editor on the left, the preview on
	//the right. the extra class out-specifies the div.form_grid rules above, so the
	//split holds on every breakpoint. below 900px the two panels stack instead.
	echo "	div.form_grid.email_template-editor-grid {\n";
	echo "		grid-template-columns: 1fr 1fr;\n";
	echo "		}\n";
	echo "	@media screen and (max-width: 900px) {\n";
	echo "		div.form_grid.email_template-editor-grid {\n";
	echo "			grid-template-columns: 1fr;\n";
	echo "			}\n";
	echo "		}\n";
	//mobile (xs): stack the action bar heading above the buttons, grow the
	//tabs into full-width tap targets, let the editor toolbar span the card
	//and scroll horizontally, and shrink the editor and preview so they fit
	//a phone screen.
	echo "	@media screen and (max-width: 600px) {\n";
	echo "		div.action_bar > div.heading,\n";
	echo "		div.action_bar > div.actions {\n";
	echo "			float: none;\n";
	echo "			}\n";
	echo "		div.action_bar > div.actions {\n";
	echo "			margin-top: 8px;\n";
	echo "			}\n";
	echo "		.email_template-tabs a.email_template-tab {\n";
	echo "			flex: 1 1 auto;\n";
	echo "			padding: 10px 8px;\n";
	echo "			text-align: center;\n";
	echo "			}\n";
	echo "		div.editor_toolbar {\n";
	echo "			float: none;\n";
	echo "			width: 100%;\n";
	echo "			}\n";
	echo "		select#size,\n";
	echo "		select#theme {\n";
	echo "			max-width: 45%;\n";
	echo "			}\n";
	echo "		div#editor {\n";
	echo "			height: 400px;\n";
	echo "			}\n";
	echo "		#sec-preview {\n";
	echo "			min-height: 300px;\n";
	echo "			}\n";
	echo "		iframe#template_preview {\n";
	echo "			min-height: 250px;\n";
	echo "			}\n";
	echo "		}\n";
	echo "</style>\n";

	echo "<script language='JavaScript' type='text/javascript'>\n";

	echo "	function toggle_option(opt) {\n";
	echo "		switch (opt) {\n";
	echo "			case 'numbering':\n";
	echo "				toggle_option_do('showLineNumbers');\n";
	echo "				toggle_option_do('fadeFoldWidgets');\n";
	echo "				break;\n";
	echo "			case 'invisibles':\n";
	echo "				toggle_option_do('showInvisibles');\n";
	echo "				break;\n";
	echo "			case 'indenting':\n";
	echo "				toggle_option_do('displayIndentGuides');\n";
	echo "				break;\n";
	echo "		}\n";
	echo "		focus_editor();\n";
	echo "	}\n";

	echo "	function toggle_option_do(opt_name) {\n";
	echo "		var opt_val = editor.getOption(opt_name);\n";
	echo "		editor.setOption(opt_name, ((opt_val) ? false : true));\n";
	echo "	}\n";

	echo "	function focus_editor() {\n";
	echo "		editor.focus();\n";
	echo "	}\n";

	//copy the value from the editor on submit
	echo "	function set_value() {\n";
	echo "		document.getElementById('template_body').value = editor.session.getValue();\n";
	echo "	}\n";

	//load editor value from hidden textarea
	echo "	function load_value() {\n";
	echo "		editor.session.setValue(document.getElementById('template_body').value);\n";
	echo "	}\n";

	//render the preview of the template body
	echo "	var preview_timer = null;\n";
	echo "	function render_preview() {\n";
	echo "		var frame = document.getElementById('template_preview');\n";
	echo "		if (!frame) { return; }\n";
	echo "		var content = editor.session.getValue();\n";
	echo "		var type_select = document.querySelector(\"select[name='template_type']\");\n";
	echo "		var template_type = type_select ? type_select.value : 'html';\n";
	echo "		var doc = frame.contentDocument || frame.contentWindow.document;\n";
	echo "		doc.open();\n";
	echo "		if (template_type === 'text') {\n";
	echo "			var escaped = content.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');\n";
	echo '			doc.write("<pre style=\'white-space: pre-wrap; font-family: monospace; margin: 0; padding: 8px;\'>" + escaped + "</pre>");';
	echo "\n";
	echo "		} else {\n";
	echo "			doc.write(content);\n";
	echo "		}\n";
	echo "		doc.close();\n";
	echo "	}\n";
	echo "	function render_preview_delayed() {\n";
	echo "		clearTimeout(preview_timer);\n";
	echo "		preview_timer = setTimeout(render_preview, 500);\n";
	echo "	}\n";

	//switch between the details and editor tabs. the ace editor is initialized
	//while its tab is hidden, so it must be resized once the tab becomes visible.
	echo "	function show_tab(tab) {\n";
	echo "		var buttons = document.querySelectorAll('.email_template-tabs .email_template-tab');\n";
	echo "		for (var i = 0; i < buttons.length; i++) {\n";
	echo "			buttons[i].classList.toggle('active', buttons[i].id === 'tab-' + tab + '-btn');\n";
	echo "		}\n";
	echo "		var panels = document.querySelectorAll('.email_template-tab-panel');\n";
	echo "		for (var i = 0; i < panels.length; i++) {\n";
	echo "			panels[i].style.display = (panels[i].id === 'tab-' + tab) ? '' : 'none';\n";
	echo "		}\n";
	echo "		if (tab === 'editor' && typeof editor !== 'undefined') {\n";
	echo "			editor.resize();\n";
	echo "		}\n";
	echo "	}\n";

	echo "</script>\n";

//show the content
	echo "<form name='frm' id='frm' method='post'>\n";

	echo "<div class='action_bar' id='action_bar'>\n";
	echo "	<div class='heading'><b>".$text['title-email_template']."</b></div>\n";
	echo "	<div class='actions'>\n";
	echo button::create(['type'=>'button','label'=>$text['button-back'],'icon'=>$settings->get('theme', 'button_icon_back'),'id'=>'btn_back','style'=>'margin-right: 15px;','link'=>'email_templates.php']);
	echo button::create(['type'=>'button','label'=>$text['button-save'],'icon'=>$settings->get('theme', 'button_icon_save'),'id'=>'btn_save','onclick'=>"set_value(); document.getElementById('frm').submit();"]);
	echo "	</div>\n";
	echo "	<div style='clear: both;'></div>\n";
	echo "</div>\n";

//tab bar. built from the tab list above. the details tab holds the input form, the
//editor tab holds the body editor and the live preview side by side.
	echo "<div class='email_template-tabs'>\n";
	foreach ($email_template_form_tabs as $email_template_form_tab) {
		$active = $email_template_form_tab['id'] == 'details' ? ' active' : null;
		echo "	<a href='javascript:void(0);' class='email_template-tab".$active."' id='tab-".escape($email_template_form_tab['id'])."-btn' onclick=\"show_tab('".escape($email_template_form_tab['id'])."');\">\n";
		echo "		<span class='fa-solid fa-".escape($email_template_form_tab['icon'])." fa-fw' style='margin-right: 6px;'></span>".$email_template_form_tab['title']."\n";
		echo "	</a>\n";
	}
	echo "</div>\n";

//tab: details. one container holds every group; the browser places the cards side
//by side (or stacked) according to available width - same approach as
//core/contacts/contact_edit.php.
	echo "<div class='email_template-tab-panel' id='tab-details'>\n";
	echo "<div class='form_grid'>\n";

//card: details
	email_template_section_open('sec-details');
	echo "<div class='label required'>\n";
	echo "	".$text['label-template_subject']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<input class='formfld' type='text' name='template_subject' maxlength='255' value=\"".escape($template_subject)."\">\n";
	echo "	<br />\n";
	echo "	".$text['description-template_subject']."\n";
	echo "</div>\n";

	echo "<div class='label required'>\n";
	echo "	".$text['label-template_language']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<input class='formfld' type='text' name='template_language' maxlength='255' value=\"".escape($template_language)."\">\n";
	echo "	<br />\n";
	echo "	".$text['description-template_language']."\n";
	echo "</div>\n";

	echo "<div class='label required'>\n";
	echo "	".$text['label-template_category']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<input class='formfld' type='text' name='template_category' maxlength='255' value=\"".escape($template_category)."\">\n";
	echo "	<br />\n";
	echo "	".$text['description-template_category']."\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "	".$text['label-template_subcategory']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<input class='formfld' type='text' name='template_subcategory' maxlength='255' value=\"".escape($template_subcategory)."\">\n";
	echo "	<br />\n";
	echo "	".$text['description-template_subcategory']."\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "	".$text['label-domain']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<select class='formfld' name='domain_uuid'>\n";
	if (!is_uuid($domain_uuid)) {
		echo "		<option value='' selected='selected'>".$text['label-global']."</option>\n";
	}
	else {
		echo "		<option value=''>".$text['label-global']."</option>\n";
	}
	foreach ($_SESSION['domains'] as $row) {
		if ($row['domain_uuid'] == $domain_uuid) {
			echo "		<option value='".escape($row['domain_uuid'])."' selected='selected'>".escape($row['domain_name'])."</option>\n";
		}
		else {
			echo "		<option value='".escape($row['domain_uuid'])."'>".escape($row['domain_name'])."</option>\n";
		}
	}
	echo "	</select>\n";
	echo "	<br />\n";
	echo "	".(!empty($text['description-domain_uuid']) ? $text['description-domain_uuid'] : null)."\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "	".$text['label-template_type']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<select class='formfld' name='template_type'>\n";
	echo "		<option value='html'>HTML</option>\n";
	echo "		<option value='text' ".($template_type == 'text' ? "selected='selected'" : null).">".$text['label-template_text']."</option>\n";
	echo "	</select>\n";
	echo "	<br />\n";
	echo "	".$text['description-template_type']."\n";
	echo "</div>\n";

	echo "<div class='label required'>\n";
	echo "	".$text['label-template_enabled']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	if ($input_toggle_style_switch) {
		echo "		<span class='switch'>\n";
	}
	echo "		<select class='formfld' id='template_enabled' name='template_enabled'>\n";
	echo "			<option value='true' ".($template_enabled == true ? "selected='selected'" : null).">".$text['option-true']."</option>\n";
	echo "			<option value='false' ".($template_enabled == false ? "selected='selected'" : null).">".$text['option-false']."</option>\n";
	echo "		</select>\n";
	if ($input_toggle_style_switch) {
		echo "			<span class='slider'></span>\n";
		echo "		</span>\n";
	}
	echo "		<br />\n";
	echo "		".$text['description-template_enabled']."\n";
	echo "</div>\n";

	echo "<div class='label'>\n";
	echo "	".$text['label-template_description']."\n";
	echo "</div>\n";
	echo "<div class='field'>\n";
	echo "	<input class='formfld' type='text' name='template_description' maxlength='255' value=\"".escape($template_description)."\">\n";
	echo "	<br />\n";
	echo "	".$text['description-template_description']."\n";
	echo "</div>\n";

//close the email template card
	email_template_section_close();

//close the details grid and tab panel
	echo "</div>\n";
	echo "</div>\n";

//tab: editor. the editor and the preview share the tab, split evenly left to right.
	echo "<div class='email_template-tab-panel' id='tab-editor' style='display: none;'>\n";
	echo "<div class='form_grid email_template-editor-grid'>\n";

//card: editor
	email_template_section_open('sec-body');
	echo "<div class='field' style='grid-column: 1 / -1;'>\n";
	echo "	<textarea class='formfld' name='template_body' id='template_body' style='display: none;'>".escape_textarea($template_body)."</textarea>\n";
	echo "	<div class='editor_toolbar'>\n";
	echo "		<table cellpadding='0' cellspacing='0' border='0'>\n";
	echo "		<tr>\n";
	echo "			<td valign='middle' style='padding-left: 6px;'><i class='fas fa-list-ul fa-lg ace_control' title=\"".$text['label-toggle_line_numbers']."\" onclick=\"toggle_option('numbering');\"></i></td>\n";
	echo "			<td valign='middle' style='padding-left: 6px;'><i class='fas fa-eye-slash fa-lg ace_control' title=\"".$text['label-toggle_invisibles']."\" onclick=\"toggle_option('invisibles');\"></i></td>\n";
	echo "			<td valign='middle' style='padding-left: 6px;'><i class='fas fa-indent fa-lg ace_control' title=\"".$text['label-toggle_indent_guides']."\" onclick=\"toggle_option('indenting');\"></i></td>\n";
	echo "			<td valign='middle' style='padding-left: 6px;'><i class='fas fa-search fa-lg ace_control' title=\"".$text['label-find_replace']."\" onclick=\"editor.execCommand('replace');\"></i></td>\n";
	echo "			<td valign='middle' style='padding-left: 6px;'><i class='fas fa-chevron-down fa-lg ace_control' title=\"".$text['label-go_to_line']."\" onclick=\"editor.execCommand('gotoline');\"></i></td>\n";
	echo "			<td valign='middle' style='padding-left: 15px;'>\n";
	echo "				<select id='size' class='formfld' onchange=\"document.getElementById('editor').style.fontSize = this.options[this.selectedIndex].value; focus_editor();\">\n";
	$sizes = explode(',','9px,10px,11px,12px,14px,16px,18px,20px');
	if (!in_array($setting_size, $sizes)) {
		echo "					<option value='".$setting_size."'>".escape($setting_size)."</option>\n";
		echo "					<option value='' disabled='disabled'></option>\n";
	}
	foreach ($sizes as $size) {
		$selected = $size == $setting_size ? 'selected' : null;
		echo "					<option value='".$size."' ".$selected.">".escape($size)."</option>\n";
	}
	echo "				</select>\n";
	echo "			</td>\n";
	echo "			<td valign='middle' style='padding-left: 4px; padding-right: 0px;'>\n";
	$themes['Light']['chrome']= 'Chrome';
	$themes['Light']['clouds']= 'Clouds';
	$themes['Light']['crimson_editor']= 'Crimson Editor';
	$themes['Light']['dawn']= 'Dawn';
	$themes['Light']['dreamweaver']= 'Dreamweaver';
	$themes['Light']['eclipse']= 'Eclipse';
	$themes['Light']['github']= 'GitHub';
	$themes['Light']['iplastic']= 'IPlastic';
	$themes['Light']['solarized_light']= 'Solarized Light';
	$themes['Light']['textmate']= 'TextMate';
	$themes['Light']['tomorrow']= 'Tomorrow';
	$themes['Light']['xcode']= 'XCode';
	$themes['Light']['kuroir']= 'Kuroir';
	$themes['Light']['katzenmilch']= 'KatzenMilch';
	$themes['Light']['sqlserver']= 'SQL Server';
	$themes['Dark']['ambiance']= 'Ambiance';
	$themes['Dark']['chaos']= 'Chaos';
	$themes['Dark']['clouds_midnight']= 'Clouds Midnight';
	$themes['Dark']['cobalt']= 'Cobalt';
	$themes['Dark']['idle_fingers']= 'idle Fingers';
	$themes['Dark']['kr_theme']= 'krTheme';
	$themes['Dark']['merbivore']= 'Merbivore';
	$themes['Dark']['merbivore_soft']= 'Merbivore Soft';
	$themes['Dark']['mono_industrial']= 'Mono Industrial';
	$themes['Dark']['monokai']= 'Monokai';
	$themes['Dark']['pastel_on_dark']= 'Pastel on dark';
	$themes['Dark']['solarized_dark']= 'Solarized Dark';
	$themes['Dark']['terminal']= 'Terminal';
	$themes['Dark']['tomorrow_night']= 'Tomorrow Night';
	$themes['Dark']['tomorrow_night_blue']= 'Tomorrow Night Blue';
	$themes['Dark']['tomorrow_night_bright']= 'Tomorrow Night Bright';
	$themes['Dark']['tomorrow_night_eighties']= 'Tomorrow Night 80s';
	$themes['Dark']['twilight']= 'Twilight';
	$themes['Dark']['vibrant_ink']= 'Vibrant Ink';
	echo "				<select id='theme' class='formfld' onchange=\"editor.setTheme('ace/theme/' + this.options[this.selectedIndex].value); focus_editor();\">\n";
	foreach ($themes as $optgroup => $theme) {
		echo "					<optgroup label='".$optgroup."'>\n";
		foreach ($theme as $value => $label) {
			$selected = strtolower($label) == strtolower($setting_theme) ? 'selected' : null;
			echo "						<option value='".$value."' ".$selected.">".escape($label)."</option>\n";
		}
		echo "					</optgroup>\n";
	}

	echo "				</select>\n";
	echo "			</td>\n";
	echo "		</tr>\n";
	echo "	</table>\n";
	echo "	</div>\n";
	echo "	<div id='editor'></div>\n";
	echo "</div>\n";

//close the email template card
	email_template_section_close();

//card: rendered preview
	email_template_section_open('sec-preview');
	echo "<div class='field' style='grid-column: 1 / -1;'>\n";
	echo "	<iframe id='template_preview' sandbox='allow-same-origin' title=\"".escape($text['title-email_template_preview'])."\"></iframe>\n";
	echo "</div>\n";

//close the email template card
	email_template_section_close();

//close the editor grid and tab panel
	echo "</div>\n";
	echo "</div>\n";

	echo "<br /><br />";

	if ($action == "update") {
		echo "<input type='hidden' name='email_template_uuid' value='".escape($email_template_uuid)."'>\n";
	}
	echo "<input type='hidden' name='".$token['name']."' value='".$token['hash']."'>\n";

	echo "</form>";

	echo "<script type='text/javascript' src='".PROJECT_PATH."/resources/ace/ace.js' charset='utf-8'></script>\n";
	echo "<script type='text/javascript'>\n";

	//load editor
		echo "	var editor = ace.edit('editor');\n";
		echo "	editor.setOptions({\n";
		echo "		mode: 'ace/mode/html',\n";
		echo "		theme: 'ace/theme/'+document.getElementById('theme').options[document.getElementById('theme').selectedIndex].value,\n";
		echo "		selectionStyle: 'text',\n";
		echo "		cursorStyle: 'smooth',\n";
		echo "		showInvisibles: ".$setting_invisibles.",\n";
		echo "		displayIndentGuides: ".$setting_indenting.",\n";
		echo "		showLineNumbers: ".$setting_numbering.",\n";
		echo "		showGutter: true,\n";
		echo "		scrollPastEnd: true,\n";
		echo "		fadeFoldWidgets: ".$setting_numbering.",\n";
		echo "		showPrintMargin: false,\n";
		echo "		highlightGutterLine: false,\n";
		echo "		useSoftTabs: false\n";
		echo "		});\n";
		echo "	document.getElementById('editor').style.fontSize='".$setting_size."';\n";
		echo "	focus_editor();\n";

	//load value into editor
		echo "	load_value();\n";

	//keep the editor sized to its container when the window or device orientation changes
		echo "	window.addEventListener('resize', function () { editor.resize(); });\n";

	//render the preview on load and on change
		echo "	render_preview();\n";
		echo "	editor.on('change', render_preview_delayed);\n";
		echo "	var type_sel = document.querySelector(\"select[name='template_type']\");\n";
		echo "	if (type_sel) { type_sel.addEventListener('change', render_preview_delayed); }\n";

	//remove certain keyboard shortcuts
		echo "	editor.commands.bindKey('Ctrl-T', null);\n"; //disable transpose letters - prefer new browser tab
		echo "	editor.commands.bindKey('Ctrl-F', null);\n"; //disable find - control broken with bootstrap
		echo "	editor.commands.bindKey('Ctrl-H', null);\n"; //disable replace - control broken with bootstrap

		echo "</script>\n";

//include the footer
	require_once "resources/footer.php";

?>
