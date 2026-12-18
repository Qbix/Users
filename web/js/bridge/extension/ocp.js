/**
 * OCP (OpenClaiming Protocol) verification for Q.Users.Bridge extension.
 *
 * Standalone — no Q.js dependency. Uses SubtleCrypto for signature
 * verification. Implements RFC 8785 / JCS canonicalization inline.
 *
 * Wire format: { ocp: 1, iss, sub, stm, key: [], sig: [] }
 *
 * Key URI scheme:
 *   data:key/es256;base64,<SPKI-DER-base64>
 *   data:key/eddsa;base64,<raw-32-byte-base64>
 *
 * Canonicalization: strip sig[], sort keys recursively (UTF-16 order),
 * serialize with JSON.stringify rules. Byte-identical to Q.Data.canonicalize().
 *
 * @namespace Q.Users.Bridge.OCP
 */
'use strict';

var Q = window.Q || {}; window.Q = Q;
Q.Users = Q.Users || {};
Q.Users.Bridge = Q.Users.Bridge || {};

Q.Users.Bridge.OCP = (function () {

	// ── RFC 8785 / JCS canonicalization ──────────────────────────────────

	function canonicalize(obj) {
		if (obj === null || obj === undefined) return 'null';
		if (typeof obj === 'boolean') return obj ? 'true' : 'false';
		if (typeof obj === 'number') {
			if (!isFinite(obj)) throw new Error('OCP: NaN/Infinity not allowed');
			return JSON.stringify(obj);
		}
		if (typeof obj === 'string') return JSON.stringify(obj);
		if (Array.isArray(obj)) {
			return '[' + obj.map(canonicalize).join(',') + ']';
		}
		// Object — sort keys by UTF-16 code unit order
		var keys = Object.keys(obj).sort();
		var parts = [];
		for (var i = 0; i < keys.length; i++) {
			var v = obj[keys[i]];
			if (v === undefined) continue;
			parts.push(JSON.stringify(keys[i]) + ':' + canonicalize(v));
		}
		return '{' + parts.join(',') + '}';
	}

	// ── Base64 helpers ──────────────────────────────────────────────────

	function base64ToBytes(b64) {
		var bin = atob(b64);
		var bytes = new Uint8Array(bin.length);
		for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
		return bytes;
	}

	function base64urlToBytes(b64url) {
		var b64 = b64url.replace(/-/g, '+').replace(/_/g, '/');
		while (b64.length % 4) b64 += '=';
		return base64ToBytes(b64);
	}

	// ── Key URI parsing ─────────────────────────────────────────────────

	function parseDataKey(keyStr) {
		if (keyStr.indexOf('data:key/') !== 0) return null;
		var comma = keyStr.indexOf(',');
		if (comma < 0) return null;
		var meta = keyStr.slice(5, comma); // after "data:"
		var data = keyStr.slice(comma + 1);
		var parts = meta.split(';');
		var fmt = parts[0].replace('key/', '').toUpperCase();
		var enc = 'raw';
		for (var i = 1; i < parts.length; i++) {
			if (parts[i] === 'base64') enc = 'base64';
			if (parts[i] === 'base64url') enc = 'base64url';
		}
		var value;
		if (enc === 'base64') value = base64ToBytes(data);
		else if (enc === 'base64url') value = base64urlToBytes(data);
		else value = new TextEncoder().encode(data);
		return { fmt: fmt, value: value };
	}

	// ── Sorted state (key[]+sig[] in canonical order) ───────────────────

	function toArray(v) {
		return v == null ? [] : Array.isArray(v) ? v : [v];
	}

	function buildSortedState(keys, sigs) {
		var pairs = keys.map(function (k, i) {
			return { key: k, sig: i < sigs.length ? sigs[i] : null };
		});
		pairs.sort(function (a, b) { return a.key < b.key ? -1 : a.key > b.key ? 1 : 0; });
		return {
			keys: pairs.map(function (p) { return p.key; }),
			sigs: pairs.map(function (p) { return p.sig; })
		};
	}

	// ── Policy parsing ──────────────────────────────────────────────────

	function parsePolicy(policy, totalKeys) {
		if (policy == null) return 1;
		if (typeof policy === 'number') return policy;
		if (policy.mode === 'all') return totalKeys;
		if (typeof policy.minValid === 'number') return policy.minValid;
		return 1;
	}

	// ── Verify one key+sig pair ─────────────────────────────────────────

	async function verifyOne(keyStr, sig, canonBytes) {
		if (!sig) return false;
		var parsed = parseDataKey(keyStr);
		if (!parsed) return false;

		var sigBytes = base64ToBytes(sig);

		// ES256 — ECDSA P-256 with SHA-256
		if (parsed.fmt === 'ES256') {
			try {
				var cryptoKey = await crypto.subtle.importKey(
					'spki', parsed.value,
					{ name: 'ECDSA', namedCurve: 'P-256' },
					false, ['verify']
				);
				return await crypto.subtle.verify(
					{ name: 'ECDSA', hash: 'SHA-256' },
					cryptoKey, sigBytes, canonBytes
				);
			} catch (e) { return false; }
		}

		// ES384 — ECDSA P-384 with SHA-384
		if (parsed.fmt === 'ES384') {
			try {
				var cryptoKey384 = await crypto.subtle.importKey(
					'spki', parsed.value,
					{ name: 'ECDSA', namedCurve: 'P-384' },
					false, ['verify']
				);
				return await crypto.subtle.verify(
					{ name: 'ECDSA', hash: 'SHA-384' },
					cryptoKey384, sigBytes, canonBytes
				);
			} catch (e) { return false; }
		}

		// EdDSA — Ed25519 (raw 32-byte public key)
		if (parsed.fmt === 'EDDSA') {
			try {
				var edKey = await crypto.subtle.importKey(
					'raw', parsed.value,
					{ name: 'Ed25519' },
					false, ['verify']
				);
				return await crypto.subtle.verify(
					{ name: 'Ed25519' },
					edKey, sigBytes, canonBytes
				);
			} catch (e) { return false; }
		}

		return false;
	}

	// ── Main verify ─────────────────────────────────────────────────────

	/**
	 * Verify an OCP claim.
	 *
	 * @param {Object} claim - OCP claim with key[] and sig[]
	 * @param {number|Object} [policy] - Verification policy
	 * @returns {Promise<boolean>}
	 */
	async function verify(claim, policy) {
		var keys = toArray(claim.key);
		var sigs = toArray(claim.sig).map(function (s) {
			return s == null ? null : String(s);
		});

		if (!keys.length) return false;

		var state = buildSortedState(keys, sigs);

		// Build canonical form: clone claim, replace key/sig with sorted, strip sig
		var tmp = Object.assign({}, claim, { key: state.keys, sig: state.sigs });
		var stripped = Object.assign({}, tmp);
		delete stripped.sig;
		var canon = canonicalize(stripped);
		var canonBytes = new TextEncoder().encode(canon);

		var valid = 0;
		var required = parsePolicy(policy, state.keys.length);

		for (var i = 0; i < state.keys.length; i++) {
			var ok = await verifyOne(state.keys[i], state.sigs[i], canonBytes);
			if (ok) valid++;
			if (valid >= required) return true;
		}

		return valid >= required;
	}

	// ── Public key fetch ────────────────────────────────────────────────

	/**
	 * Fetch a brand's public key from their bridge endpoint.
	 * Returns { publicKey, algorithm } or null.
	 */
	async function fetchPublicKey(bridgeUrl) {
		try {
			var resp = await fetch(bridgeUrl + '/Users/bridge/publicKey');
			if (!resp.ok) return null;
			return await resp.json();
		} catch (e) {
			return null;
		}
	}

	/**
	 * Verify a playbook claim from a brand server.
	 * Fetches the public key if not cached, then verifies the claim.
	 *
	 * @param {Object} claim - The playbook OCP claim
	 * @param {string} [trustedKey] - Pre-fetched public key URI to trust
	 * @returns {Promise<boolean>}
	 */
	async function verifyPlaybook(claim, trustedKey) {
		if (!claim || claim.ocp !== 1) return false;

		// Check expiry
		if (claim.exp) {
			var expiry = typeof claim.exp === 'number'
				? claim.exp * 1000
				: new Date(claim.exp).getTime();
			if (expiry < Date.now()) return false;
		}

		// If we have a trusted key, check that the claim's key matches
		if (trustedKey) {
			var claimKeys = toArray(claim.key);
			if (claimKeys.indexOf(trustedKey) === -1) return false;
		}

		return verify(claim);
	}

	return {
		verify: verify,
		verifyPlaybook: verifyPlaybook,
		fetchPublicKey: fetchPublicKey,
		canonicalize: canonicalize,
		parseDataKey: parseDataKey
	};

})();
