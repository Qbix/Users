/**
 * Q.Users.Bridge Core — adapter interface, report pipeline, event bus.
 *
 * Every platform adapter implements the Q.Users.Bridge.Adapter interface.
 * The core handles:
 *   - Adapter registration and lifecycle
 *   - Report pipeline (POST to server, relay to background for playbook)
 *   - Event deduplication
 *   - Reply dispatch (typeAndSend via adapter)
 *   - Identity resolution chain
 *
 * @namespace Q.Users.Bridge
 */
'use strict';

var Q = window.Q || {}; window.Q = Q;
Q.Users = Q.Users || {};

Q.Users.Bridge = (function () {

	var TAG = '[Q.Users.Bridge]';
	var config = {
		bridgeUrl: '',
		bridgeToken: '',
		adapterId: 'qb-' + Math.random().toString(36).substr(2, 6)
	};
	var activeAdapter = null;
	var seen = {}; // dedup: key -> timestamp

	// =====================================================================
	// Adapter interface
	// =====================================================================

	/**
	 * @typedef {Object} Adapter
	 * @property {string} platform - Platform identifier
	 *
	 * @property {function(): boolean} detect
	 *   Return true if this adapter matches the current page.
	 *
	 * @property {function(): Element|null} findCompose
	 *   Return the compose box element (contenteditable or textarea).
	 *
	 * @property {function(): Element|null} findMessageList
	 *   Return the scrollable message list container.
	 *
	 * @property {function(callback): MutationObserver|null} observeMessages
	 *   Observe new messages. callback receives { sender, text, time, id, node }.
	 *   Return the MutationObserver (or null if not found).
	 *
	 * @property {function(node): ParsedMessage|null} parseMessage
	 *   Parse a DOM node into { sender, text, time, id }.
	 *
	 * @property {function(node): Identity} resolveIdentity
	 *   Extract the sender's identity from a message node.
	 *   Returns { id: string, method: string }.
	 *
	 * @property {function(text): boolean} typeAndSend
	 *   Type text into compose and send. Return true on success.
	 *
	 * @property {function(): Element|null} [findSidebar]
	 *   Optional: find the conversation list sidebar.
	 *
	 * @property {function(callback): MutationObserver|null} [observeSidebar]
	 *   Optional: observe sidebar changes.
	 *
	 * @property {function(): Element|null} [pierceShadow]
	 *   Optional: return the shadow root if the platform uses shadow DOM.
	 */

	// =====================================================================
	// Report pipeline
	// =====================================================================

	function report(data) {
		if (!activeAdapter) return;

		data.platform = activeAdapter.platform;
		data.adapterId = config.adapterId;
		data.timestamp = data.timestamp || Math.floor(Date.now() / 1000);

		// Dedup
		var dedupKey = data.event + ':' + (data.identifier || '') + ':'
			+ (data.code || data.token || data.messageText || '');
		if (seen[dedupKey] && (Date.now() - seen[dedupKey]) < 5000) return;
		seen[dedupKey] = Date.now();

		// Clean old dedup entries
		var now = Date.now();
		for (var k in seen) {
			if (now - seen[k] > 60000) delete seen[k];
		}

		var url = config.bridgeUrl + '/Users/bridge/report';
		fetch(url, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Authorization': 'Bearer ' + config.bridgeToken
			},
			body: JSON.stringify(data)
		}).then(function (r) {
			if (!r.ok) console.warn(TAG, 'report failed:', r.status);
			return r.json();
		}).then(function (result) {
			if (result && result.matched) {
				console.log(TAG, 'MATCH via', result.method + ':', data.identifier);
			}
			// Relay to background for playbook evaluation
			if (typeof chrome !== 'undefined' && chrome.runtime) {
				chrome.runtime.sendMessage({
					type: 'bridge_report_result',
					eventData: data,
					serverResponse: result || {}
				});
			}
		}).catch(function (err) {
			console.warn(TAG, 'report error:', err.message);
		});
	}

	// =====================================================================
	// Message pattern matching
	// =====================================================================

	function isAuthToken(text) {
		return /^auth:[a-f0-9]{8,}$/i.test(text.trim());
	}

	function parseAuthToken(text) {
		var m = text.trim().match(/^auth:([a-f0-9]{8,})$/i);
		return m ? m[1] : null;
	}

	function isIntentToken(text) {
		return /^intent-[a-f0-9]{8,}$/i.test(text.trim());
	}

	function isShortCode(text) {
		return /^[A-Z0-9]{4,8}$/i.test(text.trim());
	}

	function isJoinMessage(text) {
		var lower = text.toLowerCase();
		return lower.indexOf('joined') !== -1
			|| lower.indexOf('was added') !== -1
			|| lower.indexOf('se unió') !== -1
			|| lower.indexOf('a rejoint') !== -1
			|| lower.indexOf('beigetreten') !== -1;
	}

	function isVerifyCode(text) {
		return /^verify-[a-f0-9]{4,}$/i.test(text.trim());
	}

	// =====================================================================
	// Message handler — called by adapters
	// =====================================================================

	/**
	 * Process a parsed message from any adapter.
	 * Routes to the appropriate event type and reports.
	 *
	 * @param {Object} msg - { sender, text, time, id, node }
	 */
	function handleMessage(msg) {
		if (!msg || !msg.text) return;
		var text = msg.text.trim();
		if (text.length > 500) return;

		// Resolve identity through the adapter
		var identity = { id: msg.sender || 'unknown', method: 'sender' };
		if (activeAdapter && activeAdapter.resolveIdentity && msg.node) {
			var resolved = activeAdapter.resolveIdentity(msg.node);
			if (resolved && resolved.id) identity = resolved;
		}

		// Join detection
		if (isJoinMessage(text)) {
			report({
				event: 'group_join',
				identifier: identity.id,
				identityMethod: identity.method,
				messageText: text
			});
			return;
		}

		// Auth token (re-auth)
		if (isAuthToken(text)) {
			report({
				event: 'auth_message',
				identifier: identity.id,
				identityMethod: identity.method,
				token: parseAuthToken(text),
				messageText: text
			});
			return;
		}

		// Verify code (timing collision resolution)
		if (isVerifyCode(text)) {
			report({
				event: 'verify_code',
				identifier: identity.id,
				identityMethod: identity.method,
				code: text.trim(),
				messageText: text
			});
			return;
		}

		// Intent token
		if (isIntentToken(text)) {
			report({
				event: 'code_received',
				identifier: identity.id,
				identityMethod: identity.method,
				messageText: text
			});
			return;
		}

		// Short code
		if (isShortCode(text)) {
			report({
				event: 'code_received',
				identifier: identity.id,
				identityMethod: identity.method,
				code: text.trim(),
				messageText: text
			});
		}
	}

	// =====================================================================
	// Reply dispatch
	// =====================================================================

	function sendReply(text) {
		if (!activeAdapter || !activeAdapter.typeAndSend) {
			console.warn(TAG, 'No adapter or typeAndSend not implemented');
			return false;
		}
		return activeAdapter.typeAndSend(text);
	}

	// Listen for reply instructions from background
	if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.onMessage) {
		chrome.runtime.onMessage.addListener(function (msg) {
			if (msg && msg.type === 'qbridge_reply' && msg.text) {
				sendReply(msg.text);
			}
		});
	}

	// =====================================================================
	// Adapter registration
	// =====================================================================

	var adapters = [];

	function register(adapter) {
		if (!adapter || !adapter.platform || !adapter.detect) {
			console.warn(TAG, 'Invalid adapter — needs platform and detect()');
			return;
		}
		adapters.push(adapter);
	}

	// =====================================================================
	// Initialization
	// =====================================================================

	function start(cfg) {
		config.bridgeUrl = cfg.bridgeUrl || '';
		config.bridgeToken = cfg.bridgeToken || '';

		// Find the matching adapter
		for (var i = 0; i < adapters.length; i++) {
			if (adapters[i].detect()) {
				activeAdapter = adapters[i];
				break;
			}
		}

		if (!activeAdapter) {
			console.log(TAG, 'No adapter matched this page');
			return false;
		}

		console.log(TAG, 'Using', activeAdapter.platform, 'adapter');

		// Start observing — retry until DOM is ready
		var retries = 0;
		var maxRetries = 30;
		var observing = false;

		function tryObserve() {
			if (observing) return;

			var observer = activeAdapter.observeMessages(handleMessage);
			if (observer) {
				observing = true;
				console.log(TAG, activeAdapter.platform, 'message observer attached');

				// Also observe sidebar if supported
				if (activeAdapter.observeSidebar) {
					activeAdapter.observeSidebar(function (preview) {
						handleMessage(preview);
					});
				}
				return;
			}

			if (++retries < maxRetries) {
				setTimeout(tryObserve, 1000);
			} else {
				console.warn(TAG, 'Could not attach observer after', maxRetries, 'retries');
			}
		}

		if (document.readyState === 'complete' || document.readyState === 'interactive') {
			tryObserve();
		} else {
			document.addEventListener('DOMContentLoaded', tryObserve);
		}

		return true;
	}

	function getAdapter() { return activeAdapter; }
	function getConfig() { return config; }

	return {
		register: register,
		start: start,
		report: report,
		handleMessage: handleMessage,
		sendReply: sendReply,
		getAdapter: getAdapter,
		getConfig: getConfig,
		// Expose matchers for adapters
		isAuthToken: isAuthToken,
		parseAuthToken: parseAuthToken,
		isIntentToken: isIntentToken,
		isShortCode: isShortCode,
		isJoinMessage: isJoinMessage,
		isVerifyCode: isVerifyCode
	};

})();
