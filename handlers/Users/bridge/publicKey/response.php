<?php
/**
 * GET /Users/bridge/publicKey
 *
 * Serves the bridge app's public key so the extension can verify
 * OCP claim signatures offline. Called once during extension setup
 * (from the popup) and cached in chrome.storage.local.
 *
 * No authentication required — the public key is public.
 */
function Users_bridge_publicKey_response()
{
	$app = Q::app();
	$publicKey = Q_Config::get('Users', 'apps', 'bridge', $app, 'publicKey', null);
	$algorithm = Q_Config::get('Users', 'apps', 'bridge', $app, 'keyAlgorithm', 'Ed25519');

	if (!$publicKey) {
		header('HTTP/1.1 404 Not Found');
		echo Q::json_encode(array('error' => 'Bridge public key not configured'));
		exit;
	}

	header('Content-Type: application/json');
	header('Cache-Control: public, max-age=86400'); // 24h cache
	echo Q::json_encode(array(
		'publicKey' => $publicKey,
		'algorithm' => $algorithm,
		'issuer' => Q_Request::baseUrl()
	));
}
