<?php

/**
 * Used to generate an intent and redirect to external platform app
 *
 * @module Users
 * @class HTTP Users intent
 * @method get
 * @param {array} $_REQUEST 
 * @param {string} $_REQUEST.capability May contain the required action and platform, otherwise you must specify them.
 * @param {string} [$_REQUEST.action] Override desired action, e.g. 'Users/authenticate'
 * @param {string} [$_REQUEST.platform] Override desired action. The external platform to redirect to afterwards
 * @param {string} [$_REQUEST.appId] Optional. The external platform appId used to load info
  *   with fields to interpolate into the redirection URL
 * @param {string} [$_REQUEST.field="redirect"] Optional. Names a diffent config field under
 *    the config Users/intents/actions/$action/$platform, default is "redirect"
 * @param {array} [$_REQUEST.instructions] Any additional instructions for the action, 
 *   if listed under Users/intents/actions/$action/instructions config
 * @param {array} [$_REQUEST.interpolate] Any additional fields to interpolate into the pattern
 *   found in config under Users/intents/actions/$action/$platform/$field
 * @return {void}
 */
function Users_intent_response()
{
    if (Q_Request::method() === 'POST' and (isset($_POST['confirmIntent'])
    or isset($_POST['finishIntent']) or isset($_POST['disconnect']))) {
        return false; // already handled in Users/intent/post
    }
    if (!Q_Request::isAjax() and (isset($_GET['finish'])
    or isset($_GET['disconnect']) or isset($_GET['disconnected']))) {
        echo Users_intent_response_page();
        return false;
    }
    if (!Q_Request::isAjax() and isset($_GET['confirm'])) {
        echo Users_intent_response_confirm($_GET['confirm']);
        return false;
    }

    if (Q_Request::isAjax()) {
        // just get a new token and capability
        Q_Request::requireOrigin(true);
        $slotNames = Q_Request::slotNames();
        if (in_array('token', $slotNames)) {
            $capability = Users_Intent::capability();
            Q_Response::setSlot('token', $capability->data['token']);
            Q_Response::setSlot('capability', $capability->exportArray());
        }
        return true;
    }

    // normal non-AJAX request, create new intent and redirect
    $intent = null;
    if (isset($_REQUEST['capability'])) {
        $capability = new Q_Capability($_REQUEST['capability']);
        if (!Q_Valid::capability($capability, array('Users/intent'))) {
            throw new Users_Exception_NotAuthorized();
        }
        if (isset($capability->data['token'])) {
            $intent = (new Users_Intent(array(
                'token' => $capability->data['token']
            )))->retrieve();
            if ($intent) {
                if (!empty($intent->action)) {
                    $action = $intent->action;
                }
                if ($intent->getInstruction('platform')) {
                    $platform = $intent->getInstruction('platform');
                }
            }
        }
    }
    if (!isset($action)) {
        Q_Request::requireFields(array('action'), true);
        $action = $_REQUEST['action'];
    }
    if (!isset($platform)) {
        Q_Request::requireFields(array('platform'), true);
        $platform = $_REQUEST['platform'];
    }
    $sessionId = Q_Session::requestedId();
    if (!$sessionId) {
        // no session ID, redirect back if we can
        if ($refererURL = Q::ifset($_SERVER, 'HTTP_REFERER', null)) {
            Q_Response::redirect($refererURL);
        } else {
            http_response_code(500);
            echo "No active session";
        }
        return false;
    }
    $appId = Q::ifset($_REQUEST, 'appId', Q::app());
    $field = Q::ifset($_REQUEST, 'field', 'redirect');
    list($appId, $info) = Users::appInfo($platform, $appId);
    $interpolate = Q::ifset($_REQUEST, 'interpolate', array());
    if (!$intent) {
        $user = Users::loggedInUser();
        $userId = $user ? $user->id : null;
        $intent = Users_Intent::newIntent($action, $userId, array(
            'platform' => $platform,
            'appId' => $appId
        ));
    }
    Q_Session::start();
	$intents = Q::ifset($_SESSION, 'Users', 'intents', array());
    $intents[] = $intent->token;
    $_SESSION['Users']['intents'] = $intents;
    // SECURITY: appInfo (server) must override request-supplied interpolate,
    // so a caller can't retarget the redirect to another bot or host.
    $params = array_merge(
        $interpolate,
        $info,
        $intent->getAllInstructions(),
        array('token' => $intent->token)
    );
    $pattern = Q_Config::get('Users', 'intents', 'actions', $action, $platform, $field, false);
    if (!$pattern) {
        if (empty($intent->url)) {
            http_response_code(500);
            echo "Missing intent->url to redirect to.";
        } else {
            $url = Q_Uri::fixUrl(
                $intent->url . '?Q.Users.intent=' . urlencode($intent->token)
            );
            Q_Response::redirect($url);
        }
    } else {
        $url = Q::interpolate($pattern, $params);
        Q_Response::redirect($url);
    }
    return false; // to prevent XSS, don't return anything to JS, simply redirect the user
}
/**
 * A standalone page asking whether to log in. Changes nothing by itself.
 */
