<?php

/**
 * Performs a sensitive action that was confirmed out of band. Runs when any
 * intent completes; acts only on the sensitive actions it knows, and always
 * re-validates at execution time rather than trusting request-time state.
 * @event Users/intent/complete {after}
 * @param {array} $params
 * @param {Users_Intent} $params.intent
 */
function Users_after_Users_intent_complete($params)
{
	$intent = $params['intent'];
	if ($intent->action !== 'Users/removeIdentifier') {
		return; // not a sensitive action we perform here
	}
	$user = Users_User::fetch($intent->userId);
	$identifier = $intent->getInstruction('identifier');
	if ($user and $identifier) {
		// removeIdentifier re-runs the last-identifier check itself
		$user->removeIdentifier($identifier);
	}
}
