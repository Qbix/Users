<?php
/**
 * @module Users
 */
/**
 * Class representing 'Intent' rows in the 'Users' database
 * You can create an object of this class either to
 * access its non-static methods, or to actually
 * represent a intent row in the Users database.
 *
 * @class Users_Intent
 * @extends Base_Users_Intent
 */
class Users_Intent extends Base_Users_Intent
{
	/**
	 * Retrieve intent from database by its token
	 * @method fetch
	 * @static
	 * @param {string} $token
	 * @param {boolean} $throwIfMissing Whether to throw exception if intent is missing
	 * @return {Users_Intent}
	 */
	static function fetch($token, $throwIfMissing = false)
	{
		$intent = self::fromToken($token);
		if (!$intent && $throwIfMissing) {
			throw new Users_Exception_NotAuthorized();
		}
		return $intent;
	}

	/**
	 * Retrieve intent from database by its token
	 * @method fromToken
	 * @static
	 * @param {string} $token
	 * @return {Users_Intent}
	 */
	static function fromToken($token)
	{
		$intent = (new Users_Intent(compact('token')))->retrieve();
		return $intent ? $intent : null;
	}

	/**
	 * Generate a unique token that can be used for intents
	 * @method generateToken
	 * @static
	 * @return {string}
	 */
	static function generateToken()
	{
		return self::db()->uniqueId(
			self::table(),
			'token',
			null,
			array(
				'length' => Q_Config::get('Users', 'intents', 'tokens', 'length', 16),
				'characters' => Q_Config::get('Users', 'intents', 'tokens', 'characters', 'abcdefghijklmnopqrstuvwxyz')
			)
		);
	}

	// Per-request cache. A class property, so persistent servers can reset it.
	protected static $capability_c = null;

	/**
	 * Generate a unique token that can be used for intents.
	 * Then sign capability and return it.
	 * Re-uses same capability if called multiple times.
	 * @method capability
	 * @param {array} $data Any additional data to include in the capability
	 * @static
	 * @return {Q_Capability}
	 */
	static function capability($data = array())
	{
		$data['token'] = self::generateToken();
		if (!isset(self::$capability_c)) {
			$duration = Q_Config::expect('Users', 'capability', 'duration');
			$time = floor(Q::millisecondsStarted() / 1000);
			self::$capability_c = new Q_Capability(
				array('Users/intent'), 
				$data, $time, $time + $duration
			);
		}
		return self::$capability_c;
	}

	/**
	 * Save a new intent in the database (and perhaps remove a few outdated ones)
	 * @method newIntent
	 * @static
	 * @param {string} $action the action to take
	 * @param {string} [$userId] the userId for whom the intent is generated
	 * @param {array} [$instructions=array()] any additional instructions to use with the action
	 *   such as the platform to authenticate with, etc.
	 * @param {string} [$token] optionally specify the exact token of the intent,
	 *   this is mostly for use by internal handlers like Users/intent/post.php
	 * @param {string} [$url] url of page the user was on when the intent was generated,
	 *   useful for returning to this page in another session after intent was completed
	 * @return {Users_Intent}
	 * @throws {Q_Exception_SessionHijacked}
	 */
	static function newIntent(
		$action, 
		$userId = null, 
		$instructions = array(), 
		$token = null,
		$url = null
	){
		$info = Q_Config::get('Users', 'intents', 'actions', $action, false);
		if (!$info) {
			throw new Users_Exception_NotAuthorized();
		}
		if (!empty($instructions) && !Q::isAssociative($instructions)) {
			throw new Q_Exception_WrongType(array(
				'field' => 'instructions',
				'type' => 'associative array'
			));
		}
		// foreach ($instructions as $k => $v) {
		// 	if (!isset($info['instructions'][$k])) {
		// 		throw new Q_Exception_MissingConfig(array('fieldpath' => "Users/intents/actions/\"$action\"/instructions/$k"));
		// 	}
		// }
		$sessionId = Q_Session::requestedId();
		if (!Q_Session::isValidId($sessionId)) {
			throw new Q_Exception_SessionHijacked();
		}
		$durations = Q_Config::get('Users', 'intents', 'durations', array());
		$debounce = Q::ifset($durations, 'debounce', 10); // no more than one per second
		$intents = Users_Intent::select()
			->where(array(
				'sessionId' => $sessionId,
				'action' => $action,
				'insertedTime' => new Db_Range(new Db_Expression("CURRENT_TIMESTAMP - INTERVAL $debounce SECOND"), false, false, null)
			))->andWhere(array(
				'completedTime' => Db_Values::$NOT_NULL
			))->fetchDbRows();
		if (count($intents)) {
			$intent = reset($intents);
		} else {
			// insert this new intent
			$instructions = Q::json_encode($instructions, Q::JSON_FORCE_OBJECT);
			$intent = new Users_Intent(compact('action', 'instructions'));
			if ($token) {
				$intent->token = $token;
			}
			if ($url) {
				$base = Q_Request::baseUrl();
				if (Q::startsWith($url, $base)) {
					$intent->url = $url;
				}
			}
			$intent->startTime = new Db_Expression('CURRENT_TIMESTAMP');
			if ($duration = Q::ifset($info, 'duration', 600)) {
				$intent->endTime = new Db_Expression("CURRENT_TIMESTAMP + INTERVAL $duration SECOND");
			}
			$intent->save(true);
		}
		return $intent;
	}

