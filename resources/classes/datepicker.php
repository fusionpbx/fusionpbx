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
	Copyright (C) 2008 - 2026
	All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

/**
 * datepicker class
 *
 * Renders the reusable datepicker widget (resources/datepicker) as a text input.
 * The widget is written in vanilla javascript and does not require jQuery or
 * moment.js; its assets are emitted once per page, on the first call to create().
 * The stylesheet itself is injected by the script, so only a script tag is emitted.
 *
 * The value formats match the tempusdominus plugin used elsewhere in FusionPBX,
 * so the existing server side parsing keeps working:
 *  - date:         'Y-m-d'
 *  - datetime:     'Y-m-d H:i' (24h) or 'Y-m-d h:i a' (12h)
 *  - datetime_sec: 'Y-m-d H:i:s' (24h) or 'Y-m-d h:i:s a' (12h)
 *
 * The time format and the locale default to the domain settings, the same values
 * the tempusdominus plugin is initialized with in the theme template.
 *
 * example:
 *  echo datepicker::create([
 *      'type' => 'datetime',
 *      'name' => 'start_stamp_begin',
 *      'id' => 'start_stamp_begin',
 *      'value' => $start_stamp_begin,
 *      'placeholder' => $text['label-from'],
 *  ]);
 */
class datepicker {

	/**
	 * tracks whether the widget assets have been emitted for the current page
	 *
	 * @var bool
	 */
	private static $assets_loaded = false;

	/**
	 * the supported picker types
	 *
	 * @var array
	 */
	const types = ['date', 'datetime', 'datetime_sec'];

	/**
	 * Creates a datepicker input element based on the provided array of attributes.
	 *
	 * @param array $array An array containing the input attributes: type, name, id, value,
	 *                     placeholder, title, style, class, disabled, min_date, max_date,
	 *                     week_start, time_format, locale, labels, range and onchange.
	 *
	 * @return string The created datepicker element as a string.
	 */
	public static function create($array) {
		global $settings;

		//validate the picker type
		$type = $array['type'] ?? 'datetime';
		if (!in_array($type, self::types, true)) {
			$type = 'datetime';
		}

		//default the time format and the locale to the domain settings
		$time_format = ($settings->get('domain', 'time_format') == '24h') ? '24h' : '12h';
		$locale = $settings->get('domain', 'language', 'en-us');

		//build the options passed to the javascript widget
		$options = [
			'type' => $type,
			'time_format' => !empty($array['time_format']) ? $array['time_format'] : $time_format,
			'locale' => !empty($array['locale']) ? $array['locale'] : $locale,
			'week_start' => isset($array['week_start']) ? (int) $array['week_start'] : 0,
		];
		if (!empty($array['min_date'])) {
			$options['min_date'] = $array['min_date'];
		}
		if (!empty($array['max_date'])) {
			$options['max_date'] = $array['max_date'];
		}
		if (!empty($array['labels']) && is_array($array['labels'])) {
			$options['labels'] = $array['labels'];
		}

		//the date range: 'start' snaps day selections to the
		//start of the day, 'end' to the end of the day
		if (!empty($array['range']) && in_array($array['range'], ['start', 'end'], true)) {
			$options['range'] = $array['range'];
		}

		//the json options are safe to embed in the single quoted attribute:
		//the hex flags escape every single quote and ampersand; the double quotes
		//are json syntax characters, which are valid inside a single quoted attribute
		$encoded = json_encode($options, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);

		//build the input element
		$class = 'formfld datepicker-field' . (!empty($array['class']) ? ' ' . $array['class'] : null);
		$input = "<input type='text' class='" . escape($class) . "'";
		$input .= !empty($array['name']) ? " name='" . escape($array['name']) . "'" : null;
		$input .= !empty($array['id']) ? " id='" . escape($array['id']) . "'" : null;
		$input .= " value='" . escape($array['value'] ?? '') . "'";
		$input .= !empty($array['placeholder']) ? " placeholder='" . escape($array['placeholder']) . "'" : null;
		$input .= !empty($array['title']) ? " title='" . escape($array['title']) . "'" : null;
		$input .= !empty($array['onchange']) ? " onchange='" . escape($array['onchange']) . "'" : null;
		$input .= !empty($array['style']) ? " style='" . escape($array['style']) . "'" : null;
		$input .= isset($array['disabled']) && $array['disabled'] ? " disabled='disabled'" : null;
		$input .= " autocomplete='off'";
		$input .= " data-datepicker='" . $encoded . "'>";

		//wrap the input so the widget can be aligned with it; the picker itself is
		//appended to the document body by the javascript
		$html = "<span class='datepicker-wrapper'>\n";
		$html .= $input . "\n";
		$html .= "</span>\n";

		//emit the widget assets once per page
		return self::assets() . $html;
	}

	/**
	 * Emits the widget assets. Only the script tag is emitted here, it is valid
	 * anywhere in the body; the stylesheet is injected by the script itself.
	 *
	 * Pages that build their inputs with javascript instead of create() can call
	 * this directly to load the widget, then attach it with datepicker.init().
	 *
	 * @return string The asset tags, or an empty string when already emitted.
	 */
	public static function assets() {
		if (self::$assets_loaded) {
			return '';
		}
		self::$assets_loaded = true;
		$project_path = defined('PROJECT_PATH') ? PROJECT_PATH : '';
		return "<script language='JavaScript' type='text/javascript' src='" . $project_path . "/resources/datepicker/datepicker.js.php'></script>\n";
	}

	/**
	 * Returns the canonical value format used by the widget for a picker type,
	 * useful when validating or reformatting submitted values on the server side.
	 *
	 * @param string $type The picker type: date, datetime or datetime_sec.
	 * @param string $time_format The time format: 24h or 12h. Defaults to the domain setting.
	 *
	 * @return string The PHP date format string.
	 */
	public static function format($type = 'datetime', $time_format = null) {
		global $settings;

		if (!in_array($type, self::types, true)) {
			$type = 'datetime';
		}
		if ($time_format === null) {
			$time_format = ($settings->get('domain', 'time_format') == '24h') ? '24h' : '12h';
		}

		switch ($type) {
			case 'date':
				return 'Y-m-d';
			case 'datetime_sec':
				return $time_format == '24h' ? 'Y-m-d H:i:s' : 'Y-m-d h:i:s a';
			default:
				return $time_format == '24h' ? 'Y-m-d H:i' : 'Y-m-d h:i a';
		}
	}

}