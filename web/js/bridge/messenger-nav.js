/**
 * Q.Bridge Messenger active navigation add-on
 *
 * Loaded AFTER nav-utils.js and messenger.js.
 * Scrolls the Messenger inbox sidebar to find and open a specific
 * conversation thread, ensuring the passive adapter sees new message
 * previews containing intent tokens or short codes.
 *
 * Messenger is a Meta platform — like WhatsApp, it opens chats on
 * mousedown, so the full pointer/mouse event sequence is needed.
 *
 * Configuration (chrome.storage.local or globals):
 *   BRIDGE_CHAT_NAME     — the conversation to actively monitor
 *   BRIDGE_POLL_INTERVAL — seconds between checks (default 30)
 *   BRIDGE_ACTIVE_NAV    — set to true to enable
 */
(function () {
'use strict';

var Nav = window.__QBridgeNav;
if (!Nav) {
	console.warn('[Q.Bridge/FB-Nav] nav-utils.js not loaded — skipping active nav');
	return;
}

var TAG = '[Q.Bridge/FB-Nav]';

// =========================================================================
// Messenger-specific grid/row parsing
// =========================================================================

/**
 * Find the inbox thread list.
 * Messenger uses several possible containers depending on the layout.
 */
function findGrid() {
	return document.querySelector('[role="navigation"] [role="list"]')
		|| document.querySelector('[aria-label*="Chat"] [role="grid"]')
		|| document.querySelector('[data-testid="mwthreadlist-container"]')
		|| document.querySelector('[role="navigation"] [role="grid"]')
		|| null;
}

/**
 * Parse a Messenger sidebar row.
 * Messenger renders threads with:
 *   - span[dir="auto"] or span[dir="ltr"] for name and preview
 *   - The first span is typically the sender name
 *   - Later spans contain the message preview and timestamp
 */
function parseRow(row) {
	var spans = row.querySelectorAll('span[dir="auto"], span[dir="ltr"]');
	if (spans.length < 1) return null;

	var name = spans[0] ? spans[0].textContent.trim() : null;
	if (!name) return null;

	// Find preview — last short span
	var preview = null;
	for (var i = spans.length - 1; i >= 1; i--) {
		var t = spans[i].textContent.trim();
		if (t.length > 0 && t.length < 100) {
			preview = t;
			break;
		}
	}

	// Try to extract thread id from a link
	var link = row.querySelector('a[href*="/t/"]');
	var threadId = null;
	if (link) {
		var m = link.getAttribute('href').match(/\/t\/(\d+)/);
		if (m) threadId = m[1];
	}

	// Unread indicator
	var unreadEl = row.querySelector('[data-testid*="unread"], [aria-label*="unread"]');
	var unread = !!unreadEl;

	return {
		kind: 'thread',
		key: 't:' + (threadId || name),
		title: name,
		threadId: threadId,
		preview: preview,
		unread: unread,
		avatar: Nav.avatar(row)
	};
}

/**
 * Where to dispatch the click.
 * Messenger needs the row's link or the innermost clickable container.
 */
function clickTarget(rec) {
	return rec._el.querySelector('a[href*="/t/"]')
		|| rec._el.querySelector('[data-testid*="mwthreadlist"]')
		|| rec._el.querySelector('[role="row"] > div')
		|| rec._el;
}

function getBeforeState() {
	// On messenger.com the header shows the current conversation name
	var header = document.querySelector(
		'[data-testid="mwchat-header"] span'
		+ ', [role="main"] header span[dir="auto"]'
		+ ', h2[tabindex] span'
	);
	return {
		headerText: header ? Nav.text(header) : null,
		pathname: window.location.pathname
	};
}

async function waitOpen(rec, before) {
	var t0 = performance.now();
	while (performance.now() - t0 < 3000) {
		// URL change: /t/{id}/
		if (window.location.pathname !== before.pathname) {
			return { opened: true, path: window.location.pathname };
		}

		// Header text change
		var header = document.querySelector(
			'[data-testid="mwchat-header"] span'
			+ ', [role="main"] header span[dir="auto"]'
			+ ', h2[tabindex] span'
		);
		var now = header ? Nav.text(header) : null;
		if (now && now !== before.headerText && rec.title
			&& Nav.norm(now).indexOf(Nav.norm(rec.title)) !== -1) {
			return { opened: true, header: now };
		}

		// Message input appeared (new conversation loaded)
		var input = document.querySelector(
			'[role="main"] [contenteditable="true"]'
			+ ', [data-testid="mw-message-textinput"]'
		);
		if (input && now !== before.headerText) {
			return { opened: true, header: now };
		}

		await Nav.sleep(100);
	}
	return { opened: false };
}

// =========================================================================
// Create the navigator
// =========================================================================

var navigator = Nav.create({
	tag: 'FB',
	findGrid: findGrid,
	parseRow: parseRow,
	rowSelector: '[role="row"], [role="listitem"], [data-testid*="mwthreadlist"]',
	clickTarget: clickTarget,
	getBeforeState: getBeforeState,
	waitOpen: waitOpen,
	clickMethod: 'mouse'  // Meta platform — needs full pointer/mouse sequence
});

// =========================================================================
// Active polling
// =========================================================================

var pollTimer = null;
var activeChatName = null;

async function pollChat() {
	if (!activeChatName) return;

	// Check if already viewing this chat
	var header = document.querySelector(
		'[data-testid="mwchat-header"] span'
		+ ', [role="main"] header span[dir="auto"]'
		+ ', h2[tabindex] span'
	);
	var current = header ? Nav.text(header) : '';
	if (Nav.norm(current).indexOf(Nav.norm(activeChatName)) !== -1) {
		return;
	}

	console.log(TAG, 'Navigating to chat:', activeChatName);
	var result = await navigator.openByName(activeChatName, { loose: true });

	if (result.opened) {
		console.log(TAG, 'Opened chat:', result.title || activeChatName);
	} else {
		console.warn(TAG, 'Could not open chat:', activeChatName);
	}
}

function startActiveNav(chatName, intervalSec) {
	activeChatName = chatName;
	intervalSec = intervalSec || 30;

	if (pollTimer) clearInterval(pollTimer);

	pollChat();
	pollTimer = setInterval(pollChat, intervalSec * 1000);
	console.log(TAG, 'Active nav started — chat:', chatName, 'interval:', intervalSec + 's');
}

function stopActiveNav() {
	if (pollTimer) clearInterval(pollTimer);
	pollTimer = null;
	activeChatName = null;
	console.log(TAG, 'Active nav stopped');
}

// =========================================================================
// Configuration
// =========================================================================

function loadConfig() {
	if (typeof chrome !== 'undefined' && chrome.storage && chrome.storage.local) {
		chrome.storage.local.get(
			['BRIDGE_CHAT_NAME', 'BRIDGE_POLL_INTERVAL', 'BRIDGE_ACTIVE_NAV'],
			function (cfg) {
				if (cfg.BRIDGE_ACTIVE_NAV && cfg.BRIDGE_CHAT_NAME) {
					startActiveNav(cfg.BRIDGE_CHAT_NAME, cfg.BRIDGE_POLL_INTERVAL || 30);
				}
			}
		);
	}
	if (typeof BRIDGE_CHAT_NAME !== 'undefined' && BRIDGE_CHAT_NAME) {
		var interval = typeof BRIDGE_POLL_INTERVAL !== 'undefined'
			? BRIDGE_POLL_INTERVAL : 30;
		startActiveNav(BRIDGE_CHAT_NAME, interval);
	}
}

// =========================================================================
// Expose API
// =========================================================================

window.__QBridgeFBNav = {
	navigator: navigator,
	startActiveNav: startActiveNav,
	stopActiveNav: stopActiveNav,
	readList: navigator.readList,
	openByName: navigator.openByName,
	diag: navigator.diag
};

if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.onMessage) {
	chrome.runtime.onMessage.addListener(function (msg, sender, sendResponse) {
		if (msg.type === 'qbridge_navigate') {
			navigator.openByName(msg.name, { loose: msg.loose })
				.then(sendResponse);
			return true;
		}
		if (msg.type === 'qbridge_start_active') {
			startActiveNav(msg.chatName || msg.groupName, msg.interval);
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

setTimeout(loadConfig, 2000);

console.log(TAG, 'Messenger active nav add-on loaded');

})();