	/**
	 * Accept the intent and set user from intent as the logged-in user
	 * @method accept
	 * @param {array} [$options]
	 * @param {boolean} [$options.newSessionId] Pass true to move to a new session id
	 *   when logging in, so that whoever knew the old id does not share the login.
	 * @param {array} [$options.copySessionFields] Array of session fields to copy
	 * 	from original session to current session
	 * @param {array} [$options.evenIfCompleted] Pass true to log user in even if intent
	 *   was already completed before (e.g. into for authenticating yet another session),
	 *   but the intent's endTime is still used to prevent attackers re-using old intents.
	 * @return {boolean} true if successful, false otherwise
	 */
	function accept($options = array())
	{
		$intent = $this;
		if (false === Q::event('Users/intent/accept', compact('intent', 'options'), 'before')) {
			return false;
		}
		if ((!$intent->wasRetrieved() and !$intent->retrieve())
		or Users::db()->fromDateTime($intent->endTime) < time()
		or (empty($options['evenIfCompleted']) and !empty($intent->completedTime))) {
			return false;
		}
		$userId = $content = $session = null;
		if ($intent->userId) {
			// user was already logged in when intent was created
			$userId = $intent->userId;
		}
		if ($intent->sessionId) {
			// perhaps user logged in after intent was generated,
			// although normally intent should have userId set
			$session = new Users_Session();
			$session->id = $intent->sessionId;
			if ($session->retrieve()) {
				$content = json_decode($session->content, true);
				if (!$userId) {
					$userId = Q::ifset($content, 'Users', 'loggedInUser', 'id', null);
				}
				$intent->set('sessionContent', $content);
			}
		}
		if ($userId) {
			// if user was logged into session that generated intent,
			// set them as logged-in user here too, before connecting telegram user
			Users::setLoggedInUser($userId, array(
				'keepSessionId' => empty($options['newSessionId'])
			));
		}
		if ($content and !empty($options['copySessionFields'])) {
			Q::take($content, $options['copySessionFields'], $_SESSION);
		}
		Q::event('Users/intent/accept', compact('intent', 'options', 'session', 'userId'), 'after');
		return true;
	}
	/**
	 * Mark intent completed, and set logged-in user in original session
	 * if no one was logged in there yet.
	 * @method complete
	 * @param {array} $results Any additional results to store in instructions
	 * @return {boolean} true if successful, false otherwise
	 */
	function complete($results = array())
	{
		$intent = $this;
		if (false === Q::event('Users/intent/complete', compact('intent', 'results'), 'before')) {
			return false;
		}
		if ((!$intent->wasRetrieved() and !$intent->retrieve())
		or !empty($intent->completedTime)
		or !$intent->isValid()) {
			return false;
		}
		$user = Users::loggedInUser(false, false);
		if ($user and !$intent->userId) {
			$intent->userId = $user->id;
		}
		$intent->setInstruction('results', $results);
		$intent->completedTime = new Db_Expression('CURRENT_TIMESTAMP');
		$intent->save();

		$session = null;
		if ($user and $intent->sessionId) {
			$session = new Users_Session();
			$session->id = $intent->sessionId;
			if ($session->retrieve()) {
				$content = json_decode($session->content, true);
				if (empty($content['Users']['loggedInUser']['id'])) {
					// user wasn't logged in on original session, so let's
					// set current user as logged-in on the original session, too
					if ($intent->action === 'Users/authenticate'
					and $intent->sessionId !== Q_Session::id()) {
						// Approved somewhere else. Whoever started this may not
						// be the person who approved it, so the original browser
						// has to prove they are together. See finish()
						$content['Users']['pendingIntent'] = $intent->token;
						$pending = $intent->awaitFinish($user->id);
					} else {
						$content['Users']['switchToLoggedInUserId'] = $user->id;
					}
					$session->setContent($content);
					$session->save();
				}
			}
		}

		// notify Node.js so the originating browser session can react immediately
		Q_Utils::sendToNode(array(
			"Q/method" => "Users/intentComplete",
			"token" => $intent->token,
			"userId" => $intent->userId,
			"sessionId" => $intent->sessionId
		));

		Q::event('Users/intent/complete', compact('intent', 'session', 'user'), 'after');
		if (!empty($pending)) {
			/**
			 * The approving device should be told the number, or be given the link
			 * which finishes the login if opened in the original browser.
			 * @event Users/intent/pending {after}
			 * @param {Users_Intent} intent
			 * @param {string} number
			 * @param {string} returnUrl
			 */
			Q::event('Users/intent/pending', array(
				'intent' => $intent,
				'number' => $pending['number'],
				'returnUrl' => $pending['returnUrl']
			), 'after');
		}
		return true;
	}
	/**
	 * Does necessary preparations for saving an intent in the database.
	 * @method beforeSave
	 * @param {array} $modifiedFields
	 *	The array of fields
	 * @param {array} $options
	 *  Not used at the moment
	 * @param {array} $internal
	 *  Can be used to pass pre-fetched objects
	 * @return {array}
	 * @throws {Exception}
	 *	If mandatory field is not set
	 */
	function beforeSave(
		$modifiedFields,
		$options = array(),
		$internal = array()
	) {
		if (!isset($this->instructions)) {
			$this->instructions = '{}';
		}
		// save current sessionId in the intent
		if (!isset($this->sessionId)) {
			$sessionId = Q_Session::requestedId();
			if (Q_Session::isValidId($sessionId)) {
				$this->sessionId = $sessionId;
			}
		}
		if (isset($this->attributes)
		and !is_string($this->attributes)) {
			if (is_array($this->attributes)) {
				$this->attributes = Q::json_encode($this->attributes, Q::JSON_FORCE_OBJECT);
			} else {
				throw new Q_Exception_WrongType(array(
					'field' => 'attributes',
					'type' => 'string'
				));
			}
		}
		// delete a few previous intents with this sessionId, to save space
		if ($cleanup = Q_Config::get('Users', 'intents', 'cleanupOnSave', 10)) {
			Users_Intent::delete()->where(array(
				'endTime <' => new Db_Expression("CURRENT_TIMESTAMP")
			))->limit($cleanup)->execute();
		}
		// Generate a unique token for the intent
		if (!isset($this->token)) {
			$this->token = Users::db()->uniqueId(
				Users_Intent::table(), 'token'
			);
		}
	}

