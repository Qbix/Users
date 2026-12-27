<?php
/**
 * @module Users
 */

/**
 * Interface that an adapter must support to extend the Users_ExternalFrom class.
 * @class Users_ExternalFrom_Interface
 * @static
 */

interface Users_ExternalFrom_Interface
{
	/**
	 * Interface class for external platforms, for Platform adapters.
	 * @method authenticate
	 * @static
	 * @param {string} [$appId=Q::app()] Can either be an internal appId or a platform appId.
	 * @param {boolean} [$setCookie=true] Whether to set a cookie to do auth in subsequent requests
	 * @param {boolean} [$longLived=true] Get a long-lived access token, if necessary
	 * @return {Users_Platform_Facebook|null} Facebook object
	 */
	static function authenticate($appId = null, $setCookie = true, $longLived = true);
		
	/**
	 * Gets the logged-in user icon urls
	 * @param {array} [$sizes=Q_Image::getSizes('Users/icon')]
	 *  An array of size strings such "80x80"
	 * @return {array|null} [$suffix=''] Keys are the size strings with optional $suffix
	 *  and values are the urls
	 */
	function icon($sizes = null, $suffix = '');

	/**
	 * Import some fields from the external platform. Also fills Users::$cache['platformUserData'].
	 * @param {array} $fieldNames 
	 * @return {array}
	 */
	function import($fieldNames );
	
}

/**
 * Class representing 'ExternalFrom' rows in the 'Users' database
 * You can create an object of this class either to
 * access its non-static methods, or to actually
 * represent a external_from row in the Users database.
 *
 * @class Users_ExternalFrom
 * @extends Base_Users_ExternalFrom
 */
class Users_ExternalFrom extends Base_Users_ExternalFrom
{
	// Per-request cache. A class property, so persistent servers can reset it.
	protected static $authenticate_result = array();

	/**
	 * Checks the request and cookies to possibly find information about
	 * an external platform app user. How this is done depends on the platform.
	 * If found, returns an instance of the class named Users_ExternalFrom_Foo
	 * where Foo = ucfirst(strtolower($platform)).
	 * It is your job to populate it with a user id and save it.
	 * @method authenticated
	 * @static
	 * @param {string} $platform
	 * @param {string} [$appId=Q::app()] optionally indicate the appId on the platform
	 * @return {Users_ExternalFrom_Interface|null}
	 *   May return null if no ExternalFrom was authenticated.
	 * @throws Q_Exception_MissingClass
	 */
	static function authenticate($platform, $appId = null)
	{
		if (!isset($appId)) {
			$appId = Q::app();
		}
		list($appId, $appInfo) = Users::appInfo($platform, $appId);
		$appIdForAuth = !empty($appInfo['appIdForAuth'])
			? $appInfo['appIdForAuth']
			: $appInfo['appId'];
		if (isset(self::$authenticate_result[$platform][$appIdForAuth])) {
			return self::$authenticate_result[$platform][$appIdForAuth];
		}
		$className = "Users_ExternalFrom_".ucfirst($platform);
		if (!class_exists($className, true)) {
			throw new Q_Exception_MissingClass(@compact('className'));
		}
		return self::$authenticate_result[$platform][$appIdForAuth] = call_user_func(array($className, 'authenticate'), $appId);
	}

	/**
	 * Gets a userId corresponding to an external platform xid.
	 * Tries appId and also appIdForAuth when fetching Users_ExternalFrom row.
	 * @method fetchUserId
	 * @static
	 * @param {string} $platform
	 * @param {string} $appId
	 * @param {string} $xid
	 * @return {string|null} The user id, or null if not found
	 */
	static function fetchUserId($platform, $appId, $xid)
	{
		$appInfo = Users::appInfo($platform, $appId);
		if (empty($appInfo)) {
			return null;
		}
		$appIdForAuth = !empty($appInfo['appIdForAuth'])
			? $appInfo['appIdForAuth']
			: $appInfo['appId'];
		$appId = $appInfo['appId'];
		$rows = Users_ExternalFrom::select()->where(array(
			'platform' => $platform,
			'appId' => array($appId, $appIdForAuth),
			'xid' => $xid
		))->fetchAll();
		foreach ($rows as $row) {
			return $row->userId;
		}
		return null;
	}

