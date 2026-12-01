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
	Portions created by the Initial Developer are Copyright (C) 2026
	the Initial Developer. All Rights Reserved.

	Contributor(s):
	Mark J Crane <markjcrane@fusionpbx.com>

	dashboard widget images

	A widget can use an uploaded image in place of its icon and in place of its
	background color. Images are stored as data URIs in the widget record so no
	additional storage location, web server configuration or upgrade step is
	needed beyond the two text columns added by app_config.php.

	Every submitted value is validated and re-encoded on the server before it is
	saved, and every stored value is validated again before it reaches a page.
*/

class widget_image {

	/**
	 * Image types accepted for a widget image.
	 */
	public static array $allowed_types = [
		'image/png' => 'png',
		'image/jpeg' => 'jpeg',
		'image/webp' => 'webp',
		'image/gif' => 'gif',
		'image/svg+xml' => 'svg',
	];

	const max_upload_bytes = 2097152;     //largest image accepted from the browser (2 MB)
	const max_svg_bytes = 204800;         //largest svg accepted (200 KB)
	const max_stored_icon = 131072;       //largest stored icon image (128 KB)
	const max_stored_background = 524288; //largest stored background image (512 KB)
	const max_icon_width = 256;           //largest stored icon width in pixels
	const max_icon_height = 256;          //largest stored icon height in pixels
	const max_background_width = 1920;    //largest stored background width in pixels
	const max_background_height = 1200;   //largest stored background height in pixels

	/**
	 * Validate and prepare a submitted image.
	 *
	 * @param string|null $submitted the value posted by the browser, a data URI or an empty string
	 * @param string|null $stored    the value currently stored, used to skip re-encoding unchanged images
	 * @param string      $kind      'icon', 'background' or 'image' to select the size limits
	 *
	 * @return array valid, too_large, error and data_uri, the value to store
	 */
	public static function process(?string $submitted, ?string $stored = null, string $kind = 'image'): array {
		//prepare the result
			$result = ['valid' => true, 'too_large' => false, 'error' => null, 'data_uri' => ''];

		//an empty value clears the stored image
			$submitted = trim((string) $submitted);
			if ($submitted === '') {
				return $result;
			}

		//an unchanged value has already been validated and stored, keep it as is
			if (self::normalize($stored) === $submitted) {
				$result['data_uri'] = $submitted;
				return $result;
			}

		//decode the submitted data uri
			$image = self::parse($submitted);
			if ($image === null) {
				$result['valid'] = false;
				$result['error'] = 'invalid_image';
				return $result;
			}

		//check the size of the image as it was sent, images within the limit are scaled down below
			if (strlen($image['binary']) > self::max_upload_bytes) {
				$result['valid'] = false;
				$result['too_large'] = true;
				$result['error'] = 'image_too_large';
				return $result;
			}

		//prepare the image, svg images are sanitized and raster images are scaled and re-encoded
			$limits = self::limits($kind);
			if ($image['mime'] === 'image/svg+xml') {
				$binary = self::sanitize_svg($image['binary'], self::max_svg_bytes);
			}
			else {
				$binary = self::reencode($image['binary'], $image['mime'], $limits['width'], $limits['height'], $limits['stored']);
			}

			if ($binary === null) {
				$result['valid'] = false;
				$result['too_large'] = true;
				$result['error'] = 'image_too_large';
				return $result;
			}

		//store the image as a data uri
			$result['data_uri'] = 'data:' . $image['mime'] . ';base64,' . base64_encode($binary);

			return $result;
	}

	/**
	 * Return a safe value to output. Only an accepted image data URI is returned, anything else
	 * returns an empty string so that a damaged or hostile stored value can never reach a page.
	 *
	 * @param string|null $value the stored value
	 *
	 * @return string a validated data uri or an empty string
	 */
	public static function normalize(?string $value): string {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}

		$image = self::parse($value);
		if ($image === null || strlen($image['binary']) > self::max_stored_background) {
			return '';
		}

