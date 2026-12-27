<?php

/**
 * Store the client-produced wrapped key for a passkey the logged-in user owns.
 * The server keeps only opaque bytes: it never sees the client secret (derived
 * from the authenticator's PRF output, a largeBlob, IndexedDB, or a password)
 * nor the unwrapped per-user key.
 *
 * @module Users
 * @class HTTP Users webauthn
 * @method put
 * @param {array} [$_REQUEST]
 *   @param {string} $_REQUEST.credentialId the credential to attach the key to
 *   @param {string} $_REQUEST.wrappedKey base64 of the wrapped key (or '' to clear)
 *   @param {string} $_REQUEST.mechanism one of prf, largeBlob, indexeddb, password, none
 * @return {void} sets the "enrolled" slot
 */
function Users_webauthn_put()
{
	Q_Valid::requireOrigin(true);
	Q_Request::requireFields(array('credentialId', 'mechanism'), true);
	$user = Users::loggedInUser(true);
	$pk = Users_WebAuthn::enrollSecret(
		$user,
		$_REQUEST['credentialId'],
		Q::ifset($_REQUEST, 'wrappedKey', ''),
		$_REQUEST['mechanism']
	);
	Q_Response::setSlot('enrolled', array(
		'credentialId' => $pk->credentialId,
		'mechanism' => $pk->secretMechanism
	));
}
