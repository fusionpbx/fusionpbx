/*!
 * ui_effects
 *
 * vanilla javascript effects (fade and slide) used across FusionPBX pages.
 *
 * api:
 *		ui_effects.fade_in(element, duration, callback) - fade an element in
 *		ui_effects.fade_out(element, duration, callback) - fade an element out
 *		ui_effects.fade_toggle(element, duration, callback) - toggle an element's fade state
 *		ui_effects.slide_down(element, duration, callback) - slide an element down
 *		ui_effects.slide_up(element, duration, callback) - slide an element up
 *		ui_effects.slide_toggle(element, duration, callback) - toggle an element's slide state
 *		ui_effects.toggle(element, duration, callback) - toggle the opacity and the height together
 *		ui_effects.slide_down_all(selector, duration) - slide every matching element down
 *		ui_effects.slide_up_all(selector, duration) - slide every matching element up
 *		ui_effects.fade_in_all(selector, duration) - fade every matching element in
 *		ui_effects.fade_out_all(selector, duration, callback) - fade every matching element out
 *		ui_effects.query_all(selector) - the elements matching a selector
 *		ui_effects.show_element(element) - make an element visible (handles
 *			elements hidden by a stylesheet rule, not only by an inline style)
 *
 * element: an element or an element id (string)
 * duration: milliseconds (defaults: fade in 400, fade out 200, slide 400)
 * callback: runs after the effect completes (also for the no-op cases)
 *
 * notes:
 *	- elements are expected to be hidden with an inline "display: none" style;
 *	  clearing the inline display restores the stylesheet default
 *	- effects use timers instead of transitionend so the cleanup also runs
 *	  when a transition is skipped by the browser
 */
