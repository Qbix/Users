/**
 * Q.Bridge Bookmarklet Generator
 *
 * Creates a bookmarklet that wraps one of the platform adapters with
 * hardcoded BRIDGE_URL and BRIDGE_TOKEN values. Useful for testing
 * before the Chrome extension is built / installed.
 *
 * Usage (in Node or browser console):
 *   generateBookmarklet('whatsapp', 'https://mysite.example.com', 'tok_abc123')
 *
 * The returned string is a javascript: URL you can drag to the bookmarks bar.
 *
 * Note: Bookmarklets bypass CSP for the inline script itself, but the
 * adapter's fetch() calls to BRIDGE_URL still need CORS headers on the server.
 */
(function () {
'use strict';

/**
 * Minify adapter source just enough — strip comments and collapse whitespace.
 * Not a real minifier, but gets the bookmarklet under the ~64KB limit.
 */
function cheapMinify(src) {
	return src
		// Remove block comments (but not URLs containing //)
		.replace(/\/\*[\s\S]*?\*\//g, '')
		// Remove single-line comments (be careful with URLs)
		.replace(/([^:])\/\/[^\n]*/g, '$1')
		// Collapse whitespace
		.replace(/\s+/g, ' ')
		// Remove whitespace around operators
		.replace(/\s*([{};,=():])\s*/g, '$1')
		.trim();
}

/**
 * Generate a bookmarklet URL for a given platform adapter.
 *
 * @param {string} platform  - 'whatsapp', 'instagram', 'telegram', or 'messenger'
 * @param {string} bridgeUrl - The bridge server URL (no trailing slash)
 * @param {string} bridgeToken - The bridge authentication token
 * @param {string} [adapterSource] - Raw JS source of the adapter (optional — if omitted, a loader stub is generated instead)
 * @returns {string} A javascript: URL
 */
function generateBookmarklet(platform, bridgeUrl, bridgeToken, adapterSource) {
	bridgeUrl = bridgeUrl.replace(/\/+$/, '');

	if (adapterSource) {
		// Inline the adapter
		// The adapters are IIFEs that take (BRIDGE_URL, BRIDGE_TOKEN)
		// We need to set the globals and eval the adapter
		var payload =
			'window.BRIDGE_URL=' + JSON.stringify(bridgeUrl) + ';' +
			'window.BRIDGE_TOKEN=' + JSON.stringify(bridgeToken) + ';' +
			cheapMinify(adapterSource);

		return 'javascript:' + encodeURIComponent('void(' + payload + ')');
	}

	// Without adapter source, generate a loader that fetches the adapter
	// from the bridge server itself. This requires the server to serve
	// the adapter JS at /Q/plugins/Users/js/bridge/{platform}.js
	var loader =
		'(function(){' +
		'window.BRIDGE_URL=' + JSON.stringify(bridgeUrl) + ';' +
		'window.BRIDGE_TOKEN=' + JSON.stringify(bridgeToken) + ';' +
		'var s=document.createElement("script");' +
		's.src=' + JSON.stringify(bridgeUrl + '/Q/plugins/Users/js/bridge/' + platform + '.js') + ';' +
		'document.head.appendChild(s);' +
		'})()';

	return 'javascript:' + encodeURIComponent('void(' + loader + ')');
}

/**
 * Generate an HTML page with drag-and-drop bookmarklet links for all platforms.
 */
function generateBookmarkletPage(bridgeUrl, bridgeToken) {
	var platforms = [
		{ id: 'whatsapp',  label: 'WhatsApp Web',  site: 'web.whatsapp.com' },
		{ id: 'instagram', label: 'Instagram',      site: 'www.instagram.com' },
		{ id: 'telegram',  label: 'Telegram Web',   site: 'web.telegram.org' },
		{ id: 'messenger', label: 'Messenger',      site: 'www.messenger.com' }
	];

	var html = '<!DOCTYPE html>\n<html>\n<head>\n<meta charset="utf-8">\n' +
		'<title>Q.Bridge Bookmarklets</title>\n' +
		'<style>\n' +
		'body { font-family: system-ui, sans-serif; max-width: 600px; margin: 40px auto; padding: 0 20px; }\n' +
		'h1 { font-size: 24px; }\n' +
		'p { color: #666; line-height: 1.6; }\n' +
		'.bookmarklet { display: inline-block; padding: 8px 16px; background: #1976D2; color: #fff; ' +
		'text-decoration: none; border-radius: 6px; margin: 8px 8px 8px 0; font-weight: 500; }\n' +
		'.bookmarklet:hover { background: #1565C0; }\n' +
		'.instructions { background: #f5f5f5; padding: 16px; border-radius: 8px; margin: 20px 0; }\n' +
		'.instructions ol { padding-left: 20px; }\n' +
		'.instructions li { margin: 8px 0; }\n' +
		'</style>\n</head>\n<body>\n';

	html += '<h1>Q.Bridge Bookmarklets</h1>\n';
	html += '<p>Drag these to your bookmarks bar, then click them on the corresponding platform page.</p>\n';

	html += '<div class="instructions"><ol>\n';
	html += '<li>Drag a bookmarklet link below to your bookmarks bar</li>\n';
	html += '<li>Open the corresponding platform in a new tab</li>\n';
	html += '<li>Click the bookmarklet — the adapter will load silently</li>\n';
	html += '<li>Check the browser console for <code>[Q.Bridge]</code> messages</li>\n';
	html += '</ol></div>\n';

	platforms.forEach(function (p) {
		var url = generateBookmarklet(p.id, bridgeUrl, bridgeToken);
		html += '<a class="bookmarklet" href="' + url.replace(/"/g, '&quot;') + '">' +
			'Q.Bridge: ' + p.label + '</a>\n';
	});

	html += '\n<p style="margin-top: 32px; font-size: 12px; color: #999;">' +
		'Bridge server: ' + bridgeUrl + '<br>' +
		'Generated: ' + new Date().toISOString() + '</p>\n';
	html += '</body>\n</html>';

	return html;
}

// Export for Node.js
if (typeof module !== 'undefined' && module.exports) {
	module.exports = { generateBookmarklet: generateBookmarklet, generateBookmarkletPage: generateBookmarkletPage };
}

// Export for browser
if (typeof window !== 'undefined') {
	window.QBridgeBookmarklet = { generate: generateBookmarklet, generatePage: generateBookmarkletPage };
}

})();
