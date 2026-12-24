<?php
/**
 * Server-Sent Events endpoint for the guest's browser.
 *
 * GET /Users/bridge/listen?token={intentToken}
 *
 * Holds the connection open and sends an event when the intent is
 * completed (the bridge matched the guest's platform identity).
 *
 * The guest's landing page opens this as an EventSource:
 *   new EventSource('/Users/bridge/listen?token=' + intentToken)
 *
 * When the intent state changes to 'completed', the server sends:
 *   data: {"event":"completed","platform":"whatsapp","xid":"+19175550142"}
 *
 * The connection times out after Users/bridge/sse/timeout seconds (120).
 * EventSource reconnects automatically.
 */
function Users_bridge_response_listen()
{
	$token = Q::ifset($_REQUEST, 'token', null);
	if (!$token) {
		header('HTTP/1.1 400 Bad Request');
		echo 'Missing token';
		exit;
	}

	$intent = Users_Intent::fromToken($token);
	if (!$intent) {
		header('HTTP/1.1 404 Not Found');
		echo 'Unknown token';
		exit;
	}

	// ---------------------------------------------------------------
	// Poll mode (?poll=1): one-shot JSON response for mobile clients.
	// The visibilitychange handler in bridge.js calls this when the
	// person switches back to Safari after joining the group. iOS
	// kills the SSE while the tab is backgrounded, so this is the
	// reliable path.
	// ---------------------------------------------------------------
	if (!empty($_REQUEST['poll'])) {
		header('Content-Type: application/json');
		header('Cache-Control: no-cache');

		$status = array('completed' => false);

		if ($intent->state === 'completed') {
			$status['completed'] = true;
			$status['platform'] = $intent->getExtra('platform');
			$status['xid'] = $intent->getExtra('xid');
			$status['method'] = $intent->getExtra('method');
		} else if ($intent->getExtra('needVerification')) {
			// Timing was ambiguous — two intents in the same window.
			// Tell the client to show the verify-by-DM prompt.
			$status['needVerification'] = true;
			$brandNumber = Q_Config::get('Users', 'bridge', 'brandNumber', null);
			$code = $intent->getExtra('code');
			if ($brandNumber && $code) {
				$status['verifyUrl'] = 'https://wa.me/' . $brandNumber
					. '?text=' . rawurlencode('verify-' . $code);
			}
		}

		echo Q::json_encode(array('slots' => array('status' => $status)));
		exit;
	}

	// ---------------------------------------------------------------
	// SSE mode (default): long-lived connection for desktop clients
	// ---------------------------------------------------------------

	// If already completed, send immediately and close
	if ($intent->state === 'completed') {
		header('Content-Type: text/event-stream');
		header('Cache-Control: no-cache');
		header('Connection: keep-alive');
		header('X-Accel-Buffering: no'); // nginx
		echo "data: " . Q::json_encode(array(
			'event'    => 'completed',
			'platform' => $intent->getExtra('platform'),
			'xid'      => $intent->getExtra('xid')
		)) . "\n\n";
		flush();
		exit;
	}

	// SSE headers
	header('Content-Type: text/event-stream');
	header('Cache-Control: no-cache');
	header('Connection: keep-alive');
	header('X-Accel-Buffering: no');

	// Release the session lock so other requests aren't blocked
	session_write_close();

	$timeout = Q_Config::get('Users', 'bridge', 'sse', 'timeout', 120);
	$interval = Q_Config::get('Users', 'bridge', 'sse', 'pollInterval', 0.5);
	$start = time();

	// Send an initial comment to confirm the connection
	echo ": connected\n\n";
	flush();

	while (time() - $start < $timeout) {
		// Check if client disconnected
		if (connection_aborted()) {
			break;
		}

		// Re-fetch the intent to check state
		$intent = Users_Intent::fromToken($token);
		if (!$intent) {
			echo "data: " . Q::json_encode(array('event' => 'expired')) . "\n\n";
			flush();
			break;
		}

		if ($intent->state === 'accepted') {
			echo "data: " . Q::json_encode(array('event' => 'accepted')) . "\n\n";
			flush();
		}

		if ($intent->getExtra('needVerification')) {
			$brandNumber = Q_Config::get('Users', 'bridge', 'brandNumber', null);
			$code = $intent->getExtra('code');
			$verifyUrl = ($brandNumber && $code)
				? 'https://wa.me/' . $brandNumber . '?text=' . rawurlencode('verify-' . $code)
				: null;
			echo "data: " . Q::json_encode(array(
				'event'     => 'need_verification',
				'verifyUrl' => $verifyUrl
			)) . "\n\n";
			flush();
			break;
		}

		if ($intent->state === 'completed') {
			echo "data: " . Q::json_encode(array(
				'event'    => 'completed',
				'platform' => $intent->getExtra('platform'),
				'xid'      => $intent->getExtra('xid'),
				'method'   => $intent->getExtra('method')
			)) . "\n\n";
			flush();
			break;
		}

		// Heartbeat to keep the connection alive
		echo ": heartbeat\n\n";
		flush();

		usleep((int)($interval * 1000000));
	}

	// Final timeout event
	if (time() - $start >= $timeout) {
		echo "data: " . Q::json_encode(array('event' => 'timeout')) . "\n\n";
		flush();
	}
}
