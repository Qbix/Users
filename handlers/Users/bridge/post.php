<?php
/**
 * Receives reports from the browser extension / bookmarklet.
 *
 * POST /Users/bridge/report
 * Authorization: Bearer {bridgeToken}
 *
 * Body:
 * {
 *   "platform": "whatsapp",
 *   "event": "group_join" | "code_comment" | "code_received",
 *   "identifier": "+19175550142" | "maria_r" | "123456789",
 *   "timestamp": 1723147200,
 *   "code": "X7K2M9",          // for code_comment / code_received
 *   "messageText": "intent-abc123", // for code_received
 *   "groupName": "...",         // for group_join
 *   "postUrl": "...",           // for code_comment
 *   "adapterId": "wa-ext-001"  // which adapter instance reported
 * }
 *
 * The handler validates the bridge token, checks rate limits, and
 * dispatches to Users_Bridge::processReport().
 *
 * @return void
 */
function Users_bridge_post()
{
	// --- Auth: bridge token from Authorization header or body ---
	$token = null;
	$authHeader = Q::ifset($_SERVER, 'HTTP_AUTHORIZATION', '');
	if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $m)) {
		$token = $m[1];
	}
	if (!$token) {
		$token = Q::ifset($_REQUEST, 'bridgeToken', null);
	}

	$bridgeContext = Users_Bridge::validateToken($token);
	if (!$bridgeContext) {
		header('HTTP/1.1 401 Unauthorized');
		echo Q::json_encode(array('error' => 'Invalid or expired bridge token'));
		exit;
	}

	// --- Rate limiting ---
	$rateLimit = Q_Config::get('Users', 'bridge', 'report', 'rateLimit', 60);
	try {
		Users_Quota::check($bridgeContext['userId'], 'Users/bridge/report', 1, $rateLimit, 60);
	} catch (Exception $e) {
		header('HTTP/1.1 429 Too Many Requests');
		echo Q::json_encode(array('error' => 'Rate limit exceeded'));
		exit;
	}

	// --- Parse body ---
	$body = file_get_contents('php://input');
	$report = Q::json_decode($body, true);
	if (!$report) {
		$report = $_REQUEST;
	}

	$platform = Q::ifset($report, 'platform', '');
	$event = Q::ifset($report, 'event', '');
	$identifier = Q::ifset($report, 'identifier', '');

	if (!$platform || !$event || !$identifier) {
		header('HTTP/1.1 400 Bad Request');
		echo Q::json_encode(array('error' => 'Missing platform, event, or identifier'));
		exit;
	}

	// --- Validate platform against token scope ---
	if ($bridgeContext['platform'] !== 'all' && $bridgeContext['platform'] !== $platform) {
		header('HTTP/1.1 403 Forbidden');
		echo Q::json_encode(array('error' => 'Token not authorized for platform: ' . $platform));
		exit;
	}

	// --- Log the report ---
	Q::log("Bridge report: $platform/$event from {$bridgeContext['userId']}", 'Users', array(
		'identifier' => $identifier,
		'timestamp'  => Q::ifset($report, 'timestamp', null),
		'code'       => Q::ifset($report, 'code', null),
		'adapterId'  => Q::ifset($report, 'adapterId', null)
	));

	// --- Dispatch to correlator ---
	$result = Users_Bridge::processReport($report, $bridgeContext);

	// --- Fire event for app-level hooks ---
	Q::event('Users/bridge/report', array_merge($report, array(
		'bridgeContext' => $bridgeContext,
		'result' => $result
	)), true);

	echo Q::json_encode($result);
}
