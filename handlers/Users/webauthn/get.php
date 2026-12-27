<?php

/**
 * Returns the options a browser needs to start a WebAuthn ceremony -- either
 * creating a passkey (register) or producing an assertion (authenticate). The
 * challenge is generated here and kept single-use in the session.
 *
 * @module Users
 * @class HTTP Users webauthn
 * @method get
 * @param {array} [$_REQUEST]
 *   @param {boolean} [$_REQUEST.register=false] true for a creation ceremony
 *     (requires a logged-in user); otherwise a request (assertion) ceremony
 *   @param {string} [$_REQUEST.purpose='login'] "login" or "step_up"; controls
 *     the userVerification policy
 * @return {void} sets the "options" slot
 */
function Users_webauthn_get()
{
	Q_Valid::requireOrigin(true);

	// secret bundle for a credential the logged-in user owns (PRF salt +
	// wrapped key), used by the client to re-derive its encryption key
	if (!empty($_REQUEST['secret'])) {
		Q_Request::requireFields(array('credentialId'), true);
		$user = Users::loggedInUser(true);
		Q_Response::setSlot('secret',
			Users_WebAuthn::getSecret($user, $_REQUEST['credentialId']));
		return;
	}

	$register = !empty($_REQUEST['register']);
	$purpose = Q::ifset($_REQUEST, 'purpose', 'login');
	if ($register) {
		$user = Users::loggedInUser(true);
		$options = Users_WebAuthn::registrationOptions($user, $purpose);
	} else {
		// usernameless by default: no user -> empty allowCredentials (discoverable),
		// which also avoids revealing whether an identifier has a passkey
		$user = Users::loggedInUser(false, false);
		$options = Users_WebAuthn::authenticationOptions($user, $purpose);
	}
	Q_Response::setSlot('options', $options);
}
