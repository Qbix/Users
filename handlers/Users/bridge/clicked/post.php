<?php
/**
 * Records the timestamp when the guest clicked the platform button
 * on the landing page (e.g., "Join WhatsApp Group").
 *
 * POST /Users/bridge/clicked
 * {token: "abc123", clickedAt: 1723147200}
 *
 * This timestamp is what the timing correlator matches against the
 * DOM event timestamp reported by the extension.
 */
function Users_bridge_clicked_post()
{
	$token = Q::ifset($_REQUEST, 'token', null);
	$clickedAt = Q::ifset($_REQUEST, 'clickedAt', time());

	if (!$token) {
		throw new Q_Exception_RequiredField(array('field' => 'token'));
	}

	$intent = Users_Intent::fromToken($token);
	if (!$intent) {
		throw new Q_Exception_MissingRow(array(
			'table' => 'Users_Intent',
			'criteria' => "token=$token"
		));
	}

	// Only the user who provisioned the intent can record the click
	$user = Users::loggedInUser(true);
	if ($intent->userId !== $user->id) {
		throw new Users_Exception_NotAuthorized();
	}

	$intent->setExtra('clickedAt', (int)$clickedAt);
	$intent->setExtra('platform', Q::ifset($_REQUEST, 'platform', null));
	$intent->save();

	echo Q::json_encode(array('recorded' => true));
}
