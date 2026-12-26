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

//includes files
	require_once dirname(__DIR__, 2) . "/resources/qr_code/QRErrorCorrectLevel.php";
	require_once dirname(__DIR__, 2) . "/resources/qr_code/QRCode.php";

/**
 * resolve a configured brand image (web path or url) to a gd image resource
 *
 * @param string $source the brand image path or url (theme setting qr_brand_image)
 * @return resource|false the gd image resource or false when unavailable
 */
function contact_qrcode_source_image($source) {
	if (empty($source)) {
		return false;
	}
	$data = null;
	if (preg_match('#^https?://#i', $source)) {
		//remote url: only fetched when an administrator configured the value
		$data = @file_get_contents($source);
	}
	else {
		//local web path: resolve it against the project root
		$path = (string)$source;
		if (!empty(PROJECT_PATH) && strpos($path, PROJECT_PATH) === 0) {
			$path = substr($path, strlen(PROJECT_PATH));
		}
		$path = ltrim($path, '/');
		$file = PROJECT_ROOT . '/' . $path;
		if (is_file($file)) {
			$data = @file_get_contents($file);
		}
	}
	if (empty($data)) {
		return false;
	}
	$image = @imagecreatefromstring($data);
	return ($image !== false) ? $image : false;
}

/**
 * generate a qr code image as a data uri
 *
 * encodes the text with the bundled php qr code library and applies the theme
 * branding (center image or text label) using gd. mirrors the rendering
 * options used by the contacts pages: size 650, quiet zone 6 modules, error
 * correction level H, minimum version 6.
 *
 * @param string $text the text to encode (the contact vcard)
 * @param string $brand_type branding type: image, text or none (theme setting qr_brand_type)
 * @param string $brand_image brand image path or url (theme setting qr_brand_image)
 * @param string $brand_text brand text label (theme setting qr_brand_text)
 * @param string $template the domain template name (default brand image location)
 * @return string the image data uri or an empty string when generation fails
 */
