/**
 * Q.Users.Bridge Playbook — OCP-signed SafeScript handlers for named triggers.
 *
 * Uses Q.Users.Bridge.OCP (ocp.js) for real OCP claim verification.
 *
 * OCP wire format for playbooks:
 *   {
 *     ocp: 1,
 *     iss: "https://hebrews.app",
 *     sub: "playbook/hebrews-app/v6",
 *     stm: { action: "Bridge/playbook", content: { ... } },
 *     exp: 1737072000,
 *     key: ["data:key/es256;base64,..."],
 *     sig: ["base64..."]
 *   }
 *
 * The stm.content field is the playbook:
 *   {
 *     key: "hebrews-app",
 *     version: 6,
 *     text: { en: {...}, he: {...} },
 *     handlers: { auth_message: "...", group_join: "...", "*": "..." }
 *   }
 *
 * Handler scope: event, text, config, util (all frozen).
 * Handler returns: { type, text, delay, title, body, message } or null.
 */
'use strict';

var Q = window.Q || {}; window.Q = Q;
Q.Users = Q.Users || {};
Q.Users.Bridge = Q.Users.Bridge || {};

Q.Users.Bridge.Playbook = (function () {

	var TAG = '[Q.Users.Bridge/Playbook]';
	var playbook = null;  // The active playbook content
	var claim = null;     // The full OCP claim
	var trustedKey = null; // The brand's public key URI (fetched once)

	// =====================================================================
	// Public key management
	// =====================================================================

	async function fetchPublicKey(bridgeUrl) {
		if (!Q.Users.Bridge.OCP) {
			console.warn(TAG, 'OCP module not loaded');
			return null;
		}

		var data = await Q.Users.Bridge.OCP.fetchPublicKey(bridgeUrl);
		if (!data || !data.publicKey) {
			console.warn(TAG, 'No publicKey from server');
			return null;
		}

		// Store the key URI for later verification
		// The server returns { publicKey: "base64...", algorithm: "ES256" }
		// Convert to key URI: data:key/es256;base64,{publicKey}
		var algo = (data.algorithm || 'ES256').toLowerCase();
		trustedKey = 'data:key/' + algo + ';base64,' + data.publicKey;

		chrome.storage.local.set({
			bridgePublicKey: data.publicKey,
			bridgeKeyAlgorithm: data.algorithm || 'ES256',
			bridgeTrustedKeyURI: trustedKey
		});

		console.log(TAG, 'Public key fetched and stored (' + algo + ')');
		return algo;
	}

	// =====================================================================
	// OCP claim verification
	// =====================================================================

	async function verifyClaim(claimObj) {
		if (!Q.Users.Bridge.OCP) {
			console.warn(TAG, 'OCP module not loaded — cannot verify');
			return false;
		}

		// Basic structure check
		if (!claimObj || claimObj.ocp !== 1) {
			console.warn(TAG, 'Not an OCP 1 claim');
			return false;
		}

		// Check it's a playbook claim
		var stm = claimObj.stm || {};
		if (stm.action !== 'Bridge/playbook') {
			console.warn(TAG, 'Wrong claim action:', stm.action);
			return false;
		}

		if (!stm.content || !stm.content.handlers) {
			console.warn(TAG, 'Claim has no playbook content');
			return false;
		}

		// Verify with OCP — checks expiry, signature, key match
		var valid = await Q.Users.Bridge.OCP.verifyPlaybook(claimObj, trustedKey);
		if (!valid) {
			console.warn(TAG, 'OCP signature verification failed');
		}
		return valid;
	}

	// =====================================================================
	// Language resolution
	// =====================================================================

	var phonePrefixes = {
		'+972': 'he', '+34': 'es', '+33': 'fr', '+49': 'de',
		'+55': 'pt', '+86': 'zh', '+81': 'ja', '+82': 'ko',
		'+7': 'ru', '+380': 'uk', '+48': 'pl', '+39': 'it',
		'+31': 'nl', '+90': 'tr', '+966': 'ar', '+971': 'ar',
		'+20': 'ar', '+91': 'hi'
	};

	function resolveLanguage(event) {
		if (event.lang) return event.lang;
		var phone = event.identifier || '';
		var keys = Object.keys(phonePrefixes).sort(function (a, b) {
			return b.length - a.length;
		});
		for (var i = 0; i < keys.length; i++) {
			if (phone.indexOf(keys[i]) === 0) return phonePrefixes[keys[i]];
		}
		return 'en';
	}

	function getTextForLang(pb, lang) {
		if (!pb || !pb.text) return {};
		return pb.text[lang] || pb.text['en'] || {};
	}

	// =====================================================================
	// SafeScript evaluation
	// =====================================================================

	async function runHandler(source, event, textBlock, config) {
		if (typeof SafeScript === 'undefined') {
			console.warn(TAG, 'SafeScript runtime not loaded');
			return null;
		}

		var scope = {
			event: Object.freeze(event),
			text: Object.freeze(textBlock),
			config: Object.freeze(config || {}),
			util: Object.freeze({
				trim: function (s) { return String(s || '').trim(); },
				lower: function (s) { return String(s || '').toLowerCase(); },
				upper: function (s) { return String(s || '').toUpperCase(); },
				replace: function (s, f, t) { return String(s || '').split(f).join(t); },
				has: function (s, sub) { return String(s || '').indexOf(sub) !== -1; },
				startsWith: function (s, p) { return String(s || '').indexOf(p) === 0; },
				concat: function () { return Array.prototype.slice.call(arguments).join(''); },
				interpolate: function (tpl, data) {
					return String(tpl || '').replace(/\{\{(\w+)\}\}/g, function (m, k) {
						return data && data[k] != null ? data[k] : m;
					});
				},
				len: function (s) { return s ? s.length : 0; },
				now: function () { return Date.now(); },
				floor: function (n) { return Math.floor(n); },
				keys: function (obj) { return obj ? Object.keys(obj) : []; }
			})
		};

		try {
			var result = await SafeScript.run(source, scope, {
				timeout: 5000,
				maxOps: 100000
			});
			if (result && typeof result === 'object' && typeof result.type === 'string') {
				return result;
			}
			return null;
		} catch (e) {
			console.warn(TAG, 'SafeScript error:', e.message);
			return null;
		}
	}

	// =====================================================================
	// Playbook management
	// =====================================================================

	function load(callback) {
		chrome.storage.local.get(
			['bridgePlaybookClaim', 'bridgeTrustedKeyURI'],
			function (data) {
				if (data.bridgeTrustedKeyURI) {
					trustedKey = data.bridgeTrustedKeyURI;
				}
				if (data.bridgePlaybookClaim) {
					claim = data.bridgePlaybookClaim;
					playbook = (claim.stm || {}).content || null;
					if (playbook) {
						console.log(TAG, 'Loaded playbook',
							playbook.key, 'v' + playbook.version,
							'—', Object.keys(playbook.handlers || {}).length, 'handlers',
							Object.keys(playbook.text || {}).length, 'languages');
					}
				}
				if (callback) callback();
			}
		);
	}

	async function install(claimObj) {
		if (!claimObj) return false;

		var valid = await verifyClaim(claimObj);
		if (!valid) {
			console.warn(TAG, 'Claim rejected — verification failed');
			return false;
		}

		var content = (claimObj.stm || {}).content;
		if (!content) return false;

		// Same key: only accept higher version
		if (playbook && playbook.key === content.key
			&& playbook.version >= content.version) {
			console.log(TAG, 'Playbook', content.key,
				'v' + content.version, 'not newer than v' + playbook.version);
			return false;
		}

		claim = claimObj;
		playbook = content;
		chrome.storage.local.set({ bridgePlaybookClaim: claimObj });
		console.log(TAG, 'Installed playbook', content.key, 'v' + content.version);
		return true;
	}

	async function fetch_(bridgeUrl, bridgeToken) {
		try {
			var resp = await fetch(bridgeUrl + '/Users/bridge/playbook', {
				headers: { 'Authorization': 'Bearer ' + bridgeToken }
			});
			if (!resp.ok) return false;
			var claimObj = await resp.json();
			return await install(claimObj);
		} catch (e) {
			console.error(TAG, 'Playbook fetch error:', e);
			return false;
		}
	}

	async function evaluate(event, config) {
		if (!playbook || !playbook.handlers) return [];

		var actions = [];
		var eventType = event.event || '';
		var lang = resolveLanguage(event);
		var textBlock = getTextForLang(playbook, lang);

		if (playbook.handlers[eventType]) {
			var a = await runHandler(playbook.handlers[eventType], event, textBlock, config);
			if (a) { a._trigger = eventType; actions.push(a); }
		}

		if (playbook.handlers['*'] && eventType !== '*') {
			var a2 = await runHandler(playbook.handlers['*'], event, textBlock, config);
			if (a2) { a2._trigger = '*'; actions.push(a2); }
		}

		return actions;
	}

	function getPlaybook() { return playbook; }
	function getClaim() { return claim; }

	function clear() {
		playbook = null; claim = null;
		chrome.storage.local.remove('bridgePlaybookClaim');
	}

	return {
		load: load,
		install: install,
		fetch: fetch_,
		fetchPublicKey: fetchPublicKey,
		evaluate: evaluate,
		getPlaybook: getPlaybook,
		getClaim: getClaim,
		clear: clear,
		resolveLanguage: resolveLanguage
	};

})();
