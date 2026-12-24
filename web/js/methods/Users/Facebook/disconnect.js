Q.exports(function (Users, priv) {

	/**
	 * Disconnect Facebook session for the specified appId.
	 *
	 * Clears Facebook cookies and, when the FB SDK is available,
	 * logs out of Facebook. Always invokes the callback so logout
	 * can finish even if the SDK failed to load.
	 *
	 * @method disconnect
	 * @static
	 * @param {String} [appId]
	 * @param {Function} [callback]
	 * @return {Promise}
	 */
	return Q.promisify(function _Facebook_disconnect(appId, callback) {

		var platformAppId = Users.getPlatformAppId('facebook', appId);

		if (platformAppId) {
			Q.cookie('fbs_' + platformAppId, null, { path: '/' });
			Q.cookie('fbsr_' + platformAppId, null, { path: '/' });
		}

		function done(err) {
			delete Users.connected.facebook;
			Q.handle(callback, null, [err || null]);
		}

		if (!window.FB || typeof FB.logout !== 'function') {
			return done();
		}

		try {
			FB.getLoginStatus(function (response) {
				if (!response || !response.authResponse) {
					return done();
				}
				FB.logout(function () {
					done();
				});
			}, true);
		} catch (e) {
			done(e);
		}

	});

});
