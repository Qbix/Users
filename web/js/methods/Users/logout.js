Q.exports(function (Users, priv) {

    /**
     * Users plugin's front end code
     *
     * @module Users
     * @class Users
     */
    /**
	 * Log the user out
	 * @method logout
     * @static
	 * @param {Object} [options] You can pass several options here
	 *  It is passed the user information if the user changed.
	 *  @param {String} [options.url] the URL to hit to log out. You should usually not change this.
	 *  @param {String} [options.using] can be "native", "facebook", "web3", or "native,facebook,web3"
	 *   to log out of multiple platforms in addition to logging out natively
	 *  @param {Q.Event} [options.onSuccess] event that occurs when logout is successful.
	 *  @param {String} [options.welcomeUrl] the URL of the page to show on a successful logout
	 */
	return function Users_logout(options) {
		options = options || {};
		if (typeof options === 'function') {
			options = {onSuccess: {'options': options}};
		}
		var o = Q.extend({}, Users.logout.options, options);
		if (!o.using || o.using === '*') {
			o.using = Q.getObject('login.options.using', Users) || ['native'];
		}
		if (typeof o.using === 'string') {
			o.using = o.using.split(',');
		}

		Users.logout.occurring = true;

		function callback(err, response) {
			if (response && response.slots && response.slots.script) {
				// This script is coming from our server - it's safe.
				try {
					eval(response.slots.script);
				} catch (e) {
					alert(e);
				}
			}
			if (response && response.slots && response.slots.fetch) {
				var fetches = response.slots.fetch;
				Object.keys(fetches).forEach(function(key) {
					var fetchSpec = fetches[key];
					var method = (fetchSpec.method || 'GET').toUpperCase();
					var url = fetchSpec.url;
					var fields = fetchSpec.fields || {};
			
					if (method === 'GET') {
						const params = new URLSearchParams(fields).toString();
						if (params) {
							url += (url.indexOf('?') >= 0 ? '&' : '?') + params;
						}
						fetch(url, { method: 'GET', credentials: 'include' });
					} else if (method === 'POST') {
						fetch(url, {
							method: 'POST',
							credentials: 'include',
							headers: {
								'Content-Type': 'application/x-www-form-urlencoded'
							},
							body: new URLSearchParams(fields).toString()
						});
					}
				});
			}			
			Users.lastSeenNonce = Q.cookie('Q_nonce');
			Users.roles = {};
			var appId = o.appId || Q.info.app;
			var p = new Q.Pipe();
			var loggedOutOf = {};
			/**
			 * Run a platform disconnect and always fill the pipe,
			 * even if the method 404s / rejects / never calls back.
			 */
			function _disconnect(platform, run) {
				loggedOutOf[platform] = true;
				var fill = p.fill(platform);
				var done = false;
				function once() {
					if (done) {
						return;
					}
					done = true;
					fill();
				}
				try {
					var result = run(once);
					if (result && typeof result.then === 'function') {
						result.catch(once);
					}
				} catch (e) {
					once();
				}
				setTimeout(once, 3000);
			}
			if (appId && o.using.indexOf('facebook') >= 0
			&& Users.disconnect.facebook) {
				_disconnect('facebook', function (cb) {
					return Users.disconnect.facebook(appId, cb);
				});
			}
			if (o.using.indexOf('web3') >= 0
			&& Users.disconnect.web3) {
				_disconnect('web3', function (cb) {
					return Users.disconnect.web3(cb);
				});
			}
			if (o.using.indexOf('native') >= 0) {
				if (Q.isEmpty(loggedOutOf)) {
					// if we log out natively without disconnecting others,
					// then we should ignore the logged-in user's xid
					// when authenticating, until it is forced
					var xids = Q.getObject(['loggedInUser', 'xids'], Users) || {};
					for (var key in xids) {
						var parts = key.split("_");
						Q.cookie('Users_ignorePlatformXids_'+parts.join('_'), xids[key]);
					}
					setTimeout(function () {
						Users.logout.occurring = false;
					}, 0);
				}
				Users.loggedInUser = null;
				Q.nonce = Q.cookie('Q_nonce') || Q.nonce;
				loggedOutOf.native = true;
				p.fill('native')();
			}
			p.add(Object.keys(loggedOutOf), 1, function _disconnected() {
				Users.logout.occurring = false;
				Users.onLogout.handle.call(Users, loggedOutOf, o);
				Q.handle(o.onSuccess, Users, [loggedOutOf, o]);
			}).run();
		}

		if (!o.url) {
			callback();
			return false;
		}

		var url = o.url + (o.url.indexOf('?') < 0 ? '?' : '') + '&logout=1';
		Q.request(url, 'script', callback, {"method": "post"});
		return true;
	};

});