	/**
	 * Record that a login was approved elsewhere and is waiting for the
	 * original browser.
	 * @method awaitFinish
	 * @protected
	 * @param {string} $userId
	 * @return {array} with "number" and "returnUrl"
	 */
	protected function awaitFinish($userId)
	{
		$number = sprintf('%04d', random_int(0, 9999));
		$secret = bin2hex(random_bytes(16));
		$this->setInstruction('finish', array(
			'userId' => $userId,
			'number' => $number,
			'secretHash' => hash('sha256', $secret),
			'attempts' => 0
		));
		$this->save();
		$url = $this->url ? $this->url : Q_Request::baseUrl();
		$url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query(array(
			'Q.Users.intent' => $this->token,
			'Q.Users.return' => $secret
		), '', '&');
		return array('number' => $number, 'returnUrl' => $url);
	}

	/**
	 * Log in the browser which started the intent, after it was approved
	 * elsewhere. Needs the number shown on the approving device, or the secret
	 * from the return link. Only the original session can do this.
	 * @method finish
	 * @param {string|null} $number
	 * @param {string|null} [$secret]
	 * @return {boolean}
	 */
	function finish($number, $secret = null)
	{
		$finish = $this->getInstruction('finish');
		if (!$finish or !$this->sessionId
		or $this->sessionId !== Q_Session::id()
		or !$this->isValid()) {
			return false;
		}
		$ok = ((is_string($secret) && hash_equals($finish['secretHash'], hash('sha256', $secret)))
			|| (is_string($number) and hash_equals((string)$finish['number'], trim($number))));
		if (!$ok) {
			// three wrong numbers void the approval
			$finish['attempts'] = $finish['attempts'] + 1;
			$this->setInstruction('finish', $finish['attempts'] < 3 ? $finish : null);
			$this->save();
			return false;
		}
		$this->setInstruction('finish', null);
		$this->save();
		unset($_SESSION['Users']['pendingIntent']);
		Users::setLoggedInUser($finish['userId']);
		return true;
	}

