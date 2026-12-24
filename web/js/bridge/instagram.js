/**
 * Q.Bridge Instagram Web adapter
 *
 * Injected into www.instagram.com by the Chrome extension or a bookmarklet.
 *
 * Two modes:
 *
 * 1. Comment observation (pre-approval): Staff has the brand's pinned post
 *    open in a tab. The adapter watches for new comments matching the
 *    short-code pattern (6 alphanumeric chars) and reports username + code.
 *
 * 2. DM sidebar observation (post-approval): Watches the Direct inbox
 *    sidebar for incoming messages containing intent tokens or codes.
 *    This mode only works when the brand account is logged in.
 *
 * READ-ONLY. Never clicks, types, or synthesizes events.
 *
 * @param {string} BRIDGE_URL
 * @param {string} BRIDGE_TOKEN
 */
(function (BRIDGE_URL, BRIDGE_TOKEN) {
'use strict';

var ADAPTER_ID = 'ig-' + Math.random().toString(36).substr(2, 6);
var REPORT_ENDPOINT = BRIDGE_URL + '/Users/bridge/report';

// =========================================================================
// Utilities
// =========================================================================

function report(data) {
	data.platform = 'instagram';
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
		if (!r.ok) console.warn('[Q.Bridge/IG] report failed:', r.status);
		return r.json();
	}).then(function (result) {
		if (result && result.matched) {
			console.log('[Q.Bridge/IG] MATCH via ' + result.method + ': ' + data.identifier);
		}
	}).catch(function (err) {
		console.warn('[Q.Bridge/IG] report error:', err.message);
	});
}

function isShortCode(text) {
	return /^[A-Z0-9]{4,8}$/i.test(text.trim());
}

function isIntentToken(text) {
	return /^intent-[a-f0-9]{8,}$/i.test(text.trim());
}

// =========================================================================
// Comment observation
// =========================================================================

var seenComments = new Set();

/**
 * Extract username and text from a comment element.
 * Instagram renders comments in a list with:
 *   - A username link (a[href^="/"])
 *   - A text span
 *
 * The exact selectors change frequently, so we use multiple strategies.
 */
function processCommentNode(node) {
	if (!node || node.nodeType !== 1) return;

	// Strategy 1: Look for comment containers with username + text
	var comments = node.querySelectorAll
		? node.querySelectorAll('li, [role="button"]')
		: [];

	// Also check the node itself
	var allNodes = [node].concat(Array.from(comments));

	allNodes.forEach(function (el) {
		// Find a username link
		var usernameEl = el.querySelector('a[href^="/"][href$="/"]')
			|| el.querySelector('a[role="link"] span')
			|| el.querySelector('h3 a, h2 a');

		if (!usernameEl) return;

		var username = '';
		var href = usernameEl.getAttribute('href');
		if (href) {
			// Extract username from /username/ path
			var match = href.match(/^\/([^/?]+)\/?$/);
			if (match) username = match[1];
		}
		if (!username) {
			username = usernameEl.textContent.trim().replace(/^@/, '');
		}
		if (!username || username === 'explore' || username === 'direct') return;

		// Find the comment text — usually in a sibling or child span
		var textEl = el.querySelector('span[dir="auto"]')
			|| el.querySelector('span:not(:empty)');
		if (!textEl) return;

		var text = textEl.textContent.trim();
		if (!text) return;

		var key = username + ':' + text;
		if (seenComments.has(key)) return;
		seenComments.add(key);

		// Check if the comment text contains a short code
		// The code might be the entire comment or part of it
		var codeMatch = text.match(/\b([A-Z0-9]{4,8})\b/i);
		if (codeMatch && isShortCode(codeMatch[1])) {
			var postUrl = window.location.href;
			report({
				event: 'code_comment',
				identifier: username,
				code: codeMatch[1].toUpperCase(),
				postUrl: postUrl
			});
		}
	});
}

