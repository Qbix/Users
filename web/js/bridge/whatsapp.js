/**
 * Q.Bridge WhatsApp Web adapter
 *
 * Injected into web.whatsapp.com by the Chrome extension or a bookmarklet.
 * Two operating modes:
 *
 *   1. JOIN DETECTION (first-time auth)
 *      Observes the DOM for group join system messages. When a user joins
 *      the brand's group, the adapter extracts their phone number and
 *      reports it. The server matches by timing against the provisioned
 *      Users_Intent.
 *
 *   2. MESSAGE DETECTION (re-auth)
 *      Watches for incoming DMs containing an auth token pattern
 *      (`auth:<hex>`). A returning user clicks a wa.me/<brand>?text=auth:<token>
 *      link, WhatsApp opens with the message pre-filled, user taps Send,
 *      and the extension sees the message arrive. The sender's phone number
 *      is the credential.
 *
 * Phone number resolution is MANDATORY — it is the credential. If the
 * adapter cannot resolve a phone number for a join or message event, it
 * reports the event with `phoneResolved: false` so the server knows not
 * to complete the intent.
 *
 * The adapter is primarily an observer. It can also type a reply into the
 * active chat when instructed by a signed SafeScript rule — for example,
 * sending "✓ Verified! Switch back to your browser" after a successful
 * auth match, so the person knows to return to Safari.
 *
 * @param {string} BRIDGE_URL  - e.g. "https://hebrews.app"
 * @param {string} BRIDGE_TOKEN - the staff member's bridge auth token
 */
(function (BRIDGE_URL, BRIDGE_TOKEN) {
'use strict';

var ADAPTER_ID = 'wa-' + Math.random().toString(36).substr(2, 6);
var REPORT_ENDPOINT = BRIDGE_URL + '/Users/bridge/report';

// =========================================================================
// Utilities
// =========================================================================

function report(data) {
	data.platform = 'whatsapp';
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
		if (!r.ok) console.warn('[Q.Bridge/WA] report failed:', r.status);
		return r.json();
	}).then(function (result) {
		if (result && result.matched) {
			console.log('[Q.Bridge/WA] MATCH via ' + result.method + ': ' + data.identifier);
		}
		// Send the report + response to background for rule evaluation
		if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.sendMessage) {
			chrome.runtime.sendMessage({
				type: 'bridge_report_result',
				eventData: data,
				serverResponse: result || {}
			});
		}
	}).catch(function (err) {
		console.warn('[Q.Bridge/WA] report error:', err.message);
	});
}

/**
 * Normalize a phone number: strip spaces, dashes, parens, keep + and digits.
 */
function normalizePhone(raw) {
	return raw.replace(/[^\d+]/g, '');
}

/**
 * Extract a phone number from text. WhatsApp system messages display
 * phone numbers in various locale formats with LTR/RTL marks.
 */
function extractPhone(text) {
	// Strip Unicode direction marks (U+200E, U+200F, U+202A-U+202E)
	var clean = text.replace(/[‎‏‪-‮]/g, '');
	var match = clean.match(/(\+[\d\s\-().]{7,20})/);
	return match ? normalizePhone(match[1]) : null;
}

/**
 * Check if a text node looks like a group join system message.
 * WhatsApp uses locale-specific phrasing but the key pattern is:
 * "{phone/name} joined using this group's invite link"
 * or "{phone/name} was added"
 */
function isJoinMessage(text) {
	var lower = text.toLowerCase();
	return lower.indexOf('joined') !== -1
		|| lower.indexOf('was added') !== -1
		|| lower.indexOf('se unió') !== -1    // Spanish
		|| lower.indexOf('a rejoint') !== -1  // French
		|| lower.indexOf('beigetreten') !== -1; // German
}

/**
 * Check if text looks like an intent token or short code.
 */
function isIntentToken(text) {
	return /^intent-[a-f0-9]{8,}$/i.test(text.trim());
}

function isShortCode(text) {
	return /^[A-Z0-9]{4,8}$/i.test(text.trim());
}

/**
 * Check if text is an auth-token message for re-auth.
 * Pattern: "auth:<hex>" — the prefilled message from a wa.me link.
 */
function isAuthToken(text) {
	return /^auth:[a-f0-9]{8,}$/i.test(text.trim());
}

