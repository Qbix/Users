<?php

function Users_loggedInUser_response()
{
    $user = Users::loggedInUser(false, true);
    // false rather than null: a null slot counts as unfilled, which fails the request.
    // exportArray() keeps passphraseHash, salt, sessionId etc. on the server.
    Q_Response::setSlot('user', $user ? $user->exportArray() : false);
}
