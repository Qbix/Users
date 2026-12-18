<?php
/**
 * Bridge authentication: correlate platform events observed by a browser
 * extension with pending Users_Intent records.
 *
 * Two correlation methods:
 *
 * 1. Timing — a group join event arrives within N seconds of the guest
 *    clicking "Join" on the landing page. If exactly one pending intent
 *    falls in that window, the match is unambiguous.
 *
 * 2. Code — the guest typed or messaged a short code that was displayed
 *    on the landing page. Exact match, no timing dependency.
 *
 * Both methods produce a Users_Intent completion with the platform
 * identifier (phone number, handle, user ID) attached, which is what
 * fires the SSE event back to the guest's browser.
 *
 * @class Users_Bridge
 */
class Users_Bridge
{
	/**
	 * Generate a short, human-readable code for code-based auth.
	 * Uses a charset without ambiguous characters (0/O, 1/I/l).
	 *
	 * @method generateCode
	 * @static
	 * @param {integer} [$length] Defaults to Users/bridge/code/length config (6)
	 * @return {string}
	 */
	static function generateCode($length = null)
	{
		$length = $length ?: Q_Config::get('Users', 'bridge', 'code', 'length', 6);
		$charset = Q_Config::get('Users', 'bridge', 'code', 'charset',
			'ABCDEFGHJKLMNPQRSTUVWXYZ23456789');
		$max = strlen($charset) - 1;
		$code = '';
		for ($i = 0; $i < $length; $i++) {
			$code .= $charset[random_int(0, $max)];
		}
		return $code;
	}

	/**
	 * Validate a bridge token. Bridge tokens authenticate the browser
	 * extension (the staff member's session), not the guest.
	 *
	 * Tokens are stored in the Users_Bridge table:
	 *   token, publisherId, streamName, platform, createdAt, expiresAt
	 *
	 * A token is scoped to one community (publisherId) and optionally one
	 * stream (the event/party). Pass streamName='' for a community-wide token.
	 *
	 * @method validateToken
	 * @static
	 * @param {string} $token
	 * @return {array|null} {publisherId, streamName, platform, userId}
	 */
	static function validateToken($token)
	{
		if (!$token) {
			return null;
		}
		// Bridge tokens are stored as Users_ExternalFrom with platform='bridge'
		// for simplicity — the table already has token, appId, xid, userId.
		// appId = publisherId, xid = the token string.
		$row = new Db_Row('users_bridge');
		$row->token = $token;
		if (!$row->retrieve()) {
			return null;
		}
		if ($row->expiresAt && strtotime($row->expiresAt) < time()) {
			return null;
		}
		return array(
			'publisherId' => $row->publisherId,
			'streamName'  => $row->streamName,
			'platform'    => $row->platform,
			'userId'      => $row->userId
		);
	}

	/**
	 * Provision a bridge token for a staff member.
	 *
	 * @method provisionToken
	 * @static
	 * @param {string} $publisherId Community publisher
	 * @param {string} [$streamName] Scope to a specific stream, or '' for community-wide
	 * @param {array} [$options] platform, expiresIn (seconds, default 86400)
	 * @return {string} The bridge token
	 */
	static function provisionToken($publisherId, $streamName = '', $options = array())
	{
		$userId = Users::loggedInUser(true)->id;
		$platform = Q::ifset($options, 'platform', 'all');
		$expiresIn = (int)Q::ifset($options, 'expiresIn', 86400);

		$token = Q_Utils::unique(32);

		$row = new Db_Row('users_bridge');
		$row->token = $token;
		$row->publisherId = $publisherId;
		$row->streamName = $streamName ?: '';
		$row->platform = $platform;
		$row->userId = $userId;
		$row->createdAt = date('Y-m-d H:i:s');
		$row->expiresAt = date('Y-m-d H:i:s', time() + $expiresIn);
		$row->save();

		return $token;
	}