/**
 * Extract the token from an auth message.
 */
function parseAuthToken(text) {
	var m = text.trim().match(/^auth:([a-f0-9]{8,})$/i);
	return m ? m[1] : null;
}

// =========================================================================
// Phone number resolution
// =========================================================================

/**
 * Attempt to resolve a phone number from WhatsApp's internal module system.
 * WhatsApp Web stores contact info in its RequireJS-like module store.
 * This tries the known paths; if WhatsApp changes them the fallback
 * is DOM extraction.
 */
function resolvePhoneFromModules(contactJid) {
	if (!contactJid) return null;

	// WhatsApp JIDs look like: 19175550142@s.whatsapp.net
	// The number is right there in the JID
	var m = contactJid.match(/^(\d+)@/);
	if (m) return '+' + m[1];
	return null;
}

/**
 * Try to extract a phone number from the contact info panel.
 * When a chat is open, the phone may appear in the header or
 * the contact info drawer.
 */
function resolvePhoneFromDOM(row) {
	if (!row) return null;

	// 1. Check data-id attribute on the message row (contains JID)
	var dataId = row.getAttribute('data-id');
	if (dataId) {
		// data-id format: "true_19175550142@s.whatsapp.net_3EB0..."
		var jidMatch = dataId.match(/(\d{7,15})@s\.whatsapp\.net/);
		if (jidMatch) return '+' + jidMatch[1];
	}

	// 2. Walk up to find a container with a data-id
	var container = row.closest('[data-id]');
	if (container) {
		var cid = container.getAttribute('data-id');
		var cidMatch = cid.match(/(\d{7,15})@s\.whatsapp\.net/);
		if (cidMatch) return '+' + cidMatch[1];
	}

	// 3. Check the copyable-text pre-plain-text attribute
	var copyable = row.querySelector('[data-pre-plain-text]');
	if (copyable) {
		var pre = copyable.getAttribute('data-pre-plain-text');
		// Format: "[HH:MM, M/D/YYYY] +1 917-555-0142: "
		var phone = extractPhone(pre);
		if (phone) return phone;
	}

	// 4. Look for a phone in the message sender area
	var senderEl = row.querySelector('[data-testid="msg-meta"] span[dir="auto"]');
	if (senderEl) {
		var phone2 = extractPhone(senderEl.textContent);
		if (phone2) return phone2;
	}

	return null;
}

/**
 * Try to get the phone number for the currently open DM conversation.
 * In a 1:1 chat, the header shows the contact name and sometimes
 * the phone. The chat info panel (if open) always shows it.
 */
function resolvePhoneFromChatHeader() {
	// Check the header for a phone number
	var header = document.querySelector('header span[dir="auto"][title]');
	if (header) {
		var title = header.getAttribute('title') || header.textContent || '';
		var phone = extractPhone(title);
		if (phone) return phone;
	}

	// Check the chat info drawer if it's open
	var infoPhone = document.querySelector(
		'[data-testid="contact-info-phone"] span'
		+ ', [data-testid="chat-info-drawer"] span[dir="ltr"]'
	);
	if (infoPhone) {
		var phone2 = extractPhone(infoPhone.textContent);
		if (phone2) return phone2;
	}

	return null;
}

/**
 * Mandatory phone resolution. Tries every method and returns
 * { phone, method } or { phone: null, method: 'none' }.
 */
function resolvePhone(opts) {
	opts = opts || {};

	// From JID (most reliable)
	if (opts.jid) {
		var fromJid = resolvePhoneFromModules(opts.jid);
		if (fromJid) return { phone: fromJid, method: 'jid' };
	}

	// From message row DOM attributes
	if (opts.row) {
		var fromRow = resolvePhoneFromDOM(opts.row);
		if (fromRow) return { phone: fromRow, method: 'dom-row' };
	}

	// From join system message text
	if (opts.text) {
		var fromText = extractPhone(opts.text);
		if (fromText) return { phone: fromText, method: 'text' };
	}

	// From chat header (for DMs)
	var fromHeader = resolvePhoneFromChatHeader();
	if (fromHeader) return { phone: fromHeader, method: 'header' };

	return { phone: null, method: 'none' };
}


// =========================================================================
// MODE 1: Group join detection (first-time auth)
// =========================================================================

