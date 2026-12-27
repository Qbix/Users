<?php

/**
 * WebAuthn / passkey ceremonies and verification. The server stores only the
 * public key; the private key never leaves the authenticator. This reuses the
 * plugin's existing shape (a registered public key verifying a signed
 * challenge) -- the same idea as the session-key path, with the authenticator
 * as custodian and origin/rpId binding.
 *
 * @class Users_WebAuthn
 * @static
 */
class Users_WebAuthn
{
	/**
	 * The relying-party id (a registrable domain), pinned from config -- never
	 * taken from the Host header.
	 * @method rpId
	 * @static
	 * @return {string}
	 */
	static function rpId()
	{
		$rpId = Q_Config::get('Users', 'webauthn', 'rpId', null);
		if ($rpId) {
			return $rpId;
		}
		$host = parse_url(Q_Request::baseUrl(), PHP_URL_HOST);
		return $host ? $host : 'localhost';
	}

	/**
	 * Exact-match allowlist of origins a ceremony may come from.
	 * @method origins
	 * @static
	 * @return {array}
	 */
	static function origins()
	{
		$origins = Q_Config::get('Users', 'webauthn', 'origins', array());
		if (!empty($origins)) {
			return is_array($origins) ? $origins : array($origins);
		}
		$b = Q_Request::baseUrl();
		$scheme = parse_url($b, PHP_URL_SCHEME);
		$host = parse_url($b, PHP_URL_HOST);
		$port = parse_url($b, PHP_URL_PORT);
		$origin = $scheme . '://' . $host . ($port ? ':'.$port : '');
		return array($origin);
	}

	/**
	 * The userVerification policy for a purpose ("login" or "step_up").
	 * @method userVerification
	 * @static
	 * @param {string} [$purpose='login']
	 * @return {string} one of "required", "preferred", "discouraged"
	 */
	static function userVerification($purpose = 'login')
	{
		return Q_Config::get('Users', 'webauthn', 'userVerification', $purpose,
			$purpose === 'step_up' ? 'required' : 'preferred');
	}

	// -------------------------------------------------------------------------
	// base64url
	// -------------------------------------------------------------------------

