/**
 * Q.Users.Bridge LinkedIn Messaging adapter
 *
 * Platform: www.linkedin.com/messaging/
 * Compose: contenteditable div (role="textbox", aria-label="Write a message…")
 * Identity: contact name from header; thread ID from URL
 * Shadow DOM: No
 * Framework: Ember.js — uses .msg-s-* class names (stable component names)
 *
 * Key selectors:
 *   ul[aria-label="Conversation List"]    — sidebar
 *   div.msg-s-message-list                — message container
 *   div.msg-s-event-listitem              — message events
 *   div.msg-s-event__content p.t-14       — message text
 *   div[role="textbox"][aria-label^="Write a message"] — compose
 *   div.msg-title-bar                     — chat header with contact name
 *   time.white-space-nowrap               — timestamp
 */
'use strict';

Q.Users.Bridge.register({

	platform: 'linkedin',

	detect: function () {
		return window.location.hostname === 'www.linkedin.com'
			&& window.location.pathname.indexOf('/messaging') !== -1;
	},

	// ── DOM discovery ────────────────────────────────────────────────

	findCompose: function () {
		return document.querySelector(
			'div[role="textbox"][aria-label*="Write a message"]'
			+ ', div[role="textbox"][aria-label*="Write to"]'
		);
	},

	findMessageList: function () {
		return document.querySelector(
			'div.msg-s-message-list'
			+ ', div[id^="message-list-"]'
		);
	},

	findSidebar: function () {
		return document.querySelector(
			'ul[aria-label="Conversation List"]'
		);
	},

	// ── Message observation ──────────────────────────────────────────

	observeMessages: function (callback) {
		var list = this.findMessageList();
		if (!list) return null;

		var self = this;
		var observer = new MutationObserver(function (mutations) {
			mutations.forEach(function (m) {
				m.addedNodes.forEach(function (node) {
					if (node.nodeType !== 1) return;
					var events = [node];
					if (node.querySelectorAll) {
						events = events.concat(
							Array.from(node.querySelectorAll('div.msg-s-event-listitem'))
						);
					}
					events.forEach(function (ev) {
						var msg = self.parseMessage(ev);
						if (msg) callback(msg);
					});
				});
			});
		});

		observer.observe(list, { childList: true, subtree: true });
		return observer;
	},

	// ── Message parsing ──────────────────────────────────────────────

	parseMessage: function (node) {
		if (!node) return null;

		// Find the content element
		var content = node.querySelector
			? node.querySelector('div.msg-s-event__content')
			: null;
		if (content) {
			var textEl = content.querySelector('p.t-14');
			if (!textEl) return null;
			var text = textEl.textContent.trim();
			if (!text) return null;

			// Sender name
			var sender = 'unknown';
			var senderEl = node.querySelector('span.t-14');
			if (senderEl) sender = senderEl.textContent.trim();

			// Timestamp
			var time = null;
			var timeEl = node.querySelector('time.white-space-nowrap');
			if (timeEl) time = timeEl.textContent.trim();

			return { sender: sender, text: text, time: time, id: null, node: node };
		}

		// Also check the accessible text pattern:
		// "Message sent {date} by {Sender}: {Text}"
		var fullText = node.textContent || '';
		var srMatch = fullText.match(
			/Message sent .+ by ([^:]+): (.+)/
		);
		if (srMatch) {
			return {
				sender: srMatch[1].trim(),
				text: srMatch[2].trim(),
				time: null, id: null, node: node
			};
		}

		return null;
	},

	// ── Identity resolution ──────────────────────────────────────────

	resolveIdentity: function (node) {
		// 1. Contact name from the compose box aria-label
		var compose = this.findCompose();
		if (compose) {
			var label = compose.getAttribute('aria-label') || '';
			// "Write to {Name}" or "Write a message…"
			var writeMatch = label.match(/Write to (.+)/);
			if (writeMatch) {
				return { id: writeMatch[1].trim(), method: 'compose-label' };
			}
		}

		// 2. Chat header
		var header = document.querySelector('div.msg-title-bar');
		if (header) {
			var nameEl = header.querySelector('span.pr2, button.t-14 > span');
			if (nameEl) {
				return { id: nameEl.textContent.trim(), method: 'title-bar' };
			}
		}

		// 3. Thread URL contains a base64-encoded conversation ID
		var urlMatch = window.location.pathname.match(/\/thread\/([^/]+)/);
		if (urlMatch) {
			return { id: 'li-thread:' + urlMatch[1], method: 'thread-url' };
		}

		return { id: 'unknown', method: 'none' };
	},

	// ── Compose & send ───────────────────────────────────────────────

	typeAndSend: function (text) {
		var input = this.findCompose();
		if (!input) return false;

		input.focus();
		document.execCommand('selectAll', false, null);
		document.execCommand('insertText', false, text);
		input.dispatchEvent(new InputEvent('input', { bubbles: true }));

		// LinkedIn send: Enter key or find the send button
		setTimeout(function () {
			var sendBtn = document.querySelector(
				'button.msg-form__send-button'
				+ ', button[type="submit"]'
			);
			if (sendBtn && !sendBtn.disabled) {
				sendBtn.click();
			} else {
				// Fall back to Enter key
				input.dispatchEvent(new KeyboardEvent('keydown', {
					key: 'Enter', code: 'Enter', keyCode: 13, bubbles: true
				}));
			}
		}, 200);

		return true;
	}
});
