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
<title>Enter the number</title>
</head>
<body>
	<h1>Enter the number</h1>
	<p>Type the number shown on the device where you approved this login. If you didn't approve anything yourself, close this page.</p>
	<form method="post" action="<?php echo Q_Html::text($action) ?>">
		<input type="hidden" name="finishIntent" value="<?php echo Q_Html::text($token) ?>">
		<input type="hidden" name="Q.nonce" value="<?php echo Q_Html::text($nonce) ?>">
		<input type="text" name="number" inputmode="numeric" autocomplete="off" maxlength="4" required>
		<button type="submit">Log in</button>
	</form>
	<p><a href="<?php echo Q_Html::text($home) ?>">Cancel</a></p>
</body>
</html>
