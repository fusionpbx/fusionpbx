/*!
 * datepicker
 *
 * vanilla javascript calendar / date / time picker used across FusionPBX pages.
 * It replaces the jQuery tempusdominus plugin on pages that opt in, without
 * any of its dependencies (jQuery and moment.js).
 *
 * usage:
 *		any text input with the class "datepicker-field" is initialized
 *		automatically; its options are read from the "data-datepicker" attribute:
 *			<input type='text' class='formfld datepicker-field' data-datepicker='{"type":"datetime","time_format":"24h"}'>
 *
 *		or initialize an input manually:
 *			datepicker.init(document.getElementById('my_input'), { type: 'datetime', time_format: '24h' });
 *
 * api:
 *		datepicker.init(element, options) - attach a picker to a text input, returns the instance
 *		datepicker.destroy(element) - detach the picker from a text input
 *		datepicker.parse(value, options) - parse a value string into a Date object (or null)
 *		datepicker.format(date, options) - format a Date object into a value string
 *
 * options:
 *		type: 'date' | 'datetime' | 'datetime_sec' - what the picker selects (default: 'datetime')
 *		time_format: '24h' | '12h' - used by the datetime types (default: '24h')
 *		locale: a BCP 47 language tag used for the month and weekday names (default: 'en')
 *		week_start: 0 (sunday) to 6 (saturday), the first column of the day grid (default: 0)
 *		min_date: 'YYYY-MM-DD', the earliest selectable date (optional)
 *		max_date: 'YYYY-MM-DD', the latest selectable date (optional)
 *		labels: { time, today, clear, close } button label overrides (optional)
 *		range: 'start' | 'end' - the field's role in a date range; when set, picking
 *		  a day snaps the time to the start of the day ('start', 00:00) or to the
 *		  end of the day ('end', 23:59, or 23:59:59 for datetime_sec), and an empty
 *		  field opens on the current date at that time (optional)
 *
 * value formats (the same as the tempusdominus plugin, so existing server side
 * parsing keeps working):
 *		date:         'YYYY-MM-DD'
 *		datetime:     'YYYY-MM-DD HH:mm'     (24h)  or  'YYYY-MM-DD hh:mm a'     (12h)
 *		datetime_sec: 'YYYY-MM-DD HH:mm:ss'  (24h)  or  'YYYY-MM-DD hh:mm:ss a'  (12h)
 *
 * notes:
 *		- a standard "change" event is dispatched on the input whenever the widget
 *		  changes its value, so existing listeners keep working
 *		- the picker closes on an outside click and on [escape]; [enter] commits a
 *		  typed value (and closes the picker when it is open)
 *		- the picker is appended to the document body so it is not clipped by
 *		  scrolling containers; it repositions itself on scroll and resize
 *		- the stylesheet is injected relative to this script, so the widget works
 *		  wherever the script is included without additional markup
 *		- the footer buttons are icon-only (clock / calendar-check / trash /
 *		  xmark); each label is the button's accessible name and is shown as a
 *		  tooltip when the button is hovered or focused
 *		- the clock button shows or hides the time section, which starts hidden;
 *		  the button's aria-expanded state reflects the visibility and its
 *		  highlighted style is keyed off that attribute
 *		- opening the picker with an empty or invalid input writes the current
 *		  date to it; the default is written silently (no change event)
 */
