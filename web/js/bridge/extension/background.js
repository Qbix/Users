/**
 * Q.Users.Bridge background service worker (Manifest V3)
 *
 * Responsibilities:
 * 1. Track active adapters across tabs
 * 2. Manage the OCP-signed playbook
 * 3. Evaluate SafeScript handlers on report results
 * 4. Dispatch actions (reply, notify, log)
 * 5. Badge with active adapter count
 */
'use strict';

// Initialize Q namespace for service worker context
var Q = self.Q || {}; self.Q = Q;
Q.Users = Q.Users || {};
Q.Users.Bridge = Q.Users.Bridge || {};

// Load OCP verification and playbook engine
try {
	importScripts('ocp.js', 'playbook.js');
} catch (e) {
	console.warn('[Q.Users.Bridge] Could not load OCP/playbook:', e.message);
}

var MAX_LOG = 200;
var adapters = {};
var eventLog = [];

// =========================================================================
// Badge
// =========================================================================

function updateBadge() {
	var count = Object.keys(adapters).length;
	chrome.action.setBadgeText({ text: count > 0 ? String(count) : '' });
	chrome.action.setBadgeBackgroundColor({ color: count > 0 ? '#4CAF50' : '#9E9E9E' });
}

// =========================================================================
// Event log
// =========================================================================

function logEntry(entry) {
	entry.id = Date.now().toString(36) + Math.random().toString(36).substr(2, 4);
	entry.receivedAt = Date.now();
	eventLog.unshift(entry);
	if (eventLog.length > MAX_LOG) eventLog.length = MAX_LOG;
	chrome.storage.local.set({ eventLog: eventLog });
}

// =========================================================================
// Tab lifecycle
// =========================================================================

chrome.tabs.onRemoved.addListener(function (tabId) {
	if (adapters[tabId]) { delete adapters[tabId]; updateBadge(); }
});

chrome.tabs.onUpdated.addListener(function (tabId, change) {
	if (change.status === 'loading' && adapters[tabId]) {
		delete adapters[tabId]; updateBadge();
	}
});

// =========================================================================
// Playbook evaluation
// =========================================================================

async function evaluatePlaybook(eventData, tabId) {
	if (!Q.Users.Bridge.Playbook) return;

	var stored = {};
	try {
		stored = await chrome.storage.local.get(['bridgeUrl', 'bridgeBrandNumber']);
	} catch (e) {}

	var config = {
		bridgeUrl: stored.bridgeUrl || '',
		brandNumber: stored.bridgeBrandNumber || ''
	};

	var actions = await Q.Users.Bridge.Playbook.evaluate(eventData, config);

	for (var i = 0; i < actions.length; i++) {
		await dispatchAction(actions[i], tabId);
	}
}

async function dispatchAction(action, tabId) {
	switch (action.type) {
		case 'reply':
			if (tabId) {
				if (action.delay > 0) {
					await new Promise(function (r) { setTimeout(r, action.delay); });
				}
				chrome.tabs.sendMessage(tabId, {
					type: 'qbridge_reply',
					text: action.text
				});
			}
			logEntry({ type: 'playbook_action', action: 'reply', text: action.text });
			break;

		case 'notify':
			chrome.notifications.create({
				type: 'basic',
				iconUrl: 'icons/icon128.png',
				title: action.title || 'Q.Users.Bridge',
				message: action.body || ''
			});
			logEntry({ type: 'playbook_action', action: 'notify', title: action.title });
			break;

		case 'log':
			console.log('[Q.Users.Bridge/Playbook]', action.message || '');
			break;
	}
}

// =========================================================================
// Message handling
// =========================================================================

