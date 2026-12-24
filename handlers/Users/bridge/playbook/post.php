<?php
/**
 * POST /Users/bridge/playbook
 *
 * Admin endpoint to publish or update a playbook. The posted JSON
 * becomes the playbook config at Users/bridge/playbook.
 *
 * Expected body:
 *   {
 *     "key": "my-app",
 *     "version": 2,
 *     "text": { "en": {...}, "he": {...} },
 *     "handlers": {
 *       "auth_message": "/** @safescript 1.0 ... *\/ ...",
 *       "group_join": "..."
 *     }
 *   }
 *
 * The handler validates the structure, bumps the version if needed,
 * writes to config, and invalidates the signed-claim cache.
 *
 * Authentication: requires admin or the Users/bridge/manage permission.
 */
function Users_bridge_playbook_post()
{
	// Require admin
	$user = Users::loggedInUser(true);
	if (!Users::roles(null, 'Users/admins', array(), $user->id)) {
		throw new Users_Exception_NotAuthorized();
	}

	$body = file_get_contents('php://input');
	$data = Q::json_decode($body, true);

	if (!$data || empty($data['handlers'])) {
		throw new Q_Exception_WrongValue(array(
			'field' => 'body',
			'range' => 'JSON with handlers'
		));
	}

	// Validate handler keys are known trigger names
	$validTriggers = array(
		'group_join', 'auth_message', 'code_received',
		'intent_expired', 'member_returned', 'event_starting',
		'*'
	);
	foreach ($data['handlers'] as $trigger => $source) {
		if (!in_array($trigger, $validTriggers)) {
			throw new Q_Exception_WrongValue(array(
				'field' => "handlers.$trigger",
				'range' => implode(', ', $validTriggers)
			));
		}
		if (!is_string($source)) {
			throw new Q_Exception_WrongValue(array(
				'field' => "handlers.$trigger",
				'range' => 'SafeScript source string'
			));
		}
	}

	// Validate text block structure
	if (!empty($data['text']) && is_array($data['text'])) {
		foreach ($data['text'] as $lang => $strings) {
			if (strlen($lang) !== 2) {
				throw new Q_Exception_WrongValue(array(
					'field' => "text.$lang",
					'range' => 'two-letter language code'
				));
			}
		}
	}

	$app = Q::app();
	$existing = Q_Config::get('Users', 'bridge', 'playbook', null);

	// Set key and version
	$data['key'] = Q::ifset($data, 'key', $app);
	if (!isset($data['version'])) {
		$data['version'] = $existing
			? Q::ifset($existing, 'version', 0) + 1
			: 1;
	}

	// Save to config
	Q_Config::set('Users', 'bridge', 'playbook', $data);
	Q_Config::save('Users');

	// Invalidate the signed-claim cache
	$cacheKey = 'Users_Bridge_playbook_' . $app;
	Q_Cache::clear($cacheKey);

	Q_Response::setSlot('playbook', array(
		'key' => $data['key'],
		'version' => $data['version'],
		'handlers' => array_keys($data['handlers']),
		'languages' => array_keys(Q::ifset($data, 'text', array()))
	));
}
