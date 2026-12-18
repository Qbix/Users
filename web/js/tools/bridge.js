(function (Q, $) {

/**
 * Users/bridge tool — landing page widget for platform authentication.
 *
 * Flow on mobile (the main case — person scanning a QR at an event):
 *
 *   1. Page loads, provisions a Users_Intent, renders a button.
 *   2. Person taps "Join WhatsApp Group". Safari navigates to WhatsApp
 *      (or the app opens via universal link). This tab is now backgrounded
 *      and iOS will suspend it — the SSE connection dies.
 *   3. Person joins the group in WhatsApp.
 *   4. Person switches back to Safari (via app switcher or back gesture).
 *   5. The visibilitychange listener fires, polls GET /Users/bridge/listen
 *      with the token. If the intent has completed, shows "Connected!"
 *      and fires Q.Users.onLogin.
 *
 * The SSE is a nice-to-have for desktop (where the tab stays in the
 * foreground), but mobile can't rely on it. The visibilitychange poll
 * is the primary completion detection mechanism.
 *
 * @class Users_bridge
 * @constructor
 * @param {Object} options
 * @param {String} options.platform 'whatsapp' | 'instagram' | 'telegram' | 'messenger'
 * @param {String} [options.onConnected] Callback when auth completes
 */
Q.Tool.define('Users/bridge', function () {
	var tool = this;
	var state = tool.state;
	var $te = $(tool.element);

	var data = Q.getObject('Users.bridge', Q.plugins) || {};
	state.token = state.token || data.token;
	state.code = state.code || data.code;
	state.platform = state.platform || data.platform;
	state.platformUrl = state.platformUrl || data.platformUrl;
	state.listenUrl = state.listenUrl || data.listenUrl;
	state.checkUrl = state.checkUrl || data.checkUrl;

	if (!state.token) {
		console.warn('Users/bridge: no intent token');
		return;
	}

	var completed = false;
	var flowStarted = false;

	// =================================================================
	// Completion handling — shared by SSE and poll
	// =================================================================

	function handleCompleted(msg) {
		if (completed) return;
		completed = true;

		if (tool._sse) {
			tool._sse.close();
			tool._sse = null;
		}
		document.removeEventListener('visibilitychange', onVisibilityChange);

		$te.find('.Users_bridge_status_connecting').hide();
		$te.find('.Users_bridge_status_connected').show();
		$te.find('.Users_bridge_status').show();
		$te.find('.Users_bridge_button').hide();
		$te.find('.Users_bridge_instructions').hide();
		$te.find('.Users_bridge_fallback').hide();

		Q.handle(state.onConnected, tool, [msg]);

		if (Q.Users && Q.Users.onLogin) {
			Q.Users.onLogin.handle();
		}

		setTimeout(function () {
			Q.handle(state.onComplete, tool, [msg]);
		}, 1500);
	}

	function handleNeedVerification(msg) {
		// Timing was ambiguous — show the verification DM link
		showVerifyDM(msg.verifyUrl || null);
	}

	// =================================================================
	// SSE — works on desktop, best-effort on mobile
	// =================================================================

	function startSSE() {
		if (!state.listenUrl || tool._sse) return;

		var sse = new EventSource(state.listenUrl);
		tool._sse = sse;

		sse.onmessage = function (e) {
			var msg;
			try { msg = JSON.parse(e.data); } catch (err) { return; }

			if (msg.event === 'completed') {
				handleCompleted(msg);
			}
			if (msg.event === 'need_verification') {
				handleNeedVerification(msg);
			}
			if (msg.event === 'timeout') {
				sse.close();
				tool._sse = null;
				showFallback();
			}
		};

		sse.onerror = function () {
			if (sse.readyState === EventSource.CLOSED) {
				tool._sse = null;
				// Don't show fallback — the poll will handle it
			}
		};
	}

	// =================================================================
	// Visibility poll — the reliable path on mobile
	// =================================================================
	// When the person switches back to Safari after joining the group,
	// we poll the intent status. This handles:
	//   - iOS suspending the tab (SSE died)
	//   - Android doing the same
	//   - Person coming back minutes later

	var pollInFlight = false;

	function checkIntentStatus() {
		if (completed || pollInFlight || !state.checkUrl) return;

		pollInFlight = true;
		Q.req(state.checkUrl, ['status'], function (err, response) {
			pollInFlight = false;
			if (err) return;

			var status = Q.getObject('slots.status', response);
			if (!status) return;

			if (status.completed) {
				handleCompleted(status);
			} else if (status.needVerification) {
				handleNeedVerification(status);
			}
			// else: still pending — do nothing, they can wait or tap again
		}, { method: 'get', quiet: true });
	}

	function onVisibilityChange() {
		if (document.visibilityState === 'visible' && flowStarted && !completed) {
			// Small delay — give the server a moment to process the
			// extension's report, which may have arrived while we were
			// backgrounded
			setTimeout(checkIntentStatus, 800);
		}
	}

	// =================================================================
	// Fallback UI
	// =================================================================

	function showFallback() {
		$te.find('.Users_bridge_status_connecting').hide();
		$te.find('.Users_bridge_status_fallback').show();
		$te.find('.Users_bridge_status').show();
	}

	/**
	 * Show a "verify by DM" prompt when timing was ambiguous.
	 * The person already joined the group — this is a second step
	 * that sends a code in a 1:1 DM to resolve who is who.
	 */
	function showVerifyDM(verifyUrl) {
		var $verify = $te.find('.Users_bridge_verify');
		if (!$verify.length) {
			$verify = $('<div class="Users_bridge_verify" />')
				.appendTo($te);
		}

		var dmUrl = verifyUrl;
		if (!dmUrl && state.code) {
			// Build a wa.me link with the code as prefilled text
			var brandNumber = Q.getObject('Users.bridge.brandNumber', Q.plugins);
			if (brandNumber) {
				dmUrl = 'https://wa.me/' + brandNumber
					+ '?text=' + encodeURIComponent('verify-' + state.code);
			}
		}

		$te.find('.Users_bridge_status_connecting').hide();
		$te.find('.Users_bridge_button').hide();

		var html = '<p class="Users_bridge_verify_text">'
			+ (Q.getObject('Users.bridge.verifyInstructions', Q.plugins)
				|| 'One more step — tap below to verify:')
			+ '</p>';

		if (dmUrl) {
			html += '<a class="Users_bridge_verify_button Q_button" href="'
				+ Q.htmlEncode(dmUrl) + '">'
				+ (Q.getObject('Users.bridge.verifyLabel', Q.plugins)
					|| 'Send verification')
				+ '</a>';
		} else if (state.code) {
			html += '<p>Send this code to us in a message:</p>'
				+ '<div class="Users_bridge_code">' + Q.htmlEncode(state.code) + '</div>';
		}

		$verify.html(html).show();
	}

	// =================================================================
	// Button tap — start the flow
	// =================================================================

	$te.on(Q.Pointer.fastclick, '.Users_bridge_button', function (e) {
		flowStarted = true;

		// Record the click timestamp for timing correlation
		var now = Math.floor(Date.now() / 1000);
		Q.req('Users/bridge/clicked', ['recorded'], function () {
			// fire and forget
		}, {
			method: 'post',
			fields: {
				token: state.token,
				clickedAt: now,
				platform: state.platform
			}
		});

		// Show connecting status
		$te.find('.Users_bridge_status').show();
		$te.find('.Users_bridge_status_connecting').show();

		// Start SSE (best-effort — will likely die on mobile)
		startSSE();

		// Start listening for visibility changes — this is the
		// reliable path that works when the person comes back to Safari
		document.addEventListener('visibilitychange', onVisibilityChange);

		// On mobile, the link navigates away from this page to WhatsApp.
		// The tap opens the platform URL — let it proceed naturally.
		// When the person comes back, onVisibilityChange fires.
	});

	// For Instagram (comment-based), start listening immediately
	// since the code is shown on page load
	if (state.platform === 'instagram') {
		flowStarted = true;
		startSSE();
		document.addEventListener('visibilitychange', onVisibilityChange);
	}

}, {
	platform: 'whatsapp',
	token: null,
	code: null,
	platformUrl: null,
	listenUrl: null,
	checkUrl: null,
	onConnected: new Q.Event(),
	onComplete: new Q.Event()
}, {
	Q: {
		beforeRemove: function () {
			if (this._sse) {
				this._sse.close();
			}
			document.removeEventListener('visibilitychange', onVisibilityChange);
		}
	}
});

})(Q, Q.jQuery);
