/* The shared form script (inc/helpers/forms/fields.php loads it). It sends any <form data-devbase-form>
 * to its action over AJAX and shows the answer devbase_form_submit() gives, so a form needs no script of
 * its own: everything it needs is markup.
 *
 * Checking before sending: the browser's own rules on each field (required, type="email", minlength,
 * pattern...), with surrounding spaces ignored for required fields. The message shown for a failing
 * field is its data-error attribute, else the browser's.
 *
 * Where errors go:
 *   [data-error-for="email"]  the message for the field named email (an element anywhere in the form)
 *   [data-form-message]       anything with no place of its own, and the server's general refusals
 * A failing field also gets aria-invalid="true" and the class in the form's data-invalid-class
 * (default "is-invalid").
 *
 * On success: the form is replaced by the content of its <template data-form-success>, with {key} in
 * its text filled from the server's reply data (devbase_form_submit()'s 'success'). No template: the
 * form is reset and the [data-form-message] shows the form's data-success text.
 * On failure with no message from the server: the form's data-failure text.
 *
 * Files: an input printed by devbase_form_file_input() (inc/helpers/forms/files.php). Each file is checked as it is
 * chosen; choosing again adds to the list. Large photos are made smaller here, so a phone's pictures upload quickly and
 * stay under the server's limit. What was chosen is listed after the input in <ul class="devbase-files">, one
 * <li class="devbase-files__item"> each: picture, name, size, Remove. The theme ships no style for it.
 *
 * Events, for a form with more to do: "devbase:form-success" and "devbase:form-error" on the form,
 * with the reply in event.detail. Cancelling devbase:form-success (preventDefault) keeps the form.
 *
 * The reCAPTCHA v3 script holds a submit until it has a token, then submits again, so this listens on
 * the form (it runs after that one, which listens on the document in the capture phase). A Turnstile
 * token works once, so the widget is reset after every reply.
 */