	/**
	 * Return a label for Users_Label row, from a suffix.
	 * @return {string} of the form {{platform}}_{{app}}/{{suffix}}
	 */
	function label($suffix)
	{
		return Users_Label::external(
			$this->platform, $this->appId, $suffix
		);
	}
	
	/**
	 * @method getAllExtras
	 * @return {array} The array of all extras set in the stream
	 */
	function getAllExtras()
	{
		return empty($this->extra) 
			? array()
			: json_decode($this->extra, true);
	}
	
	/**
	 * @method getExtra
	 * @param {string} $extraName The name of the extra to get
	 * @param {mixed} $default The value to return if the extra is missing
	 * @return {mixed} The value of the extra, or the default value, or null
	 */
	function getExtra($extraName, $default = null)
	{
		$attr = $this->getAllExtras();
		return isset($attr[$extraName]) ? $attr[$extraName] : $default;
	}
	
	/**
	 * @method setExtra
	 * @param {string} $extraName The name of the extra to set,
	 *  or an array of $extraName => $extraValue pairs
	 * @param {mixed} $value The value to set the extra to
	 * @return Users_ExternalFrom
	 */
	function setExtra($extraName, $value = null)
	{
		$attr = $this->getAllExtras();
		if (is_array($extraName)) {
			foreach ($extraName as $k => $v) {
				$attr[$k] = $v;
			}
		} else {
			$attr[$extraName] = $value;
		}
		$this->extra = Q::json_encode($attr, Q::JSON_FORCE_OBJECT);

		return $this;
	}
	
	/**
	 * @method clearExtra
	 * @param {string} $extraName The name of the extra to remove
	 */
	function clearExtra($extraName)
	{
		$attr = $this->getAllExtras();
		unset($attr[$extraName]);
		$this->extra = Q::json_encode($attr, Q::JSON_FORCE_OBJECT);;
	}
	
	/**
	 * @method clearAllExtras
	 */
	function clearAllExtras()
	{
		$this->extra = '{}';
	}
	
	/**
	 * Called by various Db methods to get a custom row object
	 * @param {array} $fields Any fields to set in the row
	 * @param {string} [$stripPrefix=null] Any prefix to strip from the fields
	 * @return Users_Device
	 */
	static function newRow($fields, $stripPrefix = null)
	{
		Q_Valid::requireFields(array('platform', 'appId'), $fields, true);
		$platform = ucfirst($fields['platform']);
		$className = "Users_ExternalFrom_$platform";
		$row = new $className();
		return $row->copyFrom($fields, $stripPrefix, false, false);
	}
	
	/**
	 * The setUp() method is called the first time
	 * an object of this class is constructed.
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}	

	/**
	 * Assigns a unique (and random) 'xid' field if not set
	 * @method beforeSave
	 * @param {array} $updatedFields
	 * @return {array}
	 */
	function beforeSave($updatedFields)
	{
		if (!$this->retrieved) {
			if (!isset($updatedFields['xid'])) {
				$this->xid = $updatedFields['xid'] = 
				self::db()->uniqueId(self::table(), 'xid', null);
			}
		}
		if (isset($this->extra) and is_array($this->extra)) {
			$this->extra = Q::json_encode($this->extra, Q::JSON_FORCE_OBJECT);
		}
		return parent::beforeSave($updatedFields);
	}
	
	/**
	 * Inserts or updates a corresponding Users_ExternalTo row
	 * @method afterSaveExecute
	 * @param {Db_Result} $result
	 * @return {array}
	 */
	function afterSaveExecute($result)
	{
		Users_ExternalTo::insert($this->fields)
			->onDuplicateKeyUpdate($this->fields)
			->execute();
		return $result;
	}

	/**
	 * Whether this platform can push notifications
	 * @method canPushNotifications
	 * @return {boolean} By default, it returns false
	 */
	static function canPushNotifications()
	{
		return false;
	}

