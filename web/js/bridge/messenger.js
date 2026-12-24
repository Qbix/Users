/**
 * Q.Bridge Messenger adapter
 *
 * Injected into www.messenger.com or www.facebook.com/messages.
 * Watches the inbox sidebar for incoming message previews containing
 * intent tokens or short codes.
 *
 * This is a backup/fallback adapter. Primary Messenger auth goes through
 * the Facebook plugin's webhook (refs on m.me links). The bridge adapter
 * is useful when:
 * 1. The app hasn't been approved yet (no webhook)
 * 2. The ref didn't fire (it's not guaranteed on all devices)
 * 3. Code-based auth is the only option
 *
 * READ-ONLY.
 *
 * @param {string} BRIDGE_URL
 * @param {string} BRIDGE_TOKEN
 */
(function (BRIDGE_URL, BRIDGE_TOKEN) {
'use strict';

var ADAPTER_ID = 'fb-' + Math.random().toString(36).substr(2, 6);
var REPORT_ENDPOINT = BRIDGE_URL + '/Users/bridge/report';

function report(data) {
	data.platform = 'messenger';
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
		if (!r.ok) console.warn('[Q.Bridge/FB] report failed:', r.status);
		return r.json();
	}).then(function (result) {
		if (result && result.matched) {
			console.log('[Q.Bridge/FB] MATCH: ' + data.identifier);
		}
	}).catch(function (err) {
		console.warn('[Q.Bridge/FB] report error:', err.message);
	});
}

function isShortCode(text) { return /^[A-Z0-9]{4,8}$/i.test(text.trim()); }
function isIntentToken(text) { return /^intent-[a-f0-9]{8,}$/i.test(text.trim()); }

var seen = new Set();

function processSidebarRow(node) {
	if (!node || node.nodeType !== 1) return;

	var rows = node.querySelectorAll
		? [node].concat(Array.from(node.querySelectorAll('[role="row"], [role="listitem"], [data-testid*="mwthreadlist"]')))
		: [node];

	rows.forEach(function (row) {
		var spans = row.querySelectorAll('span[dir="auto"], span[dir="ltr"]');
		if (spans.length < 2) return;

		var name = spans[0].textContent.trim();
		var preview = '';
		for (var i = spans.length - 1; i >= 1; i--) {
			var t = spans[i].textContent.trim();
			if (t.length > 0 && t.length < 100) {
				preview = t;
				break;
			}
		}

		if (!preview || !name) return;

		var key = name + ':' + preview;
		if (seen.has(key)) return;
		seen.add(key);

		if (isIntentToken(preview) || isShortCode(preview)) {
			report({
				event: 'code_received',
				identifier: name,
				messageText: preview,
				code: isShortCode(preview) ? preview.toUpperCase() : undefined
			});
		}
	});
}

function observeSidebar() {
	var sidebar = document.querySelector('[role="navigation"] [role="list"]')
		|| document.querySelector('[aria-label*="Chat"] [role="grid"]')
		|| document.querySelector('[data-testid="mwthreadlist-container"]');

	if (!sidebar) return false;

	var observer = new MutationObserver(function (mutations) {
		mutations.forEach(function (m) {
			m.addedNodes.forEach(processSidebarRow);
			if (m.type === 'characterData') {
				var row = m.target.closest ? m.target.closest('[role="row"], [role="listitem"]') : null;
				if (row) processSidebarRow(row);
			}
		});
	});

	observer.observe(sidebar, { childList: true, subtree: true, characterData: true });
	console.log('[Q.Bridge/FB] Sidebar observer attached');
	return true;
}

function init() {
	if (!observeSidebar()) {
		var retries = 0;
		var timer = setInterval(function () {
			if (observeSidebar() || ++retries >= 20) clearInterval(timer);
		}, 1000);
	}
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
	init();
} else {
	document.addEventListener('DOMContentLoaded', init);
}

console.log('[Q.Bridge/FB] Messenger adapter loaded — ' + ADAPTER_ID);

})(
	typeof BRIDGE_URL !== 'undefined' ? BRIDGE_URL : '',
	typeof BRIDGE_TOKEN !== 'undefined' ? BRIDGE_TOKEN : ''
);