function contact_qrcode_data_uri($text, $brand_type, $brand_image, $brand_text, $template) {
	//determine the branding mode
	$brand_mode = 'image';
	$brand_source = '';
	$brand_size = 0.2; //options: mSize
	if ($brand_type == 'image' && !empty($brand_image)) {
		$brand_source = $brand_image;
	}
	elseif ($brand_type == 'image') {
		//image requested but not configured: render without branding
		$brand_mode = 'none';
	}
	elseif ($brand_type == 'text' && !empty($brand_image)) {
		$brand_mode = 'text';
		$brand_size = 0.05;
	}
	elseif ($brand_type == 'none' && !empty($brand_image)) {
		$brand_mode = 'none';
	}
	else {
		//default: use the template logo
		$template = preg_replace('#[^A-Za-z0-9._-]#', '', (string)$template);
		if (empty($template)) {
			$template = 'default';
		}
		$brand_source = PROJECT_PATH . '/themes/' . $template . '/images/qr_code.png';
	}

	//create the qr code (error correction level H, minimum version 6)
	$min_version = 6;
	try {
		$code = new QRCode(-1, QRErrorCorrectLevel::H);
		$code->addData($text);
		$code->make();
		$version = ((int)$code->getModuleCount() - 17) / 4;
		if ($version < $min_version) {
			//enforce the minimum version (the data fits, the automatic version is smaller)
			$code = new QRCode($min_version, QRErrorCorrectLevel::H);
			$code->addData($text);
			$code->make();
		}
	}
	catch (Exception $error) {
		return '';
	}

	//draw the modules with a quiet zone
	$size = 650;
	$quiet = 6;
	$module_count = $code->getModuleCount();
	$module_px = $size / ($module_count + ($quiet * 2));
	$image = imagecreatetruecolor($size, $size);
	if ($image === false) {
		return '';
	}
	$background = imagecolorallocate($image, 255, 255, 255);
	$foreground = imagecolorallocate($image, 0, 0, 0);
	imagefilledrectangle($image, 0, 0, $size, $size, $background);
	for ($row = 0; $row < $module_count; $row++) {
		for ($col = 0; $col < $module_count; $col++) {
			if (!$code->isDark($row, $col)) {
				continue;
			}
			$x = (int)round(($col + $quiet) * $module_px);
			$y = (int)round(($row + $quiet) * $module_px);
			$w = (int)round(($col + $quiet + 1) * $module_px) - $x;
			$h = (int)round(($row + $quiet + 1) * $module_px) - $y;
			imagefilledrectangle($image, $x, $y, $x + $w, $y + $h, $foreground);
		}
	}

	//apply the branding
	if ($brand_mode == 'image') {
		$source_image = contact_qrcode_source_image($brand_source);
		if ($source_image !== false) {
			$source_width = imagesx($source_image);
			$source_height = imagesy($source_image);
			$brand_px = $size * $brand_size;
			//fit the image into the brand box preserving the aspect ratio
			$scale = min($brand_px / $source_width, $brand_px / $source_height);
			$draw_width = max(1, (int)round($source_width * $scale));
			$draw_height = max(1, (int)round($source_height * $scale));
			//center (options: mPosX 0.5, mPosY 0.5)
			$draw_x = (int)round(($size * 0.5) - ($draw_width * 0.5));
			$draw_y = (int)round(($size * 0.5) - ($draw_height * 0.5));
			//preserve the alpha channel of the source while blending onto the qr code
			imagealphablending($source_image, false);
			imagesavealpha($source_image, true);
			imagealphablending($image, true);
			imagecopyresampled($image, $source_image, $draw_x, $draw_y, 0, 0, $draw_width, $draw_height, $source_width, $source_height);
			if (PHP_VERSION_ID < 80000) {
				imagedestroy($source_image);
			}
		}
	}
	elseif ($brand_mode == 'text' && !empty($brand_text)) {
		//draw a white label box with the brand text, centered
		$font_size = 20;
		$font_file = dirname(__DIR__, 2) . '/resources/captcha/fonts/Zebra.ttf';
		$bbox = null;
		if (is_file($font_file) && function_exists('imagettfbbox')) {
			$bbox = @imagettfbbox($font_size, 0, $font_file, (string)$brand_text);
		}
		if (!empty($bbox)) {
			$text_width = (int)($bbox[2] - $bbox[0]);
			$text_height = (int)($bbox[1] - $bbox[7]);
			$box_width = $text_width + 10;
			$box_height = $text_height + 10;
			$box_x = (int)round(($size * 0.5) - ($box_width * 0.5));
			$box_y = (int)round(($size * 0.5) - ($box_height * 0.5));
			imagefilledrectangle($image, $box_x, $box_y, $box_x + $box_width, $box_y + $box_height, $background);
			$text_x = (int)round(($size * 0.5) - ($text_width * 0.5)) - $bbox[0];
			$text_y = (int)round(($size * 0.5) + ($text_height * 0.5)) - $bbox[7];
			@imagettftext($image, $font_size, 0, $text_x, $text_y, $foreground, $font_file, (string)$brand_text);
		}
		else {
			//fallback: the built in gd font
			$font = 5;
			$text_width = imagefontwidth($font) * strlen((string)$brand_text);
			$text_height = imagefontheight($font);
			$box_width = $text_width + 10;
			$box_height = $text_height + 10;
			$box_x = (int)round(($size * 0.5) - ($box_width * 0.5));
			$box_y = (int)round(($size * 0.5) - ($box_height * 0.5));
			imagefilledrectangle($image, $box_x, $box_y, $box_x + $box_width, $box_y + $box_height, $background);
			imagestring($image, $font, (int)round(($size * 0.5) - ($text_width * 0.5)), (int)round(($size * 0.5) - ($text_height * 0.5)), (string)$brand_text, $foreground);
		}
	}

	//return the image as a data uri
	$data = null;
	ob_start();
	if (imagejpeg($image, null, 90)) {
		$data = ob_get_clean();
	}
	else {
		ob_end_clean();
	}
	if (PHP_VERSION_ID < 80000) {
		imagedestroy($image);
	}
	if (empty($data)) {
		return '';
	}
	return 'data:image/jpeg;base64,' . base64_encode($data);
}