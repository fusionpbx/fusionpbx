<?php
/*
 * Email templates (category: authentication).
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
	'email' => [
		'template_category' => 'authentication',
		'template_subcategory' => 'email',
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
			<h1 style="margin: 0; font-size: 20px; color: #4a6fa5; font-weight: 600;">{{template-email_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-email_intro}}</p>
			<div style="text-align: center; padding: 10px 0 5px 0;">
				<span style="display: inline-block; padding: 14px 32px; background-color: #f1f5f9; border: 1px dashed #7aa2d3; border-radius: 6px; font-family: 'Courier New', Courier, monospace; font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #334155;">${auth_code}</span>
			</div>
			<p style="margin: 15px 0 0 0; font-size: 13px; color: #888888; line-height: 1.5;">{{template-email_domain_note}}</p>
		</td>
	</tr>
	<tr>
		<td style="padding: 18px 30px; background-color: #fcfdfe; text-align: center; border-top: 1px solid #f0f4f8;">
			<p style="margin: 0; font-size: 12px; color: #aaaaaa; line-height: 1.5;">{{template-email_footer}}</p>
		</td>
	</tr>
</table>
</body>
</html>
HTML,
	],
];