	/**
	 * The user who would become logged in if this intent were accepted
	 * @method targetUserId
	 * @return {string|null}
	 */
	function targetUserId()
	{
		if ($this->userId) {
			return $this->userId;
		}
		if ($this->sessionId) {
			$session = new Users_Session();
			$session->id = $this->sessionId;
			if ($session->retrieve()) {
				$content = json_decode($session->content, true);
				return Q::ifset($content, 'Users', 'loggedInUser', 'id', null);
			}
		}
		return null;
	}

	/**
	 * Atomically mark the intent completed, so that only one request can use it
	 * @method claim
	 * @return {boolean} true only for the request that claimed it
	 */
	function claim()
	{
		$claimed = Users_Intent::update()
			->set(array('completedTime' => new Db_Expression('CURRENT_TIMESTAMP')))
			->where(array('token' => $this->token, 'completedTime' => null))
			->execute()
			->rowCount();
		if ($claimed !== 1) {
			return false;
		}
		$this->retrieve(null, array('ignoreCache' => true));
		return true;
	}

	/**
	 * Validates the time on the intent
	 * @method isValid
	 * @return {boolean}
	 */
	function isValid()
	{
		$db = Users::db();
		$now = $db->toDateTime($db->getCurrentTimestamp());
		if ($this->startTime and $this->startTime > $now) {
			return false;
		}
		if ($this->endTime and $this->endTime < $now) {
			return false;
		}
		return true;
	}

	/**
	 * @method getAllInstructions
	 * @return {array} The array of all instructions set in the message
	 */
	function getAllInstructions()
	{
		return empty($this->instructions) ? array() : json_decode($this->instructions, true);
	}
	
	/**
	 * @method getInstruction
	 * @param {string} $instructionName The name of the instruction to get
	 * @param {mixed} $default The value to return if the instruction is missing
	 * @return {mixed} The value of the instruction, or the default value, or null
	 */
	function getInstruction($instructionName)
	{
		$instr = $this->getAllInstructions();
		return isset($instr[$instructionName]) ? $instr[$instructionName] : null;
	}
	
	/**
	 * @method setInstruction
	 * @param {string|array} $instructionName The name of the instruction to set,
	 *  or an array of $instructionName => $value pairs
	 * @param {mixed} $value The value to set the instruction to
	 * @return Streams_Message
	 */
	function setInstruction($instructionName, $value = null)
	{
		$instr = $this->getAllInstructions();
		if (is_array($instructionName)) {
			foreach ($instructionName as $k => $v) {
				$instr[$k] = $v;
			}
		} else {
			$instr[$instructionName] = $value;
		}
		$this->instructions = Q::json_encode($instr, Q::JSON_FORCE_OBJECT);

		return $this;
	}
	
	/**
	 * @method clearInstruction
	 * @param {string} $instructionName The name of the instruction to remove
	 */
	function clearInstruction($instructionName)
	{
		$instr = $this->getAllInstructions();
		unset($instr[$instructionName]);
		$this->instructions = Q::json_encode($instr, Q::JSON_FORCE_OBJECT);
	}

	/**
	 * Returns the fields and values we can export to clients, excluding sessionId.
	 * Can also contain "instructions", which will contain all the instructions.
	 * @method exportArray
	 * @param {$array} [$options=null]
	 * @return {array}
	 */
	function exportArray($options = null)
	{
		$fields = $this->fields;
		unset($fields['sessionId']);
		$fields['instructions'] = $this->getAllInstructions();
		return $fields;
	}

	/**
	 * The setUp() method is called the first time
	 * an object of this class is constructed.
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
		// INSERT YOUR CODE HERE
		// e.g. $this->hasMany(...) and stuff like that.
	}

	/*
	 * Add any Users_Intent methods here, whether public or not
	 */
	 
	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @static
	 * @param {array} $array
	 * @return {Users_Intent} Class instance
	 */
	static function __set_state(array $array) {
		$result = new Users_Intent();
		foreach($array as $k => $v)
			$result->$k = $v;
		return $result;
	}
};