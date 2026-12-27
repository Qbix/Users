<?php

function Users_before_Q_objects(&$params)
{
	$app = Q::app();

	// Safari auth payload handling moved to the Facebook plugin.

	$duri = Q_Dispatcher::uri();
	$actions = array('activate' => true);
	if ($duri->module === 'Users' && isset($actions[$duri->action])) {
		Q::event("Users/{$duri->action}/objects");
	}

	// Fire an event for hooking into, if necessary
	Q::event('Users/objects', array(), 'after');

	if ($user = Users::loggedInUser(false, false)
	and $user->preferredLanguage
	and Q_Config::get('Users', 'login', 'setLanguage', true)
	and !Q_Request::special('language')) {
		Q_Text::setLanguage($user->preferredLanguage);
	}

	// Signature verification for required-login endpoints
	$sigField = Q_Config::get('Users', 'signatures', 'sigField', null);
	$nonceField = Q_Config::get('Users', 'signatures', 'nonceField', null);

	if ($sigField && !empty($_SESSION['Users']['publicKey'])) {
		$sigField = str_replace('.', '_', $sigField);
		$rl = Q_Config::get('Users', 'requireLogin', array());

		foreach ($rl as $k => $v) {
			$ruri = Q_Uri::from($k);

			// Skip rules that don't match the current request
			if (($ruri->module != '*' && $ruri->module != $duri->module)
			|| ($ruri->action != '*' && $ruri->action != $duri->action)) {
				continue;
			}

			// Nonce check
			if ($nonceField) {
				Q_Valid::requireFields(array($nonceField), $_POST, true);
				$nonce = $_POST[$nonceField];
				$prevNonce = Q::ifset($_SESSION, 'Users', 'nonce', 0);
				if ($nonce <= $prevNonce) {
					throw new Q_Exception_WrongValue(array(
						'field' => $nonceField,
						'range' => "something > $prevNonce"
					));
				}
				$_SESSION['Users']['nonce'] = $nonce;
				// session will probably be saved, unless transaction is rolled back
			}

			// Validate the signature. Keep signature embedded in $payload[$sigField]
			// so Users::verify can find it; pass true for lookInSession.
			$payload = $_POST;
			if (empty($payload[$sigField])) {
				throw new Users_Exception_MissingSignature();
			}
			// Ensure nonceField is covered by the signature's fieldNames
			if ($nonceField
			&& isset($payload[$sigField]['fieldNames'])
			&& is_array($payload[$sigField]['fieldNames'])
			&& !in_array($nonceField, $payload[$sigField]['fieldNames'])) {
				$payload[$sigField]['fieldNames'][] = $nonceField;
			}

			try {
				if (Users::verify($payload, true) === false) {
					throw new Users_Exception_NotAuthorized();
				}
			} catch (Q_Exception_MissingPHPVersion $e) {
				// we can't check the signature because PHP is too old,
				// so we can silently exit, or write to the log
				// SECURITY: inform the admins to update their PHP
			}
			break; // matched a rule and verified; done
		}
	}

	// If app is in preview mode (for screenshots) and user is not logged in
	if (!$user and Q_Config::get('Users', 'previewMode', false)) {
		// find first valid user and login
		$users = Users_User::select()
			->where(array(
				'signedUpWith !=' => 'none'
			))
			->orderBy('insertedTime', false)
			->limit(1000, 0)
			->fetchDbRows();
		foreach ($users as $user) {
			if (Users::isCommunityId($user->id)) {
				continue;
			}
			Users::setLoggedInUser($user);
			break;
		}
	}

	// SECURITY: No session fixation attacks, switch to using intents
	// if (!empty($_GET['Q_Users_newSessionId'])) {
	// 	try {
	// 		Q::event("Users/session/put", [], false, false, $fieldsToClear);
	// 	} catch (Exception $exception) {}
	// 	if (empty($fieldsToClear)) {
	// 		$fieldsToClear = array('Q.Users.appId', 'Q.Users.newSessionId', 'Q.Users.signature', 'Q.Users.deviceId', 'Q.timestamp', 'Q.Users.platform');
	// 	}
	// 	$queryString = $_SERVER["QUERY_STRING"];
	// 	$request_uri_parts = explode('?', $_SERVER['REQUEST_URI']);
	// 	$request_uri = $request_uri_parts[0];
	// 	foreach ($fieldsToClear as $key) {
	// 		$queryString = preg_replace("/$key=?[^\&]*\&?/", "", $queryString);
	// 	}
	// 	$newUrl = (empty($_SERVER['HTTPS']) ? 'http' : 'https') . "://$_SERVER[HTTP_HOST]$request_uri?".$queryString;
	// 	Q_Response::redirect($newUrl);
	// }

	// The session may not be started yet on a plain page load
	if (Q_Request::method() === 'GET' and !Q_Request::isAjax()
	and Q_Session::requestedId()) {
		Q_Session::start();
	}

	// Confirming a sensitive action from a link we delivered out of band.
	// Needs both the session (logged in as the user) and the secret (proof of
	// control of the channel the link was sent to).
	if (!empty($_GET['approve']) and isset($_GET['s'])) {
		$base = Q_Request::baseUrl();
		$ai = Users_Intent::fetch($_GET['approve']);
		$au = Users::loggedInUser(false, false);
		if ($ai and $au and $ai->userId === $au->id
		and $ai->isValid() and empty($ai->completedTime)) {
			$stored = $ai->getInstruction('secret');
			if ($stored and hash_equals((string)$stored, hash('sha256', (string)$_GET['s']))) {
				$ai->complete();
			}
		}
		Q_Response::redirect($base);
		return;
	}

	// Back from the approving device, in the browser which started the intent
	if ($secret = Q_Request::special('Users.return')
	and $intent = Users_Intent::fetch(Q_Request::special('Users.intent', ''))
	and $intent->finish(null, $secret)) {
		Q_Response::redirect($intent->url ? $intent->url : Q_Request::baseUrl());
		return;
	}
	// An approval is waiting for this browser: ask for the number, once
	if (!empty($_SESSION['Users']['pendingIntent'])
	and Q_Request::method() === 'GET' and !Q_Request::isAjax()
	and !Users::loggedInUser(false, false)) {
		$pending = $_SESSION['Users']['pendingIntent'];
		unset($_SESSION['Users']['pendingIntent']);
		Q_Response::redirect(Q_Request::baseUrl() . '/Users/intent?finish=' . urlencode($pending));
		return;
	}

	if ($token = Q_Request::special('Users.intent')
	and $intent = Users_Intent::fetch($token)
	and $intent->action !== 'Users/bridge') { // see Users_before_Q_responseExtras
		if (!$intent->isValid()) {
			throw new Q_Exception_Expired();
		}
		if (!empty($intent->completedTime)) {
			return; // already used: it logs nobody in
		}
		$target = $intent->targetUserId();
		$current = Users::loggedInUser(false, false);
		if ($target and (!$current or $current->id !== $target)) {
			// Following a link must never change who is logged in.
			// Ask first, on a page which only shows the question.
			Q_Session::setNonce();
			$base = Q_Request::baseUrl();
			$then = preg_replace('/([?&])Q(\.|_|%2E)Users(\.|_|%2E)intent=[^&]*&?/i', '$1', Q_Request::url(true));
			$then = rtrim($then, '?&');
			$_SESSION['Users']['intentConfirm'][$intent->token] = array(
				'secret' => bin2hex(random_bytes(16)),
				'then' => Q::startsWith($then, $base) ? $then : $base
			);
			Q_Response::redirect($base . '/Users/intent?confirm=' . urlencode($intent->token));
			return;
		}
		$intent->accept();
		Q_Response::setScriptData('Q.plugins.Users.intent', $intent->exportArray());
	}
}