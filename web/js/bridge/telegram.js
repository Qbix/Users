/**
 * Q.Bridge Telegram Web adapter
 *
 * Injected into web.telegram.org by the Chrome extension or bookmarklet.
 * Telegram Web has two frontends:
 *   - K (web.telegram.org/k/) — based on tdesktop, uses .message classes
 *   - A (web.telegram.org/a/) — React-based, uses data-* attributes
 *
 * This adapter handles both by probing which one is active.
 *
 * Watches for:
 * 1. Bot start messages — /start {token} appears as a sent message
 * 2. Group join service messages — "User joined the group"
 * 3. Incoming messages containing intent tokens or codes
 *
 * Note: Telegram bot /start is usually handled server-side via the Bot API
 * webhook, making the bridge adapter a backup. The adapter is most useful
 * for group join timing correlation (like WhatsApp).
 *
 * READ-ONLY. Never clicks, types, or synthesizes events.
 *
 * @param {string} BRIDGE_URL
 * @param {string} BRIDGE_TOKEN
 */
(function (BRIDGE_URL, BRIDGE_TOKEN) {
'use strict';

var ADAPTER_ID = 'tg-' + Math.random().toString(36).substr(2, 6);
var REPORT_ENDPOINT = BRIDGE_URL + '/Users/bridge/report';

function report(data) {
	data.platform = 'telegram';
	data.adapterId = ADAPTER_ID;
	data.timestamp = data.timestamp || Math.floor(Date.now() / 1000);

	fetch(REPORT_ENDPOINT, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
			'Authorization': 'Bearer ' + BRIDGE_TOKEN
		},
		body: JSON.stringify(data)
	}).then(function (r) {
		if (!r.ok) console.warn('[Q.Bridge/TG] report failed:', r.status);
		return r.json();
	}).then(function (result) {
		if (result && result.matched) {
			console.log('[Q.Bridge/TG] MATCH via ' + result.method + ': ' + data.identifier);
		}
	}).catch(function (err) {
		console.warn('[Q.Bridge/TG] report error:', err.message);
	});
}

function isIntentToken(text) {
	return /^intent-[a-f0-9]{8,}$/i.test(text.trim());
}

function isShortCode(text) {
	return /^[A-Z0-9]{4,8}$/i.test(text.trim());
}

// =========================================================================
// Detect frontend version
// =========================================================================

function isVersionK() {
	return !!document.querySelector('.messages-container, .bubbles');
}

function isVersionA() {
	return !!document.querySelector('#middle-column-portals, [class*="MessageList"]');
}

// =========================================================================
// Version K (tdesktop-web)
// =========================================================================

var seenK = new Set();

function processMessageK(node) {
	if (!node || node.nodeType !== 1) return;

	var text = node.textContent.trim();
	if (!text) return;

	// Service messages (joins, leaves)
	var isService = node.classList.contains('service-msg')
		|| node.classList.contains('action-message')
		|| node.querySelector('.service-msg, .action-message');

	if (isService) {
		var lower = text.toLowerCase();
		if (lower.indexOf('joined') !== -1) {
			// Extract username — Telegram shows "Username joined the group"
			var joinMatch = text.match(/^(.+?)\s+joined/i);
			var username = joinMatch ? joinMatch[1].trim() : 'unknown';

			var key = 'join:' + username;
			if (seenK.has(key)) return;
			seenK.add(key);

			// Get group name from header
			var groupName = '';
			var header = document.querySelector('.chat-info .peer-title');
			if (header) groupName = header.textContent.trim();

			report({
				event: 'group_join',
				identifier: username,
				groupName: groupName
			});
		}
		return;
	}

	// Regular messages — check for codes
	var msgText = node.querySelector('.message, .text-content');
	if (!msgText) return;

	text = msgText.textContent.trim();
	if (text.length > 100) return;

	var key2 = 'msg:' + text;
	if (seenK.has(key2)) return;
	seenK.add(key2);

	// Get sender
	var senderEl = node.querySelector('.peer-title, .name');
	var sender = senderEl ? senderEl.textContent.trim() : 'unknown';

	if (isIntentToken(text) || isShortCode(text)) {
		report({
			event: 'code_received',
			identifier: sender,
			messageText: text,
			code: isShortCode(text) ? text.toUpperCase() : undefined
		});
	}
}

