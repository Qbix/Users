/**
 * Q.Bridge WhatsApp active navigation add-on
 *
 * Loaded AFTER nav-utils.js and whatsapp.js.
 * Wires up the QBridgeNav navigator to WhatsApp Web's specific DOM
 * structure, then adds an active polling mode that periodically
 * navigates to the brand's group to ensure join notifications
 * are visible in the main message list (not just sidebar previews).
 *
 * Configuration (set via chrome.storage.local or bookmarklet params):
 *   BRIDGE_GROUP_NAME  — the WhatsApp group name to actively monitor
 *   BRIDGE_POLL_INTERVAL — seconds between active navigation checks (default 30)
 *   BRIDGE_ACTIVE_NAV — set to true to enable (default false)
 */
(function () {
'use strict';

var Nav = window.__QBridgeNav;
if (!Nav) {
	console.warn('[Q.Bridge/WA-Nav] nav-utils.js not loaded — skipping active nav');
	return;
}

var TAG = '[Q.Bridge/WA-Nav]';

// =========================================================================
// WhatsApp-specific grid/row parsing
// =========================================================================

/**
 * Find the left-pane chat list grid.
 * Prefers search results grid when a search is active, otherwise the
 * main chat list in #pane-side.
 */
function findGrid() {
	var grids = Array.from(document.querySelectorAll('[role="grid"]'))
		.filter(function (g) { return !g.closest('[role="dialog"]'); });

	return grids.find(function (g) {
		return /search/i.test(g.getAttribute('aria-label') || '');
	}) || grids.find(function (g) {
		return g.closest('#pane-side, #side');
	}) || grids[0] || null;
}

/**
 * Parse a WhatsApp sidebar row into a structured record.
 * Uses the same data-testid selectors as the passive adapter.
 */
function parseRow(row, section) {
	var cell = row.querySelector(
		'[data-testid="cell-frame-container"], [data-testid^="chatlist-message-"]'
	);
	if (!cell) return null;

	var msgEl = row.querySelector('[data-testid^="chatlist-message-"]');
	var titleEl = row.querySelector('[data-testid="cell-frame-title"]');
	var secEl = row.querySelector('[data-testid="cell-frame-secondary"]');
	var timeEl = row.querySelector('[data-testid="chat-list-timestamp"]')
		|| row.querySelector('[data-testid="cell-frame-primary-detail"]');

	var statusEl = secEl && secEl.querySelector('[data-testid="last-msg-status"]');
	var subEl = statusEl && statusEl.querySelector('[data-testid^="subtype-"]');
	var system = subEl ? subEl.dataset.testid.replace('subtype-', '') : null;
	var preview = system ? Nav.text(statusEl) : Nav.attr(statusEl, 'title');

	// Extract sender from group message previews
	var sender = null;
	if (statusEl && !system) {
		var c = statusEl.cloneNode(true);
		c.querySelectorAll('span[dir="ltr"], [data-testid="chat-msg-symbol"]')
			.forEach(function (e) { e.remove(); });
		var rest = Nav.text(c);
		if (/:$/.test(rest)) sender = rest.slice(0, -1).trim();
	}

	var titleSpan = titleEl && titleEl.querySelector('span[title]');
	var title = Nav.attr(titleSpan, 'title') || Nav.text(titleEl) || null;

	return {
		kind: msgEl ? 'message' : 'chat',
		key: msgEl
			? 'm:' + msgEl.dataset.testid.replace('chatlist-message-', '')
			: 'c:' + (section || '') + ':' + title,
		msgId: msgEl ? msgEl.dataset.testid.replace('chatlist-message-', '') : null,
		section: section,
		title: title,
		time: Nav.text(timeEl) || null,
		sender: sender,
		preview: preview,
		system: system,
		avatar: Nav.avatar(row)
	};
}

/**
 * Where to dispatch the click inside a row.
 * WhatsApp needs the innermost card element so events bubble correctly.
 */
function clickTarget(rec) {
	return rec._el.querySelector(
		'[data-testid^="chatlist-message-"], [data-testid="cell-frame-container"]'
	) || rec._el;
}

/**
 * Snapshot the current #main state before clicking.
 */
function getBeforeState() {
	var header = document.querySelector('#main header');
	return {
		headerText: header ? Nav.text(header).slice(0, 80) : null,
		mainEl: document.querySelector('#main')
	};
}

/**
 * Wait for the chat to actually open after a click.
 */
async function waitOpen(rec, before, timeoutMs) {
	timeoutMs = timeoutMs || 2500;
	var t0 = performance.now();

	while (performance.now() - t0 < timeoutMs) {
		var header = document.querySelector('#main header');
		var now = header ? Nav.text(header).slice(0, 80) : null;
		var main = document.querySelector('#main');

		// Message result: check if the hit message appeared in #main
		var msgNode = rec.msgId
			? document.querySelector('#main [data-id*="' + rec.msgId + '"]')
			: null;

		var titled = now && rec.title && now.indexOf(rec.title) !== -1;

		if (msgNode
			|| (main && main !== before.mainEl)
			|| (now !== before.headerText && titled)) {
			return {
				opened: true,
				header: now,
				messageDataId: msgNode ? msgNode.getAttribute('data-id') : null
			};
		}
		await Nav.sleep(100);
	}
	return { opened: false, header: null };
}

// =========================================================================
// Create the navigator instance
// =========================================================================

var navigator = Nav.create({
	tag: 'WA',
	findGrid: findGrid,
	parseRow: parseRow,
	rowSelector: '[role="row"], [role="listitem"]',
	sectionSelector: 'h2, [data-testid="section-header"]',
	clickTarget: clickTarget,
	getBeforeState: getBeforeState,
	waitOpen: waitOpen,
	clickMethod: 'mouse'  // WhatsApp needs full pointer/mouse sequence
});

// =========================================================================
// Active polling
// =========================================================================

var pollTimer = null;
var activeGroupName = null;

/**
 * Navigate to the configured group and let the passive adapter's
 * MutationObserver pick up any new join notifications.
 */
async function pollGroup() {
	if (!activeGroupName) return;

	// Check if we're already viewing this group
	var header = document.querySelector('#main header');
	var currentChat = header ? Nav.text(header).slice(0, 80) : '';
	if (Nav.norm(currentChat).indexOf(Nav.norm(activeGroupName)) !== -1) {
		// Already there — the passive observers are watching
		return;
	}

	console.log(TAG, 'Navigating to group:', activeGroupName);
	var result = await navigator.openByName(activeGroupName, { loose: true });

	if (result.opened) {
		console.log(TAG, 'Opened group:', result.title || activeGroupName);
	} else {
		console.warn(TAG, 'Could not open group:', activeGroupName, result.reason);
	}
}

/**
 * Start active polling mode.
 *
 * @param {string} groupName     The WhatsApp group to monitor
 * @param {number} [intervalSec] Seconds between checks (default 30)
 */
function startActiveNav(groupName, intervalSec) {
	activeGroupName = groupName;
	intervalSec = intervalSec || 30;

	if (pollTimer) clearInterval(pollTimer);

	// Navigate immediately
	pollGroup();

	// Then on interval
	pollTimer = setInterval(pollGroup, intervalSec * 1000);
	console.log(TAG, 'Active nav started — group:', groupName, 'interval:', intervalSec + 's');
}

function stopActiveNav() {
	if (pollTimer) clearInterval(pollTimer);
	pollTimer = null;
	activeGroupName = null;
	console.log(TAG, 'Active nav stopped');
}

// =========================================================================
// Configuration from extension storage
// =========================================================================

function loadConfig() {
	if (typeof chrome !== 'undefined' && chrome.storage && chrome.storage.local) {
		chrome.storage.local.get(
			['BRIDGE_GROUP_NAME', 'BRIDGE_POLL_INTERVAL', 'BRIDGE_ACTIVE_NAV'],
			function (cfg) {
				if (cfg.BRIDGE_ACTIVE_NAV && cfg.BRIDGE_GROUP_NAME) {
					startActiveNav(cfg.BRIDGE_GROUP_NAME, cfg.BRIDGE_POLL_INTERVAL || 30);
				}
			}
		);
	}
	// Also check globals (bookmarklet mode)
	if (typeof BRIDGE_GROUP_NAME !== 'undefined' && BRIDGE_GROUP_NAME) {
		var interval = typeof BRIDGE_POLL_INTERVAL !== 'undefined'
			? BRIDGE_POLL_INTERVAL : 30;
		startActiveNav(BRIDGE_GROUP_NAME, interval);
	}
}

// =========================================================================
// Expose API
// =========================================================================

window.__QBridgeWANav = {
	navigator: navigator,
	startActiveNav: startActiveNav,
	stopActiveNav: stopActiveNav,
	readList: navigator.readList,
	openByName: navigator.openByName,
	diag: navigator.diag
};

// Listen for commands from the extension popup
if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.onMessage) {
	chrome.runtime.onMessage.addListener(function (msg, sender, sendResponse) {
		if (msg.type === 'qbridge_navigate') {
			navigator.openByName(msg.name, { loose: msg.loose })
				.then(sendResponse);
			return true; // async response
		}
		if (msg.type === 'qbridge_start_active') {
			startActiveNav(msg.groupName, msg.interval);
			sendResponse({ ok: true });
		}
		if (msg.type === 'qbridge_stop_active') {
			stopActiveNav();
			sendResponse({ ok: true });
		}
		if (msg.type === 'qbridge_nav_diag') {
			sendResponse(navigator.diag());
		}
	});
}

// Auto-start if configured
setTimeout(loadConfig, 3000); // let WhatsApp finish loading

console.log(TAG, 'WhatsApp active nav add-on loaded');

})();
