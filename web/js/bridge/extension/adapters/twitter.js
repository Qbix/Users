/**
 * Q.Users.Bridge X/Twitter DM adapter
 *
 * Platform: x.com (DM pages)
 * Compose: textarea (not contenteditable!)
 * Identity: participant IDs from conversation item data-testid
 * Shadow DOM: YES — all DM UI is inside a shadow root
 *
 * Key selectors (all inside shadow DOM):
 *   [data-testid="dm-container"]           — root
 *   [data-testid="dm-inbox-panel"]         — sidebar
 *   [data-testid^="dm-conversation-item-"] — chat rows with participant IDs
 *   [data-testid="dm-message-list"]        — message container
 *   [data-dm-message-row]                  — message rows keyed by UUID
 *   [data-testid^="message-text-"]         — message text
 *   textarea[data-testid="dm-composer-textarea"] — compose box
 *   [data-testid="dm-conversation-username"] — @handle
 */
'use strict';

Q.Users.Bridge.register({

	platform: 'twitter',

	detect: function () {
		var host = window.location.hostname;
		return (host === 'x.com' || host === 'twitter.com')
			&& window.location.pathname.indexOf('/messages') !== -1;
	},

	// ── Shadow DOM piercing ──────────────────────────────────────────

	_shadowRoot: null,

	pierceShadow: function () {
		if (this._shadowRoot) return this._shadowRoot;

		// X Chat renders inside a shadow root on a div with data-xchat-root
		var hosts = document.querySelectorAll('[data-xchat-root], [data-xchat-app]');
		for (var i = 0; i < hosts.length; i++) {
			if (hosts[i].shadowRoot) {
				this._shadowRoot = hosts[i].shadowRoot;
				return this._shadowRoot;
			}
		}

		// Fallback: walk all elements looking for a shadow root containing dm-container
		var all = document.querySelectorAll('*');
		for (var j = 0; j < all.length; j++) {
			if (all[j].shadowRoot) {
				var dm = all[j].shadowRoot.querySelector('[data-testid="dm-container"]');
				if (dm) {
					this._shadowRoot = all[j].shadowRoot;
					return this._shadowRoot;
				}
			}
		}

		return null;
	},

	_query: function (selector) {
		var root = this.pierceShadow();
		return root ? root.querySelector(selector) : null;
	},

	_queryAll: function (selector) {
		var root = this.pierceShadow();
		return root ? root.querySelectorAll(selector) : [];
	},

	// ── DOM discovery ────────────────────────────────────────────────

	findCompose: function () {
		return this._query('textarea[data-testid="dm-composer-textarea"]');
	},

	findMessageList: function () {
		return this._query('[data-testid="dm-message-list"]');
	},

	findSidebar: function () {
		return this._query('[data-testid="dm-inbox-panel"]');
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
					var rows = [node];
					if (node.querySelectorAll) {
						rows = rows.concat(
							Array.from(node.querySelectorAll('[data-dm-message-row]'))
						);
					}
					rows.forEach(function (row) {
						var msg = self.parseMessage(row);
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

		// Find the message text element
		var textEl = null;
		if (node.getAttribute && node.getAttribute('data-dm-message-row')) {
			// This IS a message row — find text inside
			textEl = node.querySelector('[data-testid^="message-text-"]');
		} else if (node.getAttribute && node.getAttribute('data-testid')
			&& node.getAttribute('data-testid').indexOf('message-text-') === 0) {
			textEl = node;
		}

		if (!textEl) return null;
		var text = textEl.textContent.trim();
		if (!text) return null;

		// Get the message row for ID
		var row = textEl.closest('[data-dm-message-row]') || node;
		var msgId = row.getAttribute('data-dm-message-row') || null;

		// Sender: X DM messages show sender + time concatenated
		// The full text pattern is "{SenderName}{Time}{MessageText}"
		var sender = 'unknown';
		var fullText = row.textContent || '';
		// Try to split: everything before the time pattern is the sender
		var timeMatch = fullText.match(/(\d{1,2}:\d{2}\s*(?:AM|PM))/i);
		if (timeMatch) {
			sender = fullText.substring(0, fullText.indexOf(timeMatch[0])).trim();
		}

		return { sender: sender, text: text, time: null, id: msgId, node: row };
	},

	// ── Identity resolution ──────────────────────────────────────────

	resolveIdentity: function (node) {
		if (!node) return { id: 'unknown', method: 'none' };

		// 1. Username from the conversation header
		var username = this._query('[data-testid="dm-conversation-username"]');
		if (username) {
			var handle = username.textContent.trim();
			if (handle) return { id: handle, method: 'dm-username' };
		}

		// 2. Participant ID from conversation item selector
		// data-testid="dm-conversation-item-{yourId}:{theirId}"
		var selected = this._query(
			'[data-testid^="dm-conversation-item-"][data-selected="true"]'
		);
		if (selected) {
			var testid = selected.getAttribute('data-testid');
			var parts = testid.replace('dm-conversation-item-', '').split(':');
			if (parts.length >= 2) {
				return { id: 'x:' + parts[1], method: 'conversation-item' };
			}
		}

		return { id: 'unknown', method: 'none' };
	},

	// ── Compose & send ───────────────────────────────────────────────

	typeAndSend: function (text) {
		var textarea = this.findCompose();
		if (!textarea) return false;

		// X uses a real <textarea>, so we can set .value directly
		textarea.focus();

		// Set value and dispatch events to trigger React state update
		var nativeInputValueSetter = Object.getOwnPropertyDescriptor(
			HTMLTextAreaElement.prototype, 'value'
		).set;
		nativeInputValueSetter.call(textarea, text);
		textarea.dispatchEvent(new Event('input', { bubbles: true }));
		textarea.dispatchEvent(new Event('change', { bubbles: true }));

		// Find and click send — look inside shadow DOM
		setTimeout(function () {
			var root = this.pierceShadow();
			if (!root) return;
			// The send button is usually the last button in the compose area
			var buttons = root.querySelectorAll(
				'[data-testid="dm-composer-send-button"], button[aria-label="Send"]'
			);
			if (buttons.length) {
				buttons[buttons.length - 1].click();
			}
		}.bind(this), 200);

		return true;
	}
});
