/**
 * Request form of Kestrel Assistant. No libraries.
 *
 * One form for two places: the Contact page (an element with the attribute
 * data-kestrel-form) and the chat window, which calls
 * KestrelAssistantForm.mount(). The labels come from the data-form attribute of
 * the chat button, so they are written in one place on the server.
 *
 * When a form is shown, the script asks the server for a signed token in a
 * request of its own. The key that guards against a double submission is made
 * here, in the browser, once per form. Every text from the server is put on the
 * page as text, never as HTML.
 */
(function () {
	'use strict';

	if (window.KestrelAssistantForm) {
		return;
	}

	var root = document.getElementById('kestrel-assistant');
	var rest = (root && root.getAttribute('data-rest')) || '/wp-json/kestrel-assistant/v1/';
	var config = {};
	try {
		config = JSON.parse((root && root.getAttribute('data-form')) || '{}') || {};
	} catch (e) {
		config = {};
	}
	var labels = config.labels || {};
	var messages = config.messages || {};
	var limits = config.limits || {};
	var topics = Array.isArray(config.topics) ? config.topics : [];
	// The server refuses a form sent sooner than this after the token was issued.
	var waitMs = ((parseInt(config.wait, 10) || 3) * 1000) + 300;
	var forms = 0;

	function make(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	function post(path, body) {
		return fetch(rest + path, {
			method: 'POST',
			// With the browser's credentials: on a site closed by a web-server password
			// a request without them gets 401. The form sets and needs no cookie.
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(body || {})
		});
	}

	/* An error that remembers the status of the reply. */
	function refusal(name, response) {
		var error = new Error(name + ' ' + response.status);
		error.status = response.status;
		return error;
	}

	/* The key of one form: a second submission with it creates no second request. */
	function newKey() {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
		var out = '';
		var bytes = new Uint8Array(16);
		if (window.crypto && window.crypto.getRandomValues) {
			window.crypto.getRandomValues(bytes);
		} else {
			for (var i = 0; i < bytes.length; i++) {
				bytes[i] = Math.floor(Math.random() * 256);
			}
		}
		for (var j = 0; j < bytes.length; j++) {
			out += ('0' + bytes[j].toString(16)).slice(-2);
		}
		return out;
	}

	function sitePath(url) {
		return typeof url === 'string' && /^\/(?!\/)/.test(url) ? url : null;
	}

	/**
	 * Builds a form inside the container.
	 *
	 * options.urgent   the "urgent" box is ticked from the start
	 * options.dialog   a function that returns the signed identifier of the chat conversation
	 * options.onDone   called with the confirmation text instead of showing it in the container
	 */
	function mount(container, options) {
		options = options || {};
		var prefix = 'kestrel-form-' + (++forms) + '-';
		var key = newKey();
		var token = null;
		var tokenAt = 0;
		var tokenRequest = null;
		var busy = false;
		var fields = {};

		var form = make('form', 'kestrel-assistant-form__form');
		form.noValidate = true;
		form.setAttribute('aria-label', labels.form || 'Request form');

		var alertBox = make('p', 'kestrel-assistant-form__alert');
		alertBox.setAttribute('role', 'alert');
		form.appendChild(alertBox);

		function addField(name, label, control, wide) {
			var box = make('div', 'kestrel-assistant-form__field kestrel-assistant-form__field--' + name + (wide ? ' kestrel-assistant-form__field--wide' : ''));
			var tag = make('label', 'kestrel-assistant-form__label', label);
			control.id = prefix + name;
			control.name = name;
			tag.htmlFor = control.id;
			var error = make('p', 'kestrel-assistant-form__error');
			error.id = prefix + name + '-error';
			error.hidden = true;
			control.setAttribute('aria-describedby', error.id);
			box.appendChild(tag);
			box.appendChild(control);
			box.appendChild(error);
			form.appendChild(box);
			fields[name] = { control: control, error: error, box: box };
			return control;
		}

		function addCheck(name, label, link) {
			var box = make('div', 'kestrel-assistant-form__check kestrel-assistant-form__check--' + name);
			var control = make('input');
			control.type = 'checkbox';
			control.id = prefix + name;
			control.name = name;
			var tag = make('label', '', label);
			tag.htmlFor = control.id;
			var error = make('p', 'kestrel-assistant-form__error');
			error.id = prefix + name + '-error';
			error.hidden = true;
			control.setAttribute('aria-describedby', error.id);
			box.appendChild(control);
			box.appendChild(tag);
			if (link) {
				box.appendChild(link);
			}
			box.appendChild(error);
			form.appendChild(box);
			fields[name] = { control: control, error: error, box: box };
			return control;
		}

		var nameInput = make('input');
		nameInput.type = 'text';
		nameInput.autocomplete = 'name';
		nameInput.maxLength = limits.name || 100;
		nameInput.required = true;
		addField('name', labels.name, nameInput, true);

		var phoneInput = make('input');
		phoneInput.type = 'tel';
		phoneInput.autocomplete = 'tel';
		phoneInput.maxLength = 30;
		phoneInput.required = true;
		addField('phone', labels.phone, phoneInput, false);

		var zipInput = make('input');
		zipInput.type = 'text';
		zipInput.inputMode = 'numeric';
		zipInput.autocomplete = 'postal-code';
		zipInput.maxLength = 10;
		zipInput.required = true;
		addField('zip', labels.zip, zipInput, false);

		var emailInput = make('input');
		emailInput.type = 'email';
		emailInput.autocomplete = 'email';
		emailInput.maxLength = limits.email || 190;
		addField('email', labels.email, emailInput, true);

		var topicSelect = make('select');
		topicSelect.required = true;
		var first = make('option', '', labels.choose);
		first.value = '';
		topicSelect.appendChild(first);
		topics.forEach(function (topic) {
			var option = make('option', '', topic);
			option.value = topic;
			topicSelect.appendChild(option);
		});
		addField('topic', labels.topic, topicSelect, true);

		var messageInput = make('textarea');
		messageInput.rows = 4;
		messageInput.maxLength = limits.message || 2000;
		messageInput.required = true;
		addField('message', labels.message, messageInput, true);

		// Hidden from people and from screen readers. A filled value means a program filled the form.
		var trap = make('div', 'kestrel-assistant-form__trap');
		trap.setAttribute('aria-hidden', 'true');
		var trapLabel = make('label', '', labels.trap);
		var trapInput = make('input');
		trapInput.type = 'text';
		trapInput.name = 'website';
		trapInput.id = prefix + 'website';
		trapInput.tabIndex = -1;
		trapInput.autocomplete = 'off';
		trapLabel.htmlFor = trapInput.id;
		trap.appendChild(trapLabel);
		trap.appendChild(trapInput);
		form.appendChild(trap);

		var urgentInput = addCheck('urgent', labels.urgent, null);
		urgentInput.checked = !!options.urgent;

		var privacy = sitePath(config.privacy);
		var privacyLink = null;
		if (privacy) {
			privacyLink = make('a', 'kestrel-assistant-form__privacy', labels.privacy);
			privacyLink.href = privacy;
		}
		var consentInput = addCheck('consent', labels.consent, privacyLink);
		consentInput.required = true;

		var button = make('button', 'kestrel-assistant-form__send', labels.send);
		button.type = 'submit';
		form.appendChild(button);

		/* ---------- errors ---------- */

		function clearErrors() {
			alertBox.textContent = '';
			Object.keys(fields).forEach(function (name) {
				fields[name].error.textContent = '';
				fields[name].error.hidden = true;
				fields[name].control.removeAttribute('aria-invalid');
				fields[name].box.classList.remove('is-invalid');
			});
		}

		/* Marks the fields, tells screen readers through the alert and moves the focus to the first field. */
		function showErrors(errors, summary) {
			var names = Object.keys(fields).filter(function (name) {
				return typeof errors[name] === 'string' && errors[name];
			});
			names.forEach(function (name) {
				fields[name].error.textContent = errors[name];
				fields[name].error.hidden = false;
				fields[name].control.setAttribute('aria-invalid', 'true');
				fields[name].box.classList.add('is-invalid');
			});
			if (summary) {
				alertBox.textContent = summary;
			} else if (names.length === 1) {
				alertBox.textContent = errors[names[0]];
			} else if (names.length > 1) {
				alertBox.textContent = messages.several;
			}
			if (names.length) {
				fields[names[0]].control.focus();
			}
		}

		/* The request was not taken. The text stands above the fields: on a small screen it has to be brought into view. */
		function showRefusal(text) {
			alertBox.textContent = text;
			button.focus({ preventScroll: true });
			alertBox.scrollIntoView({ block: 'nearest' });
		}

		function localErrors() {
			var errors = {};
			if (!nameInput.value.trim()) { errors.name = messages.required; }
			if (!phoneInput.value.trim()) { errors.phone = messages.phone; }
			if (!/^\s*\d{5}(-\d{4})?\s*$/.test(zipInput.value)) { errors.zip = messages.zip; }
			if (emailInput.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailInput.value.trim())) { errors.email = messages.email; }
			if (!topicSelect.value) { errors.topic = messages.topic; }
			if (!messageInput.value.trim()) { errors.message = messages.required; }
			if (!consentInput.checked) { errors.consent = messages.consent; }
			return errors;
		}

		/* ---------- token ---------- */

		function getToken(fresh) {
			if (fresh) {
				token = null;
				tokenRequest = null;
			}
			if (token) {
				return Promise.resolve(token);
			}
			if (!tokenRequest) {
				tokenRequest = post('form-token').then(function (response) {
					if (!response.ok) {
						throw refusal('token', response);
					}
					return response.json();
				}).then(function (data) {
					if (!data || typeof data.token !== 'string') {
						throw new Error('token');
					}
					token = data.token;
					tokenAt = Date.now();
					return token;
				}).catch(function (error) {
					tokenRequest = null;
					throw error;
				});
			}
			return tokenRequest;
		}

		function whenOldEnough() {
			var left = waitMs - (Date.now() - tokenAt);
			return left > 0 ? new Promise(function (resolve) { window.setTimeout(resolve, left); }) : Promise.resolve();
		}

		/* ---------- sending ---------- */

		function setBusy(on) {
			busy = on;
			button.disabled = on;
			button.textContent = on ? labels.sending : labels.send;
			form.setAttribute('aria-busy', on ? 'true' : 'false');
		}

		function payload() {
			return {
				token: token,
				key: key,
				name: nameInput.value,
				phone: phoneInput.value,
				zip: zipInput.value,
				email: emailInput.value,
				topic: topicSelect.value,
				message: messageInput.value,
				urgent: urgentInput.checked,
				consent: consentInput.checked,
				website: trapInput.value,
				dialog: typeof options.dialog === 'function' ? options.dialog() : null
			};
		}

		function send(retried) {
			return getToken(false).then(whenOldEnough).then(function () {
				return post('lead', payload());
			}).then(function (response) {
				if (response.status === 403 && !retried) {
					// The token expired while the page stayed open, or the form was sent too soon: take a new one once.
					return getToken(true).then(function () { return send(true); });
				}
				if (!response.ok) {
					throw refusal('lead', response);
				}
				return response.json();
			});
		}

		function done(text) {
			if (typeof options.onDone === 'function') {
				options.onDone(text);
				return;
			}
			var note = make('p', 'kestrel-assistant-form__done', text);
			note.setAttribute('role', 'status');
			note.tabIndex = -1;
			container.textContent = '';
			container.appendChild(note);
			note.focus();
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (busy) {
				return;
			}
			clearErrors();
			var errors = localErrors();
			if (Object.keys(errors).length) {
				showErrors(errors);
				return;
			}
			setBusy(true);
			send(false).then(function (data) {
				setBusy(false);
				if (data && data.status === 'ok' && typeof data.text === 'string') {
					done(data.text);
				} else if (data && data.status === 'out_of_zone' && typeof data.text === 'string') {
					showErrors({ zip: data.text });
				} else if (data && data.status === 'invalid' && data.errors && typeof data.errors === 'object') {
					showErrors(data.errors);
				} else if (data && data.status === 'limited' && typeof data.text === 'string') {
					showRefusal(data.text); // What was typed stays in the fields.
				} else {
					throw new Error('reply');
				}
			}).catch(function (error) {
				setBusy(false);
				showRefusal(error && error.status === 429 && messages.too_many ? messages.too_many : messages.failed);
			});
		});

		container.textContent = '';
		container.appendChild(form);
		// Asked for when the form is shown, so the visitor does not wait for it at the end.
		getToken(false).catch(function () {});

		return {
			element: form,
			focus: function () { nameInput.focus(); },
			setUrgent: function (on) { urgentInput.checked = !!on; }
		};
	}

	window.KestrelAssistantForm = { mount: mount, labels: labels };

	function mountAll() {
		var places = document.querySelectorAll('[data-kestrel-form]');
		Array.prototype.forEach.call(places, function (place) {
			if (!place.getAttribute('data-kestrel-form-ready')) {
				place.setAttribute('data-kestrel-form-ready', '1');
				mount(place, {});
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', mountAll);
	} else {
		mountAll();
	}
})();