(function () {
	function each(list, fn) { Array.prototype.forEach.call(list, fn); }

	// "1.4 MB"
	function weigh(bytes) {
		return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
	}

	// A photo above `side` pixels (or `max` bytes) drawn again smaller. Anything else, or any failure: the file as it was.
	function shrink(file, side, max) {
		if (!side || !/^image\/(jpeg|png|webp)$/.test(file.type) || !window.createImageBitmap) { return Promise.resolve(file); }

		return createImageBitmap(file).then(function (picture) {
			var longest = Math.max(picture.width, picture.height);
			var target = Math.min(longest, side);

			if (longest <= side && file.size <= max) { return file; }

			function draw() {
				var canvas = document.createElement('canvas');
				var scale = target / longest;
				canvas.width = Math.max(1, Math.round(picture.width * scale));
				canvas.height = Math.max(1, Math.round(picture.height * scale));
				canvas.getContext('2d').drawImage(picture, 0, 0, canvas.width, canvas.height);

				return new Promise(function (done) { canvas.toBlob(done, file.type, 0.85); }).then(function (blob) {
					if (!blob || blob.type !== file.type) { return file; }
					if (blob.size > max && target > 600) { target = Math.round(target * 0.75); return draw(); }
					return blob.size < file.size || file.size > max ? new File([blob], file.name, { type: file.type, lastModified: file.lastModified }) : file;
				});
			}

			return draw();
		}).catch(function () { return file; });
	}

	// One file input. Returns a function giving a promise that settles when the files are ready to send.
	function files(form, input, say) {
		var name = input.name.replace(/\[\]$/, '');
		var words = JSON.parse(input.getAttribute('data-files-messages') || '{}');
		var most = parseInt(input.getAttribute('data-devbase-files'), 10) || 1;
		var max = parseInt(input.getAttribute('data-max-size'), 10) || Infinity;
		var total = parseInt(input.getAttribute('data-max-total'), 10) || Infinity;
		var side = parseInt(input.getAttribute('data-shrink'), 10) || 0;
		var accept = input.accept.toLowerCase().split(',');
		var ready = Promise.resolve();
		var chosen = [];
		var list = document.createElement('ul');
		var canEdit = true;

		try { new DataTransfer().items.add(new File(['x'], 'x')); } catch (e) { canEdit = false; } // an old browser: checked, not edited

		list.className = 'devbase-files';
		list.setAttribute('aria-live', 'polite');
		list.hidden = true;
		input.insertAdjacentElement('afterend', list);

		function write() {
			var box = new DataTransfer();
			chosen.forEach(function (file) { box.items.add(file); });
			input.files = box.files;
			input.removeAttribute('aria-invalid');
		}

		function show() {
			each(list.querySelectorAll('img'), function (img) { URL.revokeObjectURL(img.src); });
			list.textContent = '';
			list.hidden = !chosen.length;

			chosen.forEach(function (file, i) {
				var item = document.createElement('li');
				var label = document.createElement('span');
				item.className = 'devbase-files__item';

				if (/^image\//.test(file.type)) {
					var img = document.createElement('img');
					img.className = 'devbase-files__image';
					img.alt = '';
					img.src = URL.createObjectURL(file);
					item.appendChild(img);
				}

				label.className = 'devbase-files__name';
				label.textContent = file.name + ' (' + weigh(file.size) + ')';
				item.appendChild(label);

				if (canEdit) {
					var remove = document.createElement('button');
					remove.type = 'button';
					remove.className = 'devbase-files__remove';
					remove.textContent = words.remove || 'Remove';
					remove.setAttribute('aria-label', remove.textContent + ' ' + file.name);
					remove.addEventListener('click', function () {
						chosen.splice(i, 1);
						write();
						say(name, '');
						show();
						input.focus();
					});
					item.appendChild(remove);
				}

				list.appendChild(item);
			});
		}

		function allowed(file) {
			var extension = '.' + file.name.split('.').pop().toLowerCase();
			return accept.indexOf(extension) > -1;
		}

		input.addEventListener('change', function () {
			var picked = Array.prototype.slice.call(input.files);
			var problem = '';

			if (!picked.length && canEdit && chosen.length) { write(); return; } // the picker was cancelled: some browsers empty the input

			// Set at once: a submit right after choosing waits for this.
			ready = ready.then(function () {
				return Promise.all(picked.map(function (file) { return allowed(file) && canEdit ? shrink(file, side, max) : file; }));
			}).then(function (made) {
				var next = canEdit && most > 1 ? chosen.slice() : [];
				var bad = false;

				made.forEach(function (file) {
					var known = next.some(function (f) { return f.name === file.name && f.size === file.size && f.lastModified === file.lastModified; });
					var why = !allowed(file) ? 'type' : (file.size > max ? 'size' : (known ? '' : (next.length >= most ? 'many' : (next.reduce(function (sum, f) { return sum + f.size; }, file.size) > total ? 'total' : 'ok'))));

					if (why === 'ok') { next.push(file); return; }
					if (why) { problem = problem || (words[why] || '').replace('{file}', file.name); bad = true; }
				});

				if (!canEdit && bad) { input.value = ''; next = []; }

				chosen = next;
				if (canEdit) { write(); }
				say(name, problem);
				show();
			});
		});

		form.addEventListener('reset', function () { chosen = []; show(); });

		return function () { return ready; };
	}

	function setup(form) {
		var invalidClass = form.getAttribute('data-invalid-class') || 'is-invalid';
		var general = form.querySelector('[data-form-message]');
		var button = form.querySelector('[type=submit]');

		function clear() {
			each(form.querySelectorAll('[aria-invalid]'), function (el) {
				el.removeAttribute('aria-invalid');
				el.classList.remove(invalidClass);
			});
			each(form.querySelectorAll('[data-error-for]'), function (el) { el.textContent = ''; });
			if (general) { general.textContent = ''; general.hidden = true; }
		}

		function say(text) {
			if (!general) { return; }
			general.textContent = text || '';
			general.hidden = !text;
		}

		// Shows an error for a field (or the general one); returns the field to focus.
		function fail(name, text) {
			name = name ? String(name).replace(/\[\]$/, '') : name; // a file input is named photos[]
			var field = name ? form.querySelector('[name="' + name + '"], [name="' + name + '[]"]') : null;
			var place = name ? form.querySelector('[data-error-for="' + name + '"]') : null;

			if (field) {
				field.setAttribute('aria-invalid', 'true');
				field.classList.add(invalidClass);
			}

			if (place) { place.textContent = text; } else { say(text); }

			return field;
		}

		function check() {
			var first = null;

			each(form.elements, function (field) {
				if (!field.name || field.disabled || field.type === 'hidden' || !field.willValidate) { return; }

				var blank = field.required && typeof field.value === 'string' && field.value.trim() === '' && field.type !== 'checkbox';

				if (blank || !field.checkValidity()) {
					var el = fail(field.name, field.getAttribute('data-error') || field.validationMessage);
					first = first || el;
				}
			});

			return first;
		}

		function fill(node, data) {
			if (node.nodeType === 3) {
				node.textContent = node.textContent.replace(/\{(\w+)\}/g, function (all, key) {
					return data && data[key] != null ? String(data[key]) : '';
				});
				return;
			}
			each(node.childNodes, function (child) { fill(child, data); });
		}

		function resetCaptcha() {
			var widget = form.querySelector('.cf-turnstile');
			if (widget && window.turnstile) { try { window.turnstile.reset(widget); } catch (e) { /* not rendered yet */ } }
		}

		function emit(type, detail) {
			var event = new CustomEvent(type, { bubbles: true, cancelable: true, detail: detail });
			return form.dispatchEvent(event);
		}

		function succeed(data) {
			if (!emit('devbase:form-success', data)) { return; }

			var template = form.querySelector('template[data-form-success]');

			if (template) {
				var box = document.createElement('div');
				box.className = template.getAttribute('data-class') || '';
				box.setAttribute('role', 'status');
				box.appendChild(template.content.cloneNode(true));
				fill(box, data);
				form.replaceWith(box);
				return;
			}

			form.reset();
			say(form.getAttribute('data-success') || '');
		}

		function refuse(data) {
			emit('devbase:form-error', data);

			var errors = data && data.errors ? data.errors : (data && data.message ? [{ field: data.field, message: data.message }] : []);
			var first = null;

			if (!errors.length) { errors = [{ field: null, message: form.getAttribute('data-failure') || '' }]; }

			errors.forEach(function (e) {
				var el = fail(e.field, e.message || form.getAttribute('data-failure') || '');
				first = first || el;
			});

			if (first) { first.focus(); }
		}

		// The nonce printed in the page may be days old when a page cache served it: ask for a fresh
		// one first. If that fails, the printed one is sent as before.
		function freshNonce() {
			var field = form.querySelector('input[data-devbase-nonce]');
			if (!field || !window.fetch) { return Promise.resolve(); }

			var url = field.getAttribute('data-nonce-url') + '?action=devbase_form_nonce&form=' + encodeURIComponent(field.getAttribute('data-devbase-nonce'));

			return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
				.then(function (r) { return r.json(); })
				.then(function (res) { if (res && res.success && res.data && res.data.nonce) { field.value = res.data.nonce; } })
				.catch(function () { /* keep the printed nonce */ });
		}

		var waits = [];

		each(form.querySelectorAll('input[type=file][data-devbase-files]'), function (input) {
			waits.push(files(form, input, function (name, text) {
				var place = form.querySelector('[data-error-for="' + name + '"]');
				if (place) { place.textContent = text; } else { say(text); }
			}));
		});

		var sending = false;

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (sending) { return; }

			// Photos still being made smaller: the submit goes on when they are done.
			if (waits.length) {
				sending = true;
				Promise.all(waits.map(function (wait) { return wait(); })).then(function () { sending = false; send(); });
				return;
			}

			send();
		});

		function send() {
			clear();

			var first = check();
			if (first) { first.focus(); return; }

			if (button) { button.disabled = true; }
			form.setAttribute('aria-busy', 'true');

			freshNonce()
				.then(function () {
					return fetch(form.getAttribute('action') || form.getAttribute('data-ajax'), { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
				})
				.then(function (r) { return r.json().catch(function () { return { success: false, data: {} }; }); })
				.then(function (res) {
					if (res.success) { succeed(res.data || {}); } else { refuse(res.data || {}); }
				}, function () { refuse({}); })
				.then(function () {
					if (button) { button.disabled = false; }
					form.removeAttribute('aria-busy');
					resetCaptcha();
				});
		}
	}

	each(document.querySelectorAll('form[data-devbase-form]'), setup);
}());