chrome.runtime.onMessage.addListener(function (msg, sender, sendResponse) {
	if (!msg || !msg.type) return;

	switch (msg.type) {

		case 'adapter_loaded':
			if (sender.tab && sender.tab.id) {
				adapters[sender.tab.id] = {
					platform: msg.platform || 'auto',
					host: msg.host,
					loadedAt: Date.now()
				};
				updateBadge();
				logEntry({ type: 'adapter_loaded', host: msg.host, tabId: sender.tab.id });
			}
			break;

		case 'bridge_report_result':
			var merged = Object.assign({}, msg.eventData || {}, msg.serverResponse || {});

			// Install playbook if the server included one
			if (msg.serverResponse && msg.serverResponse.playbook
				&& typeof Q !== 'undefined' && Q.Users.Bridge && Q.Users.Bridge.Playbook) {
				Q.Users.Bridge.Playbook.install(msg.serverResponse.playbook);
			}

			evaluatePlaybook(merged, sender.tab ? sender.tab.id : null);
			logEntry({
				type: 'report',
				platform: (msg.eventData || {}).platform || 'unknown',
				event: (msg.eventData || {}).event,
				identifier: (msg.eventData || {}).identifier
			});
			break;

		case 'get_status':
			sendResponse({ adapters: adapters, logCount: eventLog.length });
			return true;

		case 'get_log':
			sendResponse({
				entries: eventLog.slice(0, msg.limit || 50),
				total: eventLog.length
			});
			return true;

		case 'clear_log':
			eventLog = [];
			chrome.storage.local.set({ eventLog: [] });
			sendResponse({ ok: true });
			return true;

		case 'test_connection':
			testConnection(msg.bridgeUrl, msg.bridgeToken)
				.then(function (r) { sendResponse(r); })
				.catch(function (e) { sendResponse({ ok: false, error: e.message }); });
			return true;

		// ── Playbook management ──────────────────────────────────────

		case 'qbridge_fetch_public_key':
			if (typeof Q !== 'undefined' && Q.Users.Bridge && Q.Users.Bridge.Playbook) {
				Q.Users.Bridge.Playbook.fetchPublicKey(msg.bridgeUrl).then(function (algo) {
					sendResponse({ ok: !!algo, algorithm: algo });
				});
				return true;
			}
			break;

		case 'qbridge_fetch_playbook':
			if (typeof Q !== 'undefined' && Q.Users.Bridge && Q.Users.Bridge.Playbook) {
				Q.Users.Bridge.Playbook.fetch(msg.bridgeUrl, msg.bridgeToken).then(function (ok) {
					var pb = Q.Users.Bridge.Playbook.getPlaybook();
					sendResponse({
						ok: ok,
						playbook: pb ? {
							key: pb.key,
							version: pb.version,
							handlers: Object.keys(pb.handlers || {}),
							languages: Object.keys(pb.text || {})
						} : null
					});
				});
				return true;
			}
			break;

		case 'qbridge_get_playbook':
			if (typeof Q !== 'undefined' && Q.Users.Bridge && Q.Users.Bridge.Playbook) {
				var pb = Q.Users.Bridge.Playbook.getPlaybook();
				sendResponse({
					playbook: pb ? {
						key: pb.key,
						version: pb.version,
						handlers: Object.keys(pb.handlers || {}),
						languages: Object.keys(pb.text || {})
					} : null
				});
			} else {
				sendResponse({ playbook: null });
			}
			return true;

		case 'qbridge_install_playbook':
			if (typeof Q !== 'undefined' && Q.Users.Bridge && Q.Users.Bridge.Playbook) {
				Q.Users.Bridge.Playbook.install(msg.playbook).then(function (ok) {
					sendResponse({ ok: ok });
				});
				return true;
			}
			break;
	}
});

// =========================================================================
// Connection test
// =========================================================================

async function testConnection(bridgeUrl, bridgeToken) {
	if (!bridgeUrl || !bridgeToken) return { ok: false, error: 'Missing URL or token' };
	try {
		var resp = await fetch(bridgeUrl + '/Users/bridge/report', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'Authorization': 'Bearer ' + bridgeToken
			},
			body: JSON.stringify({
				platform: 'test', event: 'ping',
				adapterId: 'test', timestamp: Math.floor(Date.now() / 1000)
			})
		});
		if (resp.status === 401 || resp.status === 403) {
			return { ok: false, error: 'Invalid token (HTTP ' + resp.status + ')' };
		}
		return { ok: resp.ok };
	} catch (e) {
		return { ok: false, error: 'Cannot reach server: ' + e.message };
	}
}

// =========================================================================
// Startup
// =========================================================================

chrome.storage.local.get(['eventLog'], function (data) {
	if (data.eventLog && Array.isArray(data.eventLog)) eventLog = data.eventLog;
});

if (typeof Q !== 'undefined' && Q.Users.Bridge && Q.Users.Bridge.Playbook) {
	Q.Users.Bridge.Playbook.load(function () {
		console.log('[Q.Users.Bridge] Playbook engine ready');
	});
}

console.log('[Q.Users.Bridge] Background service worker started');
