/*!
 * ui_helpers
 *
 * shared vanilla javascript helpers for FusionPBX pages. consolidates the
 * custom functions that were previously duplicated across individual pages
 * and provides small DOM utilities used across the interface.
 *
 * the functions called by name from inline attributes, the message::html()
 * output and the theme enter-key handler are exposed as bare globals; the
 * remaining api lives on the ui_helpers namespace object.
 *
 * message bar:
 *		display_message(msg, mood, delay) - queue and show a message bar entry
 *											(same contract as message::html();
 *											delay is in milliseconds)
 * contacts:
 *		display_attachment(id), toggle_custom(field), show_qr_code()
 * password forms:
 *		compare_passwords(), show_strength_meter(), submit_form()
 * settings editors:
 *		ui_helpers.setting_value_toggle(select_element, txt_id)
 *		ui_helpers.init_setting_form(name_id)
 * DOM utilities:
 *		ui_helpers.set_element_checked / set_elements_checked /
 *		set_display_all / toggle_class_all / set_draggable_all
 */
(function (global) {
	'use strict';

	//--- message bar ---
	//queue based, displays the messages one at a time using the standard
	//effect timings (fade in 250ms, fade out + collapse 500ms, fade back in 300ms)

	const message_state = {
		queue: [],
		running: false,
		timers: [],
		waiting_for_dom: false
	};

	const message_clear_timers = function () {
		for (let i = 0; i < message_state.timers.length; i++) {
			window.clearTimeout(message_state.timers[i]);
		}
		message_state.timers = [];
	};

	const message_clear_container = function () {
		const container = document.getElementById('message_container');
		if (!container) { return; }
		while (container.firstChild) {
			container.removeChild(container.firstChild);
		}
	};

	const message_reset_container = function () {
		const container = document.getElementById('message_container');
		if (!container) { return; }
		message_clear_container();
		//clear the animated styles immediately, then restore the natural state
		container.style.transition = 'none';
		container.style.opacity = '0';
		container.style.height = '0px';
		container.style.overflow = 'hidden';
		window.requestAnimationFrame(function () {
			container.style.transition = '';
			container.style.opacity = '';
			container.style.height = '';
			container.style.overflow = '';
		});
	};

	const message_dismiss = function () {
		message_state.queue = [];
		message_clear_timers();
		message_reset_container();
		message_state.running = false;
	};

	const message_show_next = function () {
		if (message_state.queue.length === 0) {
			message_state.running = false;
			return;
		}
		const container = document.getElementById('message_container');
		if (!container) {
			//the container is not parsed yet (the script ran in the document
			//head): keep the queue and process it once the dom is ready
			if (document.readyState === 'loading') {
				if (!message_state.waiting_for_dom) {
					message_state.waiting_for_dom = true;
					document.addEventListener('DOMContentLoaded', function () {
						message_state.waiting_for_dom = false;
						message_show_next();
					});
				}
			}
			else {
				//the dom is complete and the page has no message container:
				//the message cannot be shown, drop the queue
				message_state.queue = [];
				message_state.running = false;
			}
			return;
		}
		message_state.running = true;
		const item = message_state.queue.shift();
		const message_text = document.createElement('div');
		message_text.className = 'message_text message_mood_' + item.mood;
		message_text.innerHTML = item.msg;
		message_text.addEventListener('click', function () {
			message_dismiss();
		});
		container.appendChild(message_text);
		//fade the message in, then fade the container out after the delay
		message_text.style.opacity = '0';
		void message_text.offsetHeight;
		message_text.style.transition = 'opacity 250ms linear';
		message_text.style.opacity = '1';
		message_state.timers.push(window.setTimeout(function () {
			//fade the container out and collapse its height
			container.style.height = container.scrollHeight + 'px';
			container.style.overflow = 'hidden';
			void container.offsetHeight;
			container.style.transition = 'opacity 500ms linear, height 500ms linear';
			container.style.opacity = '0';
			container.style.height = '0px';
			message_state.timers.push(window.setTimeout(function () {
				//remove the message and fade the container back in
				message_clear_container();
				container.style.transition = 'opacity 300ms linear';
				container.style.opacity = '1';
				message_state.timers.push(window.setTimeout(function () {
					container.style.transition = '';
					container.style.opacity = '';
					container.style.height = '';
					container.style.overflow = '';
					//show the next queued message
					message_show_next();
				}, 320));
			}, 520));
		}, item.delay + 270));
	};

	const display_message = function (msg, mood, delay) {
		mood = mood !== undefined ? mood : 'default';
		delay = delay !== undefined ? delay : 3000;
		if (msg === '') {
			return;
		}
		delay = parseInt(delay, 10);
		if (isNaN(delay)) {
			delay = 0;
		}
		//queue the message, displayed one at a time
		message_state.queue.push({ msg: msg, mood: mood, delay: delay });
		if (!message_state.running) {
			message_show_next();
		}
	};

	//bind the message bar dismiss-on-hover once the container exists
	const message_bind_container = function () {
		const container = document.getElementById('message_container');
		if (container) {
			container.addEventListener('mouseenter', function () {
				message_dismiss();
			});
		}
	};

	//--- contacts ---

	//load an attachment into the attachment layer and fade it in
	//the endpoint and layer default to the contact attachment pair; callers
	//pass their own endpoint and layer id when the defaults do not apply
	const display_attachment = function (id, endpoint, layer_id) {
		const layer = document.getElementById(layer_id || 'contact_attachment_layer');
		if (!layer) { return; }
		fetch((endpoint || 'contact_attachment.php') + '?id=' + encodeURIComponent(id) + '&action=display', { cache: 'no-store' })
			.then(function (response) { return response.text(); })
			.then(function (html) {
				layer.innerHTML = html;
				ui_effects.fade_in(layer, 200);
			})
			.catch(function () { });
	};

	//toggle between a select field and its custom text input
	const toggle_custom = function (field) {
		const select = document.getElementById(field);
		const custom = document.getElementById(field + '_custom');
		if (!select || !custom) { return; }
		//toggle the display of the select and the custom input
		select.style.display = (window.getComputedStyle(select).display === 'none') ? '' : 'none';
		select.selectedIndex = 0;
		custom.value = '';
		custom.style.display = (window.getComputedStyle(custom).display === 'none') ? '' : 'none';
		if (window.getComputedStyle(custom).display !== 'none') { custom.focus(); } else { select.focus(); }
	};

	//move the generated qr code into the theme container and fade it in
	const show_qr_code = function () {
		const container = document.getElementById('qr_code_container');
		const target = document.getElementById('qr_code');
		const source = document.getElementById('qr_code_source');
		if (!container || !target || !source) { return; }
		target.innerHTML = source.innerHTML;
		ui_effects.fade_in(container, 400);
	};

	//--- password forms ---

	//highlight matching / mismatching passwords while a field is focused
	const compare_passwords = function () {
		const password = document.getElementById('password');
		const password_confirm = document.getElementById('password_confirm');
		if (!password || !password_confirm) { return; }
		if (password === document.activeElement || password_confirm === document.activeElement) {
			if (password.value != '' || password_confirm.value != '') {
				if (password.value != password_confirm.value) {
					password.classList.remove('formfld_highlight_good');
					password_confirm.classList.remove('formfld_highlight_good');
					password.classList.add('formfld_highlight_bad');
					password_confirm.classList.add('formfld_highlight_bad');
				}
				else {
					password.classList.remove('formfld_highlight_bad');
					password_confirm.classList.remove('formfld_highlight_bad');
					password.classList.add('formfld_highlight_good');
					password_confirm.classList.add('formfld_highlight_good');
				}
			}
		}
		else {
			password.classList.remove('formfld_highlight_bad');
			password_confirm.classList.remove('formfld_highlight_bad');
			password.classList.remove('formfld_highlight_good');
			password_confirm.classList.remove('formfld_highlight_good');
		}
	};

	//reveal the password strength meter
	const show_strength_meter = function () {
		ui_effects.slide_down('pwstrength_progress', 400);
	};

	//hide the password fields and submit form#frm (the enter-key handler in
	//the theme template calls this function by name)
	const submit_form = function () {
		//hide_password_fields is defined by the theme template
		if (typeof hide_password_fields === 'function') {
			hide_password_fields();
		}
		const form = document.getElementById('frm');
		if (form) { form.submit(); }
	};

	//--- settings editors ---

	//toggle the custom value text input when the last select option is chosen
	const setting_value_toggle = function (select_element, txt_id) {
		const txt = document.getElementById(txt_id);
		if (!txt || !select_element) { return; }
		if (select_element.selectedIndex == select_element.options.length - 1) {
			txt.value = '';
			ui_effects.fade_in(txt, 200);
			txt.focus();
		}
		else {
			ui_effects.fade_out(txt, 200, function () {
				txt.value = select_element.value;
			});
		}
	};

	//initialize a setting form: lowercase the .lowercase fields on blur and
	//show/hide the order row depending on the setting name
	const init_setting_form = function (name_id) {
		const lowercase_fields = document.querySelectorAll('.lowercase');
		for (let i = 0; i < lowercase_fields.length; i++) {
			lowercase_fields[i].addEventListener('blur', function () {
				this.value = this.value.toLowerCase();
			});
		}
		const name_field = document.getElementById(name_id);
		if (name_field) {
			name_field.addEventListener('keyup', function () {
				if (this.value.toLowerCase() == 'array') {
					ui_effects.slide_down('tr_order', 200);
				}
				else {
					ui_effects.slide_up('tr_order', 200);
				}
			});
		}
	};

	//--- DOM utilities ---

	//set the checked state of a single element by id
	const set_element_checked = function (id, value) {
		const element = document.getElementById(id);
		if (element) { element.checked = value; }
	};

	//set the checked state of all elements matching a selector
	const set_elements_checked = function (selector, value) {
		const elements = document.querySelectorAll(selector);
		for (let i = 0; i < elements.length; i++) { elements[i].checked = value; }
	};

	//set the display style of all elements matching a selector
	const set_display_all = function (selector, display) {
		const elements = document.querySelectorAll(selector);
		for (let i = 0; i < elements.length; i++) { elements[i].style.display = display; }
	};

	//add or remove a class on all elements matching a selector
	const toggle_class_all = function (selector, name, add) {
		const elements = document.querySelectorAll(selector);
		for (let i = 0; i < elements.length; i++) {
			elements[i].classList[add ? 'add' : 'remove'](name);
		}
	};

	//set the draggable attribute on all elements matching a selector
	const set_draggable_all = function (selector, value) {
		const elements = document.querySelectorAll(selector);
		for (let i = 0; i < elements.length; i++) {
			elements[i].setAttribute('draggable', value ? 'true' : 'false');
		}
	};

	//--- public api ---

	const ui_helpers = {
		display_message: display_message,
		display_attachment: display_attachment,
		toggle_custom: toggle_custom,
		show_qr_code: show_qr_code,
		compare_passwords: compare_passwords,
		show_strength_meter: show_strength_meter,
		submit_form: submit_form,
		setting_value_toggle: setting_value_toggle,
		init_setting_form: init_setting_form,
		set_element_checked: set_element_checked,
		set_elements_checked: set_elements_checked,
		set_display_all: set_display_all,
		toggle_class_all: toggle_class_all,
		set_draggable_all: set_draggable_all
	};

	global.ui_helpers = ui_helpers;

	//bare global aliases (the inline attributes, the message::html() output
	//and the theme enter-key handler call these functions by name)
	global.display_message = display_message;
	global.display_attachment = display_attachment;
	global.toggle_custom = toggle_custom;
	global.show_qr_code = show_qr_code;
	global.compare_passwords = compare_passwords;
	global.show_strength_meter = show_strength_meter;
	global.submit_form = submit_form;

	//--- boot (auto-bind the message bar dismiss-on-hover) ---

	const boot = function () {
		message_bind_container();
	};

	if (typeof document !== 'undefined') {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', boot);
		}
		else {
			boot();
		}
	}

})(typeof window !== 'undefined' ? window : globalThis);