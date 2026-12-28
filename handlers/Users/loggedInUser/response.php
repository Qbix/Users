<?php

function Users_loggedInUser_response()
{
    $user = Users::loggedInUser(false, true);
    // false rather than null: a null slot counts as unfilled, which fails the request.
    // exportArray() keeps passphraseHash, salt, sessionId etc. on the server.
    Q_Response::setSlot('user', $user ? $user->exportArray() : false);
    // Users/Intent/start.js requests ['user','finishUrl'] on every loggedInUser poll,
    // and a missing (or null) slot fails the whole request. The out-of-band "finish
    // number" step was removed (see Users_Intent::complete, which no longer calls
    // awaitFinish), so pendingIntent is never set and there is never a pending finish.
    // Always report false so the waiting browser's poll succeeds and it can detect
    // that a Telegram/QR login completed and reload as logged in.
    Q_Response::setSlot('finishUrl', false);
}