function Users_intent_response_confirm($token)
{
    $expected = is_string($token)
        ? Q::ifset($_SESSION, 'Users', 'intentConfirm', $token, null)
        : null;
    $intent = $expected ? Users_Intent::fetch($token) : null;
    $user = ($intent and $intent->isValid() and empty($intent->completedTime))
        ? Users_User::fetch($intent->targetUserId(), false)
        : null;
    if (!$user) {
        throw new Q_Exception_Expired();
    }
    Q_Response::header('Cache-Control: no-store');
    Q_Response::header('X-Frame-Options: DENY');
    Q_Response::header("Content-Security-Policy: frame-ancestors 'none'");
    $current = Users::loggedInUser(false, false);
    return Q::view('Users/content/confirmIntent.php', array(
        'name' => $user->username ? $user->username : $user->id,
        'currentName' => $current ? ($current->username ? $current->username : $current->id) : null,
        'action' => Q_Request::baseUrl() . '/Users/intent',
        'token' => $token,
        'secret' => $expected['secret'],
        'nonce' => Q_Session::calculateNonce(),
        'cancel' => Q_Request::baseUrl()
    ));
}

/**
 * Standalone pages: type the number, or disconnect an external account
 */
function Users_intent_response_page()
{
    Q_Response::header('Cache-Control: no-store');
    Q_Response::header('X-Frame-Options: DENY');
    Q_Response::header("Content-Security-Policy: frame-ancestors 'none'");
    $base = Q_Request::baseUrl();
    $fields = array('action' => $base . '/Users/intent', 'home' => $base,
        'nonce' => Q_Session::calculateNonce());
    if (isset($_GET['disconnected'])) {
        return Q::view('Users/content/disconnect.php', $fields + array('done' => true));
    }
    $token = (string)Q::ifset($_GET, 'finish', Q::ifset($_GET, 'disconnect', ''));
    $intent = Users_Intent::fetch($token);
    if (!$intent or !$intent->isValid()) {
        throw new Q_Exception_Expired();
    }
    if (isset($_GET['finish'])) {
        if (!$intent->getInstruction('finish') or $intent->sessionId !== Q_Session::id()) {
            throw new Q_Exception_Expired();
        }
        return Q::view('Users/content/finishIntent.php', $fields + array('token' => $token));
    }
    if ($intent->action !== 'Users/disconnect' or !empty($intent->completedTime)) {
        throw new Q_Exception_Expired();
    }
    $secret = bin2hex(random_bytes(16));
    $_SESSION['Users']['intentConfirm'][$token] = array('secret' => $secret);
    return Q::view('Users/content/disconnect.php', $fields + array(
        'done' => false, 'token' => $token, 'secret' => $secret,
        'account' => $intent->getInstruction('account')
    ));
}
