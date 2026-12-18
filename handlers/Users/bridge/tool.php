<?php
/**
 * Users/bridge tool — the landing page widget that starts the auth flow.
 *
 * Renders a platform-specific button ("Join WhatsApp Group", "Comment on
 * our post", "Open Telegram", "Message us") and provisions a Users_Intent
 * with a short code.
 *
 * Options:
 *   platform    - 'whatsapp' | 'instagram' | 'telegram' | 'messenger'
 *   target      - Platform-specific: group invite URL, post URL, bot name, page name
 *   publisherId - Community publisher ID
 *   streamName  - Party/event stream name (for scoping)
 *   action      - Intent action, defaults to 'Users/authenticate'
 *
 * @param {array} $options
 */
function Users_bridge_tool($options)
{
	$platform = Q::ifset($options, 'platform', 'whatsapp');
	$target = Q::ifset($options, 'target', '');
	$publisherId = Q::ifset($options, 'publisherId', null);
	$streamName = Q::ifset($options, 'streamName', null);
	$action = Q::ifset($options, 'action', 'Users/authenticate');

	$user = Users::loggedInUser();

	// Provision an intent with a short code
	$intent = null;
	$code = null;
	$token = null;
	if ($user) {
		$intent = Users_Intent::newIntent($action, $user->id, array(
			'platform' => $platform,
			'publisherId' => $publisherId,
			'streamName' => $streamName
		));
		if ($intent) {
			$code = Users_Bridge::generateCode();
			$intent->setExtra('code', $code);
			$intent->setExtra('platform', $platform);
			$intent->save();
			$token = $intent->token;
		}
	}

	// Build the platform-specific URL
	$platformUrl = '';
	switch ($platform) {
		case 'whatsapp':
			// Target is a group invite link: chat.whatsapp.com/invite/XXXX
			// or a wa.me link for private messaging with prefilled code
			if (strpos($target, 'chat.whatsapp.com') !== false
			 || strpos($target, 'whatsapp.com/invite') !== false) {
				$platformUrl = $target;
			} else {
				// Private message with prefilled code
				$platformUrl = 'https://wa.me/' . rawurlencode($target)
					. '?text=' . rawurlencode($code ?: '');
			}
			break;
		case 'instagram':
			// Target is the post URL where they should comment the code
			$platformUrl = $target;
			break;
		case 'telegram':
			// Target is the bot username
			$platformUrl = 'https://t.me/' . rawurlencode($target)
				. '?start=' . rawurlencode($token ?: '');
			break;
		case 'messenger':
			$ref = $token ? 'intent-' . $token : '';
			$platformUrl = 'https://m.me/' . rawurlencode($target)
				. ($ref ? '?ref=' . rawurlencode($ref) : '');
			break;
	}

	// Text for each platform
	$text = Q_Text::get('Users/content');
	$labels = array(
		'whatsapp'  => Q::ifset($text, 'bridge', 'whatsapp', 'Join WhatsApp Group'),
		'instagram' => Q::ifset($text, 'bridge', 'instagram', 'Comment on our post'),
		'telegram'  => Q::ifset($text, 'bridge', 'telegram', 'Open Telegram'),
		'messenger' => Q::ifset($text, 'bridge', 'messenger', 'Message us')
	);
	$instructions = array(
		'whatsapp'  => Q::ifset($text, 'bridge', 'whatsapp_instructions',
			'Tap the button below to join our WhatsApp group.'),
		'instagram' => Q::ifset($text, 'bridge', 'instagram_instructions',
			'Comment the code below on our latest post:'),
		'telegram'  => Q::ifset($text, 'bridge', 'telegram_instructions',
			'Tap below to connect via Telegram.'),
		'messenger' => Q::ifset($text, 'bridge', 'messenger_instructions',
			'Tap below to message us.')
	);

	// brandNumber for the verify-by-DM fallback
	$brandNumber = Q_Config::get('Users', 'bridge', 'brandNumber', null);
	$verifyInstructions = Q::ifset($text, 'bridge', 'verify_instructions',
		'One more step — tap below to verify:');
	$verifyLabel = Q::ifset($text, 'bridge', 'verify_label', 'Send verification');

	Q_Response::setScriptData('Users.bridge', array(
		'platform'    => $platform,
		'token'       => $token,
		'code'        => $code,
		'platformUrl' => $platformUrl,
		'listenUrl'   => Q_Uri::url('Users/bridge/listen') . '?token=' . urlencode($token ?: ''),
		'checkUrl'    => Q_Uri::url('Users/bridge/listen') . '?token=' . urlencode($token ?: '') . '&poll=1',
		'brandNumber' => $brandNumber,
		'verifyInstructions' => $verifyInstructions,
		'verifyLabel' => $verifyLabel
	));

	Q_Response::addScript('{{Users}}/js/tools/bridge.js', 'Users');
	Q_Response::addStylesheet('{{Users}}/css/tools/bridge.css', 'Users');

	return Q::view('Users/tool/bridge.php', array(
		'platform'     => $platform,
		'platformUrl'  => $platformUrl,
		'code'         => $code,
		'token'        => $token,
		'label'        => Q::ifset($labels, $platform, 'Connect'),
		'instructions' => Q::ifset($instructions, $platform, '')
	));
}