(function (global) {
	'use strict';

	//english names, used when Intl is not available or the locale is invalid
	const MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
	const WEEKDAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

	//the instances, keyed by their input element
	const instances = new WeakMap();

	//counter used to build unique time section ids
	let instance_count = 0;

	//default button labels
	const DEFAULT_LABELS = { time: 'Time', today: 'Today', clear: 'Clear', close: 'Close' };

	//pad a number to two digits
	const pad = function (value) { return String(value).padStart(2, '0'); };

	//the date at local midnight
	const start_of_day = function (date) { return new Date(date.getFullYear(), date.getMonth(), date.getDate()); };

	//'YYYY-MM-DD' key used for the day grid data attributes and the min/max comparisons
	const date_key = function (date) { return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()); };
	//parse a 'YYYY-MM-DD' string into a date at local midnight, or null when invalid
	const parse_date_only = function (value) {
		const match = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(String(value || '').trim());
		if (match === null) { return null; }
		const date = new Date(parseInt(match[1], 10), parseInt(match[2], 10) - 1, parseInt(match[3], 10));
		//reject dates that do not exist (e.g. february 30)
		if (date.getFullYear() !== parseInt(match[1], 10) || date.getMonth() !== parseInt(match[2], 10) - 1 || date.getDate() !== parseInt(match[3], 10)) { return null; }
		return date;
	};

	//parse a value string into a Date (local time), or null when empty or invalid.
	//accepts the tempusdominus formats: 'YYYY-MM-DD', 'YYYY-MM-DD HH:mm(:ss)?' and
	//'YYYY-MM-DD hh:mm(:ss)? a[m|pm]'
	const parse = function (value, options) {
		options = options || {};
		if (typeof value !== 'string' || value.trim() === '') { return null; }
		const match = value.trim().match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?(?:\s*([apAP]\.?[mM]\.?)?)?)?$/);
		if (match === null) { return null; }
		const year = parseInt(match[1], 10);
		const month = parseInt(match[2], 10) - 1;
		const day = parseInt(match[3], 10);
		let hour = match[4] !== undefined ? parseInt(match[4], 10) : 0;
		const minute = match[5] !== undefined ? parseInt(match[5], 10) : 0;
		const second = match[6] !== undefined ? parseInt(match[6], 10) : 0;
		const meridiem = match[7] || '';
		//validate the time components
		if (minute > 59 || second > 59) { return null; }
		if (meridiem !== '') {
			//12 hour clock: the hour must be 1 through 12
			if (hour < 1 || hour > 12) { return null; }
			hour = (hour % 12) + (/p/i.test(meridiem) ? 12 : 0);
		}
		else if (hour > 23) { return null; }
		const date = new Date(year, month, day, hour, minute, second);
		//reject dates that do not exist (e.g. february 30)
		if (date.getFullYear() !== year || date.getMonth() !== month || date.getDate() !== day) { return null; }
		return date;
	};

	//format a Date into a value string (see the value formats above)
	const format = function (date, options) {
		options = options || {};
		const type = options.type || 'datetime';
		const is_24h = (options.time_format || '24h') === '24h';
		let value = date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
		if (type === 'date') { return value; }
		const hour24 = date.getHours();
		let hour = hour24;
		if (!is_24h) { hour = hour24 % 12 || 12; }
		let time = pad(hour) + ':' + pad(date.getMinutes());
		//the seconds come before the meridiem in the 12 hour format
		if (type === 'datetime_sec') { time += ':' + pad(date.getSeconds()); }
		if (!is_24h) { time += ' ' + (hour24 < 12 ? 'am' : 'pm'); }
		return value + ' ' + time;
	};
	//the month name for a date, localized with a fallback to english
	const month_name = function (date, locale) {
		try { return new Intl.DateTimeFormat(locale, { month: 'long' }).format(date); }
		catch (e) { return MONTH_NAMES[date.getMonth()]; }
	};

	//the seven localized weekday column headers, starting at week_start
	const weekday_names = function (locale, week_start) {
		const names = [];
		//january 5, 2020 was a sunday, use it as the reference week
		for (let i = 0; i < 7; i++) {
			const date = new Date(2020, 0, 5 + ((week_start + i) % 7));
			try { names.push(new Intl.DateTimeFormat(locale, { weekday: 'short' }).format(date)); }
			catch (e) { names.push(WEEKDAY_NAMES[date.getDay()]); }
		}
		return names;
	};

	//create an element with an optional class name and text content
	const create_element = function (tag, class_name, text) {
		const element = document.createElement(tag);
		if (class_name) { element.className = class_name; }
		if (text !== undefined && text !== null) { element.textContent = text; }
		return element;
	};

	//inject the stylesheet relative to this script so the widget works wherever
	//the script is included, without additional markup in the page
	const inject_stylesheet = function () {
		if (document.getElementById('datepicker-stylesheet') !== null) { return; }
		//the script is included synchronously, so currentScript is set during load
		let script = document.currentScript;
		if (script === null || script === undefined) {
			//fallback: find this script by its source
			const scripts = document.getElementsByTagName('script');
			for (let i = 0; i < scripts.length; i++) {
				if (scripts[i].src.indexOf('datepicker.js') !== -1) { script = scripts[i]; break; }
			}
		}
		const base = script !== null && script !== undefined && script.src !== '' ? script.src.replace(/[^/]*$/, '') : '';
		const link = document.createElement('link');
		link.id = 'datepicker-stylesheet';
		link.rel = 'stylesheet';
		link.type = 'text/css';
		link.href = base + 'datepicker.css.php';
		document.head.appendChild(link);
	};
	/**
	 * The datepicker instance.
	 *
	 * @param {HTMLInputElement} input the text input the picker is attached to
	 * @param {object} options the widget options (see the header above)
	 */
	const Datepicker = function (input, options) {
		const self = this;
		this.input = input;
		this.options = Object.assign({ type: 'datetime', time_format: '24h', locale: 'en', week_start: 0, range: null }, options || {});
		this.labels = Object.assign({}, DEFAULT_LABELS, this.options.labels || {});
		this.selected = null; //Date, the currently selected date and time (or null)
		this.view = new Date(); //Date, the first day of the displayed month
		this.opened = false;
		this.wrapper_created = false;
		this.class_added = false;

		//build the widget
		this.build();

		//attach the input events (bound so they can be removed on destroy)
		this.on_click = function () { self.toggle(); };
		this.on_keydown = function (event) {
			if (event.key === 'Escape' && self.opened) {
				event.preventDefault();
				event.stopPropagation();
				self.close();
			}
			else if (event.key === 'Enter') {
				//commit a typed value in the canonical format
				const value = parse(self.input.value, self.options);
				if (value !== null) {
					self.selected = value;
					self.update_input();
					self.commit();
				}
				if (self.opened) {
					//when the picker is open, [enter] commits and closes instead of submitting the form
					event.preventDefault();
					event.stopPropagation();
					self.close();
				}
			}
		};
		this.on_blur = function () {
			//normalize a typed value to the canonical format (no change event, the value is only reformatted)
			const value = parse(self.input.value, self.options);
			if (value !== null) {
				self.selected = value;
				self.update_input();
			}
		};
		this.input.addEventListener('click', this.on_click);
		this.input.addEventListener('keydown', this.on_keydown);
		this.input.addEventListener('blur', this.on_blur);
	};
	//build the picker dom and append it to the document body
	Datepicker.prototype.build = function () {
		const self = this;

		//the wrapper keeps the input aligned with its label; the picker itself is
		//appended to the body so scrolling containers cannot clip it
		this.wrapper = this.input.closest('.datepicker-wrapper');
		if (this.wrapper === null) {
			this.wrapper = create_element('span', 'datepicker-wrapper');
			this.wrapper_created = true;
			this.input.parentNode.insertBefore(this.wrapper, this.input);
			this.wrapper.appendChild(this.input);
		}
		if (!this.input.classList.contains('datepicker-field')) {
			this.input.classList.add('datepicker-field');
			this.class_added = true;
		}
		this.input.setAttribute('autocomplete', 'off');
		this.input.setAttribute('aria-expanded', 'false');

		//the picker
		this.picker = create_element('div', 'datepicker-picker');
		this.picker.setAttribute('role', 'dialog');

		//header: year / month navigation and the current month title
		const header = create_element('div', 'datepicker-header');
		const nav_prev_year = create_element('button', 'datepicker-nav', '\u00ab'); //«
		const nav_prev_month = create_element('button', 'datepicker-nav', '\u2039'); //‹
		const nav_next_month = create_element('button', 'datepicker-nav', '\u203a'); //›
		const nav_next_year = create_element('button', 'datepicker-nav', '\u00bb'); //»
		nav_prev_year.type = 'button';
		nav_prev_month.type = 'button';
		nav_next_month.type = 'button';
		nav_next_year.type = 'button';
		nav_prev_year.dataset.nav = 'prev_year';
		nav_prev_month.dataset.nav = 'prev_month';
		nav_next_month.dataset.nav = 'next_month';
		nav_next_year.dataset.nav = 'next_year';
		nav_prev_year.title = 'previous year';
		nav_prev_month.title = 'previous month';
		nav_next_month.title = 'next month';
		nav_next_year.title = 'next year';
		this.title = create_element('div', 'datepicker-title');
		//order: « ‹ title › »
		header.appendChild(nav_prev_year);
		header.appendChild(nav_prev_month);
		header.appendChild(this.title);
		header.appendChild(nav_next_month);
		header.appendChild(nav_next_year);
		this.picker.appendChild(header);

		//weekday header row
		this.weekdays = create_element('div', 'datepicker-weekdays');
		const names = weekday_names(this.options.locale, this.options.week_start);
		for (let i = 0; i < 7; i++) {
			this.weekdays.appendChild(create_element('span', null, names[i]));
		}
		this.picker.appendChild(this.weekdays);

		//day grid
		this.days = create_element('div', 'datepicker-days');
		this.picker.appendChild(this.days);

		//time section (datetime types only), hidden until the clock button shows it
		if (this.options.type !== 'date') {
			const time = create_element('div', 'datepicker-time');
			this.time_element = time;
			time.id = 'datepicker-time-' + (++instance_count);
			time.setAttribute('hidden', '');
			this.hour_select = this.build_time_select(time, 'hour', 'Hour');
			time.appendChild(create_element('span', 'datepicker-time-sep', ':'));
			this.minute_select = this.build_time_select(time, 'minute', 'Minute');
			if (this.options.type === 'datetime_sec') {
				time.appendChild(create_element('span', 'datepicker-time-sep', ':'));
				this.second_select = this.build_time_select(time, 'second', 'Second');
			}
			if (this.options.time_format !== '24h') {
				this.meridiem_button = create_element('button', 'datepicker-meridiem', 'AM');
				this.meridiem_button.type = 'button';
				time.appendChild(this.meridiem_button);
			}
			this.picker.appendChild(time);
		}

		//footer: the clock button toggles the time section; today / clear / close.
		//the buttons are icon-only; the labels are exposed as accessible names and
		//shown as tooltips on hover / focus
		const footer = create_element('div', 'datepicker-footer');
		if (this.time_element !== undefined) {
			this.time_toggle_button = this.build_footer_button(this.labels.time, 'fa-clock');
			this.time_toggle_button.setAttribute('aria-expanded', 'false');
			this.time_toggle_button.setAttribute('aria-controls', this.time_element.id);
			footer.appendChild(this.time_toggle_button);
		}
		this.today_button = this.build_footer_button(this.labels.today, 'fa-calendar-check');
		this.clear_button = this.build_footer_button(this.labels.clear, 'fa-trash');
		this.close_button = this.build_footer_button(this.labels.close, 'fa-xmark');
		footer.appendChild(this.today_button);
		footer.appendChild(this.clear_button);
		footer.appendChild(this.close_button);
		this.picker.appendChild(footer);

		//the picker is hidden until opened
		this.picker.style.display = 'none';
		document.body.appendChild(this.picker);

		//one delegated click handler for the whole picker
		this.picker.addEventListener('click', function (event) {
			const target = event.target.closest('button');
			if (target === null || target.disabled) { return; }
			event.preventDefault();
			if (target === self.meridiem_button) { self.toggle_meridiem(); }
			else if (target === self.time_toggle_button) { self.toggle_time(); }
			else if (target === self.today_button) { self.select_today(); }
			else if (target === self.clear_button) { self.clear(); }
			else if (target === self.close_button) { self.close(); }
			else if (target.dataset.nav) { self.navigate(target.dataset.nav); }
			else if (target.dataset.date) {
				const date = parse_date_only(target.dataset.date);
				if (date !== null) { self.select_day(date); }
			}
		});

		//render the initial state
		this.render_grid();
		this.render_time();
	};

	//build one hour / minute / second select list
	Datepicker.prototype.build_time_select = function (container, unit, label) {
		const select = create_element('select', 'datepicker-time-select');
		select.setAttribute('aria-label', label);
		//hours: 00-23 in the 24 hour format, 01-12 in the 12 hour format
		//minutes and seconds: 00-59
		let minimum = 0;
		let maximum = 59;
		if (unit === 'hour') {
			const is_hour_12h = this.options.time_format !== '24h';
			minimum = is_hour_12h ? 1 : 0;
			maximum = is_hour_12h ? 12 : 23;
		}
		for (let value = minimum; value <= maximum; value++) {
			const option = create_element('option', null, pad(value));
			option.value = pad(value);
			select.appendChild(option);
		}
		const self = this;
		select.addEventListener('change', function () { self.apply_time(); });
		container.appendChild(select);
		return select;
	};

	//build a footer button: an icon-only button whose label is the accessible
	//name and is shown as a tooltip when the button is hovered or focused
	Datepicker.prototype.build_footer_button = function (label, icon) {
		const button = create_element('button');
		button.type = 'button';
		button.setAttribute('aria-label', label);
		button.setAttribute('data-label', label);
		const symbol = create_element('i', 'fa-solid ' + icon);
		symbol.setAttribute('aria-hidden', 'true');
		button.appendChild(symbol);
		return button;
	};
	//render the day grid for the displayed month
	Datepicker.prototype.render_grid = function () {
		const options = this.options;
		const year = this.view.getFullYear();
		const month = this.view.getMonth();

		//the month title
		this.title.textContent = month_name(this.view, options.locale) + ' ' + year;

		//the grid starts on the week start before the first day of the month
		const first = new Date(year, month, 1);
		const offset = (first.getDay() - options.week_start + 7) % 7;
		const start = new Date(year, month, 1 - offset);
		const min = options.min_date ? parse_date_only(options.min_date) : null;
		const max = options.max_date ? parse_date_only(options.max_date) : null;
		const today = start_of_day(new Date());
		const selected = this.selected ? start_of_day(this.selected) : null;

		//rebuild the 42 day cells
		this.days.textContent = '';
		for (let i = 0; i < 42; i++) {
			const date = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
			const classes = ['datepicker-day'];
			if (date.getMonth() !== month) { classes.push('datepicker-day-other'); }
			if (date.getTime() === today.getTime()) { classes.push('datepicker-day-today'); }
			if (selected !== null && date.getTime() === selected.getTime()) { classes.push('datepicker-day-selected'); }
			const button = create_element('button', classes.join(' '), date.getDate());
			button.type = 'button';
			button.dataset.date = date_key(date);
			if ((min !== null && date < min) || (max !== null && date > max)) {
				button.disabled = true;
			}
			this.days.appendChild(button);
		}
	};

	//sync the time selects and the meridiem button with the current selection
	Datepicker.prototype.render_time = function () {
		if (this.options.type === 'date') { return; }
		const date = this.selected || new Date();
		let hour = date.getHours();
		if (this.options.time_format !== '24h') {
			this.meridiem_button.textContent = hour < 12 ? 'AM' : 'PM';
			hour = hour % 12 || 12;
		}
		this.hour_select.value = pad(hour);
		this.minute_select.value = pad(date.getMinutes());
		if (this.second_select !== undefined) { this.second_select.value = pad(date.getSeconds()); }
	};

	//open the picker, initialized from the current input value; an empty or
	//invalid input opens on the current date, which is written to the input.
	//a ranged field opens at its end of day instead of the current time
	Datepicker.prototype.open = function () {
		if (this.opened) { return; }
		const value = parse(this.input.value, this.options);
		if (value !== null) {
			this.selected = value;
		}
		else {
			const now = new Date();
			const range = this.range_time();
			this.selected = range !== null ? new Date(now.getFullYear(), now.getMonth(), now.getDate(), range.hour, range.minute, range.second) : now;
		}
		//opening is not a value change, so the default is written silently
		this.update_input();
		const base = this.selected;
		this.view = new Date(base.getFullYear(), base.getMonth(), 1);
		this.render_grid();
		this.render_time();
		this.picker.style.display = 'block';
		this.position();
		this.input.setAttribute('aria-expanded', 'true');
		this.opened = true;
		//close on an outside click and reposition while open
		const self = this;
		this.on_outside_mousedown = function (event) {
			if (!self.wrapper.contains(event.target) && !self.picker.contains(event.target)) {
				self.close();
			}
		};
		this.on_reposition = function () { self.position(); };
		document.addEventListener('mousedown', this.on_outside_mousedown, true);
		window.addEventListener('scroll', this.on_reposition, true);
		window.addEventListener('resize', this.on_reposition);
	};

	//close the picker
	Datepicker.prototype.close = function () {
		if (!this.opened) { return; }
		this.picker.style.display = 'none';
		this.input.setAttribute('aria-expanded', 'false');
		this.opened = false;
		document.removeEventListener('mousedown', this.on_outside_mousedown, true);
		window.removeEventListener('scroll', this.on_reposition, true);
		window.removeEventListener('resize', this.on_reposition);
	};

	//toggle the picker
	Datepicker.prototype.toggle = function () {
		if (this.opened) { this.close(); }
		else { this.open(); }
	};

	//show or hide the time section (the clock footer button)
	Datepicker.prototype.toggle_time = function () {
		const hidden = this.time_element.getAttribute('hidden') !== null;
		if (hidden) { this.time_element.removeAttribute('hidden'); }
		else { this.time_element.setAttribute('hidden', ''); }
		this.time_toggle_button.setAttribute('aria-expanded', hidden ? 'true' : 'false');
	};

	//position the picker under (or above, when there is no room) the input
	Datepicker.prototype.position = function () {
		const rect = this.input.getBoundingClientRect();
		const height = this.picker.offsetHeight;
		const width = this.picker.offsetWidth;
		//prefer below the input; flip above when there is not enough room and the input is low enough
		let top = rect.bottom + window.scrollY + 2;
		if (rect.bottom + height + 8 > window.innerHeight && rect.top > height) {
			top = rect.top + window.scrollY - height - 2;
		}
		let left = rect.left + window.scrollX;
		//keep the picker inside the viewport horizontally
		const max_left = window.scrollX + window.innerWidth - width - 8;
		if (left > max_left) { left = Math.max(window.scrollX + 8, max_left); }
		this.picker.style.top = top + 'px';
		this.picker.style.left = left + 'px';
	};
	//navigate the displayed month
	Datepicker.prototype.navigate = function (action) {
		let year = this.view.getFullYear();
		let month = this.view.getMonth();
		switch (action) {
			case 'prev_year': year--; break;
			case 'next_year': year++; break;
			case 'prev_month': month--; break;
			case 'next_month': month++; break;
		}
		this.view = new Date(year, month, 1);
		this.render_grid();
	};

	//the time of day a ranged field snaps to: 'start' = the start of the day,
	//'end' = the end of the day; null when the field has no range role
	Datepicker.prototype.range_time = function () {
		if (this.options.range === 'start') { return { hour: 0, minute: 0, second: 0 }; }
		if (this.options.range === 'end') { return { hour: 23, minute: 59, second: this.options.type === 'datetime_sec' ? 59 : 0 }; }
		return null;
	};

	//select a day; a ranged field snaps to its end of day ('start' / 'end'),
	//otherwise the selected time of day is kept when the picker has one
	Datepicker.prototype.select_day = function (date) {
		const range = this.range_time();
		const time = range !== null ? range : (this.selected ? { hour: this.selected.getHours(), minute: this.selected.getMinutes(), second: this.selected.getSeconds() } : { hour: 0, minute: 0, second: 0 });
		this.selected = new Date(date.getFullYear(), date.getMonth(), date.getDate(), time.hour, time.minute, time.second);
		this.view = new Date(date.getFullYear(), date.getMonth(), 1);
		this.update_input();
		this.render_grid();
		this.render_time();
		this.commit();
		//a date only picker closes on selection, the datetime pickers stay open
		if (this.options.type === 'date') { this.close(); }
	};

	//select today; a ranged field snaps to its end of day, otherwise the current
	//time is used when the picker has one
	Datepicker.prototype.select_today = function () {
		const now = new Date();
		const range = this.range_time();
		const time = range !== null ? range : { hour: now.getHours(), minute: now.getMinutes(), second: now.getSeconds() };
		this.selected = new Date(now.getFullYear(), now.getMonth(), now.getDate(), time.hour, time.minute, time.second);
		this.view = new Date(now.getFullYear(), now.getMonth(), 1);
		this.update_input();
		this.render_grid();
		this.render_time();
		this.commit();
		if (this.options.type === 'date') { this.close(); }
	};

	//clear the input
	Datepicker.prototype.clear = function () {
		this.selected = null;
		this.input.value = '';
		this.render_grid();
		this.render_time();
		this.commit();
		this.close();
	};

	//apply the typed time inputs to the selection
	Datepicker.prototype.apply_time = function () {
		const date = this.selected ? new Date(this.selected) : new Date();
		let hour = parseInt(this.hour_select.value, 10);
		let minute = parseInt(this.minute_select.value, 10);
		let second = this.second_select !== undefined ? parseInt(this.second_select.value, 10) : 0;
		if (isNaN(hour)) { hour = date.getHours(); }
		if (isNaN(minute)) { minute = date.getMinutes(); }
		if (isNaN(second)) { second = date.getSeconds(); }
		if (this.options.time_format !== '24h') {
			//the hour select holds a 12 hour value, combine it with the selected meridiem
			hour = ((hour - 1) % 12 + 12) % 12 + 1; //normalize to 1 through 12
			hour = (hour % 12) + (date.getHours() >= 12 ? 12 : 0);
		}
		else {
			hour = ((hour % 24) + 24) % 24;
		}
		minute = ((minute % 60) + 60) % 60;
		second = ((second % 60) + 60) % 60;
		this.selected = new Date(date.getFullYear(), date.getMonth(), date.getDate(), hour, minute, second);
		this.update_input();
		this.render_time();
		this.commit();
	};

	//toggle am / pm (12 hour time format only)
	Datepicker.prototype.toggle_meridiem = function () {
		const date = this.selected ? new Date(this.selected) : new Date();
		date.setHours(date.getHours() < 12 ? date.getHours() + 12 : date.getHours() - 12);
		this.selected = date;
		this.update_input();
		this.render_time();
		this.commit();
	};

	//write the selection to the input
	Datepicker.prototype.update_input = function () {
		this.input.value = this.selected !== null ? format(this.selected, this.options) : '';
	};

	//notify listeners that the value changed
	Datepicker.prototype.commit = function () {
		this.input.dispatchEvent(new Event('change', { bubbles: true }));
	};

	//remove the widget and restore the input
	Datepicker.prototype.destroy = function () {
		this.close();
		this.input.removeEventListener('click', this.on_click);
		this.input.removeEventListener('keydown', this.on_keydown);
		this.input.removeEventListener('blur', this.on_blur);
		if (this.picker !== null && this.picker.parentNode !== null) {
			this.picker.parentNode.removeChild(this.picker);
		}
		if (this.wrapper_created && this.input.parentNode === this.wrapper) {
			this.wrapper.parentNode.insertBefore(this.input, this.wrapper);
			this.wrapper.parentNode.removeChild(this.wrapper);
		}
		this.input.removeAttribute('aria-expanded');
		if (this.class_added) { this.input.classList.remove('datepicker-field'); }
	};
	/**
	 * Attach a datepicker to a text input.
	 *
	 * @param {HTMLInputElement} element the input to attach the picker to
	 * @param {object} options the widget options (see the header above)
	 *
	 * @returns {Datepicker|null} the instance, or null when the element is not an input
	 */
	const init = function (element, options) {
		if (element === null || element === undefined || element.tagName !== 'INPUT') { return null; }
		if (instances.has(element)) { return instances.get(element); }
		const instance = new Datepicker(element, options);
		instances.set(element, instance);
		return instance;
	};

	/**
	 * Detach a datepicker from a text input.
	 *
	 * @param {HTMLInputElement} element the input to detach the picker from
	 */
	const destroy = function (element) {
		if (element === null || element === undefined) { return; }
		const instance = instances.get(element);
		if (instance === undefined) { return; }
		instance.destroy();
		instances.delete(element);
	};

	//initialize every input marked with the "datepicker-field" class
	const auto_init = function () {
		const inputs = document.querySelectorAll('input.datepicker-field');
		for (let i = 0; i < inputs.length; i++) {
			let options = {};
			const data = inputs[i].getAttribute('data-datepicker');
			if (data !== null && data !== '') {
				try { options = JSON.parse(data); }
				catch (e) { options = {}; }
			}
			init(inputs[i], options);
		}
	};

	//inject the stylesheet and initialize the marked inputs
	inject_stylesheet();
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', auto_init);
	}
	else {
		auto_init();
	}

	//expose the api
	global.datepicker = {
		init: init,
		destroy: destroy,
		parse: parse,
		format: format
	};

})(window);