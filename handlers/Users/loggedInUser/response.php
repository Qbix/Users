<?php

function Users_loggedInUser_response()
{
    $user = Users::loggedInUser(false, true);
    // false rather than null: a null slot counts as unfilled, which fails the request.
    // exportArray() keeps passphraseHash, salt, sessionId etc. on the server.
    Q_Response::setSlot('user', $user ? $user->exportArray() : false);
    // an approval made on another device is waiting for this browser; fill the
    // finishUrl slot that Users/Intent/start.js reads on its loggedInUser poll
    if (!$user and !empty($_SESSION['Users']['pendingIntent'])) {
        Q_Response::setSlot('finishUrl', Q_Request::baseUrl()
            . '/Users/intent?finish=' . urlencode($_SESSION['Users']['pendingIntent']));
    }
}
