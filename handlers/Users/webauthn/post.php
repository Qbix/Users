<?php

/**
 * Verifies a WebAuthn ceremony result.
 *
 *  - register: store a new passkey for the logged-in user.
 *  - authenticate + purpose "login": verify an assertion and log the user in.
 *  - authenticate + purpose "step_up": verify a user-verified assertion and use
 *    it to complete a pending sensitive-action intent (the same gate the
 *    out-of-band confirmation link completes), so a passkey is an in-band
 *    second factor for sensitive actions.
 *
 * @module Users
 * @class HTTP Users webauthn
 * @method post
 * @param {array} [$_REQUEST]
 *   @param {boolean} [$_REQUEST.register=false]
 *   @param {string} [$_REQUEST.purpose='login'] "login" or "step_up"
 *   @param {array} $_REQUEST.response The PublicKeyCredential the browser produced
 *   @param {string} [$_REQUEST.token] For step_up: the pending intent's token
 *   @param {string} [$_REQUEST.nickname] For register: a label for the credential
 * @return {void}
 */
function Users_webauthn_post()
{
	Q_Valid::requireOrigin(true);
	Q_Request::requireFields(array('response'), true);
	$response = $_REQUEST['response'];
	$register = !empty($_REQUEST['register']);
	$purpose = Q::ifset($_REQUEST, 'purpose', 'login');

	if ($register) {
		$user = Users::loggedInUser(true);
		$pk = Users_WebAuthn::verifyRegistration($user, $response);
		Q_Response::setSlot('registered', true);
		Q_Response::setSlot('credentialId', $pk->credentialId);
		return;
	}

	$userId = Users_WebAuthn::verifyAuthentication($response, $purpose);

	if ($purpose === 'step_up') {
		Q_Request::requireFields(array('token'), true);
		$token = $_REQUEST['token'];
		$intent = new Users_Intent(array('token' => $token));
		if (!$intent->retrieve()) {
			throw new Q_Exception_MissingRow(array(
				'table' => 'Users_Intent', 'criteria' => "token=$token"
			));
		}
		// The assertion must belong to the user who started the action, and the
		// intent must belong to this very session -- a step-up can't complete
		// another session's pending action.
		if ($intent->userId !== $userId or $intent->sessionId !== Q_Session::id()) {
			throw new Users_Exception_NotAuthorized();
		}
		// completes the intent, firing Users/intent/complete; the dispatcher
		// performs the sensitive action and re-validates at execution time
		if (!$intent->complete()) {
			throw new Q_Exception("WebAuthn: could not complete the pending action");
		}
		Q_Response::setSlot('stepUp', true);
		Q_Response::setSlot('userId', $userId);
		return;
	}

	// purpose "login": set the authenticated user as logged in
	$user = Users_User::fetch($userId, true);
	Users::setLoggedInUser($user, array('newSessionId' => true));
	Q_Response::setSlot('loggedIn', true);
	Q_Response::setSlot('userId', $userId);
}
