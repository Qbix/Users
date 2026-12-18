/**
 * Q.Users.Bridge Auto-detect adapter
 *
 * Self-adapting fallback for messaging sites without a dedicated adapter.
 * Uses heuristics from the DOM probe to find:
 *   1. Compose box — editable element near the bottom with messaging aria-label
 *   2. Message list — tall scrollable on the right with mutation activity
 *   3. Sidebar — tall scrollable on the left
 *   4. Message text — from mutation text, using screen-reader patterns
 *
 * Registered last so it only activates when no platform adapter matches.
 */
'use strict';

Q.Users.Bridge.register({

	platform: 'auto',

	// ── Detection ────────────────────────────────────────────────────
	// Always returns true — this is the fallback adapter.
	// But only if the page looks like a messaging interface.

	detect: function () {
		// Look for signs of a messaging UI
		var compose = this.findCompose();
		if (!compose) return false;

		// A scrollable area with more than 100px height suggests a message list
		var scrollables = this._findScrollables();
		return scrollables.length > 0;
	},

	// ── Heuristic helpers ────────────────────────────────────────────

	_composeKeywords: /message|write|type|send|chat|reply|compose|nachricht|mensaje|messaggio/i,

	_findScrollables: function () {
		var result = [];
		var all = document.querySelectorAll('*');
		for (var i = 0; i < all.length; i++) {
			var el = all[i];
			var style = getComputedStyle(el);
			var ovY = style.overflowY;
			if ((ovY === 'auto' || ovY === 'scroll')
				&& el.scrollHeight > el.clientHeight + 50) {
				var rect = el.getBoundingClientRect();
				if (rect.width > 100 && rect.height > 200) {
					result.push({
						el: el,
						rect: rect,
						children: el.children.length,
						scrollH: el.scrollHeight
					});
				}
			}
		}
		return result;
	},

	// Also check shadow DOM for editables
	_findEditablesInShadow: function () {
		var results = [];
		var hosts = document.querySelectorAll('*');
		for (var i = 0; i < hosts.length; i++) {
			if (hosts[i].shadowRoot) {
				var inputs = hosts[i].shadowRoot.querySelectorAll(
					'[contenteditable="true"], textarea, input[type="text"]'
				);
				for (var j = 0; j < inputs.length; j++) {
					results.push(inputs[j]);
				}
			}
		}
		return results;
	},

	// ── DOM discovery ────────────────────────────────────────────────

	_cachedCompose: null,
	_cachedList: null,

	findCompose: function () {
		if (this._cachedCompose && document.contains(this._cachedCompose)) {
			return this._cachedCompose;
		}

		var keywords = this._composeKeywords;

		// 1. Find contenteditable or textarea with messaging-related aria-label
		var candidates = document.querySelectorAll(
			'[contenteditable="true"], textarea'
		);
		for (var i = 0; i < candidates.length; i++) {
			var el = candidates[i];
			var label = el.getAttribute('aria-label')
				|| el.getAttribute('placeholder')
				|| el.getAttribute('data-placeholder')
				|| '';
			if (keywords.test(label)) {
				var rect = el.getBoundingClientRect();
				if (rect.width > 100 && rect.height > 0) {
					this._cachedCompose = el;
					return el;
				}
			}
		}

		// 2. Check shadow DOM
		var shadowEditables = this._findEditablesInShadow();
		for (var j = 0; j < shadowEditables.length; j++) {
			var sel = shadowEditables[j];
			var slabel = sel.getAttribute('aria-label')
				|| sel.getAttribute('placeholder') || '';
			if (keywords.test(slabel)) {
				this._cachedCompose = sel;
				return sel;
			}
		}

		// 3. Fallback: any editable near the bottom of the page
		for (var k = 0; k < candidates.length; k++) {
			var el2 = candidates[k];
			var rect2 = el2.getBoundingClientRect();
			if (rect2.y > window.innerHeight * 0.5 && rect2.width > 200) {
				this._cachedCompose = el2;
				return el2;
			}
		}

		return null;
	},

	findMessageList: function () {
		if (this._cachedList && document.contains(this._cachedList)) {
			return this._cachedList;
		}

		var scrollables = this._findScrollables();
		// The message list is typically the tall scrollable on the right half
		for (var i = 0; i < scrollables.length; i++) {
			var s = scrollables[i];
			if (s.rect.x > 200 && s.rect.height > 300 && s.children > 3) {
				this._cachedList = s.el;
				return s.el;
			}
		}

		// Fallback: biggest scrollable that isn't the whole page
		scrollables.sort(function (a, b) { return b.scrollH - a.scrollH; });
		for (var j = 0; j < scrollables.length; j++) {
			if (scrollables[j].el !== document.body
				&& scrollables[j].el !== document.documentElement) {
				this._cachedList = scrollables[j].el;
				return scrollables[j].el;
			}
		}

		return null;
	},

	findSidebar: function () {
		var scrollables = this._findScrollables();
		for (var i = 0; i < scrollables.length; i++) {
			var s = scrollables[i];
			if (s.rect.x < 400 && s.rect.height > 300 && s.children > 3
				&& s.el !== this._cachedList) {
				return s.el;
			}
		}
		return null;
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
		var text = node.textContent.trim();
		if (!text || text.length > 500) return null;

		// Skip common non-message elements
		if (/^(Loading|Opening|Typing|Online|Draft:)/.test(text)) return null;

		// Try the screen-reader pattern: "Message sent {date} by {Sender}: {Text}"
		var srMatch = text.match(/Message sent .+? by ([^:]+): (.+)/);
		if (srMatch) {
			return {
				sender: srMatch[1].trim(),
				text: srMatch[2].trim(),
				time: null, id: null, node: node
			};
		}

		// Try "{Name} sent the following messages at {Time}" (LinkedIn pattern)
		var liMatch = text.match(/(.+) sent the following messages at (.+)/);
		if (liMatch) {
			return {
				sender: liMatch[1].trim(),
				text: '', // actual text is in a sibling
				time: liMatch[2].trim(),
				id: null, node: node
			};
		}

		// Fallback: short text that could be a message
		if (text.length < 200 && node.children && node.children.length < 10) {
			return {
				sender: 'unknown',
				text: text,
				time: null, id: null, node: node
			};
		}

		return null;
	},

	// ── Identity resolution ──────────────────────────────────────────

	resolveIdentity: function (node) {
		// Try compose box label
		var compose = this.findCompose();
		if (compose) {
			var label = compose.getAttribute('aria-label') || '';
			var match = label.match(/(?:Write to|Message|Chat with)\s+(.+)/i);
			if (match) return { id: match[1].trim(), method: 'compose-label' };
		}

		// Try data-peer-id or similar
		if (node) {
			var peer = node.closest
				? node.closest('[data-peer-id]')
				: null;
			if (peer) {
				return { id: peer.getAttribute('data-peer-id'), method: 'peer-id' };
			}
		}

		// URL-based identity
		var path = window.location.pathname;
		var threadMatch = path.match(/\/(?:t|thread|chat|messages)\/([^/]+)/);
		if (threadMatch) {
			return { id: 'thread:' + threadMatch[1], method: 'url' };
		}

		return { id: window.location.hostname, method: 'hostname' };
	},

	// ── Compose & send ───────────────────────────────────────────────

	typeAndSend: function (text) {
		var input = this.findCompose();
		if (!input) return false;

		input.focus();

		if (input.tagName === 'TEXTAREA') {
			// textarea — set .value
			var setter = Object.getOwnPropertyDescriptor(
				HTMLTextAreaElement.prototype, 'value'
			).set;
			setter.call(input, text);
			input.dispatchEvent(new Event('input', { bubbles: true }));
		} else {
			// contenteditable — use execCommand
			document.execCommand('selectAll', false, null);
			document.execCommand('insertText', false, text);
			input.dispatchEvent(new InputEvent('input', { bubbles: true }));
		}

		// Try Enter key after a tick
		setTimeout(function () {
			input.dispatchEvent(new KeyboardEvent('keydown', {
				key: 'Enter', code: 'Enter', keyCode: 13, bubbles: true
			}));
		}, 200);

		return true;
	}
});
