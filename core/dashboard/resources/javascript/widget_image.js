/*
	Dashboard widget images, used by core/dashboard/dashboard_widget_edit.php.

	An image is chosen with the file picker or dropped onto the preview. The browser scales a raster
	image down to the size that will be stored and re-encodes it so that the form posts something
	small, then shows an instant preview. The server validates and encodes whatever arrives again, so
	this code only improves the experience.

	Functions used by the page:
		widget_image_init(field_id, preview_id, status_id, file_id, options)
		widget_image_clear(field_id, preview_id, status_id)

	The labels shown to the user are set by the page in widget_image_labels.
*/

//size limits, keep these in step with core/dashboard/resources/classes/widget_image.php
var widget_image_limits = {
	max_upload_bytes: 2097152, //largest file accepted from disk (2 MB)
	max_svg_bytes: 204800,     //largest svg accepted (200 KB)
	icon: { width: 256, height: 256 },
	background: { width: 1920, height: 1200 }
};

//labels used by the status text, provided by the page
var widget_image_labels = {
	ready: 'Image ready',
	invalid: 'The file is not a valid image',
	too_large: 'The image is too large',
	error: 'The image could not be read',
	empty: 'No image'
};

//conversions that have not finished yet, the form waits for these before it submits
var widget_image_pending = 0;

function widget_image_label(key) {
	return (widget_image_labels && widget_image_labels[key]) ? widget_image_labels[key] : key;
}

//show a message in the status element, colored by its state
function widget_image_status(status_id, state) {
	var element = document.getElementById(status_id);

	if (!element) {
		return;
	}

	state = typeof state === 'string' ? state : '';

	element.className = 'widget_image_status' + (state && state !== 'ready' && state !== 'empty' ? ' ' + state : '');
	element.textContent = state === '' ? '' : widget_image_label(state);
}

//show an image in the preview element, an empty value clears it
function widget_image_preview(preview_id, value) {
	var element = document.getElementById(preview_id);

	if (!element) {
		return;
	}

	element.style.backgroundImage = value ? 'url("' + value + '")' : '';
}

//read an svg file as a data uri, the server removes anything that should not be there
function widget_image_read_svg(file, callback) {
	var reader = new FileReader();

	reader.onerror = function () {
		callback('error', '');
	};

	reader.onload = function (event) {
		var markup = String(event.target.result || '');

		if (markup.length > widget_image_limits.max_svg_bytes) {
			callback('too_large', '');
			return;
		}

		if (markup.indexOf('<svg') === -1) {
			callback('invalid', '');
			return;
		}

		callback(null, 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(markup))));
	};

	reader.readAsText(file);
}

//scale a raster file down to the stored size and return it as a data uri
function widget_image_read_raster(file, limits, callback) {
	var reader = new FileReader();

	reader.onerror = function () {
		callback('error', '');
	};

	reader.onload = function (event) {
		var image = new Image();

		image.onerror = function () {
			callback('invalid', '');
		};

		image.onload = function () {
			var width = image.naturalWidth || image.width;
			var height = image.naturalHeight || image.height;

			if (!width || !height) {
				callback('invalid', '');
				return;
			}

			//scale to fit the stored size, never scale up
			var scale = Math.min(1, limits.width / width, limits.height / height);
			var target_width = Math.max(1, Math.round(width * scale));
			var target_height = Math.max(1, Math.round(height * scale));

			//keep the format when the browser can produce it, otherwise use png
			var type = 'image/png';
			switch ((file.type || '').toLowerCase()) {
				case 'image/jpeg':
				case 'image/jpg':
					type = 'image/jpeg';
					break;
				case 'image/webp':
					type = 'image/webp';
					break;
			}

			var canvas = document.createElement('canvas');
			canvas.width = target_width;
			canvas.height = target_height;

			var context = canvas.getContext('2d');
			if (!context) {
				callback('error', '');
				return;
			}

			context.imageSmoothingEnabled = true;

			if (type === 'image/jpeg') {
				//jpeg has no transparency so it is flattened onto white
				context.fillStyle = '#ffffff';
				context.fillRect(0, 0, target_width, target_height);
			}

			context.drawImage(image, 0, 0, target_width, target_height);

			var value;
			try {
				value = canvas.toDataURL(type, 0.92);
			}
			catch (error) {
				callback('error', '');
				return;
			}

			if (!value || value.indexOf('data:image/') !== 0) {
				callback('error', '');
				return;
			}

			callback(null, value);
		};

		image.src = event.target.result;
	};

	reader.readAsDataURL(file);
}

