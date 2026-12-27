<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="same-origin">
<title>Confirm login</title>
<style>
	body { font-family: sans-serif; max-width: 24em; margin: 3em auto; padding: 0 1em; }
	button { font-size: 1.1em; padding: 0.6em 1.4em; }
</style>
</head>
<body>
	<h1>Log in as <?php echo Q_Html::text($name) ?>?</h1>
	<?php if ($currentName): ?>
		<p>This will replace your current login as <?php echo Q_Html::text($currentName) ?>.</p>
	<?php endif ?>
	<p>Continue only if you asked for this link or QR code yourself.</p>
	<form method="post" action="<?php echo Q_Html::text($action) ?>">
		<input type="hidden" name="confirmIntent" value="<?php echo Q_Html::text($token) ?>">
		<input type="hidden" name="secret" value="<?php echo Q_Html::text($secret) ?>">
		<input type="hidden" name="Q.nonce" value="<?php echo Q_Html::text($nonce) ?>">
		<button type="submit">Continue</button>
		<a href="<?php echo Q_Html::text($cancel) ?>">Cancel</a>
	</form>
</body>
</html>
