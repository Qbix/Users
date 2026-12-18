/**
 * Q.Users.Bridge Telegram Web adapter
 *
 * Platform: web.telegram.org
 * Compose: contenteditable div (#editable-message-text, role="textbox", aria-label="Message")
 * Identity: data-peer-id attribute (numeric Telegram user/group IDs)
 * Shadow DOM: No
 * Note: Clean semantic class names — div.Chat, div.message-list-item, etc.
 *
 * Key selectors:
 *   div.chat-list                          — sidebar
 *   div.Chat                               — conversation rows in sidebar
 *   [data-peer-id]                         — numeric user/group IDs
 *   div.messages-container                 — message area
 *   div.message-date-group                 — groups messages by date
 *   div.message-list-item                  — individual messages (id="message-{num}")
 *   div#editable-message-text              — compose box (stable ID!)
 *   div.message-content                    — message content wrapper
 *   div#MiddleColumn                       — active chat pane
 *   div.chat-info-wrapper                  — header with name + member count
 */
'use strict';

Q.Users.Bridge.register({

	platform: 'telegram',

	detect: function () {
		return window.location.hostname === 'web.telegram.org';
	},

	// ── DOM discovery ────────────────────────────────────────────────

	findCompose: function () {
		return document.querySelector(
			'div#editable-message-text'
			+ ', div[role="textbox"][aria-label="Message"]'
		);
	},

	findMessageList: function () {
		return document.querySelector(
			'div.messages-container'
			+ ', div#MiddleColumn div.Transition_slide'
		);
	},

	findSidebar: function () {
		return document.querySelector('div.chat-list');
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
					var items = [node];
					if (node.querySelectorAll) {
						items = items.concat(
							Array.from(node.querySelectorAll('div.message-list-item'))
						);
					}
					items.forEach(function (item) {
						var msg = self.parseMessage(item);
						if (msg) callback(msg);
					});
				});
			});
		});

		observer.observe(list, { childList: true, subtree: true });
		return observer;
	},

	observeSidebar: function (callback) {
		var sidebar = this.findSidebar();
		if (!sidebar) return null;

		var self = this;
		var observer = new MutationObserver(function (mutations) {
			mutations.forEach(function (m) {
				m.addedNodes.forEach(function (node) {
					if (node.nodeType !== 1) return;
					if (node.classList && node.classList.contains('Chat')) {
						var preview = self._parseChatRow(node);
						if (preview) callback(preview);
					}
					if (node.querySelectorAll) {
						var chats = node.querySelectorAll('div.Chat');
						chats.forEach(function (chat) {
							var preview = self._parseChatRow(chat);
							if (preview) callback(preview);
						});
					}
				});
			});
		});

		observer.observe(sidebar, { childList: true, subtree: true });
		return observer;
	},

	// ── Message parsing ──────────────────────────────────────────────

	parseMessage: function (node) {
		if (!node) return null;

		// Check if this is a message-list-item
		var isMsg = node.classList && node.classList.contains('message-list-item');
		if (!isMsg && node.id && node.id.indexOf('message-') === 0) isMsg = true;
		if (!isMsg) return null;

		var text = node.textContent.trim();
		if (!text) return null;

		// Telegram message format: "{Text}{Time}"
		// Extract: strip the trailing time (HH:MM AM/PM or HH:MM)
		var timeMatch = text.match(/(\d{1,2}:\d{2}(?:\s*(?:AM|PM))?)\s*$/i);
		var time = null;
		var msgText = text;
		if (timeMatch) {
			time = timeMatch[1];
			msgText = text.substring(0, text.lastIndexOf(timeMatch[0])).trim();
		}

		if (!msgText) return null;

		// Message ID from element id attribute
		var msgId = node.id || null;

		return {
			sender: 'unknown', // resolved via resolveIdentity
			text: msgText,
			time: time,
			id: msgId,
			node: node
		};
	},

	_parseChatRow: function (node) {
		if (!node) return null;
		var text = node.textContent.trim();
		if (!text) return null;

		// Telegram sidebar format: "{Initial}{Name}{Time}{Sender}:{Preview}"
		// Extract the last-message text from span.last-message-summary
		var summary = node.querySelector('span.last-message-summary');
		if (!summary) return null;

		var previewText = summary.textContent.trim();
		if (!previewText) return null;

		// Get peer ID
		var peerId = node.querySelector('[data-peer-id]');
		var id = peerId ? peerId.getAttribute('data-peer-id') : null;

		return {
			sender: id ? 'tg:' + id : 'unknown',
			text: previewText,
			time: null,
			id: null,
			node: node
		};
	},

	// ── Identity resolution ──────────────────────────────────────────

	resolveIdentity: function (node) {
		// 1. data-peer-id on the nearest ancestor
		if (node) {
			var peer = node.closest
				? node.closest('[data-peer-id]')
				: null;
			if (peer) {
				return {
					id: 'tg:' + peer.getAttribute('data-peer-id'),
					method: 'peer-id'
				};
			}
		}

		// 2. Chat info header
		var info = document.querySelector('div.chat-info-wrapper');
		if (info) {
			var nameEl = info.querySelector('h3, div.info span');
			if (nameEl) {
				return { id: nameEl.textContent.trim(), method: 'chat-info' };
			}
		}

		// 3. Active chat in sidebar
		var active = document.querySelector('div.Chat.selected, div.Chat.active');
		if (active) {
			var peerId = active.querySelector('[data-peer-id]');
			if (peerId) {
				return {
					id: 'tg:' + peerId.getAttribute('data-peer-id'),
					method: 'sidebar-active'
				};
			}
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

		// Telegram sends on Enter
		setTimeout(function () {
			input.dispatchEvent(new KeyboardEvent('keydown', {
				key: 'Enter', code: 'Enter', keyCode: 13, bubbles: true
			}));
		}, 200);

		return true;
	}
});
