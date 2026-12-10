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
	Copyright (C) 2010 - 2019
	All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>
*/

class button {

	public static $collapse = 'hide-md-dn';

	/**
	 * Creates a button element based on the provided array of attributes.
	 *
	 * @param array $array An array containing button attributes, such as type, name, value, id, label, title, onclick,
	 *                     etc.
	 *
	 * @return string The created button element as a string.
	 */
	public static function create($array) {
		global $settings;

		$button_icons = $settings->get('theme', 'button_icons', 'auto');
		//parse styles into array
		if (!empty($array['style'])) {
			$tmp = explode(';', $array['style']);
			foreach ($tmp as $style) {
				if (!empty($style)) {
					$style = explode(':', $style);
					if (is_array($style) && @sizeof($style) == 2) {
						$styles[trim($style[0])] = trim($style[1]);
					}
				}
			}
			$array['style'] = $styles;
			unset($styles);
		}
		//button: open
		$button = "<button ";
		$button .= "type='" . (!empty($array['type']) ? $array['type'] : 'button') . "' ";
		$button .= !empty($array['name']) ? "name=" . self::quote($array['name']) . " " : null;
		$button .= !empty($array['value']) ? "value=" . self::quote($array['value']) . " " : null;
		$button .= !empty($array['id']) ? "id='" . $array['id'] . "' " : null;
		$button .= !empty($array['label']) ? "alt=" . self::quote($array['label']) . " " : (!empty($array['title']) ? "alt=" . self::quote($array['title']) . " " : null);
		if ($button_icons == 'only' || $button_icons == 'auto' || $array['title']) {
			if (!empty($array['title']) || !empty($array['label'])) {
				$button .= "title=" . (!empty($array['title']) ? self::quote($array['title']) : self::quote($array['label'])) . " ";
			}
		}
		$button .= !empty($array['onclick']) ? "onclick=" . self::quote($array['onclick']) . " " : null;
		$button .= !empty($array['onmouseover']) ? "onmouseenter=" . self::quote($array['onmouseover']) . " " : null;
		$button .= !empty($array['onmouseout']) ? "onmouseleave=" . self::quote($array['onmouseout']) . " " : null;
		//detect class addition (using + prefix)
		$button_class = !empty($array['class']) && substr($array['class'], 0, 1) == '+' ? 'default ' . substr($array['class'], 1) : $array['class'] ?? '';
		$button .= "class='btn btn-" . (!empty($button_class) ? $button_class : 'default') . " " . (isset($array['disabled']) && $array['disabled'] ? 'disabled' : null) . "' ";
		//ensure margin* styles are not applied to the button element when a link is defined
		if (!empty($array['style']) && is_array($array['style']) && @sizeof($array['style']) != 0) {
			$styles = '';
			foreach ($array['style'] as $property => $value) {
				if (empty($array['link']) || !substr_count($property, 'margin')) {
					$styles .= $property . ': ' . $value . '; ';
				}
			}
			$button .= $styles ? "style=" . self::quote($styles) . " " : null;
			unset($styles);
		}
		$button .= isset($array['disabled']) && $array['disabled'] ? "disabled='disabled' " : null;
		$button .= ">";
		//icon
		if (!empty($array['icon']) && (
				$button_icons == 'only' ||
				$button_icons == 'always' ||
				$button_icons == 'auto' ||
				!$array['label']
			)) {
			$icon_class = is_array($array['icon']) ? $array['icon']['text'] : $array['icon'];
			$button .= "<span class='" . (substr($icon_class, 0, 3) != 'fa-' ? 'fa-solid fa-' : null) . $icon_class . " fa-fw' aria-hidden='true'></span>";
		}
		//label
		if (!empty($array['label']) && (
				$button_icons != 'only' ||
				!$array['icon'] ||
				$array['class'] == 'link'
			)) {
			if (!empty($array['icon']) && $button_icons != 'always' && $button_icons != 'never' && isset($array['collapse']) && $array['collapse'] !== false) {
				if ($array['collapse'] != '') {
					$collapse_class = $array['collapse'];
				} elseif (self::$collapse !== false) {
					$collapse_class = self::$collapse;
				}
			}
			$pad_class = !empty($array['icon']) ? 'pad' : null;
			$button .= "<span class='button-label " . ($collapse_class ?? '') . " " . $pad_class . "'>" . $array['label'] . "</span>";
		}
		//button: close
		$button .= "</button>";
		//link
		if (!empty($array['link'])) {
			$anchor = "<a ";
			$anchor .= "href='" . self::escape_href($array['link']) . "' ";
			$anchor .= "target='" . (!empty($array['target']) ? $array['target'] : '_self') . "' ";
			//ensure only margin* styles are applied to the anchor element
			if (!empty($array['style']) && is_array($array['style']) && @sizeof($array['style']) != 0) {
				$styles = '';
				foreach ($array['style'] as $property => $value) {
					if (substr_count($property, 'margin')) {
						$styles .= $property . ': ' . $value . '; ';
					}
				}
				$anchor .= $styles ? "style=" . self::quote($styles) . " " : null;
				unset($styles);
			}
			$anchor .= isset($array['disabled']) && $array['disabled'] ? "class='disabled' onclick='return false;' " : null;
			$anchor .= ">";
			$button = $anchor . $button . "</a>";
		}
		return $button;
	}