	/**
	 * You can use this method to send push notifications.
	 * It is far better, however, to use the Qbix Platform's offline notification
	 * mechanisms using Node.js instead of PHP. That way, you can be sure of re-using
	 * the same persistent connection.
	 * @method pushNotification
	 * @param {array} $notification
	 * @param {string|array} [$notification.alert] Either the text of an alert to show,
	 *  or an object with the following fields:
	 * @param {string|array} [$notification.alert.title] The title of the notification
	 * You can also pass an array($source, array($key1, ...)) to use Q_Text to obtain the title.
	 * @param {string|array} [$notification.alert.body] The body of the notification
	 * You can also pass an array($source, array($key1, ...)) to use Q_Text to obtain the body.
	 * @param {string} [$notification.alert.titleLocKey] Apple-only
	 * @param {string} [$notification.alert.titleLocArgs] Apple-only
	 * @param {string} [$notification.alert.actionLocKey] Apple-only
	 * @param {string} [$notification.alert.locKey] Apple-only
	 * @param {string} [$notification.alert.locArgs] Apple-only
	 * @param {string} [$notification.alert.launchImage] Apple-only
	 * @param {string} [$notification.badge] The badge
	 * @param {string} [$notification.sound] The name of the sound file in the app bundle or Library/Sounds folder
	 * @param {string} [$notification.icon] Url of icon, can be png any square size
	 * @param {string} [$notification.url] Url to which the notifiation will be linked
	 * @param {array} [$notification.actions] Array of up to two arrays with keys 'action', 'title' and optionally 'icon'.
	 * @param {string|array} [$notification.actions.title] Action title
	 * You can also pass an array($source, array($key1, ...)) to use Q_Text to obtain the title.
	 * @param {string} [$notification.category] Apple-only. The name of the category for actions registered on the client side.
	 * @param {array} [$notification.payload] Put all your custom notification fields here
	 * @param {integer} [$notification.expiry=null] Number of seconds until notification expires
	 *    and does not need to be stored anymore on the device.
	 *    Pass -1 to ask the device not to store it at all.
	 * @param {string} [$notification.priority="high"] Can be set to "normal" to make it lower priority
	 * @param {string} [$notification.collapseId] A string under 64 bytes for grouping and collapsing
	 *    notifications, this is passed as "tag" in Web Push.
	 * @param {string} [$notification.id] You can provide your own uuid for the notification
	 * @param {array} [$options]
	 * @param {boolean} [$options.scheduled=false] if true, doesn't send immediately.
	 *  You should call Users_Device_{YourPlatform}::sendPushNotifications()
	 *  to send all scheduled notifications in a batch.
	 * @param {boolean} [$options.silent=false] Deliver a silent notification, may throw an exception
	 */
	function pushNotification($notification, $options = array())
	{
		// if title or body are arrays, get texts from lang files
		foreach (array('alert', 'actions') as $item1) {
			foreach (array('title', 'body') as $item2) {
				$subject = Q::ifset($notification, $item1, $item2, null);
				if (!is_array($subject)) {
					continue;
				}
				$source = $subject[0];
				$keys = $subject[1];
				$texts = Q_Text::get($source, array('language' => $options['language']));
				$tree = new Q_Tree($texts);
				$keyPath = implode('/', $keys);
				$args = array_merge($keys, array("Missing $keyPath in $source"));
				$notification[$item1][$item2] = $tree->get($args);
			}
		}

		$this->handlePushNotification($notification, $options);
	}
	
	/**
	 * Schedules a push notification.
	 * This default implementation, just throws an error.
	 * @method handlePushNotification
	 */
	protected function handlePushNotification($notifications, $options = array())
	{
		throw new Q_Exception_MethodNotSupported(array(
			'method' => 'handlePushNotification'
		));
	}
	
	/**
	 * Sends all scheduled push notifications
	 * @method sendPushNotifications
	 * Default implementation
	 */
	static function sendPushNotifications()
	{
		throw new Q_Exception_MethodNotSupported(array(
			'method' => 'sendPushNotifications'
		));
	}

	/* * * */
	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @param {array} $array
	 * @return {Users_ExternalFrom} Class instance
	 */
	static function __set_state(array $array) {
		$result = new Users_ExternalFrom();
		foreach($array as $k => $v)
			$result->$k = $v;
		return $result;
	}
};