var seenJoins = new Set();

/**
 * Process a potential system message node for group joins.
 */
function processJoinNode(node) {
	if (!node || !node.textContent) return;

	var text = node.textContent.trim();
	if (!isJoinMessage(text)) return;

	// Try to extract the JID from the row's data attributes
	var row = node.closest('[data-id]') || node.closest('[role="row"]');
	var jid = null;
	if (row) {
		var dataId = row.getAttribute('data-id');
		if (dataId) {
			var jidMatch = dataId.match(/(\d+@s\.whatsapp\.net)/);
			if (jidMatch) jid = jidMatch[1];
		}
	}

	var resolved = resolvePhone({ jid: jid, row: row, text: text });
	var phone = resolved.phone;

	// Dedup
	var key = (phone || text) + ':' + Math.floor(Date.now() / 1000);
	if (seenJoins.has(key)) return;
	seenJoins.add(key);

	// Get the group name from the header
	var groupName = '';
	var header = document.querySelector('header span[dir="auto"][title]');
	if (header) {
		groupName = header.getAttribute('title') || header.textContent || '';
	}

	report({
		event: 'group_join',
		identifier: phone || 'unknown',
		phoneResolved: !!phone,
		phoneMethod: resolved.method,
		groupName: groupName
	});

	if (!phone) {
		console.warn(
			'[Q.Bridge/WA] Join detected but phone not resolved for: ' + text
			+ ' — open their contact info so we can read it'
		);
	}
}


// =========================================================================
// MODE 2: Message detection (re-auth and codes)
// =========================================================================

var seenMessages = new Set();

/**
 * Process a message node for auth tokens and short codes.
 */
function processMessageNode(node) {
	if (!node || !node.textContent) return;

	var text = node.textContent.trim();
	if (text.length > 100) return;

	// Check for join messages first (mode 1)
	if (isJoinMessage(text)) {
		processJoinNode(node);
		return;
	}

	var row = node.closest('[data-id]')
		|| node.closest('[data-testid="msg-container"]')
		|| node.closest('[role="row"]');

	// --- Auth token detection (re-auth flow) ---
	if (isAuthToken(text)) {
		var token = parseAuthToken(text);
		if (token && !seenMessages.has(token)) {
			seenMessages.add(token);

			// For auth messages in a DM, the sender IS the person re-authenticating.
			// Their phone is the credential.
			var jid = null;
			if (row) {
				var dataId = row.getAttribute('data-id');
				if (dataId) {
					var jidMatch = dataId.match(/(\d+@s\.whatsapp\.net)/);
					if (jidMatch) jid = jidMatch[1];
				}
			}

			var resolved = resolvePhone({ jid: jid, row: row });

			report({
				event: 'auth_message',
				identifier: resolved.phone || 'unknown',
				phoneResolved: !!resolved.phone,
				phoneMethod: resolved.method,
				token: token,
				messageText: text
			});

			if (!resolved.phone) {
				console.warn(
					'[Q.Bridge/WA] Auth token received but phone not resolved'
					+ ' — open their contact info so we can read it'
				);
			}
		}
		return;
	}

	// --- Intent token detection ---
	if (isIntentToken(text)) {
		var sender = getSenderFromBubble(node);
		if (!seenMessages.has(text)) {
			seenMessages.add(text);

			var resolved2 = resolvePhone({ row: row });
			report({
				event: 'code_received',
				identifier: resolved2.phone || sender,
				phoneResolved: !!resolved2.phone,
				phoneMethod: resolved2.method,
				messageText: text
			});
		}
		return;
	}

	// --- Short code detection ---
	if (isShortCode(text)) {
		var sender2 = getSenderFromBubble(node);
		if (!seenMessages.has(text + sender2)) {
			seenMessages.add(text + sender2);

			var resolved3 = resolvePhone({ row: row });
			report({
				event: 'code_received',
				identifier: resolved3.phone || sender2,
				phoneResolved: !!resolved3.phone,
				phoneMethod: resolved3.method,
				messageText: text,
				code: text
			});
		}
	}
}

/**
 * Try to extract the sender's phone/name from a chat bubble's context.
 * In group chats, the sender name appears above the bubble.
 */
