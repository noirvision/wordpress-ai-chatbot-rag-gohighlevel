/**
 * Chat window of Kestrel Assistant. No libraries.
 *
 * Loaded by the small loader next to the chat button: after the first click on
 * the button, or when the browser is idle. Every text that comes from the visitor
 * or from the server is put on the page as text, never as HTML.
 *
 * For a reply that hands the visitor over to the office, the window shows the
 * request form (assets/form.js, loaded when it is first needed): at once under
 * "lead" and "urgent", behind a button under "no_answer" and under the texts that
 * ask for the visitor's details because the chat could not answer.
 *
 * On a phone (small screen, touch) the window takes the whole visible screen, and
 * the part above the keyboard while the keyboard is open; the page behind it does
 * not scroll. The script never puts the focus into a text field there, because that
 * opens the keyboard: the focus goes to the window itself.
 */
(function () {
	'use strict';

	var root = document.getElementById('kestrel-assistant');
	if (!root || window.KestrelAssistant) {
		return;
	}

	var rest = root.getAttribute('data-rest') || '/wp-json/kestrel-assistant/v1/';
	var maxLength = parseInt(root.getAttribute('data-max-length'), 10) || 500;
	var formScript = root.getAttribute('data-form-script');
	var contactPage = root.getAttribute('data-contact');
	var offerLabel = 'Leave your details';
	try {
		offerLabel = JSON.parse(root.getAttribute('data-form') || '{}').labels.offer || offerLabel;
	} catch (e) {
		// The default label stays.
	}
	var texts = {};
	try {
		texts = JSON.parse(root.getAttribute('data-texts') || '{}') || {};
	} catch (e) {
		texts = {};
	}

	var launcher = root.querySelector('.kestrel-assistant__launcher');
	var panel = null;
	var log = null;
	var input = null;
	var sendButton = null;
	var status = null;
	var typing = null;

	var dialog = null;      // Signed identifier of the conversation.
	var dialogRequest = null;
	var waiting = false;

	var leadBox = null;     // The request form in the conversation, while it is open.
	var leadForm = null;
	var formRequest = null; // Loading of the form script.

	// A narrow screen with touch, or a phone turned on its side.
	var phone = window.matchMedia('(max-width: 600px) and (pointer: coarse), (max-height: 500px) and (pointer: coarse)');
	var viewport = window.visualViewport || null;
	var full = false;       // The window takes the whole screen now.
	var pageTop = 0;        // Where the page was when the window took the screen.
	var pageStyle = null;   // Inline styles of <body> before that.
	var behind = [];        // The parts of the page made inert under the window.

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

	/* A link is shown only when it points to a page of this site. */
	function sitePath(url) {
		return typeof url === 'string' && /^\/(?!\/)/.test(url) ? url : null;
	}

	/* Focus without moving the page. */
	function focusOn(node) {
		node.focus({ preventScroll: true });
	}

	/* Where the focus goes after opening and after a reply: the question field, on a phone the window. */
	function focusChat() {
		focusOn(full ? panel : input);
	}

	/* ---------- the whole screen of a phone ---------- */

	/* Puts the window into the visible part of the screen: iOS lays the keyboard over the page and moves the page under it. */
	function fitScreen() {
		if (!full || (viewport && viewport.scale > 1.01)) {
			return; // Not while the visitor has zoomed in.
		}
		var before = log.clientHeight;
		panel.style.top = (viewport ? Math.max(0, viewport.offsetTop) : 0) + 'px';
		panel.style.height = (viewport ? viewport.height : window.innerHeight) + 'px';
		var lost = before - log.clientHeight;
		var field = document.activeElement;
		if (lost <= 0) {
			return;
		}
		if (leadBox && leadBox.contains(field)) {
			// The keyboard took a part of the conversation: keep the field that is being filled in view.
			var view = log.getBoundingClientRect();
			var place = field.getBoundingClientRect();
			if (place.bottom > view.bottom - 16) {
				log.scrollTop += place.bottom - view.bottom + 16;
			} else if (place.top < view.top + 32) {
				log.scrollTop -= view.top + 32 - place.top;
			}
		} else if (field === input) {
			log.scrollTop += lost; // The last lines stay above the field.
		}
	}

	function enterFull() {
		var body = document.body;
		full = true;
		pageTop = window.pageYOffset;
		pageStyle = { position: body.style.position, top: body.style.top, left: body.style.left, right: body.style.right, width: body.style.width };
		// overflow: hidden is not enough: iOS still scrolls such a page to show a focused field.
		body.style.position = 'fixed';
		body.style.top = -pageTop + 'px';
		body.style.left = '0';
		body.style.right = '0';
		body.style.width = '100%';
		root.classList.add('kestrel-assistant--full');
		panel.setAttribute('aria-modal', 'true');
		// The page is covered: neither Tab nor a screen reader should get into it.
		Array.prototype.forEach.call(body.children, function (node) {
			if (node !== root && !node.inert && node.tagName !== 'SCRIPT' && node.tagName !== 'STYLE') {
				node.inert = true;
				behind.push(node);
			}
		});
		fitScreen();
	}

	function leaveFull() {
		var body = document.body;
		full = false;
		behind.forEach(function (node) { node.inert = false; });
		behind = [];
		panel.removeAttribute('aria-modal');
		panel.style.top = '';
		panel.style.height = '';
		root.classList.remove('kestrel-assistant--full');
		Object.keys(pageStyle).forEach(function (name) { body.style[name] = pageStyle[name]; });
		window.scrollTo({ top: pageTop, left: 0, behavior: 'instant' });
	}

	/* The phone was turned, or the browser window was resized, while the chat is open. */
	function onScreenChange() {
		if (!panel || panel.hidden || phone.matches === full) {
			return;
		}
		if (phone.matches) {
			enterFull();
		} else {
			leaveFull();
		}
	}

	/* On a phone the reply starts in view, under the question it answers. */
	function showExchange(reply) {
		var questions = log.querySelectorAll('.kestrel-assistant__message--visitor');
		var question = questions[questions.length - 1];
		if (!question) {
			return;
		}
		var top = question.offsetTop - log.offsetTop - 8;
		// A long question gives up its first lines, so that the reply still gets a third of the height.
		var least = reply.offsetTop - log.offsetTop - log.clientHeight * 2 / 3;
		log.scrollTop = Math.max(0, top, least);
	}

	function scrollDown() {
		log.scrollTop = log.scrollHeight;
	}

	function addMessage(who, text, links) {
		var box = make('div', 'kestrel-assistant__message kestrel-assistant__message--' + who);
		box.appendChild(make('span', 'kestrel-assistant__sr', who === 'visitor' ? 'You: ' : 'Nora: '));
		box.appendChild(make('p', 'kestrel-assistant__text', text));
		if (links && links.length) {
			var list = make('ul', 'kestrel-assistant__links');
			links.forEach(function (link) {
				var item = make('li');
				var a = make('a', '', link.title);
				a.href = link.url;
				item.appendChild(a);
				list.appendChild(item);
			});
			box.appendChild(list);
		}
		log.appendChild(box);
		scrollDown();
		return box;
	}

	/* ---------- the request form ---------- */

	function loadFormScript() {
		if (window.KestrelAssistantForm) {
			return Promise.resolve();
		}
		if (!formRequest) {
			formRequest = new Promise(function (resolve, reject) {
				if (!formScript) {
					reject(new Error('form'));
					return;
				}
				var s = document.createElement('script');
				s.src = formScript;
				s.async = true;
				s.onload = function () {
					if (window.KestrelAssistantForm) { resolve(); } else { reject(new Error('form')); }
				};
				s.onerror = function () { reject(new Error('form')); };
				document.head.appendChild(s);
			}).catch(function (error) {
				formRequest = null;
				throw error;
			});
		}
		return formRequest;
	}

	/* Brings a message, or the form, to the top of the visible part of the conversation. */
	function scrollTo(box) {
		log.scrollTop = Math.max(0, box.offsetTop - log.offsetTop - 8);
	}

	/**
	 * Shows the request form under the message, or goes to the one that is already open.
	 * urgent: the "urgent" box is ticked. toForm: the focus moves into the form.
	 */
	function openForm(messageBox, urgent, toForm) {
		if (leadBox) {
			if (urgent && leadForm) {
				leadForm.setUrgent(true);
			}
			if (toForm || !full) {
				scrollTo(toForm ? leadBox : messageBox);
			} else {
				showExchange(messageBox);
			}
			if (toForm && leadForm) {
				leadForm.focus();
			}
			return;
		}
		var box = make('div', 'kestrel-assistant__lead kestrel-assistant-form');
		leadBox = box;
		log.appendChild(box);
		loadFormScript().then(function () {
			if (leadBox !== box) {
				return;
			}
			leadForm = window.KestrelAssistantForm.mount(box, {
				urgent: urgent,
				dialog: function () { return dialog; },
				onDone: function (text) {
					if (box.parentNode) {
						box.parentNode.removeChild(box);
					}
					leadBox = null;
					leadForm = null;
					addMessage('assistant', text);
					focusChat();
				}
			});
			if (toForm || !full) {
				scrollTo(toForm ? box : messageBox);
			} else {
				showExchange(messageBox);
			}
			if (toForm) {
				leadForm.focus();
			}
		}).catch(function () {
			// The form could not be loaded: the contact page has the same form.
			if (box.parentNode) {
				box.parentNode.removeChild(box);
			}
			if (leadBox === box) {
				leadBox = null;
			}
			var page = sitePath(contactPage);
			if (page) {
				addMessage('assistant', texts.model_down, [{ url: page, title: 'Go to the contact page' }]);
			}
		});
	}

	/* The button that opens the form, under a reply that asks for the visitor's details. */
	function addOffer(messageBox) {
		var button = make('button', 'kestrel-assistant__offer', offerLabel);
		button.type = 'button';
		button.addEventListener('click', function () {
			if (button.parentNode) {
				button.parentNode.removeChild(button);
			}
			openForm(messageBox, false, true);
		});
		messageBox.appendChild(button);
		scrollDown();
	}

	function showTyping(on) {
		if (on && !typing) {
			typing = make('div', 'kestrel-assistant__typing');
			typing.setAttribute('aria-hidden', 'true');
			typing.appendChild(make('span'));
			typing.appendChild(make('span'));
			typing.appendChild(make('span'));
			log.appendChild(typing);
			status.textContent = 'Nora is typing';
			scrollDown();
		} else if (!on && typing) {
			log.removeChild(typing);
			typing = null;
			status.textContent = '';
		}
	}

	function setWaiting(on) {
		waiting = on;
		sendButton.disabled = on;
		showTyping(on);
	}

	function post(path, body) {
		return fetch(rest + path, {
			method: 'POST',
			// Not 'omit': on a site closed by a web-server password the browser attaches that
			// password only to requests that carry credentials, and without it the request
			// gets 401. The chat itself sets and needs no cookie; a WordPress login cookie that
			// comes along is ignored by the REST API, because no nonce is sent with it.
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(body || {})
		});
	}

	/* The identifier of the conversation: asked for once, when the chat opens. */
	function getDialog(fresh) {
		if (fresh) {
			dialog = null;
			dialogRequest = null;
		}
		if (dialog) {
			return Promise.resolve(dialog);
		}
		if (!dialogRequest) {
			dialogRequest = post('dialog').then(function (response) {
				if (!response.ok) {
					var refused = new Error('dialog ' + response.status);
					refused.status = response.status;
					throw refused;
				}
				return response.json();
			}).then(function (data) {
				if (!data || typeof data.dialog !== 'string') {
					throw new Error('dialog');
				}
				dialog = data.dialog;
				return dialog;
			}).catch(function (error) {
				dialogRequest = null;
				throw error;
			});
		}
		return dialogRequest;
	}

	/* The web server refused the request: too many of them at once. */
	function busyReply() {
		return { type: 'busy', text: texts.busy, links: [], form: 'offer' };
	}

	function ask(message, retried) {
		return getDialog(false).then(function (id) {
			return post('chat', { dialog: id, message: message });
		}).then(function (response) {
			if (response.status === 403 && !retried) {
				// The identifier may have expired while the page stayed open: take a new one once.
				return response.json().catch(function () { return {}; }).then(function (data) {
					if (data && data.code === 'kestrel_assistant_bad_dialog') {
						return getDialog(true).then(function () { return ask(message, true); });
					}
					throw new Error('refused');
				});
			}
			if (response.status === 429) {
				return busyReply();
			}
			if (!response.ok) {
				throw new Error('chat ' + response.status);
			}
			return response.json();
		});
	}

	function showReply(reply) {
		var text = reply && typeof reply.text === 'string' && reply.text ? reply.text : texts.model_down;
		var links = [];
		(reply && Array.isArray(reply.links) ? reply.links : []).forEach(function (link) {
			var url = link && sitePath(link.url);
			if (url && typeof link.title === 'string' && link.title) {
				links.push({ url: url, title: link.title });
			}
		});
		var box = addMessage('assistant', text, links);
		if (reply && reply.form === 'open') {
			openForm(box, reply.urgent === true, false);
		} else if (reply && reply.form === 'offer') {
			addOffer(box);
		}
		if (full) {
			showExchange(box);
		}
	}

	function send() {
		var message = input.value.trim();
		if (!message || waiting) {
			return;
		}
		if (message.length > maxLength) {
			addMessage('assistant', texts.too_long);
			return;
		}
		input.value = '';
		addMessage('visitor', message);
		setWaiting(true);
		if (full) {
			focusOn(panel); // Closes the keyboard: the reply gets the whole screen.
		}
		ask(message, false).then(function (reply) {
			setWaiting(false);
			showReply(reply);
		}).catch(function (error) {
			setWaiting(false);
			if (error && error.status === 429) {
				showReply(busyReply()); // Refused before the question was sent: no identifier.
				return;
			}
			var box = addMessage('assistant', texts.model_down);
			addOffer(box);
			if (full) {
				showExchange(box);
			}
		}).then(function () {
			// On a phone the focus stays where it is: in the field it would open the keyboard over the reply.
			if (panel && !panel.hidden && !full) {
				focusOn(input);
			}
		});
	}

	function build() {
		panel = make('div', 'kestrel-assistant__panel');
		panel.id = 'kestrel-assistant-panel';
		panel.setAttribute('role', 'dialog');
		panel.setAttribute('aria-label', 'Chat with Nora, the virtual assistant');
		panel.tabIndex = -1;
		panel.hidden = true;

		var head = make('div', 'kestrel-assistant__head');
		head.appendChild(make('p', 'kestrel-assistant__title', 'Nora — virtual assistant'));
		var close = make('button', 'kestrel-assistant__close', 'Close');
		close.type = 'button';
		close.setAttribute('aria-label', 'Close chat');
		close.addEventListener('click', closePanel);
		head.appendChild(close);
		panel.appendChild(head);

		log = make('div', 'kestrel-assistant__log');
		log.setAttribute('role', 'log');
		log.setAttribute('aria-live', 'polite');
		log.setAttribute('aria-label', 'Conversation');
		log.tabIndex = 0;
		panel.appendChild(log);

		status = make('p', 'kestrel-assistant__sr');
		status.setAttribute('role', 'status');
		panel.appendChild(status);

		var form = make('form', 'kestrel-assistant__form');
		var label = make('label', 'kestrel-assistant__sr', 'Your question');
		label.htmlFor = 'kestrel-assistant-input';
		input = make('textarea', 'kestrel-assistant__input');
		input.id = 'kestrel-assistant-input';
		input.rows = 2;
		input.maxLength = maxLength;
		input.placeholder = 'Type your question';
		input.setAttribute('enterkeyhint', 'send');
		sendButton = make('button', 'kestrel-assistant__send', 'Send');
		sendButton.type = 'submit';
		form.appendChild(label);
		form.appendChild(input);
		form.appendChild(sendButton);
		form.addEventListener('submit', function (event) {
			event.preventDefault();
			send();
		});
		input.addEventListener('keydown', function (event) {
			if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
				event.preventDefault();
				send();
			}
		});
		panel.appendChild(form);

		panel.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				event.preventDefault();
				closePanel();
			}
		});

		root.insertBefore(panel, launcher);
		addMessage('assistant', texts.greeting);
	}

	function openPanel() {
		if (!panel) {
			build();
		}
		if (!panel.hidden) {
			focusChat();
			return;
		}
		panel.hidden = false;
		launcher.setAttribute('aria-expanded', 'true');
		if (phone.matches) {
			enterFull();
		}
		focusChat();
		scrollDown();
		// Asked for now, so the first question does not wait for it.
		getDialog(false).catch(function () {});
	}

	function closePanel() {
		if (!panel || panel.hidden) {
			return;
		}
		panel.hidden = true;
		launcher.setAttribute('aria-expanded', 'false');
		if (full) {
			leaveFull();
		}
		focusOn(launcher);
	}

	launcher.addEventListener('click', function () {
		if (panel && !panel.hidden) {
			closePanel();
		} else {
			openPanel();
		}
	});

	if (viewport) {
		viewport.addEventListener('resize', fitScreen);
		viewport.addEventListener('scroll', fitScreen);
	}
	window.addEventListener('resize', fitScreen);
	if (phone.addEventListener) {
		phone.addEventListener('change', onScreenChange);
	}

	window.KestrelAssistant = { open: openPanel, close: closePanel };
})();
