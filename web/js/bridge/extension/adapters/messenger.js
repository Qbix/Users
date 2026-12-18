/**
 * Q.Users.Bridge Facebook Messenger adapter
 *
 * Platform: www.messenger.com, www.facebook.com/messages
 * Compose: contenteditable div (role="textbox", aria-label="Write to {Name}")
 * Identity: contact name from compose aria-label; thread ID from URL
 * Shadow DOM: No
 * Note: Class names are obfuscated (x78zum5, x1a2a7pz) — use ARIA selectors
 *
 * Key selectors:
 *   div[role="grid"]                              — conversation list
 *   div[role="main"]                              — active chat area
 *   div[role="textbox"][aria-label^="Write to"]   — compose box (name in label!)
 *   div[role="alert"]                             — status alerts
 *   div[role="region"][aria-label="Thread composer"] — compose region
 *
 * Message text format (screen reader):
 *   "Message sent {date} by {Sender}: {Text}"
 */
'use strict';

Q.Users.Bridge.register({

	platform: 'messenger',

	detect: function () {
		var host = window.location.hostname;
		return host === 'www.messenger.com'
			|| (host === 'www.facebook.com'
				&& window.location.pathname.indexOf('/messages') !== -1);
	},

	// ── DOM discovery ────────────────────────────────────────────────

	findCompose: function () {
		return document.querySelector(
			'div[role="textbox"][aria-label*="Write to"]'
			+ ', div[role="textbox"][aria-label*="Message"]'
		);
	},

	findMessageList: function () {
		// The message area is inside div[role="main"]
		// Messages are direct children of a div.x78zum5 container
		var main = document.querySelector('div[role="main"]');
		if (!main) return null;

		// Find the scrollable message container inside main
		// It's the div that receives message mutations
		var scrollables = main.querySelectorAll('div');
		for (var i = 0; i < scrollables.length; i++) {
			var style = getComputedStyle(scrollables[i]);
			if ((style.overflowY === 'auto' || style.overflowY === 'scroll')
				&& scrollables[i].scrollHeight > scrollables[i].clientHeight + 50) {
				return scrollables[i];
			}
		}
		return main;
	},

	findSidebar: function () {
		return document.querySelector('div[role="grid"]');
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
					var msg = self.parseMessage(node);
					if (msg) callback(msg);
				});
			});
		});

		observer.observe(list, { childList: true, subtree: true });
		return observer;
	},

	// ── Message parsing ──────────────────────────────────────────────

	parseMessage: function (node) {
		if (!node || !node.textContent) return null;
		var fullText = node.textContent.trim();
		if (!fullText || fullText.length > 1000) return null;

		// Skip alert nodes
		if (node.getAttribute && node.getAttribute('role') === 'alert') return null;

		// Facebook bakes screen-reader text into every message:
		// "Message sent {date} by {Sender}: {Text}"
		// Also visible: "{Text}Enter, Message sent {date} by {Sender}: {Text}"
		var srMatch = fullText.match(
			/Message sent .+? by ([^:]+): (.+)/
		);
		if (srMatch) {
			var sender = srMatch[1].trim();
			var text = srMatch[2].trim();

			// The SR text is often duplicated — take just the message part
			// Also strip trailing "Enter, Message sent..." if present
			var enterIdx = text.indexOf('Enter, Message sent');
			if (enterIdx > 0) text = text.substring(0, enterIdx).trim();

			if (!text) return null;

			return { sender: sender, text: text, time: null, id: null, node: node };
		}

		// Fallback: check for short standalone text that could be a code
		if (fullText.length < 50
			&& !fullText.match(/Opening chat|Loading|Message sent|Draft:|Press enter/)) {
			// Could be a message bubble text
			return { sender: 'unknown', text: fullText, time: null, id: null, node: node };
		}

		return null;
	},

	// ── Identity resolution ──────────────────────────────────────────

	resolveIdentity: function (node) {
		// 1. Compose box aria-label contains the contact name
		var compose = this.findCompose();
		if (compose) {
			var label = compose.getAttribute('aria-label') || '';
			var writeMatch = label.match(/Write to (.+)/);
			if (writeMatch) {
				return { id: writeMatch[1].trim(), method: 'compose-label' };
			}
		}

		// 2. Thread URL for messenger.com: /t/{threadId}
		var urlMatch = window.location.pathname.match(/\/t\/(\d+)/);
		if (urlMatch) {
			return { id: 'fb:' + urlMatch[1], method: 'thread-url' };
		}

		// 3. "Conversation with {Name}" text in the page
		var main = document.querySelector('div[role="main"]');
		if (main) {
			var text = main.textContent || '';
			var convMatch = text.match(/Conversation with ([^\n]+)/);
			if (convMatch) {
				return { id: convMatch[1].trim(), method: 'conversation-title' };
			}
		}

		return { id: 'unknown', method: 'none' };
	},

	// ── Compose & send ───────────────────────────────────────────────

	typeAndSend: function (text) {
		var input = this.findCompose();
		if (!input) return false;

		input.focus();

		// Facebook uses a contenteditable with React — execCommand works
		document.execCommand('selectAll', false, null);
		document.execCommand('insertText', false, text);
		input.dispatchEvent(new InputEvent('input', { bubbles: true }));

		// Facebook sends on Enter
		setTimeout(function () {
			input.dispatchEvent(new KeyboardEvent('keydown', {
				key: 'Enter', code: 'Enter', keyCode: 13, bubbles: true
			}));
		}, 200);

		return true;
	}
});
