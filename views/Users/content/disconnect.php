<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="same-origin">
<style>
	body { font-family: sans-serif; max-width: 24em; margin: 3em auto; padding: 0 1em; }
	input[type=text], button { font-size: 1.2em; padding: 0.5em 1em; }
	input[type=text] { width: 6em; }
</style>
<title>Disconnect account</title>
</head>
<body>
<?php if ($done): ?>
	<h1>Disconnected</h1>
	<p>That account can no longer log in as you. Check your other devices and settings too.</p>
<?php else: ?>
	<h1>Disconnect this account?</h1>
	<p><?php echo Q_Html::text($account) ?></p>
	<form method="post" action="<?php echo Q_Html::text($action) ?>">
		<input type="hidden" name="disconnect" value="<?php echo Q_Html::text($token) ?>">
		<input type="hidden" name="secret" value="<?php echo Q_Html::text($secret) ?>">
		<input type="hidden" name="Q.nonce" value="<?php echo Q_Html::text($nonce) ?>">
		<button type="submit">Disconnect</button>
	</form>
<?php endif ?>
	<p><a href="<?php echo Q_Html::text($home) ?>">Home</a></p>
</body>
</html>
