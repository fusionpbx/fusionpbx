<?php
/*
 * Email templates (category: voicemail).
 *
 * Installed automatically by core/email_templates/app_defaults.php when the
 * template is missing from the database. Existing templates are never
 * modified. Template rows are identified by the category, subcategory,
 * language and type; a random uuid v4 is generated for the rows missing
 * from the database and one row is installed for every language found in
 * the loaded translation arrays.
 *
 * Template subjects are defined in the app's app_languages.php as
 * template-subject_<name> keys with an entry for every language.
 *
 * Translatable strings use {{key}} tokens resolved from the app's app_languages.php
 * at install time with an en-us fallback. Optional per-language body overrides
 * replace the shared body entirely.
 */

return [
	'default' => [
		'template_category' => 'voicemail',
		'template_subcategory' => 'default',
		'template_description' => '',
		'template_body_html' => <<<'HTML'
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin: 0; padding: 0; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; background-color: #f4f7f9; color: #444444;">
<table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 600px; margin: 20px auto; background-color: #ffffff; border: 1px solid #e0e7ee; border-radius: 8px; overflow: hidden;">
	<tr>
		<td style="background-color: #dbeafe; padding: 24px 30px; text-align: center; border-bottom: 3px solid #7aa2d3;">
			<h1 style="margin: 0; font-size: 20px; color: #4a6fa5; font-weight: 600;">{{template-default_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-default_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_from}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${caller_id_name}<br><a href="tel:${caller_id_number}" style="color: #2e82d0; text-decoration: none;">${caller_id_number}</a></td>
				</tr>
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_to}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${voicemail_name_formatted}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_received}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${message_date}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_length}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${message_duration}</td>
				</tr>
			</table>
			<div style="margin-top: 25px; padding: 15px; background-color: #f9fafb; border-left: 4px solid #dbeafe; border-radius: 4px;">
				<p style="margin: 0 0 10px 0; font-size: 13px; font-weight: bold; color: #888888; text-transform: uppercase;">{{template-default_message}}</p>
				<div style="margin: 0; font-size: 15px; color: #444444; line-height: 1.6;">${message}</div>
			</div>
		</td>
	</tr>
	<tr>
		<td style="padding: 18px 30px; background-color: #fcfdfe; text-align: center; border-top: 1px solid #f0f4f8;">
			<p style="margin: 0; font-size: 12px; color: #aaaaaa; line-height: 1.5;">{{template-footer}}</p>
		</td>
	</tr>
</table>
</body>
</html>
HTML,
		'template_body_text' => <<<'TEXT'
{{template-default_txt_from}} ${caller_id_name} <${caller_id_number}>

{{template-default_txt_to}} ${voicemail_name_formatted}
{{template-default_txt_received}} ${message_date}
{{template-default_txt_length}} ${message_duration}
{{template-default_txt_message}} ${message}
TEXT,
	],
	'transcription' => [
		'template_category' => 'voicemail',
		'template_subcategory' => 'transcription',
		'template_description' => '',
		'template_body_html' => <<<'HTML'
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin: 0; padding: 0; font-family: 'Segoe UI', Helvetica, Arial, sans-serif; background-color: #f4f7f9; color: #444444;">
<table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 600px; margin: 20px auto; background-color: #ffffff; border: 1px solid #e0e7ee; border-radius: 8px; overflow: hidden;">
	<tr>
		<td style="background-color: #dbeafe; padding: 24px 30px; text-align: center; border-bottom: 3px solid #7aa2d3;">
			<h1 style="margin: 0; font-size: 20px; color: #4a6fa5; font-weight: 600;">{{template-default_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-default_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_from}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${caller_id_name}<br><a href="tel:${caller_id_number}" style="color: #2e82d0; text-decoration: none;">${caller_id_number}</a></td>
				</tr>
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_to}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${voicemail_name_formatted}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_received}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${message_date}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-default_length}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${message_duration}</td>
				</tr>
			</table>
			<div style="margin-top: 25px; padding: 15px; background-color: #f9fafb; border-left: 4px solid #dbeafe; border-radius: 4px;">
				<p style="margin: 0 0 10px 0; font-size: 13px; font-weight: bold; color: #888888; text-transform: uppercase;">{{template-default_message}}</p>
				<div style="margin: 0; font-size: 15px; color: #444444; line-height: 1.6;">${message}</div>
			</div>
			<div style="margin-top: 25px; padding: 15px; background-color: #f9fafb; border-left: 4px solid #dbeafe; border-radius: 4px;">
				<p style="margin: 0 0 10px 0; font-size: 13px; font-weight: bold; color: #888888; text-transform: uppercase;">{{template-transcription}}</p>
				<div style="margin: 0; font-size: 15px; color: #444444; line-height: 1.6;">${message_text}</div>
			</div>
		</td>
	</tr>
	<tr>
		<td style="padding: 18px 30px; background-color: #fcfdfe; text-align: center; border-top: 1px solid #f0f4f8;">
			<p style="margin: 0; font-size: 12px; color: #aaaaaa; line-height: 1.5;">{{template-footer}}</p>
		</td>
	</tr>
</table>
</body>
</html>
HTML,
		'template_body_text' => <<<'TEXT'
{{template-default_txt_from}} ${caller_id_name} <${caller_id_number}>

{{template-default_txt_to}} ${voicemail_name_formatted}
{{template-default_txt_received}} ${message_date}
{{template-default_txt_length}} ${message_duration}
{{template-default_txt_message}} ${message}

{{template-transcription}}
${message_text}
TEXT,
	],
];
