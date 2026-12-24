/**
 * Q.Users.Bridge WhatsApp Web adapter
 *
 * Platform: web.whatsapp.com
 * Compose: contenteditable div
 * Identity: JID from data-id attributes ({phone}@s.whatsapp.net)
 * Shadow DOM: No
 */
'use strict';

Q.Users.Bridge.register({

	platform: 'whatsapp',

	detect: function () {
		return window.location.hostname === 'web.whatsapp.com';
	},

	// ── DOM discovery ────────────────────────────────────────────────

	findCompose: function () {
		return document.querySelector(
			'[data-testid="conversation-compose-box-input"]'
			+ ', footer [contenteditable="true"]'
			+ ', #main [contenteditable="true"][role="textbox"]'
		);
	},

	findMessageList: function () {
		return document.querySelector(
			'[data-testid="conversation-panel-messages"]'
			+ ', #main [role="region"]'
			+ ', #main .copyable-area'
		);
	},

	findSidebar: function () {
		return document.querySelector(
			'[data-testid="chat-list"]'
			+ ', #pane-side [role="grid"]'
			+ ', #pane-side'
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
					var rows = [node];
					if (node.querySelectorAll) {
						rows = rows.concat(
							Array.from(node.querySelectorAll(
								'[role="row"], [data-testid="msg-container"]'
							))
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

	observeSidebar: function (callback) {
		var sidebar = this.findSidebar();
		if (!sidebar) return null;

		var self = this;
		var observer = new MutationObserver(function (mutations) {
			mutations.forEach(function (m) {
				m.addedNodes.forEach(function (node) {
					if (node.nodeType !== 1) return;
					var rows = [node];
					if (node.querySelectorAll) {
						rows = rows.concat(
							Array.from(node.querySelectorAll(
								'[data-testid="cell-frame-container"], [role="listitem"]'
							))
						);
					}
					rows.forEach(function (row) {
						var preview = self._parseSidebarRow(row);
						if (preview) callback(preview);
					});
				});
			});
		});

		observer.observe(sidebar, { childList: true, subtree: true, characterData: true });
		return observer;
	},

	// ── Message parsing ──────────────────────────────────────────────

	parseMessage: function (node) {
		if (!node || !node.textContent) return null;
		var text = node.textContent.trim();
		if (!text || text.length > 500) return null;

		// Get sender from various places
		var sender = 'unknown';
		var copyable = node.querySelector('[data-pre-plain-text]');
		if (copyable) {
			var pre = copyable.getAttribute('data-pre-plain-text');
			var nameMatch = pre.match(/\]\s*([^:]+):/);
			if (nameMatch) sender = nameMatch[1].trim();
		}

		return { sender: sender, text: text, time: null, id: null, node: node };
	},

	_parseSidebarRow: function (row) {
		if (!row || !row.textContent) return null;
		var preview = row.querySelector(
			'[data-testid="last-msg-status"] span[dir="auto"]'
			+ ', span[dir="auto"][title]'
		);
		if (!preview) return null;

		var text = (preview.getAttribute('title') || preview.textContent || '').trim();
		if (!text || text.length > 100) return null;

		var nameEl = row.querySelector(
			'[data-testid="cell-frame-title"] span[dir="auto"]'
		);
		var name = nameEl
			? (nameEl.getAttribute('title') || nameEl.textContent || '').trim()
			: 'unknown';

		return { sender: name, text: text, time: null, id: null, node: row };
	},

	// ── Identity resolution ──────────────────────────────────────────

	resolveIdentity: function (node) {
		if (!node) return { id: 'unknown', method: 'none' };

		// 1. data-id attribute contains JID: "true_19175550142@s.whatsapp.net_3EB0..."
		var container = node.closest ? node.closest('[data-id]') : null;
		if (!container && node.getAttribute && node.getAttribute('data-id')) {
			container = node;
		}
		if (container) {
			var dataId = container.getAttribute('data-id');
			var jidMatch = dataId.match(/(\d{7,15})@s\.whatsapp\.net/);
			if (jidMatch) return { id: '+' + jidMatch[1], method: 'jid' };
		}

		// 2. data-pre-plain-text has the phone
		var copyable = node.querySelector
			? node.querySelector('[data-pre-plain-text]')
			: null;
		if (copyable) {
			var pre = copyable.getAttribute('data-pre-plain-text');
			var phoneMatch = pre.match(/(\+[\d\s\-().]{7,20})/);
			if (phoneMatch) {
				return { id: phoneMatch[1].replace(/[^\d+]/g, ''), method: 'pre-plain-text' };
			}
		}

		// 3. Chat header
		var header = document.querySelector('header span[dir="auto"][title]');
		if (header) {
			var title = header.getAttribute('title') || '';
			var hPhone = title.match(/(\+[\d\s\-().]{7,20})/);
			if (hPhone) {
				return { id: hPhone[1].replace(/[^\d+]/g, ''), method: 'header' };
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

		setTimeout(function () {
			var sendBtn = document.querySelector(
				'[data-testid="send"], button[aria-label="Send"], span[data-icon="send"]'
			);
			if (sendBtn) {
				var btn = sendBtn.closest('button') || sendBtn;
				btn.click();
			}
		}, 200);

		return true;
	}
});
