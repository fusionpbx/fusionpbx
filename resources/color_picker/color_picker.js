/*!
 * color_picker
 *
 * vanilla javascript color picker, replacement for bootstrap-colorpicker (jquery).
 * automatically attaches to inputs with the "colorpicker" class or the
 * "data-colorpicker" attribute and keeps their value in sync with the selection.
 *
 * primary api (no jquery required):
 * 		color_picker.attach(element, options) - attach the picker to an element
 * 		color_picker.detach(element) - remove the picker from an element
 * 		color_picker.get(element) - current value of the element
 * 		color_picker.set(element, value) - set the value programmatically
 *
 * events (native CustomEvent, dispatched on the input):
 * 		color_picker:show - event.detail = { color, value }
 * 		color_picker:hide - event.detail = { color, value }
 * 		color_picker:change - event.detail = { color, value } (fired during drags and on input)
 * 		event.detail.color - Color object: .hex, .rgba, .hsva, .to_hex_string(), .to_rgba_string()
 *
 * legacy api (jquery bridge, only registered when jquery is present):
 * 		$(element).colorpicker({ align: 'left' }) - same options/methods as bootstrap-colorpicker
 * 		fires create / showPicker / hidePicker / changeColor / destroy events,
 * 		changeColor carries event.color with toHex()/toString() like bootstrap-colorpicker
 */
