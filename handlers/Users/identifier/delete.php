<?php

function Users_identifier_delete()
{
	$user = Users::loggedInUser(true);
	$identifier = Users::requestedIdentifier($type);

	if (!$type) {
		throw new Q_Exception(
			"a valid email address or mobile number is required", 
			array('identifier', 'mobileNumber', 'emailAddress')
		);
	}

	// Never remove the only way to log in (checked again inside removeIdentifier)
	if ($user->identifierCount() <= 1) {
		throw new Users_Exception_LastIdentifier();
	}

	// If configured sensitive, send a confirmation link and stop here; the
	// removal happens when the link is opened (Users/after/Users_intent_complete)
	$token = Users::requireConfirmation('Users/removeIdentifier',
		compact('identifier'), array('label' => $identifier));
	if ($token) {
		Q_Response::setSlot('pending', $token);
		return;
	}

	$user->removeIdentifier($identifier);
}