//read a chosen file and store the result in the field
function widget_image_apply(field_id, preview_id, status_id, file, options) {
	var limits = (options && options.kind === 'background') ? widget_image_limits.background : widget_image_limits.icon;
	var type = (file && file.type ? file.type : '').toLowerCase();

	//nothing was chosen
	if (!file) {
		widget_image_status(status_id, 'empty');
		return;
	}

	//too large to accept from disk
	if (file.size > widget_image_limits.max_upload_bytes) {
		widget_image_status(status_id, 'too_large');
		return;
	}

	//clear the previous message
	widget_image_status(status_id, '');

	//called when a conversion finishes
	var done = function (state, value) {
		widget_image_pending--;

		var field = document.getElementById(field_id);

		if (state || !value || !field) {
			widget_image_status(status_id, state || 'invalid');
			return;
		}

		field.value = value;
		widget_image_preview(preview_id, value);
		widget_image_status(status_id, 'ready');
	};

	//the conversion is asynchronous, only count the work that actually starts
	if (type === 'image/svg+xml' || /\.svg$/i.test(file.name || '')) {
		widget_image_pending++;
		widget_image_read_svg(file, done);
		return;
	}

	if (type.indexOf('image/') !== 0) {
		widget_image_status(status_id, 'invalid');
		return;
	}

	widget_image_pending++;
	widget_image_read_raster(file, limits, done);
}

//return the first image of a drag and drop event
function widget_image_dropped_file(event) {
	var list = event.dataTransfer ? (event.dataTransfer.files || event.dataTransfer.items) : null;

	if (!list || !list.length) {
		return null;
	}

	for (var i = 0; i < list.length; i++) {
		var item = list[i];

		if (item instanceof File && item.type.indexOf('image/') === 0) {
			return item;
		}

		if (item.kind === 'file' && item.type.indexOf('image/') === 0 && typeof item.getAsFile === 'function') {
			return item.getAsFile();
		}
	}

	return null;
}

//connect an image field to its preview, status and file input
function widget_image_init(field_id, preview_id, status_id, file_id, options) {
	var field = document.getElementById(field_id);
	var file_input = document.getElementById(file_id);
	var preview = document.getElementById(preview_id);

	if (!field || !file_input || field.widget_image_ready === true) {
		return;
	}

	field.widget_image_ready = true;
	options = options || {};

	//show an image that is already stored
	if (field.value) {
		widget_image_preview(preview_id, field.value);
		widget_image_status(status_id, 'ready');
	}
	else {
		widget_image_status(status_id, 'empty');
	}

	//the file picker
	file_input.addEventListener('change', function () {
		if (!file_input.files || !file_input.files.length) {
			return;
		}

		widget_image_apply(field_id, preview_id, status_id, file_input.files[0], options);

		//allow the same file to be chosen again after a change of mind
		file_input.value = '';
	});

	//the preview opens the file picker, accepts a dropped image and shows the result
	if (preview) {
		preview.style.cursor = 'pointer';

		preview.addEventListener('click', function () {
			file_input.click();
		});

		preview.addEventListener('dragover', function (event) {
			event.preventDefault();
		});

		preview.addEventListener('drop', function (event) {
			event.preventDefault();
			widget_image_apply(field_id, preview_id, status_id, widget_image_dropped_file(event), options);
		});
	}

	//paste an image from the clipboard while the control is in use
	document.addEventListener('paste', function (event) {
		var target = document.activeElement;

		if (target !== document.body && target !== file_input && !(preview && preview.contains(target))) {
			return;
		}

		var items = event.clipboardData ? event.clipboardData.items : null;
		if (!items) {
			return;
		}

		for (var i = 0; i < items.length; i++) {
			if (items[i].kind === 'file' && items[i].type.indexOf('image/') === 0) {
				var file = typeof items[i].getAsFile === 'function' ? items[i].getAsFile() : null;

				if (file) {
					event.preventDefault();
					widget_image_apply(field_id, preview_id, status_id, file, options);
				}

				return;
			}
		}
	});
}

//remove the image from a field
function widget_image_clear(field_id, preview_id, status_id) {
	var field = document.getElementById(field_id);

	if (field) {
		field.value = '';
	}

	widget_image_preview(preview_id, '');
	widget_image_status(status_id, 'empty');
}

//wait for a conversion to finish before the form is submitted
document.addEventListener('submit', function (event) {
	if (widget_image_pending <= 0 || event.defaultPrevented || event.target.widget_image_released === true) {
		return;
	}

	event.preventDefault();
	event.target.widget_image_released = true;

	var check = function () {
		if (widget_image_pending > 0) {
			window.setTimeout(check, 50);
			return;
		}

		event.target.submit();
	};

	check();
}, true);