/**
 * Observe the comment section on a post page.
 */
function observeComments() {
	// Detect if we're on a post page (/p/ or /reel/)
	if (!/\/(p|reel)\//.test(window.location.pathname)) {
		return false;
	}

	// Find the comment list container
	// Instagram uses article > div > ul for comments
	var commentSection = document.querySelector('article ul')
		|| document.querySelector('[role="presentation"] ul')
		|| document.querySelector('main article');

	if (!commentSection) return false;

	// Process existing comments first
	processCommentNode(commentSection);

	var observer = new MutationObserver(function (mutations) {
		mutations.forEach(function (mutation) {
			mutation.addedNodes.forEach(processCommentNode);
		});
	});

	observer.observe(commentSection, { childList: true, subtree: true });
	console.log('[Q.Bridge/IG] Comment observer attached on ' + window.location.pathname);
	return true;
}

// =========================================================================
// DM sidebar observation (post-approval)
// =========================================================================

var seenDMs = new Set();

/**
 * Process a DM sidebar row for message previews containing codes.
 */
function processDMRow(node) {
	if (!node || node.nodeType !== 1) return;

	// Find the message preview and sender name
	var rows = node.querySelectorAll
		? [node].concat(Array.from(node.querySelectorAll('[role="listitem"], [role="row"]')))
		: [node];

	rows.forEach(function (row) {
		// The DM sidebar shows: sender name, message preview, timestamp
		var spans = row.querySelectorAll('span[dir="auto"]');
		if (spans.length < 2) return;

		var name = spans[0].textContent.trim();
		var preview = '';
		// The preview is usually the last short span
		for (var i = spans.length - 1; i >= 1; i--) {
			var t = spans[i].textContent.trim();
			if (t.length > 0 && t.length < 100) {
				preview = t;
				break;
			}
		}

		if (!preview || !name) return;

		var key = name + ':' + preview;
		if (seenDMs.has(key)) return;
		seenDMs.add(key);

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

/**
 * Observe the Direct inbox sidebar.
 */
function observeDMSidebar() {
	// Only on the /direct/ pages
	if (!/\/direct\//.test(window.location.pathname)) {
		return false;
	}

	var sidebar = document.querySelector('[role="list"]')
		|| document.querySelector('main [role="presentation"]');

	if (!sidebar) return false;

	var observer = new MutationObserver(function (mutations) {
		mutations.forEach(function (mutation) {
			mutation.addedNodes.forEach(processDMRow);
		});
	});

	observer.observe(sidebar, { childList: true, subtree: true });
	console.log('[Q.Bridge/IG] DM sidebar observer attached');
	return true;
}

// =========================================================================
// Main
// =========================================================================

function init() {
	var commentOk = observeComments();
	var dmOk = observeDMSidebar();

	if (!commentOk && !dmOk) {
		var retries = 0;
		var timer = setInterval(function () {
			if (!commentOk) commentOk = observeComments();
			if (!dmOk) dmOk = observeDMSidebar();
			if (commentOk || dmOk || ++retries >= 20) {
				clearInterval(timer);
			}
		}, 1000);
	}

	// Instagram is a SPA — watch for URL changes to re-attach observers
	var lastPath = window.location.pathname;
	setInterval(function () {
		if (window.location.pathname !== lastPath) {
			lastPath = window.location.pathname;
			// Wait a moment for the new page to render
			setTimeout(function () {
				observeComments();
				observeDMSidebar();
			}, 1500);
		}
	}, 500);
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
	setTimeout(init, 1000); // Instagram needs a moment after DOMContentLoaded
} else {
	document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 1000); });
}

console.log('[Q.Bridge/IG] Instagram adapter loaded — ' + ADAPTER_ID);

})(
	typeof BRIDGE_URL !== 'undefined' ? BRIDGE_URL : '',
	typeof BRIDGE_TOKEN !== 'undefined' ? BRIDGE_TOKEN : ''
);