		return $value;
	}

	/**
	 * Return the css for one widget. The icon image replaces the icon, the background image
	 * replaces the background color and its gradient.
	 *
	 * @param string      $widget_id        the id of the widget container
	 * @param string|null $icon_image       the stored icon image
	 * @param string|null $background_image the stored background image
	 * @param array       $options          icon_size and background_size
	 *
	 * @return string the css, empty when there is nothing to draw
	 */
	public static function css(string $widget_id, ?string $icon_image, ?string $background_image, array $options = []): string {
		//prepare the options
			$widget_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $widget_id);
			if ($widget_id === '') {
				return '';
			}
			$icon_size = self::css_value($options['icon_size'] ?? '48px', '/^[0-9]{1,4}(px|%)$/i', '48px');
			$background_size = self::css_value($options['background_size'] ?? 'cover', '/^(cover|contain|auto|[0-9]{1,4}(%|px)( [0-9]{1,4}(%|px))?)$/i', 'cover');

		//prepare the css
			$css = '';

		//icon image, drawn over the space the font icon would use so that the layout does not change
			$icon_image = self::normalize($icon_image);
			if ($icon_image !== '') {
				$css .= "#" . $widget_id . " span.hud_stat {\n";
				$css .= "	position: relative;\n";
				$css .= "	background-color: transparent;\n";
				$css .= "}\n";
				$css .= "#" . $widget_id . " span.hud_stat > i {\n";
				$css .= "	visibility: hidden;\n";
				$css .= "}\n";
				$css .= "#" . $widget_id . " span.hud_stat::before {\n";
				$css .= "	content: \"\";\n";
				$css .= "	position: absolute;\n";
				$css .= "	top: 50%;\n";
				$css .= "	left: 50%;\n";
				$css .= "	transform: translate(-50%, -50%);\n";
				$css .= "	width: " . $icon_size . ";\n";
				$css .= "	height: " . $icon_size . ";\n";
				$css .= "	max-width: 100%;\n";
				$css .= "	max-height: 100%;\n";
				$css .= "	background-image: url(\"" . $icon_image . "\");\n";
				$css .= "	background-position: center;\n";
				$css .= "	background-repeat: no-repeat;\n";
				$css .= "	background-size: contain;\n";
				$css .= "	pointer-events: none;\n";
				$css .= "}\n";
			}

		//background image, replaces the background color and gradient of the widget box
			$background_image = self::normalize($background_image);
			if ($background_image !== '') {
				$css .= "#" . $widget_id . " > .hud_box:first-of-type,\n";
				$css .= "#" . $widget_id . ":hover > .hud_box:first-of-type {\n";
				$css .= "	background-image: url(\"" . $background_image . "\");\n";
				$css .= "	background-position: center;\n";
				$css .= "	background-repeat: no-repeat;\n";
				$css .= "	background-size: " . $background_size . ";\n";
				$css .= "}\n";
			}

			return $css;
	}

	/**
	 * Return the size limits for a kind of image.
	 *
	 * @param string $kind icon, background or image
	 *
	 * @return array width, height and stored limits in pixels and bytes
	 */
	private static function limits(string $kind): array {
		switch (strtolower($kind)) {
			case 'icon':
				return ['width' => self::max_icon_width, 'height' => self::max_icon_height, 'stored' => self::max_stored_icon];
			default:
				return ['width' => self::max_background_width, 'height' => self::max_background_height, 'stored' => self::max_stored_background];
		}
	}

	/**
	 * Parse and validate a data uri.
	 *
	 * @param string $value the value to parse
	 *
	 * @return array|null mime and binary on success, null when the value is not an accepted image
	 */
	private static function parse(string $value): ?array {
		if (!preg_match('/^data:(image\/(?:png|jpe?g|webp|gif|svg\+xml));base64,([A-Za-z0-9+\/=]*)$/', $value, $matches)) {
			return null;
		}

		//only accepted image types
			$mime = strtolower($matches[1]);
			if ($mime === 'image/jpg') {
				$mime = 'image/jpeg';
			}
			if (!isset(self::$allowed_types[$mime])) {
				return null;
			}

		//strict base64 decoding
			if (strlen($matches[2]) % 4 !== 0) {
				return null;
			}
			$binary = base64_decode($matches[2], true);
			if ($binary === false || $binary === '') {
				return null;
			}

		//svg images are checked by content here, the document itself is validated when it is sanitized
			if ($mime === 'image/svg+xml') {
				if (!preg_match('/<svg[\s>]/i', $binary)) {
					return null;
				}

				return ['mime' => $mime, 'binary' => $binary];
			}

		//confirm the content matches the declared type
			if (function_exists('getimagesizefromstring')) {
				$info = @getimagesizefromstring($binary);
				if ($info === false || empty($info['mime'])) {
					return null;
				}
				if (strtolower((string) $info['mime']) !== $mime) {
					return null;
				}
			}
			elseif (@imagecreatefromstring($binary) === false) {
				return null;
			}

			return ['mime' => $mime, 'binary' => $binary];
	}

	/**
	 * Scale and re-encode a raster image so that it fits the given limits.
	 *
	 * @param string $binary     the image as sent by the browser
	 * @param string $mime       the image mime type
	 * @param int    $max_width  the maximum width in pixels
	 * @param int    $max_height the maximum height in pixels
	 * @param int    $max_bytes  the maximum number of bytes to store
	 *
	 * @return string|null the encoded image, or null when it cannot be made to fit
	 */
	private static function reencode(string $binary, string $mime, int $max_width, int $max_height, int $max_bytes): ?string {
		//without gd the image is accepted unchanged when it is already within the limits
			if (!function_exists('imagecreatefromstring')) {
				return strlen($binary) <= $max_bytes ? $binary : null;
			}

		//decode the image
			$image = @imagecreatefromstring($binary);
			if ($image === false) {
				return null;
			}
			$width = imagesx($image);
			$height = imagesy($image);
			if ($width < 1 || $height < 1) {
				imagedestroy($image);
				return null;
			}

		//scale to fit the maximum dimensions, never scale up
			$scale = min(1, $max_width / $width, $max_height / $height);

		//work down through the sizes and qualities until the image fits the storage limit
			foreach ([1.0, 0.75, 0.55, 0.4] as $step) {
				$canvas = self::resample($image, $width, $height, max(1, (int) round($width * $scale * $step)), max(1, (int) round($height * $scale * $step)), $mime);
				foreach ([88, 78, 68, 58] as $quality) {
					$data = self::encode($canvas, $mime, $quality);
					if ($data !== false && strlen($data) <= $max_bytes) {
						imagedestroy($canvas);
						imagedestroy($image);
						return $data;
					}
				}
				imagedestroy($canvas);
			}

			imagedestroy($image);

			return null;
	}

	/**
	 * Copy an image onto a canvas of the requested size.
	 *
	 * @param \GdImage $image      the source image
	 * @param int      $width      the source width
	 * @param int      $height     the source height
	 * @param int      $to_width   the target width
	 * @param int      $to_height  the target height
	 * @param string   $mime       the target mime type
	 *
	 * @return \GdImage the new canvas
	 */
	private static function resample($image, int $width, int $height, int $to_width, int $to_height, string $mime) {
		$canvas = imagecreatetruecolor($to_width, $to_height);

		//jpeg has no transparency so it is flattened onto white, other formats keep the alpha channel
			if ($mime === 'image/jpeg') {
				$white = imagecolorallocate($canvas, 255, 255, 255);
				imagefill($canvas, 0, 0, (int) $white);
			}
			else {
				imagealphablending($canvas, false);
				imagesavealpha($canvas, true);
				$transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
				imagefill($canvas, 0, 0, (int) $transparent);
			}

		//scale the image
			imagecopyresampled($canvas, $image, 0, 0, 0, 0, $to_width, $to_height, $width, $height);

			if ($mime !== 'image/jpeg') {
				imagesavealpha($canvas, true);
			}

			return $canvas;
	}

	/**
	 * Encode a canvas in the requested format.
	 *
	 * @param \GdImage $canvas  the image to encode
	 * @param string   $mime    the mime type to encode as
	 * @param int      $quality the quality from 0 to 100
	 *
	 * @return string|false the encoded image
	 */
	private static function encode($canvas, string $mime, int $quality) {
		$result = false;
		ob_start();

		switch ($mime) {
			case 'image/jpeg':
				if (function_exists('imagejpeg')) {
					$result = imagejpeg($canvas, null, $quality);
				}
				break;
			case 'image/webp':
				if (function_exists('imagewebp')) {
					$result = imagewebp($canvas, null, $quality);
				}
				break;
			case 'image/gif':
				if (function_exists('imagegif')) {
					$result = imagegif($canvas);
				}
				break;
			default: //png, the quality maps to a compression level
				if (function_exists('imagepng')) {
					$compression = (int) max(0, min(9, round((100 - $quality) / 10)));
					$result = imagepng($canvas, null, $compression);
				}
				break;
		}

		$data = ob_get_clean();

		return !empty($result) && !empty($data) ? $data : false;
	}

	/**
	 * Remove scripts, event handlers, entities and external references from an svg image.
	 *
	 * @param string $svg       the svg document
	 * @param int    $max_bytes the maximum number of bytes
	 *
	 * @return string|null the sanitized svg, or null when it is not usable
	 */
	private static function sanitize_svg(string $svg, int $max_bytes): ?string {
		if (strlen($svg) > $max_bytes) {
			return null;
		}

		//remove comments, the xml declaration and any doctype or entity declaration
			$svg = (string) preg_replace('/<!--.*?-->/s', '', $svg);
			$svg = (string) preg_replace('/<\?xml[^>]*\?>/i', '', $svg);
			$svg = (string) preg_replace('/<!DOCTYPE\b(?:[^>\[\]]|\[[^\]]*\])*>/i', '', $svg);

		//remove scripts, foreign content and style blocks which can load remote resources
			$svg = (string) preg_replace('/<script\b[^>]*>.*?<\/script\s*>/is', '', $svg);
			$svg = (string) preg_replace('/<script\b[^>]*\/?>/is', '', $svg);
			$svg = (string) preg_replace('/<foreignObject\b[^>]*>.*?<\/foreignObject\s*>/is', '', $svg);
			$svg = (string) preg_replace('/<style\b[^>]*>.*?<\/style\s*>/is', '', $svg);

		//remove event handler attributes such as onclick= and onload='
			$svg = (string) preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $svg);

		//remove references to anything outside of the document itself
			$svg = (string) preg_replace_callback('/\s+(?:xlink:)?href\s*=\s*("[^"]*"|\'[^\']*\')/i', function ($matches) {
				$value = trim(substr($matches[1], 1, -1));

				return str_starts_with($value, '#') ? $matches[0] : '';
			}, $svg);

		//reject anything that is no longer a usable svg document
			$svg = trim($svg);
			if (strlen($svg) === 0 || strlen($svg) > $max_bytes) {
				return null;
			}
			if (!preg_match('/^<svg[\s>]/i', $svg) || stripos($svg, '</svg>') === false) {
				return null;
			}
			if (stripos($svg, '<script') !== false || preg_match('/\son[a-z]+\s*=/i', $svg)) {
				return null;
			}

		//confirm the result is still well formed xml when the support is available
			if (function_exists('simplexml_load_string')) {
				$previous = libxml_use_internal_errors(true);
				$parsed = @simplexml_load_string($svg);
				libxml_clear_errors();
				libxml_use_internal_errors($previous);
				if ($parsed === false) {
					return null;
				}
			}

			return $svg;
	}

	/**
	 * Return a css value only when it matches the expected pattern, otherwise the default.
	 *
	 * @param mixed  $value   the configured value
	 * @param string $pattern the pattern the value must match
	 * @param string $default the value to use when it does not match
	 *
	 * @return string a value that is safe to write into css
	 */
	private static function css_value($value, string $pattern, string $default): string {
		$value = trim((string) $value);

		return preg_match($pattern, $value) === 1 ? $value : $default;
	}
}

?>




