<?php
/**
 * Generate an Ed25519 key pair for the bridge playbook signing.
 *
 * Usage:
 *   php scripts/Users/bridge-keygen.php
 *
 * Outputs the keys as base64 strings. Add them to local/app.json:
 *
 *   "Users": {
 *     "apps": {
 *       "bridge": {
 *         "MyApp": {
 *           "publicKey": "<paste public key>",
 *           "privateKey": "<paste private key>",
 *           "keyAlgorithm": "Ed25519"
 *         }
 *       }
 *     }
 *   }
 *
 * The public key is served at /Users/bridge/publicKey for the extension
 * to fetch during setup. The private key signs playbook OCP claims and
 * never leaves the server.
 */

if (function_exists('sodium_crypto_sign_keypair')) {
	// Use libsodium (PHP 7.2+ with sodium extension)
	$keypair = sodium_crypto_sign_keypair();
	$privateKey = sodium_crypto_sign_secretkey($keypair);
	$publicKey = sodium_crypto_sign_publickey($keypair);

	echo "Algorithm: Ed25519 (libsodium)\n\n";
	echo "Public key:  " . base64_encode($publicKey) . "\n";
	echo "Private key: " . base64_encode($privateKey) . "\n";
} elseif (function_exists('openssl_pkey_new')) {
	// Fall back to OpenSSL with ECDSA P-256
	$config = array(
		'curve_name' => 'prime256v1',
		'private_key_type' => OPENSSL_KEYTYPE_EC
	);
	$key = openssl_pkey_new($config);
	if (!$key) {
		echo "Error: could not generate key\n";
		exit(1);
	}

	openssl_pkey_export($key, $privatePem);
	$details = openssl_pkey_get_details($key);
	$publicPem = $details['key'];

	echo "Algorithm: ECDSA P-256 (OpenSSL)\n\n";
	echo "Public key (PEM):\n$publicPem\n";
	echo "Private key (PEM):\n$privatePem\n";
	echo "\nBase64 (SPKI):\n";
	echo "Public key:  " . base64_encode($details['key']) . "\n";
} else {
	echo "Error: neither sodium nor openssl extension available.\n";
	echo "Install php-sodium (preferred) or php-openssl.\n";
	exit(1);
}

echo "\nAdd these to local/app.json under Users/apps/bridge/{appName}\n";
echo "Then restart the app and fetch the public key from /Users/bridge/publicKey\n";