	static function b64url($bytes)
	{
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	static function unb64url($s)
	{
		$s = strtr($s, '-_', '+/');
		$pad = strlen($s) % 4;
		if ($pad) {
			$s .= str_repeat('=', 4 - $pad);
		}
		return base64_decode($s);
	}

	// -------------------------------------------------------------------------
	// Challenge, kept in the session (single-use, short-lived)
	// -------------------------------------------------------------------------

	protected static function newChallenge()
	{
		Q_Session::start(false);
		$challenge = random_bytes(32);
		$_SESSION['Users']['webauthn']['challenge'] = self::b64url($challenge);
		$_SESSION['Users']['webauthn']['challengeTime'] = time();
		return $challenge;
	}

	protected static function takeChallenge()
	{
		$c = Q::ifset($_SESSION, 'Users', 'webauthn', 'challenge', null);
		$t = Q::ifset($_SESSION, 'Users', 'webauthn', 'challengeTime', 0);
		// invalidate on read, always -- single use
		unset($_SESSION['Users']['webauthn']['challenge']);
		unset($_SESSION['Users']['webauthn']['challengeTime']);
		$ttl = Q_Config::get('Users', 'webauthn', 'challengeSeconds', 300);
		if (!$c or (time() - $t) > $ttl) {
			return null;
		}
		return $c; // base64url string, as it appears in clientDataJSON
	}

	// -------------------------------------------------------------------------
	// Minimal CBOR decoder (enough for attestationObject + COSE keys)
	// -------------------------------------------------------------------------

	/**
	 * Decode one CBOR item starting at $offset; advances $offset past it.
	 * Supports unsigned/negative ints, byte/text strings, arrays, maps and the
	 * simple values false/true/null -- the subset WebAuthn uses.
	 * @method cborDecode
	 * @static
	 * @param {string} $data
	 * @param {integer} $offset
	 * @return {mixed}
	 */
	static function cborDecode($data, &$offset)
	{
		if ($offset >= strlen($data)) {
			throw new Q_Exception("WebAuthn: CBOR truncated");
		}
		$ib = ord($data[$offset++]);
		$major = $ib >> 5;
		$info = $ib & 0x1f;
		$val = self::cborLength($data, $offset, $info);
		switch ($major) {
			case 0: // unsigned int
				return $val;
			case 1: // negative int
				return -1 - $val;
			case 2: // byte string
			case 3: // text string
				$s = substr($data, $offset, $val);
				$offset += $val;
				return $s;
			case 4: // array
				$arr = array();
				for ($i = 0; $i < $val; ++$i) {
					$arr[] = self::cborDecode($data, $offset);
				}
				return $arr;
			case 5: // map
				$map = array();
				for ($i = 0; $i < $val; ++$i) {
					$k = self::cborDecode($data, $offset);
					$v = self::cborDecode($data, $offset);
					$map[is_int($k) ? $k : (string)$k] = $v;
				}
				return $map;
			case 7: // simple / float
				if ($info === 20) { return false; }
				if ($info === 21) { return true; }
				if ($info === 22) { return null; }
				return $val;
			default:
				throw new Q_Exception("WebAuthn: unsupported CBOR major type $major");
		}
	}

	protected static function cborLength($data, &$offset, $info)
	{
		if ($info < 24) {
			return $info;
		}
		$n = array(24 => 1, 25 => 2, 26 => 4, 27 => 8);
		if (!isset($n[$info])) {
			throw new Q_Exception("WebAuthn: CBOR length form $info unsupported");
		}
		$bytes = substr($data, $offset, $n[$info]);
		$offset += $n[$info];
		$val = 0;
		for ($i = 0; $i < strlen($bytes); ++$i) {
			$val = ($val << 8) | ord($bytes[$i]);
		}
		return $val;
	}

	// -------------------------------------------------------------------------
	// COSE public key -> verify a signature (ES256, RS256)
	// -------------------------------------------------------------------------

	/**
	 * Verify a signature made by a COSE public key over $data.
	 * @method verifySignature
	 * @static
	 * @param {array} $cose The decoded COSE key map
	 * @param {string} $data The signed bytes
	 * @param {string} $sig The signature bytes (DER ECDSA for ES256)
	 * @return {boolean}
	 */
	static function verifySignature($cose, $data, $sig)
	{
		$kty = Q::ifset($cose, 1, null);
		$alg = Q::ifset($cose, 3, null);
		if ($kty === 2 and $alg === -7) { // EC2, ES256, P-256
			$x = Q::ifset($cose, -2, null);
			$y = Q::ifset($cose, -3, null);
			if (strlen($x) !== 32 or strlen($y) !== 32) {
				return false;
			}
			$pem = self::p256Pem($x, $y);
			return openssl_verify($data, $sig, $pem, OPENSSL_ALGO_SHA256) === 1;
		}
		if ($kty === 3 and $alg === -257) { // RSA, RS256
			$n = Q::ifset($cose, -1, null);
			$e = Q::ifset($cose, -2, null);
			$pem = self::rsaPem($n, $e);
			return openssl_verify($data, $sig, $pem, OPENSSL_ALGO_SHA256) === 1;
		}
		throw new Q_Exception("WebAuthn: unsupported key type/alg (kty=$kty alg=$alg)");
	}

	/**
	 * Build a PEM SubjectPublicKeyInfo for a P-256 public point.
	 * @method p256Pem
	 * @static
	 */
	static function p256Pem($x, $y)
	{
		// fixed SPKI prefix for id-ecPublicKey + prime256v1, then 0x04||X||Y
		$der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')
			. "\x04" . $x . $y;
		return "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split(base64_encode($der), 64, "\n")
			. "-----END PUBLIC KEY-----\n";
	}

	/**
	 * Build a PEM SubjectPublicKeyInfo for an RSA public key (modulus, exponent).
	 * @method rsaPem
	 * @static
	 */
	static function rsaPem($n, $e)
	{
		$encInt = function ($bytes) {
			if (ord($bytes[0]) > 0x7f) {
				$bytes = "\x00" . $bytes; // keep positive
			}
			return "\x02" . self::derLen(strlen($bytes)) . $bytes;
		};
		$seq = $encInt($n) . $encInt($e);
		$rsa = "\x30" . self::derLen(strlen($seq)) . $seq;
		$bit = "\x03" . self::derLen(strlen($rsa) + 1) . "\x00" . $rsa;
		$algId = hex2bin('300d06092a864886f70d0101010500');
		$spki = "\x30" . self::derLen(strlen($algId) + strlen($bit)) . $algId . $bit;
		return "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split(base64_encode($spki), 64, "\n")
			. "-----END PUBLIC KEY-----\n";
	}

	protected static function derLen($len)
	{
		if ($len < 0x80) {
			return chr($len);
		}
		$bytes = '';
		while ($len > 0) {
			$bytes = chr($len & 0xff) . $bytes;
			$len >>= 8;
		}
		return chr(0x80 | strlen($bytes)) . $bytes;
	}

	// -------------------------------------------------------------------------
	// authenticatorData parsing
	// -------------------------------------------------------------------------

	/**
	 * Parse authenticatorData into its fields.
	 * @method parseAuthData
	 * @static
	 * @param {string} $authData raw bytes
	 * @return {array} rpIdHash, flags (UP/UV/BE/BS/AT/ED), signCount, and when
	 *   an attested credential is present: aaguid, credentialId, cose
	 */
	static function parseAuthData($authData)
	{
		if (strlen($authData) < 37) {
			throw new Q_Exception("WebAuthn: authenticatorData too short");
		}
		$rpIdHash = substr($authData, 0, 32);
		$flags = ord($authData[32]);
		$signCount = unpack('N', substr($authData, 33, 4));
		$signCount = $signCount[1];
		$out = array(
			'rpIdHash' => $rpIdHash,
			'flags' => $flags,
			'UP' => (bool)($flags & 0x01),
			'UV' => (bool)($flags & 0x04),
			'BE' => (bool)($flags & 0x08),
			'BS' => (bool)($flags & 0x10),
			'AT' => (bool)($flags & 0x40),
			'ED' => (bool)($flags & 0x80),
			'signCount' => $signCount
		);
		$offset = 37;
		if ($out['AT']) {
			$out['aaguid'] = substr($authData, $offset, 16);
			$offset += 16;
			$len = unpack('n', substr($authData, $offset, 2));
			$len = $len[1];
			$offset += 2;
			$out['credentialId'] = substr($authData, $offset, $len);
			$offset += $len;
			$out['cose'] = self::cborDecode($authData, $offset);
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Registration (attestation)
	// -------------------------------------------------------------------------

	/**
	 * Build PublicKeyCredentialCreationOptions for the client.
	 * @method registrationOptions
	 * @static
	 * @param {Users_User} $user
	 * @param {string} [$purpose='login']
	 * @return {array}
	 */
	static function registrationOptions($user, $purpose = 'login')
	{
		$challenge = self::newChallenge();
		$exclude = array();
		foreach (Users_Passkey::select()->where(array('userId' => $user->id))->fetchDbRows() as $pk) {
			$exclude[] = array('type' => 'public-key', 'id' => $pk->credentialId);
		}
		$algs = Q_Config::get('Users', 'webauthn', 'algorithms', array(-7, -257));
		$params = array();
		foreach ($algs as $a) {
			$params[] = array('type' => 'public-key', 'alg' => $a);
		}
		return array(
			'rp' => array(
				'id' => self::rpId(),
				'name' => Q_Config::get('Users', 'webauthn', 'rpName', Q::app())
			),
			'user' => array(
				'id' => self::b64url($user->id),
				'name' => self::label($user),
				'displayName' => self::label($user)
			),
			'challenge' => self::b64url($challenge),
			'pubKeyCredParams' => $params,
			'timeout' => Q_Config::get('Users', 'webauthn', 'timeout', 120000),
			'attestation' => Q_Config::get('Users', 'webauthn', 'attestation', 'none'),
			'excludeCredentials' => $exclude,
			'authenticatorSelection' => array(
				'residentKey' => Q_Config::get('Users', 'webauthn', 'residentKey', 'preferred'),
				'userVerification' => self::userVerification($purpose)
			),
			'extensions' => array(
				// per-credential PRF salt, kept so the same salt is used at
				// every later assertion; the client turns the PRF output into a
				// secret that wraps a per-user data-encryption key
				'prf' => array('eval' => array('first' => self::b64url(self::prfSaltForRegistration()))),
				'largeBlob' => array('support' => 'preferred')
			)
		);
	}

	/**
	 * Generate (and remember, for this ceremony) the PRF salt that will be
	 * stored on the credential at verifyRegistration.
	 * @method prfSaltForRegistration
	 * @static
	 * @return {string} raw salt bytes
	 */
	protected static function prfSaltForRegistration()
	{
		$salt = random_bytes(32);
		$_SESSION['Users']['webauthn']['prfSalt'] = base64_encode($salt);
		return $salt;
	}

	protected static function label($user)
	{
		foreach (array('emailAddress', 'mobileNumber', 'username') as $f) {
			if (!empty($user->$f)) {
				return $user->$f;
			}
		}
		return 'user-' . $user->id;
	}

	/**
	 * Verify a registration response and store the credential.
	 * @method verifyRegistration
	 * @static
	 * @param {Users_User} $user
	 * @param {array} $response client result: id, response.clientDataJSON,
	 *   response.attestationObject (all base64url)
	 * @return {Users_Passkey}
	 */
	static function verifyRegistration($user, $response)
	{
		$clientDataJSON = self::unb64url(Q::ifset($response, 'response', 'clientDataJSON', ''));
		$C = json_decode($clientDataJSON, true);
		if (Q::ifset($C, 'type', null) !== 'webauthn.create') {
			throw new Q_Exception("WebAuthn: wrong clientData type");
		}
		$challenge = self::takeChallenge();
		if (!$challenge or !hash_equals($challenge, Q::ifset($C, 'challenge', ''))) {
			throw new Q_Exception("WebAuthn: challenge mismatch");
		}
		if (!in_array(Q::ifset($C, 'origin', ''), self::origins(), true)) {
			throw new Q_Exception("WebAuthn: origin not allowed");
		}
		$att = self::unb64url(Q::ifset($response, 'response', 'attestationObject', ''));
		$o = 0;
		$attObj = self::cborDecode($att, $o);
		$authData = $attObj['authData'];
		$ad = self::parseAuthData($authData);
		if (!hash_equals(hash('sha256', self::rpId(), true), $ad['rpIdHash'])) {
			throw new Q_Exception("WebAuthn: rpIdHash mismatch");
		}
		if (!$ad['UP']) {
			throw new Q_Exception("WebAuthn: user presence required");
		}
		if (!$ad['AT'] or empty($ad['cose'])) {
			throw new Q_Exception("WebAuthn: no attested credential");
		}
		$credentialId = self::b64url($ad['credentialId']);
		$existing = Users_Passkey::select()
			->where(array('credentialId' => $credentialId))
			->caching(false)
			->fetchDbRow();
		if ($existing) {
			throw new Q_Exception("WebAuthn: credential already registered");
		}
		$pk = new Users_Passkey();
		$pk->credentialId = $credentialId;
		$pk->userId = $user->id;
		$pk->publicKey = base64_encode(self::coseEncode($ad['cose']));
		$pk->signCount = $ad['signCount'];
		$pk->aaguid = isset($ad['aaguid']) ? bin2hex($ad['aaguid']) : '';
		$pk->transports = json_encode(Q::ifset($response, 'response', 'transports', array()));
		$pk->rpId = self::rpId();
		$pk->backupEligible = $ad['BE'] ? 1 : 0;
		$pk->backupState = $ad['BS'] ? 1 : 0;
		$pk->uv = $ad['UV'] ? 1 : 0;
		$pk->nickname = Q::ifset($response, 'nickname', '');
		$pk->secretMechanism = 'none'; // until the client enrolls a wrapped key
		$salt = Q::ifset($_SESSION, 'Users', 'webauthn', 'prfSalt', null);
		$pk->prfSalt = $salt ? $salt : base64_encode(random_bytes(32));
		unset($_SESSION['Users']['webauthn']['prfSalt']);
		$pk->wrappedKey = '';
		$pk->save();

		// register for lookup, consistent with the plugin's identify model
		list($hashed, $ui_type) = Users::hashing($credentialId, 'webauthn');
		$ui = new Users_Identify();
		$ui->identifier = "$ui_type:$hashed";
		if (!$ui->retrieve()) {
			$ui->state = 'verified';
			$ui->userId = $user->id;
			$ui->save();
		}
		return $pk;
	}

	/**
	 * Re-encode a decoded COSE key map to canonical bytes for storage. We store
	 * what we need to verify later (kty, alg, and the key material).
	 * @method coseEncode
	 * @static
	 */
	static function coseEncode($cose)
	{
		// store as JSON of the fields we use; compact and lossless for our keys
		$out = array();
		foreach ($cose as $k => $v) {
			$out[$k] = is_string($v) ? base64_encode($v) : $v;
		}
		return json_encode($out);
	}

	static function coseDecode($stored)
	{
		$in = json_decode(base64_decode($stored), true);
		$out = array();
		foreach ($in as $k => $v) {
			$out[(int)$k] = is_string($v) ? base64_decode($v) : $v;
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Authentication (assertion)
	// -------------------------------------------------------------------------

	/**
	 * Build PublicKeyCredentialRequestOptions for the client.
	 * @method authenticationOptions
	 * @static
	 * @param {Users_User} [$user=null] if known, limit to their credentials;
	 *   otherwise leave empty for discoverable (usernameless) login
	 * @param {string} [$purpose='login']
	 * @return {array}
	 */
	static function authenticationOptions($user = null, $purpose = 'login')
	{
		$challenge = self::newChallenge();
		$allow = array();
		$evalByCredential = array();
		if ($user) {
			foreach (Users_Passkey::select()->where(array('userId' => $user->id))->fetchDbRows() as $pk) {
				$allow[] = array('type' => 'public-key', 'id' => $pk->credentialId);
				if ($pk->prfSalt) {
					$evalByCredential[$pk->credentialId] = array(
						'first' => self::b64url(base64_decode($pk->prfSalt))
					);
				}
			}
		}
		$out = array(
			'challenge' => self::b64url($challenge),
			'rpId' => self::rpId(),
			'timeout' => Q_Config::get('Users', 'webauthn', 'timeout', 120000),
			'userVerification' => self::userVerification($purpose),
			'allowCredentials' => $allow,
			'extensions' => array('largeBlob' => array('read' => true))
		);
		// PRF keyed per credential when we know them; discoverable logins get a
		// single fallback salt (domain-separated, not secret)
		if ($evalByCredential) {
			$out['extensions']['prf'] = array('evalByCredential' => $evalByCredential);
		} else {
			$out['extensions']['prf'] = array('eval' => array(
				'first' => self::b64url(hash('sha256', 'Users/webauthn/prf/' . self::rpId(), true))
			));
		}
		return $out;
	}

	/**
	 * Store (or clear) the client-produced wrapped key for a credential the
	 * logged-in user owns. The server keeps only opaque bytes -- it never sees
	 * the client secret or the unwrapped key.
	 * @method enrollSecret
	 * @static
	 * @param {Users_User} $user
	 * @param {string} $credentialId
	 * @param {string} $wrappedKey base64 of the wrapped per-user key (or '')
	 * @param {string} $mechanism one of prf, largeBlob, indexeddb, password, none
	 * @return {Users_Passkey}
	 */
	static function enrollSecret($user, $credentialId, $wrappedKey, $mechanism)
	{
		$pk = self::ownedCredential($user, $credentialId);
		$allowed = array('prf', 'largeBlob', 'indexeddb', 'password', 'none');
		if (!in_array($mechanism, $allowed, true)) {
			throw new Q_Exception_WrongValue(array('field' => 'mechanism', 'range' => implode('|', $allowed)));
		}
		Users_Passkey::update()
			->set(array('wrappedKey' => (string)$wrappedKey, 'secretMechanism' => $mechanism))
			->where(array('credentialId' => $credentialId))
			->execute();
		$pk->wrappedKey = (string)$wrappedKey;
		$pk->secretMechanism = $mechanism;
		return $pk;
	}

	/**
	 * Return what the client needs to re-derive and unwrap its key for a
	 * credential the logged-in user owns: the PRF salt, the wrapped key, and
	 * which mechanism produced it.
	 * @method getSecret
	 * @static
	 * @param {Users_User} $user
	 * @param {string} $credentialId
	 * @return {array} prfSalt (base64url), wrappedKey (base64), mechanism
	 */
	static function getSecret($user, $credentialId)
	{
		$pk = self::ownedCredential($user, $credentialId);
		return array(
			'prfSalt' => $pk->prfSalt ? self::b64url(base64_decode($pk->prfSalt)) : '',
			'wrappedKey' => $pk->wrappedKey,
			'mechanism' => $pk->secretMechanism
		);
	}

	protected static function ownedCredential($user, $credentialId)
	{
		$pk = Users_Passkey::select()
			->where(array('credentialId' => $credentialId))
			->caching(false)
			->fetchDbRow();
		if (!$pk or !$user or $pk->userId !== $user->id) {
			throw new Users_Exception_NotAuthorized();
		}
		return $pk;
	}

	/**
	 * Verify an authentication response. Returns the userId on success.
	 * @method verifyAuthentication
	 * @static
	 * @param {array} $response client result: id, response.clientDataJSON,
	 *   response.authenticatorData, response.signature (all base64url)
	 * @param {string} [$purpose='login'] when "step_up", requires user verification
	 * @return {string} the userId of the authenticated credential
	 */
	static function verifyAuthentication($response, $purpose = 'login')
	{
		$clientDataJSON = self::unb64url(Q::ifset($response, 'response', 'clientDataJSON', ''));
		$C = json_decode($clientDataJSON, true);
		if (Q::ifset($C, 'type', null) !== 'webauthn.get') {
			throw new Q_Exception("WebAuthn: wrong clientData type");
		}
		$challenge = self::takeChallenge();
		if (!$challenge or !hash_equals($challenge, Q::ifset($C, 'challenge', ''))) {
			throw new Q_Exception("WebAuthn: challenge mismatch");
		}
		if (!in_array(Q::ifset($C, 'origin', ''), self::origins(), true)) {
			throw new Q_Exception("WebAuthn: origin not allowed");
		}
		$credentialId = Q::ifset($response, 'id', '');
		$pk = Users_Passkey::select()
			->where(array('credentialId' => $credentialId))
			->caching(false)
			->fetchDbRow();
		if (!$pk) {
			throw new Q_Exception("WebAuthn: unknown credential");
		}
		$authData = self::unb64url(Q::ifset($response, 'response', 'authenticatorData', ''));
		$ad = self::parseAuthData($authData);
		if (!hash_equals(hash('sha256', $pk->rpId, true), $ad['rpIdHash'])) {
			throw new Q_Exception("WebAuthn: rpIdHash mismatch");
		}
		if (!$ad['UP']) {
			throw new Q_Exception("WebAuthn: user presence required");
		}
		if ($purpose === 'step_up' and !$ad['UV']) {
			throw new Q_Exception("WebAuthn: user verification required");
		}
		$signedData = $authData . hash('sha256', $clientDataJSON, true);
		$sig = self::unb64url(Q::ifset($response, 'response', 'signature', ''));
		$cose = self::coseDecode($pk->publicKey);
		if (!self::verifySignature($cose, $signedData, $sig)) {
			throw new Q_Exception("WebAuthn: bad signature");
		}
		// clone detection: counters must advance when the authenticator uses them
		$newCount = $ad['signCount'];
		if (($newCount > 0 or $pk->signCount > 0) and $newCount <= $pk->signCount) {
			throw new Q_Exception("WebAuthn: signature counter did not advance");
		}
		Users_Passkey::update()
			->set(array(
				'signCount' => $newCount,
				'lastUsedTime' => new Db_Expression('CURRENT_TIMESTAMP')
			))
			->where(array('credentialId' => $credentialId))
			->execute();
		return $pk->userId;
	}
}
