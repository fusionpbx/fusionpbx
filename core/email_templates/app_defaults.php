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
	Portions created by the Initial Developer are Copyright (C) 2018
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

//load the email templates defined in resources/templates/email/templates.php
if ($domains_processed == 1) {

	//each app contains a single templates.php file under resources/templates/email/
	//that returns all of the email templates for that app:
	//  '<name>' => array(
	//      'template_category'     => category (required),
	//      'template_subcategory'  => subcategory (defaults to the template name),
	//      'template_description'  => string,
	//      'template_body_html'    => shared html body, translatable strings use {{key}} tokens,
	//      'template_body_text'    => shared text body,
	//      'body_overrides'        => optional per-language body overrides
	//  )
	//the {{key}} tokens and the template subjects (template-subject_<name> keys)
	//are resolved from the app's app_languages.php with an en-us fallback
	//one template row is installed for every canonical ui language (the
	//language-name keys of the global resources/app_languages.php) that is
	//found in the loaded translation arrays; the category, subcategory,
	//language and type identify a template row so the rows missing from the
	//database are installed with a generated uuid v4
	$project_root = dirname(__DIR__, 2);
	$template_list = glob($project_root . "/*/*/resources/templates/email/templates.php");
	$template_text_cache = array();
	$template_keys = array();
	if (!empty($template_list)) {
		foreach ($template_list as $template_path) {
			//block direct web access to the template files
			if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath($template_path)) {
				continue;
			}
			//get the template definitions
			$template_definitions = include($template_path);
			if (!is_array($template_definitions)) {
				continue;
			}
			//derive the app path (example: app/extensions, core/users) for the language files
			$template_app = preg_replace('#/resources/templates/email/.*$#', '', str_replace($project_root . '/', '', $template_path));
			//load the app language files once and cache them (global languages included)
			if (!isset($template_text_cache[$template_app])) {
				$text = array();
				if (file_exists($project_root . '/resources/app_languages.php')) {
					include($project_root . '/resources/app_languages.php');
				}
				if (file_exists($project_root . '/' . $template_app . '/app_languages.php')) {
					include($project_root . '/' . $template_app . '/app_languages.php');
				}
				$template_text_cache[$template_app] = $text;
				unset($text);
			}
			$template_text = $template_text_cache[$template_app];
			//get the language codes from the loaded translation arrays
			$template_languages = array();
			foreach ($template_text as $template_translation) {
				if (!is_array($template_translation)) {
					continue;
				}
				foreach (array_keys($template_translation) as $template_language_code) {
					$template_languages[$template_language_code] = true;
				}
			}
			//remove the languages that are not defined in the global language-name array
			//this prevents invalid language codes, for example a typo in a translation
			//file, from being installed as template rows
			if (!empty($template_text['language-name']) && is_array($template_text['language-name'])) {
				foreach (array_keys($template_languages) as $template_language_code) {
					if (!isset($template_text['language-name'][$template_language_code])) {
						unset($template_languages[$template_language_code]);
					}
				}
			}
			//sort the languages so the installation order is stable, en-us first
			if (isset($template_languages['en-us'])) {
				unset($template_languages['en-us']);
			}
			ksort($template_languages);
			$template_languages = array_merge(array('en-us' => true), $template_languages);
			//iterate the templates (skip the ones without a category or a body)
			foreach ($template_definitions as $template_name => $template) {
				if (!is_array($template) || empty($template['template_category'])) {
					continue;
				}
				//get the template types from the defined bodies, the html body is installed
				//enabled and the text body is installed as a disabled placeholder
				$template_types = array();
				if (!empty($template['template_body_html'])) {
					$template_types[] = 'html';
				}
				if (!empty($template['template_body_text'])) {
					$template_types[] = 'text';
				}
				if (empty($template_types)) {
					continue;
				}
				//iterate the languages
				foreach (array_keys($template_languages) as $template_language) {
					//resolve the subject from the app languages: template-subject_<name> with an en-us fallback
					$template_subject_key = 'template-subject_' . $template_name;
					$template_subject = '';
					if (isset($template_text[$template_subject_key][$template_language]) && $template_text[$template_subject_key][$template_language] !== '') {
						$template_subject = $template_text[$template_subject_key][$template_language];
					}
					elseif (isset($template_text[$template_subject_key]['en-us'])) {
						$template_subject = $template_text[$template_subject_key]['en-us'];
					}
					//iterate the template types (html and/or text)
					foreach ($template_types as $template_type) {
						//get the template body: per-language override first, then the shared body
						$template_other_type = $template_type == 'text' ? 'html' : 'text';
						$template_body = false;
						if (isset($template['body_overrides'][$template_language][$template_type])) {
							$template_body = $template['body_overrides'][$template_language][$template_type];
						}
						elseif (!empty($template['template_body_' . $template_type])) {
							$template_body = $template['template_body_' . $template_type];
						}
						elseif (!empty($template['template_body_' . $template_other_type])) {
							$template_body = $template['template_body_' . $template_other_type];
						}
						//skip the template when the body is missing
						if ($template_body === false) {
							continue;
						}
						//resolve the {{token}} strings using the app languages with an en-us fallback
						preg_match_all('/\{\{([a-zA-Z0-9_-]+)\}\}/', $template_body . $template_subject, $template_tokens);
						foreach (array_unique($template_tokens[1]) as $template_token) {
							$template_value = '';
							if (isset($template_text[$template_token][$template_language]) && $template_text[$template_token][$template_language] !== '') {
								$template_value = $template_text[$template_token][$template_language];
							}
							elseif (isset($template_text[$template_token]['en-us']) && $template_text[$template_token]['en-us'] !== '') {
								$template_value = $template_text[$template_token]['en-us'];
							}
							else {
								//leave the token in place when no translation exists
								continue;
							}
							$template_body = str_replace('{{' . $template_token . '}}', $template_value, $template_body);
							$template_subject = str_replace('{{' . $template_token . '}}', $template_value, $template_subject);
						}
						//identify the template row by the category, subcategory, language and type
						$template_subcategory = !empty($template['template_subcategory']) ? $template['template_subcategory'] : $template_name;
						$template_key = $template['template_category'] . '|' . $template_subcategory . '|' . $template_language . '|' . $template_type;
						//skip the template when it is already defined in the array
						if (isset($template_keys[$template_key])) {
							continue;
						}
						//add the template to the array
						$template_keys[$template_key] = true;
						$array['email_templates'][] = array(
							'template_language' => $template_language,
							'template_category' => $template['template_category'],
							'template_subcategory' => $template_subcategory,
							'template_subject' => $template_subject,
							'template_body' => $template_body,
							'template_type' => $template_type,
							'template_enabled' => $template_type == 'html',
							'template_description' => !empty($template['template_description']) ? $template['template_description'] : '',
						);
					}
				}
			}
		}
		unset($template_list, $template_path, $template_definitions, $template_name, $template, $template_app, $template_text_cache, $template_text, $template_translation, $template_language_code, $template_languages, $template_language, $template_subject_key, $template_subject, $template_types, $template_type, $template_other_type, $template_body, $template_tokens, $template_token, $template_value, $template_subcategory, $template_key);
	}

	//find the templates that are already defined in the database, the category,
	//subcategory, language and type identify a template row
	$email_templates = $database->select("select template_category, template_subcategory, template_language, template_type from v_email_templates", null, 'all');
	$template_existing = array();
	if (is_array($email_templates)) {
		foreach ($email_templates as $email_template) {
			$template_key = $email_template['template_category'] . '|' . $email_template['template_subcategory'] . '|' . $email_template['template_language'] . '|' . $email_template['template_type'];
			$template_existing[$template_key] = true;
		}
	}
	unset($email_templates);

	//remove the templates that already exist from the array and generate a
	//random uuid v4 for the missing ones
	if (!empty($array['email_templates'])) {
		foreach ($array['email_templates'] as $index => $row) {
			$template_key = $row['template_category'] . '|' . $row['template_subcategory'] . '|' . $row['template_language'] . '|' . $row['template_type'];
			if (isset($template_existing[$template_key])) {
				unset($array['email_templates'][$index]);
				continue;
			}
			$template_uuid = uuid();
			if (!is_uuid($template_uuid)) {
				unset($array['email_templates'][$index]);
				continue;
			}
			$array['email_templates'][$index]['email_template_uuid'] = $template_uuid;
		}
		unset($template_key, $template_uuid, $index);
	}
	unset($template_existing);

	//add the missing email templates
	if (!empty($array['email_templates'])) {
		//add the temporary permission
		$p = permissions::new();
		$p->add("email_template_add", 'temp');
		$p->add("email_template_edit", 'temp');

		//save the data
		$database->save($array, false);
		//$message = $database->message;

		//remove the temporary permission
		$p->delete("email_template_add", 'temp');
		$p->delete("email_template_edit", 'temp');
	}

	//remove the array
	if (!empty($array)) {
		unset($array);
	}

	//set the default value of template_enabled to true
	$sql = "update v_email_templates set template_enabled = 'true' where template_enabled is null";
	$database->execute($sql);
	unset($sql);

	//email templates moved to core this removes the email_templates from the app directory
	$app_email_templates = dirname(__DIR__, 2).'/app/email_templates';
	if (file_exists($app_email_templates)) {
		recursive_delete($app_email_templates);
	}
}

?>