function getSenderFromBubble(node) {
	var row = node.closest('[data-testid="msg-container"]')
		|| node.closest('[role="row"]')
		|| node.closest('.message-in, .message-out');
	if (!row) return 'unknown';

	// First try to get the phone from the row
	var phone = resolvePhoneFromDOM(row);
	if (phone) return phone;

	// Fall back to contact name
	var contact = row.querySelector('[data-testid="msg-meta"] span[dir="auto"]')
		|| row.querySelector('.copyable-text[data-pre-plain-text]');
	if (contact) {
		var pre = contact.getAttribute('data-pre-plain-text');
		if (pre) {
			var nameMatch = pre.match(/\]\s*([^:]+):/);
			if (nameMatch) return nameMatch[1].trim();
		}
		return contact.textContent.trim();
	}

	return 'unknown';
}


// =========================================================================
// DOM observation: sidebar (conversation list)
// =========================================================================

var seenSidebar = new Set();

/**
 * Process a sidebar conversation row for message previews containing
 * auth tokens, intent tokens, or short codes.
 */
function processSidebarRow(node) {
	if (!node || !node.textContent) return;

	// Find the last message preview text
	var preview = node.querySelector('[data-testid="last-msg-status"] span[dir="auto"]')
		|| node.querySelector('span[dir="auto"][title]')
		|| node.querySelector('.aumms, ._11JPr');

	if (!preview) return;
	var text = (preview.getAttribute('title') || preview.textContent || '').trim();
	if (!text || text.length > 100) return;

	// Get the contact name from the sidebar row
	var nameEl = node.querySelector('[data-testid="cell-frame-title"] span[dir="auto"]')
		|| node.querySelector('span[dir="auto"][title]');
	var name = nameEl ? (nameEl.getAttribute('title') || nameEl.textContent || '').trim() : 'unknown';

	var key = name + ':' + text;
	if (seenSidebar.has(key)) return;
	seenSidebar.add(key);

	// Auth token (re-auth flow)
	if (isAuthToken(text)) {
		var token = parseAuthToken(text);
		// In sidebar, the contact name may be a phone number
		var phone = extractPhone(name);
		report({
			event: 'auth_message',
			identifier: phone || name,
			phoneResolved: !!phone,
			phoneMethod: phone ? 'sidebar-name' : 'none',
			token: token,
			messageText: text,
			source: 'sidebar'
		});
		return;
	}

	if (isIntentToken(text) || isShortCode(text)) {
		var phone2 = extractPhone(name);
		report({
			event: 'code_received',
			identifier: phone2 || name,
			phoneResolved: !!phone2,
			phoneMethod: phone2 ? 'sidebar-name' : 'none',
			messageText: text,
			code: isShortCode(text) ? text : undefined,
			source: 'sidebar'
		});
	}
}


// =========================================================================
// Observer setup
// =========================================================================

var chatObserver = null;
var sidebarObserver = null;

/**
 * Find the chat message list and attach an observer.
 */
function observeChat() {
	var chatPanel = document.querySelector('[data-testid="conversation-panel-messages"]')
		|| document.querySelector('#main [role="region"]')
		|| document.querySelector('#main .copyable-area');

	if (!chatPanel) return false;

	if (chatObserver) chatObserver.disconnect();

	chatObserver = new MutationObserver(function (mutations) {
		mutations.forEach(function (mutation) {
			mutation.addedNodes.forEach(function (node) {
				if (node.nodeType !== 1) return;

				var rows = node.querySelectorAll
					? [node].concat(Array.from(node.querySelectorAll('[role="row"], [data-testid="msg-container"]')))
					: [node];

				rows.forEach(processMessageNode);
			});
		});
	});

	chatObserver.observe(chatPanel, { childList: true, subtree: true });
	console.log('[Q.Bridge/WA] Chat observer attached');
	return true;
}

/**
 * Find the sidebar conversation list and attach an observer.
 */
