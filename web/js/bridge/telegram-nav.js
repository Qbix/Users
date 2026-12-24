/**
 * Q.Bridge Telegram Web active navigation add-on
 *
 * Loaded AFTER nav-utils.js and telegram.js.
 * Handles both K (tdesktop-based) and A (React) frontends.
 *
 * The chat list in Telegram Web is also virtualized. This add-on scrolls
 * the left sidebar to find and open the brand's group or bot conversation,
 * ensuring join notifications and code messages are visible for the
 * passive MutationObserver.
 *
 * Telegram A is React-based (plain click works).
 * Telegram K uses its own event handling — plain click also works here
 * because K binds on actual click events, not mousedown like WhatsApp.
 *
 * Configuration (chrome.storage.local or globals):
 *   BRIDGE_CHAT_NAME     — the chat/group/bot to actively monitor
 *   BRIDGE_POLL_INTERVAL — seconds between checks (default 30)
 *   BRIDGE_ACTIVE_NAV    — set to true to enable
 */
(function () {
'use strict';

var Nav = window.__QBridgeNav;
if (!Nav) {
	console.warn('[Q.Bridge/TG-Nav] nav-utils.js not loaded — skipping active nav');
	return;
}

var TAG = '[Q.Bridge/TG-Nav]';

// =========================================================================
// Frontend detection (mirrors passive adapter)
// =========================================================================

function isVersionK() {
	return !!document.querySelector('.messages-container, .bubbles');
}

function isVersionA() {
	return !!document.querySelector('#middle-column-portals, [class*="MessageList"]');
}

// =========================================================================
// Version K navigator
// =========================================================================

function findGridK() {
	return document.querySelector('.chatlist ul, #chatlist-container ul')
		|| document.querySelector('.chatlist, #chatlist-container')
		|| null;
}

function parseRowK(row) {
	var titleEl = row.querySelector('.peer-title, .user-title');
	var title = titleEl ? Nav.text(titleEl) : null;
	if (!title) return null;

	var previewEl = row.querySelector('.dialog-subtitle .message-text, .last-message .text');
	var preview = previewEl ? Nav.text(previewEl) : null;

	var timeEl = row.querySelector('.dialog-subtitle-time, .tgico-pinnedchat + span, time');
	var time = timeEl ? Nav.text(timeEl) : null;

	var unreadEl = row.querySelector('.unread-count, .badge');
	var unread = unreadEl ? parseInt(Nav.text(unreadEl)) || 0 : 0;

	return {
		kind: 'chat',
		key: 'c:' + title,
		title: title,
		preview: preview,
		time: time,
		unread: unread,
		avatar: Nav.avatar(row)
	};
}

function clickTargetK(rec) {
	return rec._el.querySelector('a, .dialog-body') || rec._el;
}

function getBeforeStateK() {
	var header = document.querySelector('.chat-info .peer-title, .top .peer-title');
	return {
		headerText: header ? Nav.text(header) : null
	};
}

async function waitOpenK(rec, before) {
	var t0 = performance.now();
	while (performance.now() - t0 < 2500) {
		var header = document.querySelector('.chat-info .peer-title, .top .peer-title');
		var now = header ? Nav.text(header) : null;
		if (now && now !== before.headerText && rec.title
			&& Nav.norm(now).indexOf(Nav.norm(rec.title)) !== -1) {
			return { opened: true, header: now };
		}
		// Also check if the messages container refreshed
		var bubbles = document.querySelector('.bubbles-inner');
		if (bubbles && now && now !== before.headerText) {
			return { opened: true, header: now };
		}
		await Nav.sleep(100);
	}
	return { opened: false };
}

// =========================================================================
// Version A navigator
// =========================================================================

function findGridA() {
	return document.querySelector('[class*="ChatList"] [class*="scroll"]')
		|| document.querySelector('[class*="chat-list"]')
		|| document.querySelector('#left-column-portals')
		|| null;
}

function parseRowA(row) {
	var titleEl = row.querySelector('[class*="title"] h3, [class*="info"] h3, [class*="ChatInfo"] h4');
	if (!titleEl) {
		// Fallback: first strong or bold text
		titleEl = row.querySelector('h3, h4, strong');
	}
	var title = titleEl ? Nav.text(titleEl) : null;
	if (!title) return null;

	var previewEl = row.querySelector('[class*="last-message"], [class*="subtitle"]');
	var preview = previewEl ? Nav.text(previewEl) : null;

	var timeEl = row.querySelector('[class*="time"], time');
	var time = timeEl ? Nav.text(timeEl) : null;

	var unreadEl = row.querySelector('[class*="badge"], [class*="unread"]');
	var unread = unreadEl ? parseInt(Nav.text(unreadEl)) || 0 : 0;

	return {
		kind: 'chat',
		key: 'c:' + title,
		title: title,
		preview: preview,
		time: time,
		unread: unread,
		avatar: Nav.avatar(row)
	};
}

function clickTargetA(rec) {
	return rec._el.querySelector('a, [class*="ListItem"]') || rec._el;
}

function getBeforeStateA() {
	var header = document.querySelector(
		'[class*="ChatInfo"] h3, [class*="ProfileInfo"] h3, [class*="middle-header"] h3'
	);
	return {
		headerText: header ? Nav.text(header) : null
	};
}

async function waitOpenA(rec, before) {
	var t0 = performance.now();
	while (performance.now() - t0 < 2500) {
		var header = document.querySelector(
			'[class*="ChatInfo"] h3, [class*="ProfileInfo"] h3, [class*="middle-header"] h3'
		);
		var now = header ? Nav.text(header) : null;
		if (now && now !== before.headerText && rec.title
			&& Nav.norm(now).indexOf(Nav.norm(rec.title)) !== -1) {
			return { opened: true, header: now };
		}
		await Nav.sleep(100);
	}
	return { opened: false };
}

// =========================================================================
// Create the right navigator based on detected version
// =========================================================================

var navigator = null;

function ensureNavigator() {
	if (navigator) return navigator;

	if (isVersionK()) {
		navigator = Nav.create({
			tag: 'TG-K',
			findGrid: findGridK,
			parseRow: parseRowK,
			rowSelector: 'li, a[data-peer-id]',
			clickTarget: clickTargetK,
			getBeforeState: getBeforeStateK,
			waitOpen: waitOpenK,
			clickMethod: 'click'
		});
	} else if (isVersionA()) {
		navigator = Nav.create({
			tag: 'TG-A',
			findGrid: findGridA,
			parseRow: parseRowA,
			rowSelector: '[class*="ListItem"], [class*="chat-item"], li',
			clickTarget: clickTargetA,
			getBeforeState: getBeforeStateA,
			waitOpen: waitOpenA,
			clickMethod: 'click'
		});
	}

	return navigator;
}

// =========================================================================
// Active polling
// =========================================================================

var pollTimer = null;
var activeChatName = null;

async function pollChat() {
	if (!activeChatName) return;

	var nav = ensureNavigator();
	if (!nav) {
		console.warn(TAG, 'Cannot determine Telegram Web version');
		return;
	}

	// Check if already viewing this chat
	var headerSel = isVersionK()
		? '.chat-info .peer-title, .top .peer-title'
		: '[class*="ChatInfo"] h3, [class*="middle-header"] h3';
	var header = document.querySelector(headerSel);
	var current = header ? Nav.text(header) : '';

	if (Nav.norm(current).indexOf(Nav.norm(activeChatName)) !== -1) {
		return; // Already viewing
	}

	console.log(TAG, 'Navigating to chat:', activeChatName);
	var result = await nav.openByName(activeChatName, { loose: true });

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

window.__QBridgeTGNav = {
	ensureNavigator: ensureNavigator,
	startActiveNav: startActiveNav,
	stopActiveNav: stopActiveNav,
	readList: function () {
		var nav = ensureNavigator();
		return nav ? nav.readList() : [];
	},
	openByName: function (name, opts) {
		var nav = ensureNavigator();
		return nav ? nav.openByName(name, opts)
			: Promise.resolve({ opened: false, reason: 'no navigator' });
	},
	diag: function () {
		var nav = ensureNavigator();
		return nav ? nav.diag()
			: { platform: 'TG', error: 'version not detected' };
	}
};

if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.onMessage) {
	chrome.runtime.onMessage.addListener(function (msg, sender, sendResponse) {
		if (msg.type === 'qbridge_navigate') {
			var nav = ensureNavigator();
			if (nav) {
				nav.openByName(msg.name, { loose: msg.loose }).then(sendResponse);
				return true;
			}
			sendResponse({ opened: false, reason: 'no navigator' });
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
			var n = ensureNavigator();
			sendResponse(n ? n.diag() : { error: 'version not detected' });
		}
	});
}

setTimeout(loadConfig, 2000);

console.log(TAG, 'Telegram active nav add-on loaded');

})();