function observeChatK() {
	var container = document.querySelector('.bubbles-inner, .messages-container');
	if (!container) return false;

	// Process existing messages
	container.querySelectorAll('.bubble, .message').forEach(processMessageK);

	var observer = new MutationObserver(function (mutations) {
		mutations.forEach(function (m) {
			m.addedNodes.forEach(processMessageK);
		});
	});

	observer.observe(container, { childList: true, subtree: true });
	console.log('[Q.Bridge/TG] Chat observer attached (version K)');
	return true;
}

// =========================================================================
// Version A (React)
// =========================================================================

var seenA = new Set();

function processMessageA(node) {
	if (!node || node.nodeType !== 1) return;

	var text = node.textContent.trim();
	if (!text) return;

	// Service messages in version A have a distinct wrapper
	var isService = node.querySelector('[class*="ActionMessage"], [class*="action-message"]')
		|| (node.className && node.className.toString().indexOf('ActionMessage') !== -1);

	if (isService) {
		var lower = text.toLowerCase();
		if (lower.indexOf('joined') !== -1) {
			var joinMatch = text.match(/^(.+?)\s+joined/i);
			var username = joinMatch ? joinMatch[1].trim() : 'unknown';

			var key = 'join:' + username;
			if (seenA.has(key)) return;
			seenA.add(key);

			var groupName = '';
			var header = document.querySelector('[class*="ChatInfo"] h3, [class*="ProfileInfo"] h3');
			if (header) groupName = header.textContent.trim();

			report({
				event: 'group_join',
				identifier: username,
				groupName: groupName
			});
		}
		return;
	}

	// Regular messages
	var msgText = node.querySelector('[class*="text-content"], [dir="auto"]');
	if (!msgText) return;

	text = msgText.textContent.trim();
	if (text.length > 100) return;

	var key2 = 'msg:' + text;
	if (seenA.has(key2)) return;
	seenA.add(key2);

	var senderEl = node.querySelector('[class*="message-title"], [class*="sender-title"]');
	var sender = senderEl ? senderEl.textContent.trim() : 'unknown';

	if (isIntentToken(text) || isShortCode(text)) {
		report({
			event: 'code_received',
			identifier: sender,
			messageText: text,
			code: isShortCode(text) ? text.toUpperCase() : undefined
		});
	}
}

function observeChatA() {
	var container = document.querySelector('[class*="MessageList"], #middle-column-portals');
	if (!container) return false;

	var observer = new MutationObserver(function (mutations) {
		mutations.forEach(function (m) {
			m.addedNodes.forEach(processMessageA);
		});
	});

	observer.observe(container, { childList: true, subtree: true });
	console.log('[Q.Bridge/TG] Chat observer attached (version A)');
	return true;
}

// =========================================================================
// Main
// =========================================================================

function init() {
	var ok = false;

	if (isVersionK()) {
		ok = observeChatK();
	} else if (isVersionA()) {
		ok = observeChatA();
	}

	if (!ok) {
		var retries = 0;
		var timer = setInterval(function () {
			if (isVersionK()) {
				ok = observeChatK();
			} else if (isVersionA()) {
				ok = observeChatA();
			}
			if (ok || ++retries >= 20) {
				clearInterval(timer);
				if (!ok) {
					console.error('[Q.Bridge/TG] Could not detect Telegram Web version');
				}
			}
		}, 1000);
	}
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
	init();
} else {
	document.addEventListener('DOMContentLoaded', init);
}

console.log('[Q.Bridge/TG] Telegram adapter loaded — ' + ADAPTER_ID);

})(
	typeof BRIDGE_URL !== 'undefined' ? BRIDGE_URL : '',
	typeof BRIDGE_TOKEN !== 'undefined' ? BRIDGE_TOKEN : ''
);