function observeSidebar() {
	var sidebar = document.querySelector('[data-testid="chat-list"]')
		|| document.querySelector('#pane-side [role="grid"]')
		|| document.querySelector('#pane-side');

	if (!sidebar) return false;

	if (sidebarObserver) sidebarObserver.disconnect();

	sidebarObserver = new MutationObserver(function (mutations) {
		mutations.forEach(function (mutation) {
			mutation.addedNodes.forEach(function (node) {
				if (node.nodeType !== 1) return;
				var rows = node.querySelectorAll
					? [node].concat(Array.from(node.querySelectorAll('[data-testid="cell-frame-container"], [role="listitem"]')))
					: [node];
				rows.forEach(processSidebarRow);
			});

			if (mutation.type === 'characterData' || mutation.type === 'attributes') {
				var row = mutation.target.closest
					? mutation.target.closest('[data-testid="cell-frame-container"], [role="listitem"]')
					: null;
				if (row) processSidebarRow(row);
			}
		});
	});

	sidebarObserver.observe(sidebar, {
		childList: true,
		subtree: true,
		characterData: true
	});
	console.log('[Q.Bridge/WA] Sidebar observer attached');
	return true;
}

/**
 * Main initialization. Retries until both panels are found.
 */
function init() {
	var chatOk = observeChat();
	var sidebarOk = observeSidebar();

	if (!chatOk || !sidebarOk) {
		var retries = 0;
		var maxRetries = 30;
		var timer = setInterval(function () {
			if (!chatOk) chatOk = observeChat();
			if (!sidebarOk) sidebarOk = observeSidebar();

			if ((chatOk && sidebarOk) || ++retries >= maxRetries) {
				clearInterval(timer);
				if (!chatOk && !sidebarOk) {
					console.error('[Q.Bridge/WA] Could not find chat or sidebar panels after ' + maxRetries + 's');
				}
			}
		}, 1000);
	}

	// Re-attach when the active chat changes
	var mainObserver = new MutationObserver(function () {
		if (!chatObserver || !document.querySelector('[data-testid="conversation-panel-messages"]')) {
			observeChat();
		}
	});
	var main = document.getElementById('main') || document.getElementById('app');
	if (main) {
		mainObserver.observe(main, { childList: true, subtree: false });
	}
}

// =========================================================================
// Start
// =========================================================================

if (document.readyState === 'complete' || document.readyState === 'interactive') {
	init();
} else {
	document.addEventListener('DOMContentLoaded', init);
}

// =========================================================================
// Rule actions: reply into the active chat
// =========================================================================

/**
 * Type text into the WhatsApp Web compose box and send it.
 * This is called only when a signed SafeScript rule returns
 * { type: 'reply', text: '...' }. The rule was verified before
 * it was cached, so the text is brand-controlled.
 */
function typeAndSend(text) {
	var input = document.querySelector(
		'[data-testid="conversation-compose-box-input"]'
		+ ', footer [contenteditable="true"]'
		+ ', #main [contenteditable="true"][role="textbox"]'
	);
	if (!input) {
		console.warn('[Q.Bridge/WA] Cannot find compose box for reply');
		return false;
	}

	// Focus and set text via execCommand (works with React/contenteditable)
	input.focus();
	document.execCommand('selectAll', false, null);
	document.execCommand('insertText', false, text);

	// Dispatch input event so WhatsApp enables the send button
	input.dispatchEvent(new InputEvent('input', { bubbles: true }));

	// Find and click the send button after a tick
	setTimeout(function () {
		var sendBtn = document.querySelector(
			'[data-testid="send"]'
			+ ', button[aria-label="Send"]'
			+ ', span[data-icon="send"]'
		);
		if (sendBtn) {
			sendBtn.closest('button') && (sendBtn = sendBtn.closest('button'));
			sendBtn.click();
			console.log('[Q.Bridge/WA] Sent rule reply:', text.substr(0, 40));
		} else {
			console.warn('[Q.Bridge/WA] Send button not found');
		}
	}, 200);

	return true;
}

// Listen for reply instructions from the background script (via rules)
if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.onMessage) {
	chrome.runtime.onMessage.addListener(function (msg) {
		if (msg && msg.type === 'qbridge_reply' && msg.text) {
			typeAndSend(msg.text);
		}
	});
}

console.log('[Q.Bridge/WA] WhatsApp adapter loaded (join + message auth + rules) — ' + ADAPTER_ID);

})(
	typeof BRIDGE_URL !== 'undefined' ? BRIDGE_URL : '',
	typeof BRIDGE_TOKEN !== 'undefined' ? BRIDGE_TOKEN : ''
);