	/**
	 * Quotes a value by surrounding it with single or double quotes based on whether it contains single quotes.
	 *
	 * The quote character used to open the attribute is escaped in the value so a
	 * value containing both quote characters cannot break out of the attribute.
	 *
	 * @param string $value The value to be quoted.
	 *
	 * @return string The quoted value.
	 */
	private static function quote($value) {
		return substr_count($value, "'") ? '"' . str_replace('"', '&quot;', $value) . '"' : "'" . $value . "'";
	}

	/**
	 * Escapes a URL for safe use in an href attribute.
	 *
	 * In addition to HTML-encoding the value, this blocks URLs that could be
	 * used to execute script or navigate the user to an external origin:
	 *   - active/unsafe URI schemes (javascript:, vbscript:, data:, file:, ...)
	 *   - protocol-relative URLs (//example.com)
	 * Only relative same-origin paths and http(s) URLs are permitted.
	 *
	 * The scheme is resolved the same way a browser does: leading whitespace is
	 * skipped and embedded tab/line-feed/carriage-return characters are ignored,
	 * so obfuscated schemes such as "  javascript:" or "java\tscript:" are still
	 * detected and blocked.
	 *
	 * @param string $url The URL to escape.
	 *
	 * @return string The escaped URL, or an empty string if the URL is not safe.
	 */
	private static function escape_href(string $url): string {
		// clear leading and trailing whitespace
		$url = trim($url);
		if ($url === '') {
			return '';
		}

		// normalized copy used only for the safety checks below: browsers ignore
		// control characters when resolving the scheme, and schemes are case-insensitive
		$normalized = strtolower(preg_replace('/[\x00-\x20\x7F]/', '', $url));

		// if the URL defines a URI scheme, only http and https are permitted;
		// block javascript:, vbscript:, data:, file:, blob:, ftp:, etc.
		if (preg_match('/^[a-z][a-z0-9+.\-]*:/', $normalized, $matches)) {
			if (!in_array(substr($matches[0], 0, -1), ['http', 'https'], true)) {
				return '';
			}
		}

		// block protocol-relative URLs that would navigate to an external origin
		if (strncmp($normalized, '//', 2) === 0) {
			return '';
		}

		return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
	}
}

/*

//usage

	echo button::create(['type'=>'button','label'=>$text['button-label'],'icon'=>'icon','name'=>'btn','id'=>'btn','value'=>'value','link'=>'url','target'=>'_blank','onclick'=>'javascript','onmouseover'=>'javascript','onmouseout'=>'javascript','class'=>'name','style'=>'css','title'=>$text['button-label'],'collapse'=>'class','disabled'=>false]);

	echo button::create([
		'type'=>'button',
		'label'=>$text['button-label'],
		'icon'=>'icon',
		'name'=>'btn',
		'id'=>'btn',
		'value'=>'value',
		'link'=>'url',
		'target'=>'_blank',
		'onclick'=>'javascript',
		'onmouseover'=>'javascript',
		'onmouseout'=>'javascript',
		'class'=>'name',
		'style'=>'css',
		'title'=>$text['button-label'],
		'collapse'=>'class',
		'disabled'=>false
		]);


//options

	type		'button' (default) | 'submit' | 'link'
	label		button text
	icon		name with full vendor style and prefix (e.g. 'fa-solid fa-user' instead of 'fa-user' or 'user')
	value		submitted value (if type is also set to 'submit')
	target		'_blank' | '_self' (default) | etc
	onclick		javascript
	onmouseover	javascript (actually uses onmouseenter so doesn't bubble to child elements)
	onmouseout	javascript (actually uses onmouseleave so doesn't bubble to child elements)
	class		css class[es]
	style		css style[s]
	title		tooltip text (if not set, defaults to value of label)
	collapse	overide the default hide class ('hide-md-dn')
	disabled	boolean true/false, or a value that evaluates to a boolean


//notes

	1) all parameters are optional, but at least set a value for label or icon
	2) overide the default hide class ('hide-md-dn') for all buttons that follow by using...

		button::$collapse = '...';

	3) setting either collapse (instance or default) to false (boolean) will cause the button label to always be visible


//example: enable/disable buttons with javascript

	//javascript
		onclick='button_enable('disabled_button');
	//button
		echo button::create(['type'=>'button', ... ,'id'=>'disabled_button','disabled'=>true]);

	//javascript
		onclick='button_disable('enabled_button');

	//button
		echo button::create(['type'=>'button', ... ,'id'=>'enabled_button']);


	//enable button class button
		echo "<script>\n";
		echo "	function button_enable(button_id) {\n";
		echo "		button = document.getElementById(button_id);\n";
		echo "		button.disabled = false;\n";
		echo "		button.classList.remove('disabled');\n";
		echo "		if (button.parentElement.nodeName == 'A') {\n";
		echo "			anchor = button.parentElement;\n";
		echo "			anchor.classList.remove('disabled');\n";
		echo "			anchor.setAttribute('onclick','');\n";
		echo "		}\n";
		echo "	}\n";
		echo "</script>\n";

	//disable button class button
		echo "<script>\n";
		echo "	function button_disable(button_id) {\n";
		echo "		button = document.getElementById(button_id);\n";
		echo "		button.disabled = true;\n";
		echo "		button.classList.add('disabled');\n";
		echo "		if (button.parentElement.nodeName == 'A') {\n";
		echo "			anchor = button.parentElement;\n";
		echo "			anchor.classList.add('disabled');\n";
		echo "			anchor.setAttribute('onclick','return false;');\n";
		echo "		}\n";
		echo "	}\n";
		echo "</script>\n";

	//note: the javascript functions above are already contained in the template.php file.


*/
