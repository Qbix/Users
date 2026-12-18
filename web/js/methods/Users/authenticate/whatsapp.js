Q.exports(function (Users, priv) {

	/**
	 * WhatsApp platform authentication adapter.
	 * Authenticates user via Q.Bridge — the brand owner's extension
	 * observes WhatsApp Web and reports phone numbers back to the server,
	 * which completes the Users_Intent.
	 *
	 * Three cases:
	 *
	 *   Case 1 — Cookie resume: a `bridge_whatsapp_` cookie exists
	 *            from a previous bridge auth → POST Users/authenticate.
	 *
	 *   Case 2 — New user (no stored phone): provision a Users_Intent
	 *            with method='join', redirect to the WhatsApp group
	 *            invite link. The bridge extension detects the join
	 *            and reports the phone number.
	 *
	 *   Case 3 — Returning user (stored phone): two sub-paths:
	 *
	 *     3a — Extension active: provision a Users_Intent with
	 *          method='message', show a wa.me/<brand>?text=auth:<token>
	 *          link. User taps Send, extension sees the message, matches
	 *          the token to the phone. Free, instant.
	 *
	 *     3b — No extension / fallback: send an SMS OTP to the stored
	 *          phone via Twilio. User enters the code on the site.
	 *          Costs money per message, but always works.
	 *
	 * @method authenticate
	 * @param {String} platform  'whatsapp'
	 * @param {String} platformAppId  app identifier under Users.apps.whatsapp
	 * @param {Function} onSuccess  Called on successful auth with user info
	 * @param {Function} onCancel   Called if authentication is canceled
	 * @param {Object} [options]
	 *   @param {Boolean} [options.ignoreCookies=false]  Skip cookie resume
	 *   @param {String}  [options.appId=Q.info.app]     Qbix app id
	 *   @param {String}  [options.method]  Force a method: 'join', 'message', 'sms'
	 *   @param {Object}  [options.interpolate]           Extra URL interpolation fields
	 */
	function whatsapp(platform, platformAppId, onSuccess, onCancel, options) {

		options = Q.extend({}, options);
		var appId = options.appId || Q.info.app;
		var cookieName = 'bridge_whatsapp_' + platformAppId;

		// ============================================================
		// CASE 1: Cookie Resume
		// ============================================================

		if (!options.ignoreCookies) {
			var cookieVal = Q.cookie(cookieName);
			if (cookieVal) {
				try {
					var saved = JSON.parse(cookieVal);
					if (saved && saved.xid) {
						priv.handleXid(
							platform,
							platformAppId,
							saved.xid,
							onSuccess,
							onCancel,
							Q.extend({ bridge: true }, options)
						);
						return;
					}
				} catch (e) {
					Q.cookie(cookieName, null, { path: '/' });
				}
			}
		}

		// ============================================================
		// Determine which method to use
		// ============================================================

		var storedPhone = Q.getObject(
			['loggedInUser', 'xids', 'whatsapp'], Users
		);
		var method = options.method;

		if (!method) {
			if (storedPhone) {
				// Returning user — prefer message-auth (free),
				// fall back to SMS if the extension isn't running
				method = 'message';
			} else {
				// New user — group join flow
				method = 'join';
			}
		}

		// ============================================================
		// CASE 2: New user — group join intent
		// ============================================================

		if (method === 'join') {
			Users.Intent.provision(
				"Users/authenticate",
				"whatsapp",
				appId,
				function (slots) {
					if (!slots) {
						return priv._doCancel(
							platform, platformAppId,
							"Intent provision failed",
							onSuccess, onCancel, options
						);
					}

					Users.Intent.start(slots.capability, {
						platform: "whatsapp",
						action: "Users/authenticate",
						method: "join",
						appId: appId,
						interpolate: Q.extend({}, options.interpolate)
					}).then(function () {
						// Listening for Users/intentComplete via socket.
						// The bridge extension reports the join, server
						// matches by timing, intent completes, user logs in.
					});
				}
			);
			return;
		}

		// ============================================================
		// CASE 3a: Returning user — message auth intent
		// ============================================================

		if (method === 'message') {
			Users.Intent.provision(
				"Users/authenticate",
				"whatsapp",
				appId,
				function (slots) {
					if (!slots) {
						return priv._doCancel(
							platform, platformAppId,
							"Intent provision failed",
							onSuccess, onCancel, options
						);
					}

					var token = slots.token || slots.capability;

					Users.Intent.start(slots.capability, {
						platform: "whatsapp",
						action: "Users/authenticate",
						method: "message",
						appId: appId,
						interpolate: Q.extend({
							authToken: token
						}, options.interpolate),
						// If the intent doesn't complete within timeout,
						// fall back to SMS
						timeout: Q.Config.get(
							['Users', 'bridge', 'messageAuthTimeout'], 60
						)
					}).then(function () {
						// Intent completed — user sent the auth message,
						// extension saw it, server matched the token.
					}).catch(function (err) {
						// Message auth timed out or failed.
						// Fall back to SMS OTP if we have a stored phone.
						if (storedPhone && method !== 'sms') {
							console.log('[Q.Bridge/WA] Message auth timed out, falling back to SMS');
							options.method = 'sms';
							options.ignoreCookies = true;
							whatsapp(platform, platformAppId, onSuccess, onCancel, options);
						} else {
							priv._doCancel(
								platform, platformAppId,
								err.message || "Message auth failed",
								onSuccess, onCancel, options
							);
						}
					});
				}
			);
			return;
		}

		// ============================================================
		// CASE 3b: Returning user — SMS OTP fallback
		// ============================================================

		if (method === 'sms') {
			if (!storedPhone) {
				return priv._doCancel(
					platform, platformAppId,
					"No stored phone for SMS verification",
					onSuccess, onCancel, options
				);
			}

			// Request an OTP to the stored phone
			Q.req('Users/otp', 'send', function (err, response) {
				if (err) {
					return priv._doCancel(
						platform, platformAppId,
						"SMS send failed",
						onSuccess, onCancel, options
					);
				}

				// Show OTP input dialog
				Q.prompt(
					Q.text.Users.whatsapp.enterOTP,
					function (code) {
						if (!code) {
							return priv._doCancel(
								platform, platformAppId,
								"OTP entry cancelled",
								onSuccess, onCancel, options
							);
						}

						// Verify the OTP
						Q.req('Users/otp', 'verify', function (err2, resp2) {
							if (err2 || !Q.getObject(['slots', 'verify', 'verified'], resp2)) {
								return priv._doCancel(
									platform, platformAppId,
									"OTP verification failed",
									onSuccess, onCancel, options
								);
							}
							// OTP verified — the server has re-authenticated
							// the user via their stored phone.
							priv.handleXid(
								platform, platformAppId,
								storedPhone,
								onSuccess, onCancel,
								Q.extend({ bridge: true, smsVerified: true }, options)
							);
						}, {
							method: 'post',
							fields: {
								phone: storedPhone,
								code: code,
								platform: 'whatsapp',
								appId: appId
							}
						});
					},
					{ placeholder: '000000', maxLength: 6 }
				);
			}, {
				method: 'post',
				fields: {
					phone: storedPhone,
					platform: 'whatsapp',
					appId: appId
				}
			});
			return;
		}

		// Unknown method
		priv._doCancel(
			platform, platformAppId,
			"Unknown auth method: " + method,
			onSuccess, onCancel, options
		);
	}

	/**
	 * Builds authentication fields for server-side authenticate call.
	 * For WhatsApp/bridge auth the server already has the phone number
	 * from the extension report, so this just passes along the bridge
	 * cookie payload if present.
	 */
	whatsapp.buildAuthFields = function (
		platform,
		platformAppId,
		onSuccess,
		onCancel,
		options
	) {
		options = options || {};
		var cookieName = 'bridge_whatsapp_' + platformAppId;
		var cookieVal = Q.cookie(cookieName);

		if (!cookieVal) {
			priv._doCancel(
				platform,
				platformAppId,
				"No WhatsApp bridge session",
				onSuccess,
				onCancel,
				options
			);
			return null;
		}

		try {
			var saved = JSON.parse(cookieVal);
			return {
				'Q.Users.authPayload.whatsapp': {
					xid: saved.xid,
					platform: 'whatsapp',
					appId: options.appId || Q.info.app
				}
			};
		} catch (e) {
			Q.cookie(cookieName, null, { path: '/' });
			priv._doCancel(
				platform,
				platformAppId,
				"Corrupt WhatsApp cookie",
				onSuccess,
				onCancel,
				options
			);
			return null;
		}
	};

	// ============================================================
	// Prompt Adapter
	// ============================================================

	Users.prompt = Users.prompt || {};

	Users.prompt.whatsapp = {

		template: null,

		getData: function (context) {
			return context;
		},

		render: function (context, container, done) {

			var platform = context.platform;
			var platformCapitalized = 'WhatsApp';

			var areUsing = Q.text.Users.prompt.areUsing.interpolate({
				platform: platform,
				Platform: platformCapitalized
			});
			var noLongerUsing = Q.text.Users.prompt.noLongerUsing.interpolate({
				platform: platform,
				Platform: platformCapitalized
			});

			var currentXid = Q.getObject(['loggedInUser', 'xids', 'whatsapp'], Users);
			var caption;

			if (currentXid) {
				container.append(_infoBlock(
					currentXid,
					noLongerUsing
				));
				caption = Q.text.Users.prompt.doSwitch.interpolate({
					platform: platform,
					Platform: platformCapitalized
				});
			} else {
				caption = Q.text.Users.prompt.doAuth.interpolate({
					platform: platform,
					Platform: platformCapitalized
				});
			}

			container.append(_authenticateActions(caption));
			done && done();
		}
	};

	function _infoBlock(xid, explanation) {
		var icon = Q.url('{{Users}}/img/platforms/whatsapp.png');
		var display = xid.length > 4
			? xid.slice(0, 3) + '****' + xid.slice(-4)
			: xid;
		return $("<div class='Users_whatsapp_block' />").append(
			$("<div class='Users_whatsapp_row' />")
				.append($("<img class='Users_whatsapp_icon' />").attr('src', icon))
				.append($("<div class='Users_whatsapp_text' />")
					.append($("<div class='Users_explanation' />").html(explanation))
					.append($("<div class='Users_whatsapp_xid' />").text(display))
				)
		);
	}

	function _authenticateActions(caption) {
		return $("<div class='Users_actions Q_buttons Q_big_prompt' />").append(
			$('<button type="submit" class="Q_button Q_main_button Users_confirm" />')
				.html(caption)
		);
	}

	return whatsapp;
});
