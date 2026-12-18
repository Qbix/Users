<?php
/**
 * GET /Users/bridge/playbook
 *
 * Serves the current playbook as a signed OCP (OpenClaiming Protocol)
 * claim. The bridge extension fetches this on startup and periodically
 * to pick up handler updates.
 *
 * The playbook source lives in config at Users/bridge/playbook (a JSON
 * object with key, version, text, handlers). This handler wraps it in
 * an OCP claim envelope, signs it with the bridge app's private key,
 * and returns the envelope.
 *
 * The signed claim is cached so it isn't re-signed on every request.
 * The cache invalidates when the playbook version changes.
 *
 * Authentication: requires a valid bridge token (same as report endpoint).
 */
function Users_bridge_playbook_response()
{
	$app = Q::app();

	// Authenticate the extension
	$token = Q_Request::special('token', null);
	if (!$token) {
		$auth = Q_Request::header('Authorization');
		if ($auth && stripos($auth, 'Bearer ') === 0) {
			$token = trim(substr($auth, 7));
		}
	}
	if (!$token || !Users_Bridge::verifyToken($token)) {
		header('HTTP/1.1 401 Unauthorized');
		echo 'Invalid bridge token';
		exit;
	}

	// Read the playbook from config
	$playbook = Q_Config::get('Users', 'bridge', 'playbook', null);
	if (!$playbook || empty($playbook['handlers'])) {
		header('HTTP/1.1 404 Not Found');
		echo Q::json_encode(array('error' => 'No playbook configured'));
		exit;
	}

	// Check the cache
	$cacheKey = 'Users_Bridge_playbook_' . $app;
	$cached = Q_Cache::get($cacheKey);
	if ($cached
	&& Q::ifset($cached, 'stm', 'content', 'version', 0) === Q::ifset($playbook, 'version', 0)) {
		header('Content-Type: application/json');
		echo Q::json_encode($cached);
		exit;
	}

	// Build the OCP claim envelope
	$privateKey = Q_Config::get('Users', 'apps', 'bridge', $app, 'privateKey', null);
	$publicKey = Q_Config::get('Users', 'apps', 'bridge', $app, 'publicKey', null);
	$algorithm = Q_Config::get('Users', 'apps', 'bridge', $app, 'keyAlgorithm', 'Ed25519');

	if (!$privateKey) {
		header('HTTP/1.1 500 Internal Server Error');
		echo Q::json_encode(array('error' => 'Bridge signing key not configured'));
		exit;
	}

	$now = date('c');
	$expiryDays = Q_Config::get('Users', 'bridge', 'playbook', 'claimExpiryDays', 30);
	$expires = date('c', strtotime("+$expiryDays days"));

	// Build the claim in real OCP wire format: { ocp, iss, sub, stm, exp, key, sig }
	$algo = strtolower($algorithm ?: 'es256');
	$keyUri = 'data:key/' . $algo . ';base64,' . $publicKey;
	$expTimestamp = strtotime("+$expiryDays days");

	$claim = array(
		'ocp' => 1,
		'iss' => Q_Request::baseUrl(),
		'sub' => 'playbook/' . Q::ifset($playbook, 'key', $app)
			. '/v' . Q::ifset($playbook, 'version', 1),
		'stm' => array(
			'action' => 'Bridge/playbook',
			'content' => $playbook
		),
		'iat' => time(),
		'exp' => $expTimestamp,
		'key' => array($keyUri)
	);

	// Sign with Q_Crypto_OpenClaim
	$secret = base64_decode($privateKey);
	$claim = Q_Crypto_OpenClaim::sign($claim, $secret, array(
		'format' => $algorithm ?: 'ES256'
	));

	// Cache the signed claim
	Q_Cache::set($cacheKey, $claim, 3600); // 1 hour

	header('Content-Type: application/json');
	echo Q::json_encode($claim);
}
