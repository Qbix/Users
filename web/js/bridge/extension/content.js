/**
 * Q.Users.Bridge content script — injected into all pages by the extension.
 *
 * Loads bridge-core.js, all adapters, and starts the bridge.
 * The adapter pattern means content.js doesn't need to know
 * which platform it's on — Q.Users.Bridge.start() finds the right adapter.
 */
(function () {
'use strict';

// Get config from extension storage, then load scripts
chrome.storage.local.get(
	['bridgeUrl', 'bridgeToken', 'enabledPlatforms'],
	function (config) {
		if (!config.bridgeUrl || !config.bridgeToken) {
			return; // Not configured
		}

		// Script loading order matters:
		// 1. bridge-core.js (defines Q.Users.Bridge namespace)
		// 2. adapters/*.js (register with Q.Users.Bridge)
		// 3. auto.js (fallback, must be last)
		// Then start
		var scripts = [
			'bridge-core.js',
			'adapters/whatsapp.js',
			'adapters/twitter.js',
			'adapters/linkedin.js',
			'adapters/messenger.js',
			'adapters/telegram.js',
			'adapters/auto.js'
		];

		var loader = document.createElement('script');
		loader.textContent = '(' + function (bridgeUrl, bridgeToken, scriptUrls) {
			var loaded = 0;
			function loadNext() {
				if (loaded >= scriptUrls.length) {
					// All loaded — start the bridge
					if (typeof Q !== "undefined" && Q.Users && Q.Users.Bridge) {
						var ok = Q.Users.Bridge.start({
							bridgeUrl: bridgeUrl,
							bridgeToken: bridgeToken
						});
						if (ok) {
							var adapter = Q.Users.Bridge.getAdapter();
							console.log('[Q.Users.Bridge] Started with', adapter.platform, 'adapter');
						}
					}
					return;
				}
				var s = document.createElement('script');
				s.src = scriptUrls[loaded];
				s.onload = function () { loaded++; loadNext(); };
				s.onerror = function () {
					console.warn('[Q.Users.Bridge] Failed to load:', scriptUrls[loaded]);
					loaded++;
					loadNext();
				};
				document.head.appendChild(s);
			}
			loadNext();
		}.toString() + ')(' +
			JSON.stringify(config.bridgeUrl) + ',' +
			JSON.stringify(config.bridgeToken) + ',' +
			JSON.stringify(scripts.map(function (s) {
				return chrome.runtime.getURL(s);
			})) +
		')';

		(document.head || document.documentElement).appendChild(loader);
		loader.remove();

		// Notify background
		chrome.runtime.sendMessage({
			type: 'adapter_loaded',
			host: window.location.hostname
		});
	}
);

})();
