<?php
/*
 * Email templates (category: fax).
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
	'fail_busy' => [
		'template_category' => 'fax',
		'template_subcategory' => 'fail_busy',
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
		<td style="background-color: #fef3c7; padding: 24px 30px; text-align: center; border-bottom: 3px solid #fbbf24;">
			<h1 style="margin: 0; font-size: 20px; color: #b45309; font-weight: 600;">{{template-fail_busy_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-fail_busy_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-fail_busy_to}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${number_dialed}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-fail_busy_busy_attempts}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${fax_busy_attempts}</td>
				</tr>
			</table>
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
	],
	'fail_default' => [
		'template_category' => 'fax',
		'template_subcategory' => 'fail_default',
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
		<td style="background-color: #fee2e2; padding: 24px 30px; text-align: center; border-bottom: 3px solid #f87171;">
			<h1 style="margin: 0; font-size: 20px; color: #b91c1c; font-weight: 600;">{{template-fail_default_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-fail_default_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-fail_default_to}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${number_dialed}</td>
				</tr>
			</table>
			<p style="margin: 15px 0 0 0; font-size: 13px; color: #888888; line-height: 1.5;">{{template-fail_default_note}}</p>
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
	],
	'fail_invalid' => [
		'template_category' => 'fax',
		'template_subcategory' => 'fail_invalid',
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
		<td style="background-color: #fee2e2; padding: 24px 30px; text-align: center; border-bottom: 3px solid #f87171;">
			<h1 style="margin: 0; font-size: 20px; color: #b91c1c; font-weight: 600;">{{template-fail_invalid_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-fail_invalid_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-fail_invalid_to}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${number_dialed}</td>
				</tr>
			</table>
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
	],
	'inbound' => [
		'template_category' => 'fax',
		'template_subcategory' => 'inbound',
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
			<h1 style="margin: 0; font-size: 20px; color: #4a6fa5; font-weight: 600;">{{template-inbound_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-inbound_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">Name</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${fax_file_name}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-inbound_extension}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${fax_extension}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-inbound_messages}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${fax_messages}</td>
				</tr>
			</table>
			<div style="margin-top: 25px; padding: 15px; background-color: #f9fafb; border-left: 4px solid #dbeafe; border-radius: 4px;">
				<p style="margin: 0 0 10px 0; font-size: 13px; font-weight: bold; color: #888888; text-transform: uppercase;">{{template-inbound_file}}</p>
				<div style="margin: 0; font-size: 15px; color: #444444; line-height: 1.6;">${fax_file_warning}<br />${fax_file_message}</div>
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
	],
	'relay' => [
		'template_category' => 'fax',
		'template_subcategory' => 'relay',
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
			<h1 style="margin: 0; font-size: 20px; color: #4a6fa5; font-weight: 600;">{{template-relay_heading}}</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">{{template-relay_intro}}</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">Name</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${fax_file_name}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-relay_extension}}</td>
					<td style="padding: 10px 0; border-bottom: 1px solid #f0f4f8; font-size: 15px; color: #333333; vertical-align: top;">${fax_extension}</td>
				</tr>
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">{{template-relay_messages}}</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${fax_messages}</td>
				</tr>
			</table>
			<div style="margin-top: 25px; padding: 15px; background-color: #f9fafb; border-left: 4px solid #dbeafe; border-radius: 4px;">
				<div style="margin: 0; font-size: 15px; color: #444444; line-height: 1.6;">${fax_file_warning}</div>
			</div>
			<p style="margin: 15px 0 0 0; font-size: 13px; color: #888888; line-height: 1.5;">{{template-relay_queued_note}}</p>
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
	],
	'success_default' => [
		'template_category' => 'fax',
		'template_subcategory' => 'success_default',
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
		<td style="background-color: #dcfce7; padding: 24px 30px; text-align: center; border-bottom: 3px solid #4ade80;">
			<h1 style="margin: 0; font-size: 20px; color: #15803d; font-weight: 600;">Fax Sent Successfully</h1>
		</td>
	</tr>
	<tr>
		<td style="padding: 30px;">
			<p style="margin-top: 0; font-size: 16px; color: #666666; line-height: 1.5;">We are happy to report the fax was sent successfully.</p>
			<table width="100%" border="0" cellpadding="0" cellspacing="0" style="border-collapse: collapse;">
				<tr>
					<td style="padding: 10px 0;  font-size: 14px; color: #888888; width: 140px; vertical-align: top;">To</td>
					<td style="padding: 10px 0;  font-size: 15px; color: #333333; vertical-align: top;">${number_dialed}</td>
				</tr>
			</table>
			<p style="margin: 15px 0 0 0; font-size: 13px; color: #888888; line-height: 1.5;">It has been attached for your records.</p>
		</td>
	</tr>
	<tr>
		<td style="padding: 18px 30px; background-color: #fcfdfe; text-align: center; border-top: 1px solid #f0f4f8;">
			<p style="margin: 0; font-size: 12px; color: #aaaaaa; line-height: 1.5;">This is an automated notification from your phone system.</p>
		</td>
	</tr>
</table>
</body>
</html>
HTML,
	],
];