	/**
	 * Match a platform event to a pending intent by timestamp proximity.
	 *
	 * The intent records when the guest clicked the platform button on the
	 * landing page (intent extra 'clickedAt'). The bridge reports when
	 * the corresponding event appeared in the DOM (event timestamp).
	 *
	 * If exactly one pending intent falls within the timing window, the
	 * correlation is unambiguous and the intent is returned.
	 *
	 * When multiple intents match, returns null — the caller must fall
	 * back to code-based auth.
	 *
	 * @method correlateByTiming
	 * @static
	 * @param {string} $platform 'whatsapp', 'instagram', 'telegram', etc.
	 * @param {string} $identifier Phone number, handle, or user ID
	 * @param {integer} $eventTimestamp Unix timestamp of the DOM event
	 * @param {array} [$options] window, publisherId, streamName
	 * @return {Users_Intent|null}
	 */
	static function correlateByTiming($platform, $identifier, $eventTimestamp, $options = array())
	{
		$window = Q::ifset($options, 'window',
			Q_Config::get('Users', 'bridge', 'timing', 'window', 10));
		$maxPending = Q_Config::get('Users', 'bridge', 'timing', 'maxPending', 100);

		$from = $eventTimestamp - $window;
		$to = $eventTimestamp + $window;

		// Find pending intents whose clickedAt falls in the window
		$criteria = array(
			'purpose' => 'Users/authenticate',
			'state'   => 'pending'
		);
		if (!empty($options['publisherId'])) {
			$criteria['publisherId'] = $options['publisherId'];
		}

		$rows = Users_Intent::select()
			->where($criteria)
			->orderBy('insertedTime', false)
			->limit($maxPending)
			->fetchDbRows();

		$matches = array();
		foreach ($rows as $row) {
			$clickedAt = $row->getExtra('clickedAt');
			if (!$clickedAt) {
				continue;
			}
			// Match platform if the intent specifies one
			$intentPlatform = $row->getExtra('platform');
			if ($intentPlatform && $intentPlatform !== $platform) {
				continue;
			}
			if ($clickedAt >= $from && $clickedAt <= $to) {
				$matches[] = $row;
			}
		}

		if (count($matches) === 1) {
			return $matches[0];
		}

		// Ambiguous — fire an event so the app can handle it
		// (e.g., send a fallback code request)
		if (count($matches) > 1) {
			Q::event('Users/bridge/ambiguous', array(
				'platform'   => $platform,
				'identifier' => $identifier,
				'timestamp'  => $eventTimestamp,
				'candidates' => count($matches)
			), true);
		}

		return null;
	}

	/**
	 * Match by explicit code — the guest typed a short code that was
	 * displayed on the landing page.
	 *
	 * @method correlateByCode
	 * @static
	 * @param {string} $platform
	 * @param {string} $code The 6-character code
	 * @param {string} $identifier Phone number, handle, or user ID
	 * @param {array} [$options]
	 * @return {Users_Intent|null}
	 */
	static function correlateByCode($platform, $code, $identifier, $options = array())
	{
		$code = strtoupper(trim($code));
		if (!$code) {
			return null;
		}

		$criteria = array(
			'purpose' => 'Users/authenticate',
			'state'   => 'pending'
		);

		$rows = Users_Intent::select()
			->where($criteria)
			->orderBy('insertedTime', false)
			->limit(200)
			->fetchDbRows();

		foreach ($rows as $row) {
			$intentCode = $row->getExtra('code');
			if ($intentCode && strtoupper($intentCode) === $code) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Process a bridge report and attempt to authenticate.
	 *
	 * This is the main entry point called by the bridge/report handler.
	 * It tries timing correlation first, then code correlation, and
	 * completes the intent if either succeeds.
	 *
	 * @method processReport
	 * @static
	 * @param {array} $report The decoded JSON from the extension
	 * @param {array} $bridgeContext From validateToken()
	 * @return {array} {matched: bool, method: string, intentToken: string|null}
	 */
	static function processReport($report, $bridgeContext)
	{
		$platform = Q::ifset($report, 'platform', '');
		$event = Q::ifset($report, 'event', '');
		$identifier = Q::ifset($report, 'identifier', '');
		$timestamp = Q::ifset($report, 'timestamp', time());
		$code = Q::ifset($report, 'code', null);

		$options = array(
			'publisherId' => $bridgeContext['publisherId']
		);

		$intent = null;
		$method = null;

		// Try code match first (more reliable)
		if ($code) {
			$intent = self::correlateByCode($platform, $code, $identifier, $options);
			$method = 'code';
		}

		// Try timing correlation for group_join events
		if (!$intent && $event === 'group_join') {
			$intent = self::correlateByTiming($platform, $identifier, $timestamp, $options);
			$method = 'timing';
		}

		// Try code from message content (sidebar preview)
		if (!$intent && $event === 'code_received') {
			$messageText = Q::ifset($report, 'messageText', '');
			if (preg_match('/^intent-([a-f0-9]+)$/i', $messageText, $m)) {
				// Direct intent token in message
				$intent = Users_Intent::fromToken($m[1]);
				$method = 'token_message';
			} elseif (preg_match('/^([A-Z0-9]{4,8})$/i', $messageText, $m)) {
				// Short code in message
				$intent = self::correlateByCode($platform, $m[1], $identifier, $options);
				$method = 'code_message';
			}
		}

		if (!$intent || !$intent->isValid()) {
			Q::log("Bridge: no match for $platform/$event/$identifier", 'Users');
			return array('matched' => false, 'method' => null, 'intentToken' => null);
		}

		// Complete the intent
		try {
			$intent->accept();
			$intent->complete(array(
				'platform'    => $platform,
				'xid'         => $identifier,
				'method'      => $method,
				'claimedOnly' => true  // bridge-reported, not webhook-verified
			));
		} catch (Exception $e) {
			Q::log("Bridge: intent completion failed — " . $e->getMessage(), 'Users');
			return array('matched' => false, 'method' => $method, 'intentToken' => $intent->token);
		}

		Q::log("Bridge: matched $platform/$identifier via $method → intent {$intent->token}", 'Users');
		return array('matched' => true, 'method' => $method, 'intentToken' => $intent->token);
	}
}
