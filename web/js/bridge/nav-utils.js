/**
 * Q.Bridge Active Navigation Utilities
 *
 * Shared primitives for navigating virtualized chat lists across platforms.
 * Extracted from the safebotsWA probe and generalized.
 *
 * Injected by the Chrome extension BEFORE any platform adapter.
 * Each adapter calls QBridgeNav.create(config) to get a navigator
 * wired to its platform-specific selectors and parse logic.
 *
 * READ-WRITE: unlike the passive adapters, these utilities DO dispatch
 * synthetic pointer/mouse/keyboard events in order to open conversations.
 * They never type text or submit forms — they only navigate the UI.
 */
(function () {
'use strict';

if (window.__QBridgeNav) return; // already loaded

var BIDI = /[‎‏‪-‮⁦-⁩]/g;
var ZWS  = /[​-‍﻿]/g;

function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

/**
 * Visible text from a DOM subtree.
 * Emoji <img> become their alt text; SVG icons are skipped
 * (their <title> would leak internal names like "wds-ic-read").
 */
function text(el) {
	if (!el) return '';
	var s = '';
	var walk = function (n) {
		if (n.nodeType === 3) s += n.nodeValue;
		else if (n.nodeName === 'IMG') s += n.alt || '';
		else if (n.nodeName.toLowerCase() === 'svg') return;
		else n.childNodes.forEach(walk);
	};
	walk(el);
	return s.replace(BIDI, '').replace(ZWS, '').replace(/\s+/g, ' ').trim();
}

function attr(el, a) {
	return (el && el.getAttribute(a) || '').replace(BIDI, '').replace(ZWS, '').trim() || null;
}

function norm(s) {
	return (s || '').replace(BIDI, '').replace(ZWS, '').trim().toLowerCase();
}

/**
 * Extract the translateY value from a virtualized row's inline transform.
 * Returns 0 if none is present.
 */
function rowY(el) {
	var m = /translateY\((-?[\d.]+)px\)/.exec(el.style.transform || '');
	return m ? Math.round(parseFloat(m[1])) : 0;
}

/**
 * Avatar URL from an element's descendant images.
 * Checks <img> first, then SVG <image> (WhatsApp uses both).
 */
function avatar(el) {
	var imgs = el.querySelectorAll('img');
	for (var i = 0; i < imgs.length; i++) {
		if (!imgs[i].classList.contains('emoji') && /^https?:/.test(imgs[i].src)) {
			return imgs[i].src;
		}
	}
	var svgImg = el.querySelector('svg image');
	var href = svgImg && (svgImg.getAttribute('href') || svgImg.getAttribute('xlink:href'));
	return href && /^https?:/.test(href) ? href : null;
}

// =========================================================================
// Synthetic event dispatch
// =========================================================================

/**
 * Dispatch a full pointer/mouse click sequence on a target element.
 *
 * WhatsApp Web opens chats on mousedown, so a plain el.click() does nothing.
 * Messenger (also Meta) likely has the same behavior.
 * This fires the complete sequence: pointerover → mouseover → pointerdown →
 * mousedown → focus → pointerup → mouseup → click.
 *
 * @param {Element} el     Target element
 * @param {string}  method 'mouse' (full sequence), 'click' (plain), 'keyboard' (Enter)
 */
function fire(el, method) {
	if (!el) return;
	if (method === 'click') { el.click(); return; }

	var r = el.getBoundingClientRect();
	var xy = {
		clientX: r.left + r.width / 2,
		clientY: r.top + r.height / 2,
		bubbles: true, cancelable: true, composed: true, view: window
	};

	if (method === 'keyboard') {
		if (el.focus) el.focus();
		var k = { key: 'Enter', code: 'Enter', keyCode: 13, which: 13,
		           bubbles: true, cancelable: true, composed: true };
		el.dispatchEvent(new KeyboardEvent('keydown', k));
		el.dispatchEvent(new KeyboardEvent('keyup', k));
		return;
	}

	// Default: full mouse sequence
	var p = {
		pointerId: 1, pointerType: 'mouse', isPrimary: true,
		button: 0, buttons: 1,
		clientX: xy.clientX, clientY: xy.clientY,
		bubbles: true, cancelable: true, composed: true, view: window
	};

	el.dispatchEvent(new PointerEvent('pointerover', p));
	el.dispatchEvent(new MouseEvent('mouseover', xy));
	el.dispatchEvent(new PointerEvent('pointerdown', p));
	el.dispatchEvent(new MouseEvent('mousedown', Object.assign({}, xy, { button: 0, buttons: 1 })));
	if (el.focus) el.focus();
	el.dispatchEvent(new PointerEvent('pointerup', Object.assign({}, p, { buttons: 0 })));
	el.dispatchEvent(new MouseEvent('mouseup', Object.assign({}, xy, { button: 0 })));
	el.dispatchEvent(new MouseEvent('click', Object.assign({}, xy, { button: 0 })));
}

// =========================================================================
// Navigator factory
// =========================================================================

/**
 * Create a platform navigator.
 *
 * @param {Object} config
 * @param {string}   config.tag            Short platform tag for logging (e.g. 'WA', 'IG')
 * @param {Function} config.findGrid       () → grid Element (the scrollable list container)
 * @param {Function} config.parseRow       (rowEl, section) → record | null
 * @param {string}   config.rowSelector    CSS selector for rows inside the grid
 * @param {string}   [config.sectionSelector]  CSS selector for section headers (optional)
 * @param {Function} config.clickTarget    (record) → Element to fire() on
 * @param {Function} config.waitOpen       (record, beforeState) → Promise<{opened, ...}>
 * @param {Function} config.getBeforeState () → any  (snapshot before click, for waitOpen)
 * @param {string}   [config.clickMethod]  'mouse' | 'click' | 'keyboard' (default: 'mouse')
 */
function create(config) {
	var TAG = '[Q.Bridge/Nav/' + config.tag + ']';
	var clickMethod = config.clickMethod || 'mouse';

	/**
	 * Find the scrollable ancestor of the grid.
	 */
	function scrollerOf(grid) {
		for (var el = grid; el && el !== document.body; el = el.parentElement) {
			var oy = getComputedStyle(el).overflowY;
			if ((oy === 'auto' || oy === 'scroll') && el.scrollHeight > el.clientHeight + 4) {
				return el;
			}
		}
		return null;
	}

	/**
	 * Read the currently rendered rows from the grid.
	 */
	function readList() {
		var grid = config.findGrid();
		if (!grid) return [];

		var rows = Array.from(grid.querySelectorAll(config.rowSelector))
			.sort(function (a, b) { return rowY(a) - rowY(b); });

		var section = null;
		var out = [];
		for (var i = 0; i < rows.length; i++) {
			var r = rows[i];
			// Check for section headers
			if (config.sectionSelector) {
				var h = r.querySelector(config.sectionSelector);
				if (h && !config.parseRow(r, section)) {
					section = text(h);
					continue;
				}
			}
			var rec = config.parseRow(r, section);
			if (rec) {
				rec._el = r;
				rec._y = rowY(r);
				out.push(rec);
			}
		}
		return out;
	}

	/**
	 * Stable key for deduplication during scanning.
	 * config.parseRow should return a .key or .id property; otherwise we fall
	 * back to title + position.
	 */
	function keyOf(rec) {
		if (rec.key) return rec.key;
		if (rec.id)  return rec.id;
		return (rec.section || '') + ':' + (rec.title || '') + ':' + rec._y;
	}

	/**
	 * Scroll the grid top-to-bottom, collecting every row.
	 * Stops early if `until` predicate returns true on a row.
	 *
	 * @param {Object}   [opts]
	 * @param {Function} [opts.until]         Stop when this returns true
	 * @param {number}   [opts.stepRatio]     Scroll step as fraction of viewport (default 0.7)
	 * @param {number}   [opts.delayMs]       Pause between scroll steps (default 300)
	 * @param {number}   [opts.settleRounds]  How many at-bottom ticks before giving up (default 3)
	 * @return {Promise<{rows, found, reason}>}
	 */
	async function scanList(opts) {
		opts = opts || {};
		var until = opts.until || null;
		var stepRatio = opts.stepRatio || 0.7;
		var delayMs = opts.delayMs || 300;
		var settleRounds = opts.settleRounds || 3;

		var grid = config.findGrid();
		if (!grid) return { rows: [], found: null, reason: 'no grid found' };

		var sc = scrollerOf(grid);
		if (!sc) {
			var rows = readList();
			var found = until ? rows.find(until) : null;
			return { rows: rows, found: found || null, reason: 'no scrollable container' };
		}

		var seen = new Map();
		sc.scrollTop = 0;
		await sleep(delayMs);

		var idle = 0;
		while (idle < settleRounds) {
			var current = readList();
			for (var i = 0; i < current.length; i++) {
				var r = current[i];
				var k = keyOf(r);
				if (!seen.has(k)) seen.set(k, r);
				if (until && until(r)) {
					return { rows: Array.from(seen.values()), found: r, reason: null };
				}
			}

			var atBottom = sc.scrollTop + sc.clientHeight >= sc.scrollHeight - 2;
			idle = atBottom ? idle + 1 : 0;
			sc.scrollTop += Math.max(1, Math.floor(sc.clientHeight * stepRatio));
			await sleep(delayMs);
		}

		return {
			rows: Array.from(seen.values()),
			found: null,
			reason: 'reached end after ' + seen.size + ' rows'
		};
	}

	/**
	 * Scroll until a row matches the predicate, center it, and return
	 * a freshly read copy (scrolling recycles DOM nodes).
	 */
	async function locate(pred, opts) {
		opts = opts || {};
		var delayMs = opts.delayMs || 300;
		var result = await scanList({ until: pred, delayMs: delayMs });

		if (!result.found) {
			console.warn(TAG, 'Not found:', result.reason);
			return null;
		}

		var key = keyOf(result.found);
		result.found._el.scrollIntoView({ block: 'center' });
		await sleep(delayMs);

		// Re-read after scroll (DOM may have recycled)
		var fresh = readList();
		return fresh.find(function (r) { return keyOf(r) === key; }) || null;
	}

	/**
	 * Locate a row matching the predicate and open it.
	 */
	async function openEntry(pred, opts) {
		var rec = await locate(pred, opts);
		if (!rec) return { opened: false, reason: 'not found' };

		var before = config.getBeforeState ? config.getBeforeState() : null;
		var target = config.clickTarget(rec);
		fire(target, clickMethod);

		if (config.waitOpen) {
			var result = await config.waitOpen(rec, before);
			return Object.assign({ title: rec.title }, result);
		}

		// No waitOpen — assume success after a short delay
		await sleep(500);
		return { opened: true, title: rec.title };
	}

	/**
	 * Open a conversation by name (exact or substring match).
	 */
	function openByName(name, opts) {
		opts = opts || {};
		var loose = opts.loose || false;
		var n = norm(name);
		return openEntry(function (r) {
			var t = norm(r.title);
			return loose ? t.indexOf(n) !== -1 : t === n;
		}, opts);
	}

	/**
	 * Diagnostic info about the grid and scroller.
	 */
	function diag() {
		var grid = config.findGrid();
		var sc = grid ? scrollerOf(grid) : null;
		return {
			platform: config.tag,
			gridFound: !!grid,
			renderedRows: grid ? readList().length : 0,
			scrollerFound: !!sc,
			scrollTop: sc ? sc.scrollTop : null,
			scrollHeight: sc ? sc.scrollHeight : null,
			clientHeight: sc ? sc.clientHeight : null
		};
	}

	return {
		readList: readList,
		scanList: scanList,
		locate: locate,
		openEntry: openEntry,
		openByName: openByName,
		diag: diag,
		fire: fire
	};
}

// =========================================================================
// Export
// =========================================================================

window.__QBridgeNav = {
	create: create,
	fire: fire,
	text: text,
	attr: attr,
	norm: norm,
	rowY: rowY,
	avatar: avatar,
	sleep: sleep,
	BIDI: BIDI
};

console.log('[Q.Bridge/Nav] Navigation utilities loaded');

})();
