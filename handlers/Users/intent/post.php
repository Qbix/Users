<?php
/**
 * Used by HTTP clients to create (or reuse) an authentication intent.
 * An "intent" represents a pending authentication or connection flow
 * (e.g. via Telegram, Web3 wallet, or another external identity provider).
 *
 * @module Users
 * @class HTTP Users intent
 * @method post
 * @param {array} [$params] Parameters that can come from the request
 *   @param {string} [$params.capability] Optional. A capability token granting permission to create or reuse the intent.
 *   @param {string} [$params.platform] Optional. Target platform some the authentication (e.g. "telegram", "web3").
 *   @param {string} [$params.redirect] Optional. URL to redirect to after completing the external authentication.
 *   @param {string} [$params.sessionId] Optional. A specific sessionId to attach this intent to (defaults to current session).
 *   @param {string} [$params.userId] Optional. If provided, associates the intent with this user.
 * @throws {Users_Exception_NotAuthorized}
 * @throws {Q_Exception_MissingValue}
 * @return {array} Returns the created intent in the "intent" slot:
 *   {
 *     "token": "...",
 *     "sessionId": "...",
 *     "platform": "...",
 *     "createdTime": "..."
 *   }
 */
function Users_intent_post()
{
	if (isset($_POST['finishIntent'])) {
		$intent = Users_Intent::fetch((string)$_POST['finishIntent'], true);
		$base = Q_Request::baseUrl();
		Q_Response::redirect($intent->finish(Q::ifset($_POST, 'number', ''))
			? ($intent->url ? $intent->url : $base)
			: $base . '/Users/intent?finish=' . urlencode($intent->token));
		return;
	}
	if (isset($_POST['disconnect'])) {
		return Users_intent_post_disconnect($_POST['disconnect']);
	}
	if (isset($_POST['confirmIntent'])) {
		return Users_intent_post_confirm($_POST['confirmIntent']);
	}

	Q_Request::requireFields(array('capability'), true);
	$capability = new Q_Capability($_REQUEST['capability']);

	// Validate capability signature and permission
	if (!Q_Valid::capability($capability, 'Users/intent')) {
		throw new Users_Exception_NotAuthorized();
	}

	// Extract relevant fields from capability data
	$data = Q::ifset($capability, 'data', $capability);
	$fieldNames = array('token', 'action', 'platform', 'appId', 'url');
	$fields = Q::take($data, $fieldNames);
	Q::take($_REQUEST, $fieldNames, $fields);

	// Validate required fields
    if ($fields['action'] === 'Users/authenticate') {
        foreach ($fields as $k => $v) {
            if (!isset($v)) {
                throw new Q_Exception_MissingField(array('field' => $k));
            }
        }
    }

	// Attach user ID and timestamp
	$user = Users::loggedInUser();
	$fields['userId'] = $user ? $user->id : null;

	// Idempotent insert: reuse existing intent if same token already exists
	$intent = Users_Intent::select()
		->where(array('token' => $fields['token']))
		->fetchDbRow();

	if (!$intent) {
		$instructions = $fields;
		foreach (Users_Intent::fieldNames() as $f) {
			unset($instructions[$f]);
		}
		$intent = Users_Intent::newIntent(
			$fields['action'], $fields['userId'], $instructions, $fields['token'], $fields['url']
		);
		Q_Session::start();
		$intents = Q::ifset($_SESSION, 'Users', 'intents', array());
		$intents[] = $intent->token;
		$_SESSION['Users']['intents'] = $intents;
	}

	$socketCapability = new Q_Capability($capability);
	$socketCapability->addPermission('Users/socket');

	// Return minimal info (AJAX-safe)
	Q_Response::setSlot('intent', $intent->exportArray());
	Q_Response::setSlot('capability', $socketCapability->exportArray());
}
/**
 * The person pressed Continue on the confirmation page. The secret was stored
 * in their own session when that page was requested, so another site cannot
 * submit this form for them.
 */
function Users_intent_post_confirm($token)
{
	$expected = Q::ifset($_SESSION, 'Users', 'intentConfirm', $token, null);
	$secret = Q::ifset($_POST, 'secret', '');
	if (!$expected or !is_string($secret)
	or !hash_equals($expected['secret'], $secret)) {
		throw new Users_Exception_NotAuthorized();
	}
	unset($_SESSION['Users']['intentConfirm'][$token]);

	$intent = Users_Intent::fetch($token, true);
	if (!$intent->isValid() or !$intent->claim()) {
		throw new Q_Exception_Expired();
	}
	$intent->accept(array(
		'evenIfCompleted' => true,
		'newSessionId' => true
	));
	Q_Response::redirect($expected['then']);
}

/**
 * Undo a connection to an external account, from the link in the notice.
 * Also ends the session in which the account was connected.
 */
function Users_intent_post_disconnect($token)
{
	$expected = Q::ifset($_SESSION, 'Users', 'intentConfirm', $token, null);
	$secret = Q::ifset($_POST, 'secret', '');
	if (!$expected or !is_string($secret)
	or !hash_equals($expected['secret'], $secret)) {
		throw new Users_Exception_NotAuthorized();
	}
	unset($_SESSION['Users']['intentConfirm'][$token]);
	$intent = Users_Intent::fetch($token, true);
	if ($intent->action !== 'Users/disconnect'
	or !$intent->isValid() or !$intent->claim()) {
		throw new Q_Exception_Expired();
	}
	Users::disconnect(
		$intent->userId,
		$intent->getInstruction('platformApp'),
		$intent->getInstruction('xid'),
		$intent->getInstruction('sessionId')
	);
	Q_Response::redirect(Q_Request::baseUrl() . '/Users/intent?disconnected=1');
}
