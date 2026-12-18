/**
 * Q.Bridge Instagram active navigation add-on
 *
 * Loaded AFTER nav-utils.js and instagram.js.
 * Two active modes:
 *
 * 1. DM navigation — scrolls the Direct inbox sidebar to find and open
 *    a specific conversation, ensuring the passive adapter sees new
 *    messages containing intent tokens or short codes.
 *
 * 2. Post navigation — navigates to the brand's post URL so the comment
 *    observer picks up new code-bearing comments.
 *
 * Instagram is React-based, so plain el.click() works (no need for the
 * full pointer/mouse sequence Meta platforms need).
 *
 * Configuration (chrome.storage.local or globals):
 *   BRIDGE_DM_NAME       — DM thread to monitor (username or display name)
 *   BRIDGE_POST_URL      — post URL to navigate to for comment watching
 *   BRIDGE_POLL_INTERVAL — seconds between checks (default 30)
 *   BRIDGE_ACTIVE_NAV    — set to true to enable
 */
(function () {
'use strict';

var Nav = window.__QBridgeNav;
if (!Nav) {
	console.warn('[Q.Bridge/IG-Nav] nav-utils.js not loaded — skipping active nav');
	return;
}

var TAG = '[Q.Bridge/IG-Nav]';

// =========================================================================
// Instagram DM sidebar navigator
// =========================================================================

/**
 * Find the DM thread list.
 * Instagram Direct uses [role="list"] or a presentation wrapper inside /direct/.
 */
function findGrid() {
	if (!/\/direct\//.test(window.location.pathname)) return null;

	return document.querySelector('[role="listbox"]')
		|| document.querySelector('[role="list"]')
		|| document.querySelector('main [role="presentation"] div[style]')
		|| null;
}

/**
 * Parse a DM sidebar row.
 * Instagram renders threads with span[dir="auto"] elements:
 *   - First span = sender name
 *   - Later spans = message preview, timestamp
 */
function parseRow(row) {
	var spans = row.querySelectorAll('span[dir="auto"]');
	if (spans.length < 1) return null;

	var name = spans[0] ? spans[0].textContent.trim() : null;
	if (!name) return null;

	// Find preview text — usually the last short span
	var preview = null;
	for (var i = spans.length - 1; i >= 1; i--) {
		var t = spans[i].textContent.trim();
		if (t.length > 0 && t.length < 100) {
			preview = t;
			break;
		}
	}

	// Try to get username from a link
	var link = row.querySelector('a[href*="/direct/t/"]');
	var threadId = null;
	if (link) {
		var m = link.getAttribute('href').match(/\/direct\/t\/(\d+)/);
		if (m) threadId = m[1];
	}

	return {
		kind: 'dm',
		key: 'dm:' + (threadId || name),
		title: name,
		threadId: threadId,
		preview: preview,
		avatar: Nav.avatar(row)
	};
}

function clickTarget(rec) {
	// Click the link or the row itself
	var link = rec._el.querySelector('a[href*="/direct/"]');
	return link || rec._el;
}

function getBeforeState() {
	return {
		pathname: window.location.pathname,
		headerText: (function () {
			var h = document.querySelector('header h1, [role="heading"]');
			return h ? Nav.text(h) : null;
		})()
	};
}

async function waitOpen(rec, before) {
	var t0 = performance.now();
	while (performance.now() - t0 < 3000) {
		// Instagram navigates to /direct/t/{id}/ when a thread opens
		if (window.location.pathname !== before.pathname) {
			return { opened: true, path: window.location.pathname };
		}
		// Or the right panel content changes
		var msgArea = document.querySelector('[role="main"] [class*="message"]')
			|| document.querySelector('[role="main"] form');
		if (msgArea) {
			return { opened: true, path: window.location.pathname };
		}
		await Nav.sleep(100);
	}
	return { opened: false };
}

var dmNavigator = Nav.create({
	tag: 'IG-DM',
	findGrid: findGrid,
	parseRow: parseRow,
	rowSelector: '[role="listitem"], [role="row"], a[href*="/direct/t/"]',
	clickTarget: clickTarget,
	getBeforeState: getBeforeState,
	waitOpen: waitOpen,
	clickMethod: 'click'  // React handles standard clicks
});

// =========================================================================
// Active polling
// =========================================================================

var pollTimer = null;
var activeDMName = null;
var activePostUrl = null;

/**
 * Navigate to the configured DM thread.
 */
async function pollDM() {
	if (!activeDMName) return;

	// Make sure we're on /direct/
	if (!/\/direct\//.test(window.location.pathname)) {
		// Navigate to inbox first
		window.location.href = '/direct/inbox/';
		return; // will re-poll on next interval
	}

	console.log(TAG, 'Checking DM thread:', activeDMName);
	var result = await dmNavigator.openByName(activeDMName, { loose: true });

	if (result.opened) {
		console.log(TAG, 'Opened DM:', result.title || activeDMName);
	} else {
		console.warn(TAG, 'Could not open DM:', activeDMName);
	}
}

/**
 * Navigate to the configured post URL for comment observation.
 */
function pollPost() {
	if (!activePostUrl) return;

	// Check if we're already on this post
	if (window.location.href.indexOf(activePostUrl) !== -1) return;

	// Navigate — the SPA URL change detector in the passive adapter
	// will re-attach the comment observer
	console.log(TAG, 'Navigating to post:', activePostUrl);
	window.location.href = activePostUrl;
}

function startActiveNav(opts) {
	opts = opts || {};
	activeDMName = opts.dmName || null;
	activePostUrl = opts.postUrl || null;
	var intervalSec = opts.interval || 30;

	if (pollTimer) clearInterval(pollTimer);

	// Run immediately
	if (activeDMName) pollDM();
	else if (activePostUrl) pollPost();

	pollTimer = setInterval(function () {
		if (activeDMName) pollDM();
		else if (activePostUrl) pollPost();
	}, intervalSec * 1000);

	console.log(TAG, 'Active nav started — dm:', activeDMName,
		'post:', activePostUrl, 'interval:', intervalSec + 's');
}

function stopActiveNav() {
	if (pollTimer) clearInterval(pollTimer);
	pollTimer = null;
	activeDMName = null;
	activePostUrl = null;
	console.log(TAG, 'Active nav stopped');
}

// =========================================================================
// Configuration
// =========================================================================

function loadConfig() {
	if (typeof chrome !== 'undefined' && chrome.storage && chrome.storage.local) {
		chrome.storage.local.get(
			['BRIDGE_DM_NAME', 'BRIDGE_POST_URL', 'BRIDGE_POLL_INTERVAL', 'BRIDGE_ACTIVE_NAV'],
			function (cfg) {
				if (cfg.BRIDGE_ACTIVE_NAV && (cfg.BRIDGE_DM_NAME || cfg.BRIDGE_POST_URL)) {
					startActiveNav({
						dmName: cfg.BRIDGE_DM_NAME,
						postUrl: cfg.BRIDGE_POST_URL,
						interval: cfg.BRIDGE_POLL_INTERVAL || 30
					});
				}
			}
		);
	}
	if (typeof BRIDGE_DM_NAME !== 'undefined' && BRIDGE_DM_NAME) {
		startActiveNav({
			dmName: BRIDGE_DM_NAME,
			postUrl: typeof BRIDGE_POST_URL !== 'undefined' ? BRIDGE_POST_URL : null,
			interval: typeof BRIDGE_POLL_INTERVAL !== 'undefined' ? BRIDGE_POLL_INTERVAL : 30
		});
	}
}

// =========================================================================
// Expose API
// =========================================================================

window.__QBridgeIGNav = {
	navigator: dmNavigator,
	startActiveNav: startActiveNav,
	stopActiveNav: stopActiveNav,
	readList: dmNavigator.readList,
	openByName: dmNavigator.openByName,
	diag: dmNavigator.diag
};

if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.onMessage) {
	chrome.runtime.onMessage.addListener(function (msg, sender, sendResponse) {
		if (msg.type === 'qbridge_navigate') {
			dmNavigator.openByName(msg.name, { loose: msg.loose })
				.then(sendResponse);
			return true;
		}
		if (msg.type === 'qbridge_start_active') {
			startActiveNav(msg);
			sendResponse({ ok: true });
		}
		if (msg.type === 'qbridge_stop_active') {
			stopActiveNav();
			sendResponse({ ok: true });
		}
		if (msg.type === 'qbridge_nav_diag') {
			sendResponse(dmNavigator.diag());
		}
	});
}

setTimeout(loadConfig, 3000);

console.log(TAG, 'Instagram active nav add-on loaded');

})();