(function (global) {
	'use strict';

	//accept an element or an element id
	const get_element = function (element) {
		if (!element) { return null; }
		if (typeof element === 'string') { return document.getElementById(element); }
		return element;
	};

	//true when the element is currently hidden
	const is_hidden = function (element) {
		return window.getComputedStyle(element).display === 'none';
	};

	//make the element visible. elements hidden with an inline "display: none"
	//become visible by clearing the inline style; elements hidden by a
	//stylesheet rule keep their hidden computed value when cleared, so fall
	//back to an explicit visible value for those
	const show_element = function (element) {
		element.style.display = '';
		if (is_hidden(element)) { element.style.display = 'block'; }
	};

	//run the callback after the effect duration
	const after = function (duration, callback) {
		window.setTimeout(function () {
			if (typeof callback === 'function') { callback(); }
		}, duration + 20);
	};

	const fade_in = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		duration = (typeof duration === 'number') ? duration : 400;
		if (!is_hidden(element)) {
			//already visible: nothing to animate
			after(0, callback);
			return;
		}
		show_element(element);
		element.style.opacity = '0';
		//commit the starting state before enabling the transition
		void element.offsetHeight;
		element.style.transition = 'opacity ' + duration + 'ms linear';
		element.style.opacity = '1';
		after(duration, function () {
			element.style.transition = '';
			element.style.opacity = '';
			if (typeof callback === 'function') { callback(); }
		});
	};

	const fade_out = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		duration = (typeof duration === 'number') ? duration : 200;
		if (is_hidden(element)) {
			//already hidden: nothing to animate
			after(0, callback);
			return;
		}
		element.style.transition = 'opacity ' + duration + 'ms linear';
		element.style.opacity = '0';
		after(duration, function () {
			element.style.display = 'none';
			element.style.transition = '';
			element.style.opacity = '';
			if (typeof callback === 'function') { callback(); }
		});
	};

	const fade_toggle = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		if (is_hidden(element)) { fade_in(element, duration, callback); }
		else { fade_out(element, duration, callback); }
	};

	const slide_down = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		duration = (typeof duration === 'number') ? duration : 400;
		if (!is_hidden(element)) {
			//already visible: nothing to animate
			after(0, callback);
			return;
		}
		show_element(element);
		const target = element.scrollHeight;
		element.style.overflow = 'hidden';
		element.style.height = '0px';
		//commit the starting state before enabling the transition
		void element.offsetHeight;
		element.style.transition = 'height ' + duration + 'ms ease';
		element.style.height = target + 'px';
		after(duration, function () {
			element.style.transition = '';
			element.style.height = '';
			element.style.overflow = '';
			if (typeof callback === 'function') { callback(); }
		});
	};

	const slide_up = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		duration = (typeof duration === 'number') ? duration : 400;
		if (is_hidden(element)) {
			//already hidden: nothing to animate
			after(0, callback);
			return;
		}
		const start = element.scrollHeight;
		element.style.overflow = 'hidden';
		element.style.height = start + 'px';
		//commit the starting state before enabling the transition
		void element.offsetHeight;
		element.style.transition = 'height ' + duration + 'ms ease';
		element.style.height = '0px';
		after(duration, function () {
			element.style.display = 'none';
			element.style.transition = '';
			element.style.height = '';
			element.style.overflow = '';
			if (typeof callback === 'function') { callback(); }
		});
	};

	const slide_toggle = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		if (is_hidden(element)) { slide_down(element, duration, callback); }
		else { slide_up(element, duration, callback); }
	};

	//toggle the opacity and the height at the same time
	const toggle = function (element, duration, callback) {
		element = get_element(element);
		if (!element) { return; }
		duration = (typeof duration === 'number') ? duration : 400;
		if (is_hidden(element)) {
			//show: fade in and expand
			show_element(element);
			const target = element.scrollHeight;
			element.style.opacity = '0';
			element.style.height = '0px';
			element.style.overflow = 'hidden';
			void element.offsetHeight;
			element.style.transition = 'opacity ' + duration + 'ms linear, height ' + duration + 'ms ease';
			element.style.opacity = '1';
			element.style.height = target + 'px';
			after(duration, function () {
				element.style.transition = '';
				element.style.opacity = '';
				element.style.height = '';
				element.style.overflow = '';
				if (typeof callback === 'function') { callback(); }
			});
		}
		else {
			//hide: fade out and collapse
			element.style.height = element.scrollHeight + 'px';
			element.style.overflow = 'hidden';
			void element.offsetHeight;
			element.style.transition = 'opacity ' + duration + 'ms linear, height ' + duration + 'ms ease';
			element.style.opacity = '0';
			element.style.height = '0px';
			after(duration, function () {
				element.style.display = 'none';
				element.style.transition = '';
				element.style.opacity = '';
				element.style.height = '';
				element.style.overflow = '';
				if (typeof callback === 'function') { callback(); }
			});
		}
	};

	//apply an effect to every element matching a selector
	const query_all = function (selector) {
		return document.querySelectorAll(selector);
	};

	const slide_down_all = function (selector, duration) {
		const elements = query_all(selector);
		for (let i = 0; i < elements.length; i++) { slide_down(elements[i], duration); }
	};

	const slide_up_all = function (selector, duration) {
		const elements = query_all(selector);
		for (let i = 0; i < elements.length; i++) { slide_up(elements[i], duration); }
	};

	const fade_in_all = function (selector, duration) {
		const elements = query_all(selector);
		for (let i = 0; i < elements.length; i++) { fade_in(elements[i], duration); }
	};

	const fade_out_all = function (selector, duration, callback) {
		const elements = query_all(selector);
		for (let i = 0; i < elements.length; i++) { fade_out(elements[i], duration, callback); }
	};

	const ui_effects = {
		fade_in: fade_in,
		fade_out: fade_out,
		fade_toggle: fade_toggle,
		slide_down: slide_down,
		slide_up: slide_up,
		slide_toggle: slide_toggle,
		toggle: toggle,
		//selector variants (apply the effect to every matching element)
		query_all: query_all,
		slide_down_all: slide_down_all,
		slide_up_all: slide_up_all,
		fade_in_all: fade_in_all,
		fade_out_all: fade_out_all,
		//helpers (also used by the unit tests)
		get_element: get_element,
		is_hidden: is_hidden,
		show_element: show_element
	};

	global.ui_effects = ui_effects;

})(typeof window !== 'undefined' ? window : globalThis);