(function (global) {
	'use strict';

	//common named colors (the full css color list is not needed, theme values are hex/rgb)
	const named_colors = {
		'black': '#000000', 'white': '#ffffff', 'red': '#ff0000', 'green': '#008000',
		'blue': '#0000ff', 'gray': '#808080', 'grey': '#808080', 'silver': '#c0c0c0',
		'yellow': '#ffff00', 'cyan': '#00ffff', 'aqua': '#00ffff', 'magenta': '#ff00ff',
		'fuchsia': '#ff00ff', 'orange': '#ffa500', 'purple': '#800080', 'pink': '#ffc0cb',
		'brown': '#a52a2a', 'navy': '#000080', 'teal': '#008080', 'olive': '#808000',
		'maroon': '#800000', 'lime': '#00ff00', 'gold': '#ffd700', 'indigo': '#4b0082',
		'violet': '#ee82ee', 'beige': '#f5f5dc', 'ivory': '#fffff0', 'khaki': '#f0e68c',
		'salmon': '#fa8072', 'tan': '#d2b48c', 'turquoise': '#40e0d0', 'crimson': '#dc143c',
		'darkblue': '#00008b', 'darkgreen': '#006400', 'darkred': '#8b0000', 'darkgray': '#a9a9a9',
		'darkgrey': '#a9a9a9', 'lightblue': '#add8e6', 'lightgreen': '#90ee90', 'lightgray': '#d3d3d3',
		'lightgrey': '#d3d3d3', 'lightyellow': '#ffffe0', 'skyblue': '#87ceeb', 'steelblue': '#4682b4',
		'slateblue': '#6a5acd', 'royalblue': '#4169e1', 'coral': '#ff7f50', 'tomato': '#ff6347'
	};

	//--- color math (pure functions, unit tested) ---

	const clamp = function (value, min, max) {
		return Math.max(min, Math.min(max, value));
	};

	const parse_hex = function (str) {
		const match = /^#?([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.exec(str);
		if (!match) { return null; }
		const hex = match[1];
		let r, g, b, a = 1;
		if (hex.length === 3 || hex.length === 4) {
			r = parseInt(hex[0] + hex[0], 16);
			g = parseInt(hex[1] + hex[1], 16);
			b = parseInt(hex[2] + hex[2], 16);
			if (hex.length === 4) { a = parseInt(hex[3] + hex[3], 16) / 255; }
		}
		else {
			r = parseInt(hex.substring(0, 2), 16);
			g = parseInt(hex.substring(2, 4), 16);
			b = parseInt(hex.substring(4, 6), 16);
			if (hex.length === 8) { a = parseInt(hex.substring(6, 8), 16) / 255; }
		}
		return { r: r, g: g, b: b, a: a };
	};

	const parse_channel = function (part, max) {
		const value = parseFloat(part);
		if (isNaN(value)) { return null; }
		if (part.slice(-1) === '%') { return clamp(value / 100 * max, 0, max); }
		return clamp(value, 0, max);
	};

	const parse_numeric = function (str) {
		const match = /^(rgba?|hsla?)\s*\(([^)]+)\)$/i.exec(str);
		if (!match) { return null; }
		const fn = match[1].toLowerCase();
		const parts = match[2].split(/[\s,\/]+/).filter(function (part) { return part !== ''; });
		if (parts.length < 3) { return null; }
		let alpha = 1;
		if (parts.length > 3) {
			alpha = (parts[3].slice(-1) === '%') ? parseFloat(parts[3]) / 100 : parseFloat(parts[3]);
			alpha = clamp(isNaN(alpha) ? 1 : alpha, 0, 1);
		}
		if (fn === 'rgb' || fn === 'rgba') {
			const r = parse_channel(parts[0], 255);
			const g = parse_channel(parts[1], 255);
			const b = parse_channel(parts[2], 255);
			//reject malformed channels instead of propagating NaN
			if (r === null || g === null || b === null) { return null; }
			return { r: Math.round(r), g: Math.round(g), b: Math.round(b), a: alpha };
		}
		//hsl / hsla
		const h_value = parseFloat(parts[0]);
		const s_value = parseFloat(parts[1]);
		const l_value = parseFloat(parts[2]);
		if (isNaN(h_value) || isNaN(s_value) || isNaN(l_value)) { return null; }
		const h = ((h_value % 360) + 360) % 360;
		const s = clamp(parts[1].slice(-1) === '%' ? s_value / 100 : s_value, 0, 1);
		const l = clamp(parts[2].slice(-1) === '%' ? l_value / 100 : l_value, 0, 1);
		const rgba = hsl_to_rgb(h, s, l);
		rgba.a = alpha;
		return rgba;
	};

	const hsl_to_rgb = function (h, s, l) {
		const c = (1 - Math.abs(2 * l - 1)) * s;
		const x = c * (1 - Math.abs((h / 60) % 2 - 1));
		const m = l - c / 2;
		let rgb;
		if (h < 60) { rgb = [c, x, 0]; }
		else if (h < 120) { rgb = [x, c, 0]; }
		else if (h < 180) { rgb = [0, c, x]; }
		else if (h < 240) { rgb = [0, x, c]; }
		else if (h < 300) { rgb = [x, 0, c]; }
		else { rgb = [c, 0, x]; }
		return {
			r: Math.round((rgb[0] + m) * 255),
			g: Math.round((rgb[1] + m) * 255),
			b: Math.round((rgb[2] + m) * 255),
			a: 1
		};
	};

	const rgb_to_hsv = function (r, g, b) {
		r /= 255; g /= 255; b /= 255;
		const max = Math.max(r, g, b);
		const min = Math.min(r, g, b);
		const d = max - min;
		let h = 0;
		if (d !== 0) {
			if (max === r) { h = ((g - b) / d) % 6; }
			else if (max === g) { h = (b - r) / d + 2; }
			else { h = (r - g) / d + 4; }
			h *= 60;
			if (h < 0) { h += 360; }
		}
		const s = (max === 0) ? 0 : d / max;
		return { h: h, s: s, v: max };
	};

	const hsv_to_rgb = function (h, s, v) {
		h = ((h % 360) + 360) % 360;
		const c = v * s;
		const x = c * (1 - Math.abs((h / 60) % 2 - 1));
		const m = v - c;
		let rgb;
		if (h < 60) { rgb = [c, x, 0]; }
		else if (h < 120) { rgb = [x, c, 0]; }
		else if (h < 180) { rgb = [0, c, x]; }
		else if (h < 240) { rgb = [0, x, c]; }
		else if (h < 300) { rgb = [x, 0, c]; }
		else { rgb = [c, 0, x]; }
		return {
			r: Math.round((rgb[0] + m) * 255),
			g: Math.round((rgb[1] + m) * 255),
			b: Math.round((rgb[2] + m) * 255)
		};
	};

	const to_hex_pair = function (value) {
		const hex = clamp(Math.round(value), 0, 255).toString(16);
		return hex.length === 1 ? '0' + hex : hex;
	};

	const rgb_to_hex = function (r, g, b) {
		return '#' + to_hex_pair(r) + to_hex_pair(g) + to_hex_pair(b);
	};

	const rgba_to_string = function (rgba) {
		return 'rgba(' + rgba.r + ',' + rgba.g + ',' + rgba.b + ',' + (Math.round(rgba.a * 100) / 100) + ')';
	};

	//parse any supported color string to { r, g, b, a }, or null when invalid
	const parse_color = function (str) {
		if (typeof str !== 'string') { return null; }
		str = str.trim().toLowerCase();
		if (str === '') { return null; }
		if (str === 'transparent') { return { r: 0, g: 0, b: 0, a: 0 }; }
		const rgba = parse_hex(str) || parse_numeric(str);
		if (rgba) { return rgba; }
		if (Object.prototype.hasOwnProperty.call(named_colors, str)) { return parse_hex(named_colors[str]); }
		return null;
	};

	//--- color object (event.detail.color) ---

	const Color = function (value) {
		const parsed = parse_color(value) || { r: 0, g: 0, b: 0, a: 1 };
		const hsv = rgb_to_hsv(parsed.r, parsed.g, parsed.b);
		this.hsva = { h: hsv.h, s: hsv.s, v: hsv.v, a: parsed.a };
		//remember the format of the source value so hex inputs stay hex on output
		this.orig_format = 'hex';
		if (parse_numeric(typeof value === 'string' ? value : '')) { this.orig_format = 'rgba'; }
	};

	Color.prototype.to_rgba = function () {
		const rgb = hsv_to_rgb(this.hsva.h, this.hsva.s, this.hsva.v);
		rgb.a = this.hsva.a;
		return rgb;
	};

	Color.prototype.to_hex_string = function () {
		const rgba = this.to_rgba();
		return rgb_to_hex(rgba.r, rgba.g, rgba.b);
	};

	Color.prototype.to_rgba_string = function () {
		return rgba_to_string(this.to_rgba());
	};

	Color.prototype.to_string = function (format) {
		if (format === 'rgba') { return this.to_rgba_string(); }
		const rgba = this.to_rgba();
		if (rgba.a < 1) { return this.to_rgba_string(); }
		return this.to_hex_string();
	};

	Object.defineProperty(Color.prototype, 'hex', { get: function () { return this.to_hex_string(); } });
	Object.defineProperty(Color.prototype, 'rgba', { get: function () { return this.to_rgba_string(); } });

	//legacy bootstrap-colorpicker compatible color object (event.color)
	const legacy_color = function (color) {
		return {
			toHex: function () { return color.to_hex_string(); },
			toHexString: function () { return color.to_hex_string(); },
			toRgb: function () { const rgba = color.to_rgba(); return { r: rgba.r, g: rgba.g, b: rgba.b }; },
			toRgba: function () { return color.to_rgba(); },
			toRgbaString: function () { return color.to_rgba_string(); },
			toString: function (format) { return color.to_string(format); },
			value: { h: color.hsva.h / 360, s: color.hsva.s, b: color.hsva.v, a: color.hsva.a }
		};
	};
//--- event helpers ---

	const trigger_event = function (element, type, detail) {
		if (typeof document === 'undefined') { return; }
		let event;
		if (typeof CustomEvent === 'function') {
			event = new CustomEvent(type, { bubbles: true, cancelable: false, detail: detail });
		}
		else {
			event = document.createEvent('CustomEvent');
			event.initCustomEvent(type, true, false, detail);
		}
		//expose the payload directly on the event as well, for convenience
		event.color = detail.color;
		event.value = detail.value;
		element.dispatchEvent(event);
	};

	//legacy jquery events (only when jquery is present, for backwards compatibility)
	const trigger_legacy = function (element, type, color, value) {
		const jq = global.jQuery;
		if (!jq) { return; }
		if (type === 'create') { jq(element).trigger('create'); return; }
		jq(element).trigger({ type: type, color: legacy_color(color), value: value });
	};

	//--- picker ---

	const ColorPicker = function (element, options) {
		this.element = element;
		this.options = options || {};
		this.align = (this.options.align === 'right') ? 'right' : 'left';
		//format: false = auto (follow the format of the initial value), 'hex' or 'rgba'
		this.format = (typeof this.options.format !== 'undefined') ? this.options.format : false;
		this.is_visible = false;
		this.current_slider = null;

		//initial color (options.color wins, then the input value, then black)
		let initial = '';
		if (typeof this.options.color === 'string' && this.options.color !== '') { initial = this.options.color; }
		else if (typeof element.value === 'string' && element.value !== '') { initial = element.value; }
		this.color = new Color(initial !== '' ? initial : '#000000');
		this.orig_format = this.color.orig_format;

		this.build();
		this.bind();
		this.update_picker();
	};

	ColorPicker.prototype.build = function () {
		const picker = document.createElement('div');
		picker.className = 'color_picker' + ((this.align === 'right') ? ' color_picker_right' : '');
		picker.innerHTML =
			'<div class="color_picker_saturation"><i><b></b></i></div>' +
			'<div class="color_picker_hue"><i></i></div>' +
			'<div class="color_picker_alpha"><i></i></div>' +
			'<div class="color_picker_color"><div></div></div>';
		this.picker = picker;
		this.saturation = picker.querySelector('.color_picker_saturation');
		this.hue = picker.querySelector('.color_picker_hue');
		this.alpha = picker.querySelector('.color_picker_alpha');
		this.preview = picker.querySelector('.color_picker_color div');
		document.body.appendChild(picker);
	};

	ColorPicker.prototype.bind = function () {
		const self = this;

		//picker dragging
		this.on_picker_pointerdown = function (event) { self.picker_pointerdown(event); };
		this.picker.addEventListener('pointerdown', this.on_picker_pointerdown);

		//input events
		this.on_input_focus = function () { self.show(); };
		this.on_input_keyup = function (event) { self.input_keyup(event); };
		this.element.addEventListener('focus', this.on_input_focus);
		this.element.addEventListener('keyup', this.on_input_keyup);
		this.element.addEventListener('change', this.on_input_keyup);
		this.on_element_focusout = function (event) {
			//keep the picker open when focus lands inside it (pointerdown preventDefault
			//usually keeps focus on the input, this is the safety net)
			if (self.picker.contains(event.relatedTarget)) { return; }
			self.hide();
		};
		this.element.addEventListener('focusout', this.on_element_focusout);

		//hide on outside pointerdown
		this.on_document_pointerdown = function (event) {
			if (self.picker.contains(event.target)) { return; }
			if (self.element === event.target || self.element.contains(event.target)) { return; }
			self.hide();
		};
		document.addEventListener('pointerdown', this.on_document_pointerdown);

		//hide on escape
		this.on_document_keydown = function (event) {
			if (event.key === 'Escape' && self.is_visible) { self.hide(); }
		};
		document.addEventListener('keydown', this.on_document_keydown);

		//keep the picker under the input
		this.on_reposition = function () { if (self.is_visible) { self.reposition(); } };
		window.addEventListener('resize', this.on_reposition);
		window.addEventListener('scroll', this.on_reposition, true);
	};

	ColorPicker.prototype.picker_pointerdown = function (event) {
		event.preventDefault(); //keep focus on the input so focusout doesn't fire
		event.stopPropagation();

		const zone = event.target.closest('.color_picker_saturation, .color_picker_hue, .color_picker_alpha');
		if (!zone) { return; }
		this.current_slider = zone;

		const self = this;
		this.on_slider_move = function (move_event) { self.slider_move(move_event); };
		this.on_slider_up = function () { self.slider_up(); };
		document.addEventListener('pointermove', this.on_slider_move);
		document.addEventListener('pointerup', this.on_slider_up);
		document.addEventListener('pointercancel', this.on_slider_up);
		this.slider_move(event);
	};

	ColorPicker.prototype.slider_move = function (event) {
		if (!this.current_slider) { return; }
		const rect = this.current_slider.getBoundingClientRect();
		const x = clamp(event.clientX - rect.left, 0, rect.width);
		const y = clamp(event.clientY - rect.top, 0, rect.height);

		if (this.current_slider === this.saturation) {
			this.color.hsva.s = (rect.width > 0) ? x / rect.width : 0;
			this.color.hsva.v = (rect.height > 0) ? 1 - (y / rect.height) : 1;
		}
		else if (this.current_slider === this.hue) {
			this.color.hsva.h = (rect.height > 0) ? (1 - (y / rect.height)) * 360 : 0;
		}
		else if (this.current_slider === this.alpha) {
			this.color.hsva.a = (rect.height > 0) ? 1 - (y / rect.height) : 1;
		}

		this.update(true);
	};

	ColorPicker.prototype.slider_up = function () {
		this.current_slider = null;
		document.removeEventListener('pointermove', this.on_slider_move);
		document.removeEventListener('pointerup', this.on_slider_up);
		document.removeEventListener('pointercancel', this.on_slider_up);
	};

	ColorPicker.prototype.input_keyup = function (event) {
		//up/down arrows adjust alpha, same as bootstrap-colorpicker
		if (event.type === 'keyup' && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
			const delta = (event.key === 'ArrowUp') ? 0.01 : -0.01;
			this.color.hsva.a = clamp(Math.round((this.color.hsva.a + delta) * 100) / 100, 0, 1);
			this.update(true);
			return;
		}
		//reparse whatever is typed in the input
		const parsed = parse_color(this.element.value);
		if (parsed) {
			const hsv = rgb_to_hsv(parsed.r, parsed.g, parsed.b);
			this.color.hsva = { h: hsv.h, s: hsv.s, v: hsv.v, a: parsed.a };
		}
		this.update_picker();
		this.trigger_change(this.element.value);
	};

	ColorPicker.prototype.get_value_string = function () {
		const rgba = this.color.to_rgba();
		let format = this.format;
		if (format === false) { format = (this.orig_format === 'rgba') ? 'rgba' : 'hex'; }
		if (format === 'rgba' || rgba.a < 1) { return rgba_to_string(rgba); }
		return rgb_to_hex(rgba.r, rgba.g, rgba.b);
	};

	ColorPicker.prototype.update = function (write_input) {
		this.update_picker();
		if (write_input) {
			const value = this.get_value_string();
			this.element.value = value;
			this.trigger_change(value);
		}
	};

	ColorPicker.prototype.update_picker = function () {
		const hsva = this.color.hsva;
		const rgba = this.color.to_rgba();

		//saturation area shows the current hue (white/black gradients come from css)
		const pure = hsv_to_rgb(hsva.h, 1, 1);
		this.saturation.style.backgroundColor = rgb_to_hex(pure.r, pure.g, pure.b);
		this.saturation.querySelector('i').style.left = (hsva.s * 100) + '%';
		this.saturation.querySelector('i').style.top = ((1 - hsva.v) * 100) + '%';

		//hue marker
		this.hue.querySelector('i').style.top = ((1 - (hsva.h / 360)) * 100) + '%';

		//alpha marker + underlying color (checkerboard comes from css)
		this.alpha.querySelector('i').style.top = ((1 - hsva.a) * 100) + '%';
		this.alpha.style.setProperty('--color_picker_alpha_color', 'rgb(' + rgba.r + ',' + rgba.g + ',' + rgba.b + ')');

		//preview strip
		this.preview.style.backgroundColor = rgba_to_string(rgba);
	};

	ColorPicker.prototype.trigger_change = function (value) {
		trigger_event(this.element, 'color_picker:change', { color: this.color, value: value });
		trigger_legacy(this.element, 'changeColor', this.color, value);
	};

	ColorPicker.prototype.reposition = function () {
		const rect = this.element.getBoundingClientRect();
		const top = rect.bottom + window.pageYOffset;
		let left;
		if (this.align === 'right') {
			left = rect.right + window.pageXOffset - this.picker.offsetWidth;
		}
		else {
			left = rect.left + window.pageXOffset;
		}
		this.picker.style.top = top + 'px';
		this.picker.style.left = left + 'px';
	};

	ColorPicker.prototype.show = function () {
		if (this.element.disabled) { return; }
		//resync from the input in case the value changed externally
		const parsed = parse_color(this.element.value);
		if (parsed) {
			const hsv = rgb_to_hsv(parsed.r, parsed.g, parsed.b);
			this.color.hsva = { h: hsv.h, s: hsv.s, v: hsv.v, a: parsed.a };
		}
		this.is_visible = true;
		this.picker.classList.add('color_picker_visible');
		this.reposition();
		this.update_picker();
		const value = this.get_value_string();
		trigger_event(this.element, 'color_picker:show', { color: this.color, value: value });
		trigger_legacy(this.element, 'showPicker', this.color, value);
	};

	ColorPicker.prototype.hide = function () {
		if (!this.is_visible) { return; }
		this.slider_up();
		this.is_visible = false;
		this.picker.classList.remove('color_picker_visible');
		const value = this.get_value_string();
		trigger_event(this.element, 'color_picker:hide', { color: this.color, value: value });
		trigger_legacy(this.element, 'hidePicker', this.color, value);
	};

	ColorPicker.prototype.set_value = function (value) {
		const parsed = parse_color(value);
		if (!parsed) { return false; }
		const hsv = rgb_to_hsv(parsed.r, parsed.g, parsed.b);
		this.color.hsva = { h: hsv.h, s: hsv.s, v: hsv.v, a: parsed.a };
		this.update(true);
		return true;
	};

	ColorPicker.prototype.get_value = function () {
		return this.element.value;
	};

	ColorPicker.prototype.destroy = function () {
		this.slider_up();
		this.picker.removeEventListener('pointerdown', this.on_picker_pointerdown);
		this.element.removeEventListener('focus', this.on_input_focus);
		this.element.removeEventListener('keyup', this.on_input_keyup);
		this.element.removeEventListener('change', this.on_input_keyup);
		this.element.removeEventListener('focusout', this.on_element_focusout);
		document.removeEventListener('pointerdown', this.on_document_pointerdown);
		document.removeEventListener('keydown', this.on_document_keydown);
		window.removeEventListener('resize', this.on_reposition);
		window.removeEventListener('scroll', this.on_reposition, true);
		this.picker.remove();
		trigger_legacy(this.element, 'destroy', this.color, this.element.value);
		this.element.color_picker_instance = null;
	};

	//--- public api ---

	const read_options = function (element) {
		const options = {};
		const align = element.getAttribute('data-colorpicker-align');
		if (align) { options.align = align; }
		//data-colorpicker can carry a json options object
		const json = element.getAttribute('data-colorpicker');
		if (json) {
			try {
				const parsed = JSON.parse(json);
				if (parsed && typeof parsed === 'object') { options = parsed; }
			}
			catch (e) { /* not json, ignore */ }
		}
		return options;
	};

	const init_all = function (root) {
		root = root || document;
		const elements = root.querySelectorAll('.colorpicker, [data-colorpicker]');
		for (let i = 0; i < elements.length; i++) {
			color_picker.attach(elements[i], read_options(elements[i]));
		}
	};

	const color_picker = {
		attach: function (element, options) {
			if (!element || element.color_picker_instance) { return null; }
			element.color_picker_instance = new ColorPicker(element, options);
			trigger_legacy(element, 'create', element.color_picker_instance.color, element.value);
			return element.color_picker_instance;
		},
		detach: function (element) {
			if (element && element.color_picker_instance) { element.color_picker_instance.destroy(); }
		},
		get: function (element) {
			if (!element) { return ''; }
			return (element.color_picker_instance) ? element.color_picker_instance.get_value() : element.value;
		},
		set: function (element, value) {
			if (element && element.color_picker_instance) { return element.color_picker_instance.set_value(value); }
			return false;
		},
		init: init_all,
		//helpers (also used by the unit tests)
		parse_color: parse_color,
		parse_hex: parse_hex,
		parse_numeric: parse_numeric,
		hsl_to_rgb: hsl_to_rgb,
		rgb_to_hsv: rgb_to_hsv,
		hsv_to_rgb: hsv_to_rgb,
		rgb_to_hex: rgb_to_hex,
		rgba_to_string: rgba_to_string,
		Color: Color
	};

	global.color_picker = color_picker;

	//--- auto init (primary api: markup only, no init code needed) ---

	const observe = function () {
		if (typeof MutationObserver !== 'function') { return; }
		const observer = new MutationObserver(function (mutations) {
			for (let i = 0; i < mutations.length; i++) {
				const added = mutations[i].addedNodes;
				for (let j = 0; j < added.length; j++) {
					const node = added[j];
					if (node.nodeType !== 1) { continue; }
					if (node.matches && node.matches('.colorpicker, [data-colorpicker]')) {
						color_picker.attach(node, read_options(node));
					}
					init_all(node);
				}
			}
		});
		observer.observe(document.body, { childList: true, subtree: true });
	};

	const boot = function () {
		if (typeof document === 'undefined' || !document.body) { return; }
		init_all();
		observe();
	};

	if (typeof document !== 'undefined') {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', boot);
		}
		else {
			boot();
		}
	}

	//--- legacy jquery bridge (backwards compatibility only) ---

	const init_jquery_bridge = function () {
		const jq = global.jQuery;
		if (!jq || jq.fn.colorpicker) { return; } //never override an existing plugin
		jq.fn.colorpicker = function (option) {
			const args = Array.prototype.slice.call(arguments, 1);
			let rv;
			this.each(function () {
				const inst = this.color_picker_instance;
				if (typeof option === 'object' || typeof option === 'undefined') {
					color_picker.attach(this, option || {});
				}
				else if (typeof option === 'string' && inst && typeof inst[option] === 'function') {
					rv = inst[option].apply(inst, args);
				}
			});
			return (typeof rv !== 'undefined') ? rv : this;
		};
	};

	init_jquery_bridge();

})(typeof window !== 'undefined' ? window : globalThis);