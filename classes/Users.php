<?php
/**
 * Users plugin
 * @module Users
 * @main Users
 */
/**
 * Static methods for the Users models.
 * @class Users
 * @extends Base_Users
 * @abstract
 */
abstract class Users extends Base_Users
{
	/*
	 * This is where you would place all the static methods for the models,
	 * the ones that don't strongly pertain to a particular row or table.

	 * * * */
	
	/**
	 * Determine whether a user id is that of a community
	 * @method isCommunityId
	 * @static
	 * @param {string} $userId The user id to test 
	 * @return {boolean}
	 */
	static function isCommunityId($userId)
	{
        if (in_array($userId, Q_Config::expect("Q", "plugins"))) {
			return false;
        }
		$first = mb_substr($userId, 0, 1, "UTF-8");
		return (mb_strtolower($first, "UTF-8") != $first);
	}

	/**
	 * Split an array of userIds into community and person userIds
	 * @method splitIntoCommunityAndPersonIds
	 * @static
	 * @param {array} $userIds
	 * @return {array} An array of two arrays: communityIds and userIds
	 */
	static function splitIntoCommunityAndPersonIds($userIds)
	{
		$communityIds = array();
		$personIds = array();
		foreach ($userIds as $userId) {
			if (Users::isCommunityId($userId)) {
				$communityIds[] = $userId;
			} else {
				$personIds[] = $userId;
			}
		}
		return array($communityIds, $personIds);
	}
	
	/**
	 * Check if an icon is custom or whether it's been automatically generated
	 * @method isCustomIcon
	 * @static
	 * @param {String} $icon
	 * @param {Boolean} [$unlessImported=false] - If true, don't treat imported icon as custom
	 * @return {boolean}
	 */
	static function isCustomIcon ($icon, $unlessImported=false) {
		if (!$icon) {
			return false;
		}
		return (!$unlessImported && strpos($icon, '/imported') !== false)
		|| preg_match("/\/icon\/[0-9]+/", $icon)
		|| strpos($icon, 'invited') !== false;
	}

	/**
	 * Get the id of the main community from the config. Defaults to the app name.
	 * @method communityId
	 * @static
	 * @return {string} The id of the main community for the installed app.
	 */
	static function communityId()
	{
		$communityId = Q_Config::get('Users', 'community', 'id', null);
		return $communityId ? $communityId : Q::app();
	}
	/**
	 * Get the id of the currently selected community, if one was set in the session.
	 * @method currentCommunityId
	 * @static
	 * @param {bool} $fallbackToMainCommunityId If true and communityId from session empty, return the main community id.
	 * @return {string} The id of the current community, or null if none and defaultMainCommunity = false
	 */
	static function currentCommunityId($fallbackToMainCommunityId = false)
	{
		$communityId = Q::ifset($_SESSION, 'Users', 'communityId', null);

		if (!$communityId && $fallbackToMainCommunityId) {
			$communityId = self::communityId();
		}

		return $communityId;
	}
	/**
	 * Get the name of the main community from the config. Defaults to the app name.
	 * @method communityName
	 * @static
	 * @param {boolean} $includeSuffix Whether to include the community suffix
	 * @return {string} The name of the main community for the installed app.
	 */
	static function communityName($includeSuffix = false)
	{
		$communityName = Q_Config::get('Users', 'community', 'name', null);
		$suffix = Q_Config::get('Users', 'community', 'suffix', null);
		if (!$communityName) {
			$communityName = Q::app();
		}
		if ($suffix) {
			$communityName .= " $suffix";
		}
		return $communityName;
	}
	
	/**
	 * Get the suffix of the main community from the config, such as "Inc." or "LLC"
	 * @return {string|null} The suffix of the main community for the installed app.
	 */
	static function communitySuffix()
	{
		return Q_Config::get('Users', 'community', 'suffix', null);
	}
	
	/**
	 * Get default user language from users_user table
	 * @method getLanguage
	 * @static
	 * @param {string} $userId
	 * @return {string}
	 */
	static function getLanguage($userId)
	{
		$user = self::fetch($userId, true);
		return isset($user->preferredLanguage) ? $user->preferredLanguage : Q_Text::$language;
	}
	
	/**
	 * Return an array of the user's roles relative to a publisher
	 * @method roles
	 * @static
	 * @param {string} [$publisherId=Users::currentCommunityId()]
	 *  The id of the publisher relative to whom to calculate the roles.
	 *  Defaults to the current community ID.
	 * @param {string|array|Db_Expression} [$filter=null] 
	 *  You can pass additional criteria here for the label field
	 *  in the `Users_Contact::select`, such as an array or Db_Range
	 * @param {array} [$queryOptions=array()] Any additional options to pass to the query, such as "ignoreCache"
	 * @param {string} [$userId=null] If not passed, the logged in user is used, if any
	 * @return {array} An associative array of $roleName => $contactRow pairs
	 */
	static function roles(
		$publisherId = null,
		$filter = null,
		$queryOptions = array(),
		$userId = null)
	{
		if (empty($publisherId)) {
			$publisherId = Users::currentCommunityId(true);
		}
		if (!isset($userId)) {
			$user = Users::loggedInUser(false, false);
			if (!$user) {
				return array();
			}
			$userId = $user->id;
		}
		$contacts = Users_Contact::select()
			->where(array(
				'userId' => $publisherId,
				'contactUserId' => $userId
			))->andWhere($filter ? array('label' => $filter) : null)
			->options($queryOptions)
			->fetchDbRows(null, null, 'label');
		return $contacts;
	}
	
	/**
	 * Return an array of users_contact rows where user assigned by labels
	 * @method byRoles
	 * @static
	 * @param {string|array|Db_Expression} [$filter=null]
	 *  You can pass additional criteria here for the label field
	 *  in the `Users_Contact::select`, such as an array or Db_Range
	 * @param {array} [$options=array()] Any additional options to pass to the query, such as "ignoreCache"
	 * @param {bool} [$options.onlyCommunities=false] Set this to true if you want to get only communities rows (userId - is community).
	 * @param {string} [$userId=null] If not passed, the logged in user is used, if any
	 * @return {array} An associative array of $roleName => $contactRow pairs
	 * @throws {Users_Exception_NotLoggedIn}
	 */
	static function byRoles ($filter = null, $options = array(), $userId = null)
	{
		if (!isset($userId)) {
			$user = Users::loggedInUser(false, false);
			if (!$user) {
				return array();
			}
			$userId = $user->id;
		}

		$contacts = Users_Contact::select()
			->where(array(
				'contactUserId' => $userId
			))->andWhere($filter ? array('label' => $filter) : null)
			->options($options)
			->fetchDbRows(null, null, 'userId');

		if (Q::ifset($options, "onlyCommunities", false)) {
			foreach ($contacts as $i => $contact) {
				if (Users::isCommunityId($contact->userId)) {
					continue;
				}

				unset($contacts[$i]);
			}
		}

		return $contacts;
	}
	/**
	 * Intelligently retrieves user by id
	 * @method fetch
	 * @static
	 * @param {string} $userId
	 * @param {boolean} [$throwIfMissing=false] If true, throws an exception if the user can't be fetched
	 * @return {Users_User|null}
	 * @throws {Users_Exception_NoSuchUser} If the URI contains an invalid "username"
	 */
	static function fetch ($userId, $throwIfMissing = false)
	{
		return Users_User::fetch($userId, $throwIfMissing);
	}

	/**
	 * Retrieves the currently logged-in user from the session.
	 * If the user was not originally retrieved from the database,
	 * inserts a new one.
	 * Thus, this can also be used to turn visitors into registered
	 * users by authenticating with some external platform.
	 * @method authenticate
	 * @static
	 * @param {string} $platform Currently only supports "facebook", "ios" or "android"
	 * @param {string} [$appId=null] The id of the app within the specified platform.
	 * @param {&boolean} [$authenticated=null] If authentication fails, puts false here.
	 *  Otherwise, puts one of the following:
	 *  * 'registered' if user just registered,
	 *  * 'adopted' if a futureUser was just adopted,
	 *  * 'connected' if a logged-in user just connected the platform account for the first time,
	 *  * 'authorized' if a logged-in user was connected to platform but just authorized this app for the first time
	 *  or true otherwise.
	 * @param {array} [$import=Q_Config::get('Users','import',$platform)]
	 *  Array of things to import from platform if a new user is being inserted or displayName was not set.
	 *  Can include various fields of the user on the external platform, such as
	 *  "email", "first_name", "last_name", "gender", "icon" etc.
	 *  If the email address is imported, it is set without requiring verification, and
	 *  any email under Users/transactional/authenticated is sent.
	 * @param {boolean} [$dontUpdateXid=false] If true and user already has xid for the platform,
	 *  switches user rather than update its xid
	 * @return {Users_User}
	 */
	static function authenticate(
		$platform,
		$appId = null,
		&$authenticated = null,
		$import = null,
		$dontUpdateXid = false)
	{
		$platforms = Q_Config::get('Users', 'apps', 'platforms', array());
		if (!in_array($platform, $platforms)) {
			throw new Q_Exception_WrongValue(array(
				'field' => 'platform',
				'range' => 'One of the platforms named in Users/apps/platforms config',
				'value' => $platform
			));
		}
		
		if (!isset($appId)) {
			$appId = Q::app();
		}
		list($appId, $appInfo) = Users::appInfo($platform, $appId);
		if (empty($appInfo)) {
			$authenticated = false;
			return;
		}
		
		$authenticated = null;
		$during = 'authenticate';
		$return = null;
		
		/**
		 * @event Users/authenticate {before}
		 * @param {string} platform
		 * @param {string} appId
		 * @return {Users_User}
		 */
		$return = Q::event('Users/authenticate', @compact('platform', 'appId'), 'before');
		if (isset($return)) {
			return $return;
		}

		Q_Session::start();

		// First, see if we've already logged in somehow
			if ($user = self::loggedInUser()) {
			// Get logged in user from session
			$userWasLoggedIn = true;
			$retrieved = true;
		} else {
			// Get an existing user or create a new one
			$userWasLoggedIn = false;
			$retrieved = false;
			$user = new Users_User();
		}
		$authenticated = false;
		$emailAddress = null;

		$appIdForAuth = !empty($appInfo['appIdForAuth'])
			? $appInfo['appIdForAuth']
			: $appInfo['appId'];
		$appId = $appInfo['appId'];

		// Try authenticating the user with the specified platform
		$externalFrom = Users_ExternalFrom::authenticate($platform, $appId);
		if (!$externalFrom) {
			// no authentication happened
			return $userWasLoggedIn ? $user : false;
		}
		if (!$userWasLoggedIn) {
			if ($u = self::loggedInUser()) {
				// user must have been logged in during authentication
				// handler, e.g. through an intent from another session.
				$user = $u;
				$userWasLoggedIn = true;
				$retrieved = true;
			}
		}
		if ($appId and $appIdForAuth !== $appId) {
			// Add this appId into the extras, to be saved in row and info for session
			$appIds = $externalFrom->getExtra('appIds', array());
			if (!in_array($appId, $appIds)) {
				$appIds[] = $appId;
				$externalFrom->setExtra('appIds', $appIds);
			}
		}
		$xid = $externalFrom->xid;
		$authenticated = true;
		$platformApp = $platform . '_' . $appIdForAuth;
		if ($retrieved) {
			$user_xid = $user->getXid($platformApp);
			if (!$user_xid) {
				// this is a logged-in user who was never authenticated with this platform.
				// First, let's find any other user who has authenticated with the
				// authenticated xid, and clear their xid
				$authenticated = 'connected';
				$ui = Users::identify($platformApp, $xid);
				if ($ui and $ui->userId and $ui->userId != $user->id) {
					// SECURITY: this platform account is already linked to a different
					// user. Refuse to move it silently; a genuine move must be an
					// explicit, separately-authorized disconnect + reconnect.
					throw new Users_Exception_AlreadyLinked(array(
						'platform' => $platform, 'xid' => $xid
					));
				}
				if ($ui) {
					$u = $ui->userId == $user->id ? $user : new Users_User();
					$u->id = $ui->userId;
					if ($u->retrieve()) {
						$u->clearXid($platformApp);
						$u->save();
					};

					$ui->remove();
				}

				// clear users_external_from for xid and for userId, because than we will add row for current user with current xid
				$userExternalFroms = Users_ExternalFrom::select()
				->where(array(
					"platform" => $platform,
					"appId" => $appIdForAuth,
					"xid" => $xid
				))->orWhere(array(
					"platform" => $platform,
					"appId" => $appIdForAuth,
					"userId" => $user->id
				))->fetchDbRows();
				foreach ($userExternalFroms as $userExternalFrom) {
					if ($userExternalFrom->xid === $xid
					and $userExternalFrom->userId
					and $userExternalFrom->userId != $user->id) {
						// same guard, in case the quick-lookup row was out of sync.
						// A null/empty userId is an orphaned row, NOT a link to another
						// user -- mirrors the $ui->userId null-check on the guard above.
						throw new Users_Exception_AlreadyLinked(array(
							'platform' => $platform, 'xid' => $xid
						));
					}
					$userExternalFrom->remove();
					if (!$userExternalFrom->userId) {
						continue; // orphaned row: no other user to clear
					}
					$otherUser = Users_User::fetch($userExternalFrom->userId);
					if ($otherUser) {
						$otherUser->clearXid($platformApp);
						$otherUser->save();
					}
				}

				// clear users_external_to for xid and for userId, because than we will add row for current user with current xid
				Users_ExternalTo::delete()
				->where(array(
					"platform" => $platform,
					"appId" => $appIdForAuth,
					"xid" => $xid
				))->orWhere(array(
					"platform" => $platform,
					"appId" => $appIdForAuth,
					"userId" => $user->id
				))->execute();

				// also clear the quick lookup table for this xid
				list($hashed, $ui_type) = self::hashing($xid, $platformApp);
				Users_Identify::update()
				->set(array(
					'state' => 'unlinked',
					'updatedTime' => new Db_Expression('CURRENT_TIMESTAMP')
				))->where(array(
					'identifier' => "$ui_type:$hashed"
				))->limit(1)
				->execute();

				// Now, let's associate the current user's account with this platform xid.
				$user->setXid($platformApp, $xid);
				$user->save();

				// Save the identifier in the quick lookup table
				$ui = new Users_Identify();
				$ui->identifier = "$ui_type:$hashed";
				$ui->state = 'verified';
				$ui->userId = $user->id;
				$ui->save(true);
			} else if ($user_xid !== $xid and $dontUpdateXid) {
				// The logged-in user was authenticated with the platform already,
				// and associated with a different platform xid.
				// Most likely, a completely different person has logged into the platform
				// at this computer. So rather than changing the associated plaform xid
				// for the logged-in user, simply log out and essentially run this function
				// from the beginning again.
				Users::logout();
				$userWasLoggedIn = false;
				$user = new Users_User();
				$retrieved = false;
			}
		}
		if (!$retrieved) {
			$ui = Users::identify($platformApp, $xid, null);
			if ($ui) {
				// we found a user corresponding to this xid
				Users::$cache['user'] = $user = new Users_User();
				$user->id = $ui->userId;
				$exists = $user->retrieve();
				if (!$exists) {
					throw new Q_Exception("Users_Identify for $platform xid $xid exists but not user with id {$ui->userId}");
				}
				$retrieved = true;
				$platformApp = $platform . '_' . $appIdForAuth;
				$user->setXid($platformApp, $xid);
				if ($ui->state === 'future') {
					$authenticated = 'adopted';
					$user->signedUpWith = $platformApp; // should have been "none" before this
					/**
					 * @event Users/adoptFutureUser {before}
					 * @param {Users_User} user
					 * @param {string} during
					 * @return {Users_User}
					 */
					$ret = Q::event('Users/adoptFutureUser', @compact('user', 'during'), 'before');
					if ($ret) {
						$user = $ret;
					}
					$imported = $externalFrom->import($import);
					self::applyPreferredLanguage($user, $imported);

					$user->save();

					$ui->state = 'verified';
					$ui->save();
					/**
					 * @event Users/adoptFutureUser {after}
					 * @param {Users_User} user
					 * @param {array} links
					 * @param {string} during
					 * @return {Users_User}
					 */
					Q::event('Users/adoptFutureUser', @compact('user', 'links', 'during'), 'after');
				} else {
					// If we are here, that simply means that we already verified the
					// $xid => $userId mapping for some existing user who signed up
					// and has been using the system. So there is nothing more to do besides
					// setting this user as the logged-in user below.
				}
			} else {
				// user is logged out and no user corresponding to $xid yet

				$authenticated = 'registered';
				
				$imported = $externalFrom->import($import);

				if (!empty($imported['email'])) {
					$ui = Users::identify('email', $imported['email'], 'verified');
					if ($ui) {
						// existing user identified from verified email address
						// load it into $user
						$user = new Users_User();
						$user->id = $ui->userId;
						$user->retrieve(null, null, true)
						->caching()
						->resume();
					}
				}

				self::applyPreferredLanguage($user, $imported);

				$platformApp = $platform . '_' . $appIdForAuth;
				$user->setXid($platformApp, $xid);
				/**
				 * @event Users/insertUser {before}
				 * @param {Users_User} user
				 * @param {string} during
				 * @return {Users_User}
				 */
				$ret = Q::event('Users/insertUser', @compact('user', 'during'), 'before');
				if (isset($ret)) {
					$user = $ret;
				}

				// Register a new user basically and give them an empty username for now
				$user->username = "";
				$user->icon = '{{Users}}/img/icons/default';
				$user->signedUpWith = $platform;

				$user->save();

				// Save the identifier in the quick lookup table
				$platformApp = $platform . '_' . $appIdForAuth;
				list($hashed, $ui_type) = self::hashing($xid, $platformApp);
				$ui = new Users_Identify();
				$ui->identifier = "$ui_type:$hashed";
				$ui->state = 'verified';
				$ui->userId = $user->id;
				$ui->save(true);

				// Download and save platform icon for the user
				$sizes = array_keys(Q_Image::getSizes('Users/icon'));
				$icon = $externalFrom->icon($sizes, '.png');
				if (!Q_Config::get('Users', 'register', 'icon', 'leaveDefault', false)) {
					self::importIcon($user, $icon);
					$user->save();
				}
		 	}
		}
		$externalFrom->userId = $user->id;
		Users::$cache['platformUserData'] = null; // in case some other user is saved later
		Users::$cache['authenticated'] = $authenticated;
		if ($authenticated === 'connected') {
			try {
				self::notifyConnected($user, $platformApp, $externalFrom);
			} catch (\Throwable $e) {
				Q::log("Users::notifyConnected failed: " . $e->getMessage());
			}
		}
		Users::$cache['user'] = $user;
		Users::$cache['externalFrom'] = $externalFrom;

		if (!$user->displayName(array('fallback' => ''))) {
			// import some fields automatically from the platform
			$imported = $externalFrom->import($import);
			self::applyPreferredLanguage($user, $imported);
			// make sure the user will be saved to db and trigger hooks
			$user->updatedTime = new Db_Expression('CURRENT_TIMESTAMP');
			$user->set('processPlatformUserData', true);
		}
		if (!Users::isCustomIcon($user->icon, false)) {
			// If the user has no custom icon, set it to the platform icon
			$sizes = array_keys(Q_Image::getSizes('Users/icon'));
			$icon = $externalFrom->icon($sizes, '.png');
			self::importIcon($user, $icon);
			// make sure the user will be saved to db and trigger hooks
			$user->updatedTime = new Db_Expression('CURRENT_TIMESTAMP');
			$user->set('processPlatformUserData', true);
		}

		if (!empty($imported['email']) and empty($user->emailAddress)) {
			$emailAddress = $imported['email'];
			// We automatically set their email as verified, without a confirmation message,
			// because we trust the authentication platform.
			$user->setEmailAddress($emailAddress, true, $email);
			// But might send a welcome email to the users who just authenticated
			$emailSubject = Q_Config::get('Users', 'transactional', 'authenticated', 'subject', false);
			$emailView = Q_Config::get('Users', 'transactional', 'authenticated', 'body', false);
			if ($emailSubject !== false and $emailView) {
				$email->sendMessage($emailAddress, $emailSubject, $emailView);
			}
		}
		$cookiesToClearOnLogout = $externalFrom->get('cookiesToClearOnLogout', null);
		if (!$userWasLoggedIn) {
			self::setLoggedInUser($user, @compact('cookiesToClearOnLogout'));
		} else {
			$user->save(); // in case something changed, it will save the user 
		}

		if ($intent = $externalFrom->get('intent')) {
			$results = array_merge(
				$externalFrom->get('results', array()),
				array('loggedInUserId' => $user->id)
			);
			$intent->complete($results);
		}

		if ($retrieved) {
			/**
			 * @event Users/updateUser {after}
			 * @param {Users_User} user
			 * @param {Users_ExternalFrom} externalFrom
			 * @param {string} during
			 */
			Q::event('Users/updateUser', @compact('user', 'externalFrom', 'during'), 'after');
		} else {
			/**
			 * @event Users/insertUser {after}
			 * @param {Users_User} 'user'
			 * @param {Users_ExternalFrom} externalFrom
			 * @param {string} during
			 */
			Q::event('Users/insertUser', @compact('user', 'externalFrom', 'during'), 'after');
		}

		$savedEF = $externalFrom;

		// Now make sure our master session contains the
		// session info for the platform app.
		$accessToken = $externalFrom->accessToken;
		$sessionExpires = $externalFrom->expires;
		$extra = isset($externalFrom->extra) ? $externalFrom->extra : null;
		$changed = false;
		if (isset($_SESSION['Users']['externalFroms'][$platformApp])) {
			// Platform app user exists. Do we need to update it? (Probably not!)
			$pk = $_SESSION['Users']['externalFroms'][$platformApp];
			unset($pk['@extra']);
			$ef = new Users_ExternalFrom($pk);

			if (isset($ef->platform) and isset($ef->appId) and isset($ef->xid)
			and !$ef->retrieve()) {
				Q::event('Users/insertExternalFrom', @compact('user', 'during'), 'before');
				$ef->userId = $externalFrom->userId;
				$ef->save();
				$savedEF = $ef;
				Q::event('Users/authenticate/insertExternalFrom', @compact('user'), 'after');
			}

			if ((!isset($ef->accessToken) and isset($accessToken))
			or (!isset($ef->expires) and isset($sessionExpires)) 
			or (!isset($ef->extra) and isset($extra)) 
			or (!isset($sessionExpires) or $ef->expires != $sessionExpires)
			or ($ef->accessToken != $accessToken)
			or ($ef->accessToken != $extra)) {
				/**
				 * @event Users/authenticate/updateExternalFrom {before}
				 * @param {Users_User} user
				 */
				Q::event('Users/authenticate/updateExternalFrom', @compact('user', 'externalFrom'), 'before');
				$ef->accessToken = $accessToken;
				$ef->expires = $sessionExpires;
				$ef->extra = $extra;
				$changed = $ef->save(); // update accessToken in externalFrom
				$savedEF = $ef;
				/**
				 * @event Users/authenticate/updateExternalFrom {after}
				 * @param {Users_User} user
				 */
				Q::event('Users/authenticate/updateExternalFrom', @compact('user', 'externalFrom'), 'after');
			}
		} else {
			// We have to put the session info in
			if ($externalFrom->retrieve(null, true)) {
				// App user exists in database. Do we need to update it?
				if ((!isset($externalFrom->accessToken) and isset($accessToken))
				or (!isset($externalFrom->expires) and isset($sessionExpires)) 
				or (!isset($externalFrom->extra) and isset($extra)) 
				or ($externalFrom->accessToken != $accessToken)
				or ($externalFrom->expires != $sessionExpires)
				or ($externalFrom->extra != $extra)) {
					/**
					 * @event Users/authenticate/updateExternalFrom {before}
					 * @param {Users_User} user
					 */
					Q::event('Users/authenticate/updateExternalFrom', @compact('user', 'externalFrom'), 'before');
					$externalFrom->accessToken = $accessToken;
					$externalFrom->expires = $sessionExpires;
					$externalFrom->extra = $extra;
					$changed = $externalFrom->save(); // update accessToken in externalFrom
					/**
					 * @event Users/authenticate/updateExternalFrom {after}
					 * @param {Users_User} user
					 */
					Q::event('Users/authenticate/updateExternalFrom', @compact('user', 'externalFrom'), 'after');
				}
			} else {
				/**
				 * @event Users/insertExternalFrom {before}
				 * @param {Users_User} user
				 * @param {string} 'during'
				 */
				Q::event('Users/insertExternalFrom', @compact('user', 'during'), 'before');
				// The following may update an existing externalFrom row
				// in the rare event that someone tries to tie the same
				// platform account to two different accounts.
				// A platform app user can only be tied to one native user, so the
				// old connection will be dropped, and the new connection saved.
				$changed = $externalFrom->save(true);
				/**
				 * @event Users/authenticate/insertExternalFrom {after}
				 * @param {Users_User} user
				 */
				Q::event('Users/authenticate/insertExternalFrom', @compact('user'), 'after');

				if (!isset($authenticated)){
					$authenticated = 'authorized';
				}
			}
		}

		if ($changed and $appIdForAuth !== $appId) {
			// also save a specific Users_ExternalFrom row,
			// indicating that the user has authenticated with this appId on this platform
			$specificEF = new Users_ExternalFrom($savedEF->fields);
			$specificEF->appId = $appId;
			$specificEF->save(true);
		}

		$infoForSession = $externalFrom->calculatePKValue(true);
		$infoForSession['@extra'] = $externalFrom->getAllExtras();
		$_SESSION['Users']['externalFroms'][$platformApp] = $infoForSession;

		Users::$cache['authenticated'] = $authenticated;

		/**
		 * @event Users/authenticate {after}
		 * @param {string} platform
		 * @param {string} appId
		 */
		Q::event('Users/authenticate', @compact('platform', 'appId'), 'after');

		// At this point, $user is set.
		return $user;
	}

	/**
	 * Logs a user in using a login identifier and a pasword
	 * @method login
	 * @static
	 * @param {string} $identifier Could be an email address, a mobile number, or a user id.
	 * @param {string} $passphrase The passphrase to hash, etc.
	 * @param {boolean} $isHashed Whether the first passphrase hash iteration occurred, e.g. on the client
	 * @return {Users_User}
	 * @throws {Q_Exception_RequiredField} If 'identifier' field is not defined
	 * @throws {Q_Exception_WrongValue} If identifier is not e-mail or modile
	 * @throws {Users_Exception_NoSuchUser} If user does not exists
	 * @throws {Users_Exception_WrongPassphrase} If passphrase is wrong
	 */
	static function login(
		$identifier,
		$passphrase,
		$isHashed)
	{
		$return = null;
		/**
		 * @event Users/login {before}
		 * @param {string} identifier
		 * @param {string} passphrase
		 * @return {Users_User}
		 */
		$return = Q::event('Users/login', @compact('identifier', 'passphrase'), 'before');
		if (isset($return)) {
			return $return;
		}

		if (!isset($identifier)) {
			throw new Q_Exception_RequiredField(array('field' => 'identifier'), 'identifier');
		}

		Q_Session::start();
		$sessionId = Q_Session::id();

		if (Q_Valid::email($identifier, $emailAddress)) {
			$user = Users::userFromContactInfo('email', $emailAddress);
		} else if (Q_Valid::phone($identifier, $mobileNumber)) {
			$user = Users::userFromContactInfo('mobile', $mobileNumber);
		} else {
			throw new Q_Exception_WrongValue(array(
				'field' => 'identifier',
				'range' => 'email address or mobile number'
			), array('identifier', 'emailAddress', 'mobileNumber'));
		}
		if (!$user) {
			throw new Users_Exception_NoSuchUser(@compact('identifier'));
		}

		// First, see if we've already logged in somehow
		if ($logged_in_user = self::loggedInUser()) {
			// Get logged in user from session
			if ($logged_in_user->id === $user->id) {
				return $logged_in_user;
			}
		}

		// User exists in database. Now check the passphrase.
		if (!$user->verifyPassphrase($user->passphraseHash, $passphrase, $isHashed)) {
			throw new Users_Exception_WrongPassphrase(@compact('identifier'), 'passphrase');
		}

		// Now save this user in the session as the logged-in user
		self::setLoggedInUser($user);

		/**
		 * @event Users/login {after}
		 * @param {string} identifier
		 * @param {string} passphrase
		 * @param {Users_User} 'user'
		 */
		Q::event('Users/login', @compact(
			'identifier', 'passphrase', 'user'
		), 'after');

		return $user;
	}

	/**
	 * Logs a user out
	 * @method logout
	 * @static
	 */
	static function logout()
	{
		// Access the session, if we haven't already.
		$user = self::loggedInUser();
		$sessionId = Q_Session::id();

		/**
		 * One last chance to do something.
		 * Hooks shouldn't be able to cancel the logout, though.
		 * @event Users/logout {before}
		 * @param {Users_User} user
		 */
		Q::event('Users/logout', @compact('user'), 'before');

		$deviceId = null;
		if ($session = Q_Session::row()) {
			$deviceId = isset($session->deviceId) ? $session->deviceId : null;
		}
		
		if ($user) {
			Q_Utils::sendToNode(array(
				"Q/method" => "Users/logout",
				"sessionId" => $sessionId,
				"userId" => $user->id,
				"deviceId" => $deviceId
			));

			// forget the device for this user/session
			Users_Device::delete()->where(array(
				'userId' => $user->id,
				'sessionId' => $sessionId
			))->execute();
		}

		if (!empty($_SESSION['Users']['cookiesToClearOnLogout'])) {
			foreach ($_SESSION['Users']['cookiesToClearOnLogout'] as $parts) {
				Q_Response::clearCookie($parts[0], $parts[1]);
			}
		}

		// Destroy the current session, which clears the $_SESSION and all notices, etc.
		Q_Session::destroy();
		
		/**
		 * After the logout has taken place
		 * @event Users/logout {after}
		 * @param {Users_User} user
		 */
		Q::event('Users/logout', @compact('user'), 'after');
	}

	/**
	 * Get the logged-in user's information
	 * @method loggedInUser
	 * @static
	 * @param {boolean} [$throwIfNotLoggedIn=false]
	 *   Whether to throw a Users_Exception_NotLoggedIn if no user is logged in.
	 * @param {boolean} [$startSession=true]
	 *   Whether to start a PHP session if one doesn't already exist.
	 *   But this only happens if Q_Dispatcher::$startedResponse is false.
	 * @return {Users_User|null}
	 * @throws {Users_Exception_NotLoggedIn} If user is not logged in and
	 *   $throwIfNotLoggedIn is true
	 */
	static function loggedInUser(
		$throwIfNotLoggedIn = false,
		$startSession = true
	) {
		if ($startSession === false and !Q_Session::id()) {
			return null;
		}
		try {
			Q_Session::start(false, null, 'authenticated');
		} catch (Exception $e) {
			if (Q_Dispatcher::$startedResponse and !Q_Request::isInternal() ) {
				// can't start a session in the middle of a response, just return null
				return null;
			}
		}

		$nonce = Q_Session::$nonceWasSet || Q_Valid::nonce($throwIfNotLoggedIn, false);

		if (!$nonce or !isset($_SESSION['Users']['loggedInUser']['id'])) {
			if ($throwIfNotLoggedIn) {
				throw new Users_Exception_NotLoggedIn();
			}
			return null;
		}
		$id = $_SESSION['Users']['loggedInUser']['id'];
		$user = Users_User::fetch($id);
		if (!$user && $throwIfNotLoggedIn) {
			throw new Users_Exception_NotLoggedIn();
		}

		return $user;
	}

	/**
	 * Get the logged-in userId, or "" if no one is logged in
	 * @method loggedInUserId
	 * @static
	 * @param {boolean} [$startSession=true]
	 *   Whether to start a PHP session if one doesn't already exist.
	 *   But this only happens if Q_Dispatcher::$startedResponse is false.
	 * @return {string}
	 */
	static function loggedInUserId(
		$startSession = true
	) {
		$user = self::loggedInUser(false, $startSession);
		return $user ? $user->id : '';
	}

	/**
	 * Use with caution! This bypasses the usual methods of authentication.
	 * This functionality should not be exposed externally.
	 * @method setLoggedInUser
	 * @static
	 * @param {Users_User|string} $user The user object or user id
	 * @param {array} [$options] Some options for the method
	 * @param {string} [$options.notice=Q_Config::expect('Users','login','notice')]
	 *  A notice to show to the newly logged-in user that they have been
	 *  logged in. This notice only appears if another user was logged in
	 *  before this method was called, to draw their attention to the sudden
	 *  switch. To turn off this notice, pass null here.
	 * @param {boolean} [$options.keepSessionId=false]
	 *  Set to true to skip regenerating the session id, perhaps because you just
	 *  generated your own session id and you are sure that 
	 *  there cannot be any session fixation attacks.
	 * @param {array} [$options.cookiesToClearOnLogout=array()]
	 *  Array of cookie names or [$cookieName, $path] to clear on logout, stored in the session.
	 * @return {boolean} Whether logged in user id was changed.
	 */
	static function setLoggedInUser($user = null, $options = array())
	{
		if ($user && is_string($user)) {
			$user = Users_User::fetch($user, true);
		}
		$loggedInUserId = Q::ifset($_SESSION, 'Users', 'loggedInUser', 'id', null);
		if (Q::ifset($user, "id", null) === $loggedInUserId) {
			// This user is already the logged-in user. Do nothing.
			return false;
		}
		
		/**
		 * @event Users/setLoggedInUser {before}
		 * @param {Users_User} user
		 * @param {string} loggedInUserId
		 */
		Q::event('Users/setLoggedInUser', @compact('user', 'loggedInUserId'), 'before');
		
		if ($loggedInUserId) {
			// Always log out existing user, so their session data isn't carried over.
			// This also removes the devices for this session, stopping notifications.
			Users::logout();
		} else {
			// Otherwise the session data of the logged-out user is merged
			// into the logged-in user's session, so it can be used!
		}
		if (!$user) {
			// nothing more to do, this is essentially a call to log out
			return;
		}

		// Change the session id to prevent session fixation attacks
		if (empty($options['keepSessionId'])) {
			$duration = null;
			$session = new Users_Session();
			$session->id = Q_Session::id();
			if ($session->id and $session->retrieve()) {
				$duration = $session->duration;
			}
			$internalSessionIdPrefix = Q_Config::get(
				'Q', 'session', 'id', 'prefixes', 'internal', 'sessionId_internal_'
			);
			if (!Q::startsWith($session->id, $internalSessionIdPrefix)) {
				$sessionId = Q_Session::regenerateId(true, $duration, 'authenticated');	
			}
		}

		Q_Session::setNonce();

		// The above might have started a new session, and if that session
		// was deterministic, then it might have a loggedInUser after all, so
		// do this check one more time before saving the session
		$loggedInUserId = Q::ifset($_SESSION, 'Users', 'loggedInUser', 'id', null);
		if (Q::ifset($user, "id", null) === $loggedInUserId) {
			// This user is already the logged-in user. Do nothing.
			return false;
		}

		// Store the new information in the session (to be saved at request shutdown)
		$snf = Q_Config::get('Q', 'session', 'nonceField', 'nonce');
		$_SESSION['Users']['loggedInUser']['id'] = $user->id;
		
		$user->sessionCount = isset($user->sessionCount)
			? $user->sessionCount + 1
			: 1;

		/**
		 * @event Users/setLoggedInUser/updateSessionId {before}
		 * @param {Users_User} user
		 */
		Q::event('Users/setLoggedInUser/updateSessionId', @compact('user'), 'before');
		
		$sessionId = Q_Session::id();
		$user->sessionId = $sessionId;
		$user->save(); // update sessionId in user

		// update the language for this session
		Q_Text::setLanguage($user->preferredLanguage);
		
		/**
		 * @event Users/setLoggedInUser/updateSessionId {after}
		 * @param {Users_User} user
		 */
		Q::event('Users/setLoggedInUser/updateSessionId', @compact('user'), 'after');
		
		$votes = Users_Vote::select()
			->where(array(
				'userId' => $user->id,
				'forType' => 'Users/hinted'
			))->fetchDbRows(null, null, 'forId');
		
		// Cache already shown hints in the session.
		// The consistency of this mechanism across sessions is not perfect, i.e.
		// the same hint may repeat in multiple concurrent sessions, but it's ok.
		$_SESSION['Users']['hinted'] = array_keys($votes);

		if (!empty($options['cookiesToClearOnLogout'])) {
			foreach ($options['cookiesToClearOnLogout'] as $item) {
				$_SESSION['Users']['cookiesToClearOnLogout'][] = is_array($item) ? $item : array($item, null);
			}
		}
		
		if ($loggedInUserId) {
			// Set a notice for the user, to alert the user that the account has changed
			$template = Q_Config::expect('Users', 'login', 'notice');
			$displayName = $user->displayName();
			$html = Q_Handlebars::renderSource($template, @compact(
				'user', 'displayName'
			));
			Q_Response::setNotice('Users::setLoggedInUser', $html, array(
				'timeout' => Q_Config::get('Users', 'notices', 'timeout', 5)
			));
		}

		$clientId = Q_Request::special('clientId');
		if ($clientId) {
			Q_Utils::sendToNode(array(
				"Q/method" => "Users/setLoggedInUser",
				"sessionId" => $sessionId,
				"userId" => $user->id,
				"clientId" => $clientId
			));
		}

		/**
		 * @event Users/setLoggedInUser {after}
		 * @param {Users_User} user
		 */
		Q::event('Users/setLoggedInUser', @compact('user'), 'after');
		self::$loggedOut = false;
		
		return true;
	}

	/**
	 * Registers a user in the system.
	 * @method register
	 * @static
	 * @param {string} $username The name of the user
	 * @param {string|array} $identifier Can be an email address or mobile number. Or it could be an array of $type => $info
	 * @param {string} [$identifier.identifier] an email address or phone number
	 * @param {array} [$identifier.device] an array with keys
	 *   "deviceId", "platform", "appId", "version", "formFactor"
	 *   to store in the Users_Device table for sending notifications
	 * @param {array} [$identifier.app] an array with "platform" key, and optional "appId"
	 * @param {array|string|true} [$icon=array()] By default, the user icon would be "default".
	 *  But you can pass here an array of basename => filename or basename => url pairs, or a gravatar url to
	 *  download the various sizes from gravatar. 
	 *  You can pass a closure or a string here, referring to a function to call for the icon, such as "b" or "A::b" or an anonymous function () { }
	 *  If $identifier['app']['platform'] is specified, and $icon array is empty, then
	 *  an attempt will be made to download the icon from the user's account on the platform.
	 *  Finally, you can pass true to generate an icon instead of using the default icon.
	 * @param {array} [$options=array()] An array of options that could include:
	 * @param {string} [$options.activation] The key under "Users"/"transactional" config to use for sending an activation message.
	 *   Set to false to skip sending the activation message and automatically set the email or phone number as confirmed.
	 * @param {string} [$options.skipIdentifier=false] Whether skip empty identifier
	 * @param {boolean} [$options.leaveDefaultIcon=null] Set to true or false, to override what's in the config
	 * @param {string} [$options.passphraseHash] Set a custom passphrase hash, such as with hash_pbkdf2, but be careful where it comes from, as it could let someone impersonate this user
	 * @param {string} [$options.salt] Set a custom passphrase salt, such as from other platforms, but be careful where it comes from, as it could let someone impersonate this user
	 * @param {string} [$options.idPrefix] Set a prefix for the user ID, such as "bot-"
	 * @return {Users_User}
	 * @throws {Q_Exception_WrongType} If identifier is not e-mail or modile
	 * @throws {Q_Exception} If user was already verified for someone else
	 * @throws {Users_Exception_AlreadyVerified} If user was already verified
	 * @throws {Users_Exception_UsernameExists} If username exists
	 */
	static function register(
		$username, 
		$identifier, 
		$icon = array(), 
		$options = array())
	{
		/**
		 * @event Users/register {before}
		 * @param {string} username
		 * @param {string|array} identifier
		 * @param {string} icon
		 * @param {string} platform
		 * @return {Users_User}
		 */
		$return = Q::event('Users/register', @compact('username', 'identifier', 'icon', 'platform', 'options'), 'before');
		if (isset($return)) {
			return $return;
		}

		Users_User::begin()->execute();

		$during = 'register';
		$platform = null;
		$appId = null;

		if (is_array($identifier)) {
			reset($identifier);
			switch (key($identifier)) {
				case 'app':
					$app = $identifier['app'];
					$fields = array('platform');
					Q_Valid::requireFields($fields, $app, true);
					$platform = $app['platform'];
					$appId = Q::ifset($app, 'appId', null);
					break;
				case 'device':
					$device = $identifier['device'];
					$fields = array('deviceId', 'platform', 'appId', 'version', 'formFactor');
					Q_Valid::requireFields($fields, $device, true);
					$identifier = Q::ifset($identifier, 'identifier', null);
					if (empty($device['platform'])) {
						throw new Q_Exception_RequiredField(array('field' => 'identifier.device.platform'));
					}
					$signedUpWith = $device['platform'];
					break;
				default:
					throw new Q_Exception_WrongType(array(
						'field' => 'identifier', 
						'type' => 'an array with entry named "device"'
					));
			}
		} else if (!$identifier && !Q::ifset($options, 'skipIdentifier', false)) {
			throw new Q_Exception_RequiredField(array('field' => 'identifier'));
		}
		$ui_identifier = null;
		if ($identifier) {
			if (Q_Valid::email($identifier, $emailAddress)) {
				$ui_identifier = $emailAddress;
				$key = 'email address';
				$signedUpWith = 'email';
			} else if (Q_Valid::phone($identifier, $mobileNumber)) {
				$ui_identifier = $mobileNumber;
				$key = 'mobile number';
				$signedUpWith = 'mobile';
			} else {
				throw new Q_Exception_WrongType(array(
					'field' => 'identifier',
					'type' => 'email address or mobile number'
				), array('emailAddress', 'mobileNumber'));
			}
		}

		$user = false;
		$inserting = true;
		if ($platform) {
			$platforms = Q_Config::get('Users', 'apps', 'platforms', array());
			if (!in_array($platform, $platforms)) {
				throw new Q_Exception_WrongValue(array(
					'field' => 'platform',
					'fieldpath' => 'One of the platforms named in Users/apps/platforms config'
				));
			}
			try {
				// authenticate (and possibly adopt) an existing platform user
				// or insert a new user during this authentication
				$user = Users::authenticate($platform, $appId, $authenticated, null);
			} catch (Exception $e) {

			}
			if ($user) {
				$inserting = false;
			}
			if ($user and $authenticated === 'adopted') {
				/**
				 * @event Users/adoptFutureUser {before}
				 * @param {Users_User} user
				 * @param {string} during
				 * @return {Users_User}
				 */
				$ret = Q::event('Users/adoptFutureUser', @compact('user', 'during'), 'before');
				if ($ret) {
					$user = $ret;
				}
			}
		}
		if (!$user) {
			$user = new Users_User(); // the user we will save in the database
		}
		if ($inserting and $ui_identifier) {
			// We will be inserting a new user into the database, so check if
			// this identifier was already verified for someone else.
			$ui = Users::identify($signedUpWith, $ui_identifier);
			if ($ui) {
				throw new Users_Exception_AlreadyVerified(@compact('key'), array(
					'emailAddress', 'mobileNumber', 'identifier'
				));
			}
		}
		$leaveDefaultIcon = Q::ifset(
			$options, 'leaveDefaultIcon', 
			Q_Config::get('Users', 'register', 'icon', 'leaveDefault', false)
		);
		$user->set('leaveDefaultIcon', $leaveDefaultIcon);
		if (is_array($icon)) {
			$user->set('skipIconSearch', $icon);
		} else if ((is_string($icon) or is_object($icon))
		and is_callable($icon)) {
			$icon = call_user_func_array($icon, func_get_args());
			$user->set('skipIconSearch', $icon);
		} else {
			$usersRegisterIcon = Q::ifset($_SESSION, 'Users', 'register', 'icon', null);
			if ($usersRegisterIcon) {
				$icon = $usersRegisterIcon;
				unset($_SESSION['Users']['register']['icon']);
				$user->set('skipIconSearch', $icon);
			}
		}

		$languages = Q_Request::languages();
		if ($firstLanguage = reset($languages)) {
			$language = reset($firstLanguage);
			$list = array_keys(Q_Config::expect('Q', 'web', 'languages'));
			if (in_array(reset($firstLanguage), $list)) {
				$user->preferredLanguage = $language;
			}
		}

		Users::$cache['user'] = $user;

		if ($username) {
			if ( ! preg_match('/^[A-Za-z0-9\-_]+$/', $username)) {
				throw new Q_Exception_WrongType(array(
					'field' => 'username',
					'type' => 'valid username'
				), array('username'));
			}
		}
		
		// Insert a new user into the database, or simply modify an existing (adopted) user
		$idPrefix = Q::ifset($options, 'idPrefix', '');
		$user->id = $idPrefix . Users_User::db()->uniqueId(Users_User::table(), 'id', null, array(
			'filter' => array('Users_User', 'idFilter')
		));
		$user->username = $username;
		if (!isset($user->signedUpWith) or $user->signedUpWith == 'none') {
			$user->signedUpWith = $signedUpWith;
		}
		$user->icon = is_string($icon) ? $icon : '{{Users}}/img/icons/default';
		$user->passphraseHash = Q::ifset($options, 'passphraseHash', '');
		$user->salt = Q::ifset($options, 'salt', null);
		$url_parts = parse_url(Q_Request::baseUrl());
		if (isset($url_parts['host'])) {
			// By default, the user's url would be this:
			$user->url = "https://".$user->id.'.'.$url_parts['host'];
		}
		/**
		 * @event Users/insertUser {before}
		 * @param {string} during
		 * @param {Users_User} user
		 */
		Q::event('Users/insertUser', @compact('user', 'during'), 'before');

		// Save the user with the id!
		// NOTE: This will trigger Users/User/afterSaveExecute handlers
		$user->save();

		// Now that the user is saved and hooks have run,
		// we can add email address and mobile number, and displayName should be ready.

		// The following code could throw exceptions
		if (empty($user->emailAddress) and empty($user->mobileNumber)
		and ($signedUpWith === 'email' or $signedUpWith === 'mobile')) {
			// Add an email address or mobile number to the user, that they'll have to verify
			$activation = Q::ifset($options, 'activation', 'activation');
			if ($activation) {
				if ($signedUpWith === 'email') {
					$subject = Q_Config::get('Users', 'transactional', $activation, "subject", null);
					$body = Q_Config::get('Users', 'transactional', $activation, "body", null);
					$user->addEmail($identifier, $subject, $body, array(), $options);
				} else if ($signedUpWith === 'mobile') {
					$p = $options;
					if ($delay = Q_Config::get('Users', 'register', 'delaySms', 0)) {
						$p['delay'] = $delay;
					}
					$sms = Q_Config::get('Users', 'transactional', $activation, "mobile", 
						Q_Config::get('Users', 'transactional', 'charge', 'sms', null)
					);
					$user->addMobile($mobileNumber, $sms, array(), $p);
				}
			} else {
				if ($signedUpWith === 'email') {
					$user->setEmailAddress($identifier, true);
				} else if ($signedUpWith === 'mobile') {
					$user->setMobileNumber($identifier, true);
				}
			}
		}
		if (!empty($device)) {
			$device['userId'] = $user->id;
			Users_Device::add($device);
		}

		/**
		 * @event Users/insertUser {after}
		 * @param {string} during
		 * @param {Users_User} user
		 */
		Q::event('Users/insertUser', @compact('user', 'during'), 'after');

		$directory = null;
		$sizes = array_keys(Q_Image::getSizes('Users/icon'));
		if (empty($icon)) {
			if ($externalFrom = Users_ExternalFrom::authenticate($platform, $appId)) {
				$icon = $externalFrom->icon($sizes, '.png');
			}
		} else {
			// Import the user's icon and save it
			if (is_string($icon)) {
				if (Q_Valid::url($icon)) {
					// download it from a URL, try to append gravatar-like querystrings for size hints
					$iconString = $icon;
					$icon = array();
					foreach ($sizes as $size) {
						$icon["$size.png"] = Q_Uri::fixUrl("$iconString?s=$size");
					}
				} else if (file_exists($icon)) {
					$iconString = $icon;
					$icon = array();
					foreach ($sizes as $size) {
						$icon["$size.png"] = $iconString;
					}
				}
			} else if ($icon === true) {				
				// locally generated icons
				$identifier = $identifier ? $identifier : microtime();
				$hash = md5(strtolower(trim($identifier)));
				$icon = array();
				foreach ($sizes as $size) {
					$icon["$size.png"] = array('hash' => $hash, 'size' => $size);
				}
				$app = Q::app();
				$directory = APP_FILES_DIR.DS.$app.DS.'uploads'.DS.'Users'
					.DS.Q_Utils::splitId($user->id).DS.'icon'.DS.'generated';
			}
		}
		if (!$leaveDefaultIcon and !Users::isCustomIcon($user->icon)) {
			self::importIcon($user, $icon, $directory);
			$user->save();
		}

		Users_User::commit()->execute();

		/**
		 * @event Users/register {after}
		 * @param {string} username
		 * @param {string|array} identifier
		 * @param {string} icon
		 * @param {Users_User} user
		 * @param {string} platform
		 * @return {Users_User}
		 */
		$return = Q::event('Users/register', @compact(
			'username', 'identifier', 'icon', 'user', 'platform', 'options', 'device'
		), 'after');
		
		return $return ? $return : $user;
	}

	/**
	 * Returns a user in the database that corresponds to the contact info, if any.
	 * @method userFromContactInfo
	 * @static
	 * @param {string} $type can be "email", "mobile", "$platform_$appId",
	 *  or any of the above with optional "_hashed" suffix to indicate
	 *  that the value has already been hashed.
	 * @param {string} $value The value corresponding to the type. If $type is
	 *
	 * * "email" - this is one of the user's email addresses
	 * * "mobile" - this is one of the user's mobile numbers
	 * * "email_hashed" - this is the standard hash of the user's email address
	 * * "mobile_hashed" - this is the standard hash of the user's mobile number
	 * * $platform - this is the user's id on that platform
	 * @return {Users_User|null}
	 */
	static function userFromContactInfo($type, $value)
	{
		$ui = Users::identify($type, $value, null, $normalized);
		if (!$ui) {
			return null;
		}
		$user = new Users_User();
		$user->id = $ui->userId;
		if (!$user->retrieve()) {
			return null;
		}
		$user->set('identify', $ui);
		return $user;
	}
	
	/**
	 * Determines whether the identifier is an email address or mobile number
	 * @method identifierType
	 * @static
	 * @param {string} $identifier The identifier
	 * @param {&string} [$normalized=null] Will be filled with the string representing the normalized
	 *   email address or mobile number
	 * @return {string} The identifier type, either "mobile", "email", or null if neither
	 * @throws {Q_Exception_WrongType} if the identifier is not a valid email or phone number
	 */
	static function identifierType($identifier, &$normalized = null)
	{
		$identifierType = null;
		if (Q_Valid::email($identifier, $normalized)) {
			$identifierType = 'email';
		} else if (Q_Valid::phone($identifier, $normalized)) {
			$identifierType = 'mobile';
		}
		return $identifierType;
	}

	/**
	 * Returns Users_Identifier rows that correspond to the identifier in the database, if any.
	 * @method identify
	 * @static
	 * @param {string|array} $type can be "username", "email", "mobile", or $platform."_".$appId",
	 *  or any of the above with optional "_hashed" suffix to indicate
	 *  that the value has already been hashed.
	 *  It could also be an array of ($type => $value) pairs.
	 *  Then the second parameter should be null.
	 * @param {string} $value The value corresponding to the type. If $type is
	 *
	 * * "username" - this is the user's username, if any
	 * * "email" - this is one of the user's email addresses
	 * * "mobile" - this is one of the user's mobile numbers
	 * * "email_hashed" - this is the standard hash of the user's email address
	 * * "mobile_hashed" - this is the standard hash of the user's mobile number
	 * * $platformApp - a string of the form $platform."_".$appId"
	 *
	 * @param {string} [$state='verified'] The state of the identifier => userId mapping.
	 *  Could also be 'future' to find identifiers attached to a "future user",
	 *  and can also be null (in which case we find mappings in all states)
	 * @return {Users_Identify|null}
	 *  The row corresponding to this type and value, otherwise null
	 */
	static function identify($type, $value, $state = 'verified')
	{
		$type = Q_Utils::normalize($type);
		$identifiers = array();
		$expected_array = is_array($type);
		$types = is_array($type) ? $type : array($type => $value);
		foreach ($types as $type => $value) {
			list($hashed, $ui_type) = self::hashing($value, $type);
			$identifiers[] = "$ui_type:$hashed";
		}
		$uis = Users_Identify::select()->where(array(
			'identifier' => $identifiers,
			'state' => isset($state) ? $state : array('verified', 'future')
		))->limit(1)->fetchDbRows();
		if ($expected_array) {
			return $uis;
		}
		return !empty($uis) ? reset($uis) : null;
	}

	/**
	 * Resolves a URL segment that could be either a chosen username or a
	 * raw userId — for pretty-URL routes (e.g. Media's /:usernameOrId
	 * channel route) that need to accept either without the caller having
	 * to know which one they got. Tries username first (the human-facing
	 * case), falls back to treating it as a literal userId.
	 * @method userIdFromUsernameOrId
	 * @static
	 * @param {string} $segment
	 * @return {string|null} The userId, or null if neither resolves.
	 */
	static function userIdFromUsernameOrId($segment)
	{
		if (empty($segment)) {
			return null;
		}
		$identify = self::identify('username', $segment);
		if ($identify) {
			return $identify->userId;
		}
		$user = Users_User::fetch($segment, false);
		return $user ? $user->id : null;
	}

	/**
	 * Returns a user in the database that will correspond to a new user in the future
	 * once they authenticate or follow an invite.
	 * Inserts a new user if one doesn't already exist.
	 *
	 * @method futureUser
	 * @param {string} $type can be "email", "mobile", 
	 *  a string of the form $platform."_".$appId"
	 *  or any of the above with optional "_hashed" suffix to indicate
	 *  that the value has already been hashed.
	 *  It can also be "none", in which case the type is ignored, no "identify" rows are
	 *  inserted into the database at this time. Later, as the user adds an email address
	 *  or platform xids, they will be inserted.
	 * @param {string} $value The value corresponding to the type. 
	 * NOTE: If the person we are representing here comes and registers the regular way,
	 * and then later adds an email, mobile, or authenticates with a platform,
	 * which happens to match the "future" mapping we inserted in users_identify table, 
	 * then this futureUser will not be converted, since they already registered
	 * a different user. Later on, we may have some sort function to merge users together. 
	 *
	 * @param {&string} [$status=null] The status of the user - 'verified' or 'future'
	 * @param {&boolean} [$inserted=false] Whether a new user was inserted
	 * @return {Users_User}
	 * @throws {Q_Exception_WrongType} If $type is not supported
	 * @throws {Q_Exception_MissingRow} If identity for user exists but user does not exists
	 */
	static function futureUser($type, $value, &$status = null, &$inserted = false)
	{
		$inserted = false;
		if ($type !== 'none') {
			$ui = Users::identify($type, $value, null);
			if ($ui && !empty($ui->userId)) {
				$user = new Users_User();
				$user->id = $ui->userId;
				if ($user->retrieve()) {
					$status = $ui->state;
					return $user;
				} else {
					$userId = $ui->userId;
					throw new Q_Exception_MissingRow(array(
						'table' => 'user',
						'criteria' => 'that id'
					), 'userId');
				}
			}
		}

		// Make a user row to represent a "future" user and give them an empty username
		$user = new Users_User();
		$user->signedUpWith = 'none'; // this marks it as a future user for now
		$user->username = "";
		$user->icon = '{{Users}}/img/icons/future';
		if ($type === 'email') {
			$user->emailAddressPending = $value;
		} else if ($type === 'mobile') {
			$user->mobileNumberPending = $value;
		} else if (substr($type, -7) !== '_hashed') {
			$user->setXid($type, $value, true);
		}
		$during = 'future';
		/**
		 * @event Users/insertUser {before}
		 * @param {string} during
		 * @param {Users_User} 'user'
		 */
		Q::event('Users/insertUser', @compact('user', 'during'), 'before');
		$user->save(); // sets the user's id
		$inserted = true;
		/**
		 * @event Users/insertUser {after}
		 * @param {string} during
		 * @param {Users_User} user
		 */
		Q::event('Users/insertUser', @compact('user', 'during'), 'after');

		if ($type != 'email' and $type != 'mobile') {
			if ($type !== 'none') {
				// Save an identifier => user pair for this future user
				list($hashed, $ui_type) = self::hashing($value, $type);
				$ui = new Users_Identify();
				$ui->identifier = "$ui_type:$hashed";
				$ui->state = 'future';
				if (!$ui->retrieve()) {
					$ui->userId = $user->id;
					$ui->save();
				}
				$status = $ui->state;
			} else {
				$status = 'future';
			}
		} else {
			// Find existing identifier or save a new one
			$ui = new Users_Identify();
			list($hashed, $ui_type) = self::hashing($value, $type);
			$hashed = Q_Utils::hash($value);
			$ui->identifier = "$ui_type:$hashed";
			$ui->state = 'future';
			if (!$ui->retrieve()) {
				$ui->userId = $user->id;
				$ui->save(true);
			}
			$status = $ui->state;
		}
		return $user;
	}

	/**
	 * Imports an icon and sets $user->icon to the new icon's url.
	 * @method importIcon
	 * @static
	 * @param {Users_User|object} $obj An object on which this function will set ->icon field.
	 * @param {array} [$sources=array()] Array of $basename => $filename (of an existing file)
	 *   or $basename => $url to download from, or
	 *   of $basename => arrays("hash"=>..., "size"=>...) for gravatar icons.
	 *   If this object is empty, then the function returns null
	 * @param {string} [$directory=null] Set this unless $obj is a Users_User, in which case it will
	 *   defaults to APP/files/APP/uploads/Users/USERID/icon/imported
	 * @param {string|array} [$cookies=null] The cookies to pass, if downloading from URLs
	 * @return {string|null} the path to the icon directory, or null if files weren't created
	 */
	static function importIcon($obj, $sources = array(), $directory = null, $cookies = null)
	{
		$app = Q::app();
		if (empty($directory) and !empty($obj->id)) {
			$directory = APP_FILES_DIR.DS.$app.DS.'uploads'.DS.'Users'
				.DS.Q_Utils::splitId($obj->id).DS.'icon'.DS.'imported';
		}
		if (empty($sources)) {
			return null;
		}
		Q_Utils::canWriteToPath($directory, null, true);
		if (!is_dir($directory)) {
			return null;
		}
		$largestWidth = 0;
		$largestHeight = 0;
		$largestSource = null;
		$largestCookie = null;
		$largestImage = null;
		$o = array();
		// get image with largest width and height at the same time
		foreach ($sources as $basename => $source) {
			if (!is_string($source)) continue;
			$filename = $directory.DS.$basename;
			$info = pathinfo($filename);
			$parts = explode('x', $info['filename']);
			if ($parts[0] && !empty($parts[1])) {
				$width = $parts[0];
				$height = $parts[1];
			} else if (empty($parts[0])) {
				$width = $height = $parts[1];
			} else if (empty($parts[1])) {
				$width = $height = $parts[0];
			}
			if ($largestWidth < (int)$width
			and $largestHeight < (int)$height) {
				$largestWidth = (int)$width;
				$largestHeight = (int)$height;
				$largestSource = $source;
				$largestCookie = is_string($cookies) ? $cookies : Q::ifset($cookies, $basename, null);
				$o = $largestCookie ? array("cookie: $largestCookie") : array();
			}
		}
		if ($largestSource) {
			$data = null;
			try {
				if (Q_Valid::url($largestSource)) {
					$data = Q_Utils::get($largestSource, null, true, $o);
				} else {
					$data = file_get_contents($largestSource);
				}
			} catch (Exception $e) {
				
			}
			if (pathinfo($source, PATHINFO_EXTENSION) == 'ico') {
				$_composerAutoload = USERS_PLUGIN_DIR.DS.'vendor'.DS.'autoload.php';
				if (file_exists($_composerAutoload)) {
					require_once $_composerAutoload; // optional: plugin works without it
				}
				$icoFileService = new Elphin\IcoFileLoader\IcoFileService;
				$largestImage = $icoFileService->extractIcon($data, 32, 32);
			} else {
				$largestImage = @imagecreatefromstring($data);
			}

			if ($largestImage) {
				$sw = imagesx($largestImage);
				$sh = imagesy($largestImage);
			}
		}
		foreach ($sources as $basename => $source) {
			$filename = $directory.DS.$basename;
			if (is_string($source)) { // where we get the file
				$info = pathinfo($filename);
				if ($largestImage) {
					$source = $largestImage;
				} else {
					$cookie = is_string($cookies) ? $cookies : Q::ifset($cookies, $basename, null);
					$o = $cookie ? array("cookie: $largestCookie") : array();
					if (Q_Valid::url($source)) {
						$data = Q_Utils::get($source, null, true, $o);
					} else {
						$data = file_get_contents($source);
					}
					if (pathinfo($source, PATHINFO_EXTENSION) == 'ico') {
						$_composerAutoload = USERS_PLUGIN_DIR.DS.'vendor'.DS.'autoload.php';
						if (file_exists($_composerAutoload)) {
							require_once $_composerAutoload; // optional: plugin works without it
						}
						$icoFileService = new Elphin\IcoFileLoader\IcoFileService;
						$source = $icoFileService->extractIcon($data, 32, 32);
					} else {
						$source = imagecreatefromstring($data);
					}
					$sw = imagesx($source);
					$sh = imagesy($source);
				}
				$parts = explode('x', $info['filename']);
				if (count($parts) === 1) {
					$w = $h = $parts[0];
				} else {
					if ($parts[0] && $parts[1]) {
						$w = $sw;
						$h = $sh;
					} else if (!$parts[0]) {
						$h = $parts[1];
						$w = $h / $sh * $sw;
					} else if (!$parts[1]) {
						$w = $parts[0];
						$h = $w / $sw * $sh;
					}
				}
				if ($sw == $w and $sh == $h) {
					$image = $largestImage;
				} else {
					$min = min($sw / $w, $sh / $h);
					$w2 = $w * $min;
					$h2 = $h * $min;
					$sx = round(($sw - $w2) / 2);
					$sy = round(($sh - $h2) / 2);
					$image = imagecreatetruecolor($w, $h);
					imagealphablending($image, false);
					imagecopyresampled($image, $source, 0, 0, (int)$sx, (int)$sy, (int)$w, (int)$h, (int)$w2, (int)$h2);
				}
				$info = pathinfo($filename);
				imagesavealpha($image, true);
				imagealphablending($image, false);
				imagepng($image, $directory.DS.$info['filename'].'.png');
			} else { // source is an array with "size" and "hash" for avatar generator
				$type = Q_Config::get('Users', 'login', 'iconType', 'wavatar');
				$gravatar = Q_Config::get('Users', 'login', 'gravatar', false);
				$data = Q_Image::avatar($source['hash'], $source['size'], $type, $gravatar);
				if (is_string($data)) {
					file_put_contents($filename, $data); // downloaded				
				} else {
					imagepng($data, $filename); // locally generated
				}
			}
			if (!file_exists($filename)) {
				return null;
			}
		}
		$head = APP_FILES_DIR.DS.$app.DS.'uploads';
		$tail = str_replace(DS, '/', substr($directory, strlen($head)));
		$obj->icon = '{{baseUrl}}/Q/uploads'.$tail;
		return $directory;
	}

	/**
	 * Tries to parse a platformApp string into an array of (platform, appId)
	 * @static
	 * @param {string} $platformApp in the form of {{platform}}_{{appId}}
	 * @return {array} of platform, appId when possible
	 */
	static function platformApp($platformApp)
	{
		$parts = explode("\t", $platformApp);
		if (count($parts) > 1) {
			return $parts; // for backward compatibility
		}
		return explode('_', $platformApp);
	}
	
	/**
	 * Get the internal app id and info
	 * @method appId
	 * @static
	 * @param {string} $platform The platform or platform for the app
	 * @param {string} [$appId=Q::app()] Can be either an internal or external app id
	 * @param {boolean} [$throwIfMissing=false] Whether to throw an exception if missing
	 * @return {array} Returns array($appId, $appInfo) where $appId is internal app id,
	 *   or if that is not found, then the originally passed $appId
	 * @throws {Q_Exception_MissingConfig}
	 */
	static function appInfo($platform, $appId = null, $throwIfMissing = false)
	{
		if ($appId === null) {
			$appId = Q::app();
		}
		$apps = Q_Config::get('Users', 'apps', $platform, array());
		$id = $appId;
		if (isset($apps[$id])) {
			$appInfo = $apps[$id];
		} else {
			$appInfo = null;
			foreach ($apps as $k => $v) {
				if (!empty($v['appId'])
				&& $v['appId'] === $appId) {
					$appInfo = $v;
					$id = $k;
					break;
				}
			}
		}
		if ($throwIfMissing and !isset($id)) {
			throw new Q_Exception_MissingConfig(array(
				'fieldpath' => "Users/apps/$platform/$appId"
			));
		}
		if (!empty($apps['*'])) {
			// tree-merge over default values
			$tree = new Q_Tree($apps['*']);
			$tree->merge($appInfo);
			$appInfo = $tree->getAll();
		}
		return array($id, $appInfo);
	}

	/**
	 * Adds a link to someone who is not yet a user
	 * @method addLink
	 * @static
	 * @param {string} $address Could be email address, mobile number, etc.
	 * @param {string} [$type=null] can be "email", "mobile", "$platform/t$appId",
	 *  or any of the above with optional "_hashed" suffix to indicate
	 *  that the value has already been hashed.
	 *  If null, the function tries to guess the $type by using Q_Valid functions.
	 * @param {array} [$extraInfo=array()] Associative array of information you have imported
	 * from the address book. Should contain at least the keys:
	 *
	 * * "firstName" => the imported first name
	 * * "lastName" => the imported last name
	 * * "labels" => array of the imported names of the contact groups to add this user to once they sign up
	 *
	 * @return {boolean|integer} Returns true if the link row was created
	 * Or returns a string $userId if user already exists and has verified this address.
	 * @throws {Q_Exception_WrongValue} If $address is not a valid id
	 * @throws {Users_Exception_NotLoggedIn} If user is not logged in
	 */
	static function addLink(
		$address,
		$type = null,
		$extraInfo = array())
	{
		list($hashed, $ui_type) = self::hashing($address, $type);

		$user = Users::loggedInUser(true);

		// Check if the contact user already exists, and if so, add a contact instead of a link
		$ui = Users::identify($ui_type, $address);
		if ($ui) {
			// Add a contact instead of a link
			$user->addContact($ui->userId, Q::ifset($extraInfo, 'labels', null));
			return $user->id;
		}

		// Add a link if one isn't already there
		$link = new Users_Link();
		$link->identifier = "$ui_type:$hashed";
		$link->userId = $user->id;
		if ($link->retrieve()) {
			return false;
		}
		$link->extraInfo = Q::json_encode($extraInfo);
		$link->save();
		return true;
	}

	/**
	 * @method links
	 * @static
	 * @param {array} $contactInfo An array of key => value pairs, where keys
	 *  can be "email", "mobile", the name of a platform, or any of the above
	 *  with optional "_hashed" suffix to indicate that the value has already been hashed.
	 * @return {array}
	 *  Returns an array of all links to this user's contact info
	 */
	static function links($contactInfo)
	{
		$links = array();
		$identifiers = array();
		foreach ($contactInfo as $k => $v) {
			list($hashed, $ui_type) = self::hashing($v, $k);
			$identifiers[] = "$ui_type:$hashed";
		}
		return Users_Link::select()->where(array(
			'identifier' => $identifiers
		))->fetchDbRows();
	}

	/**
	 * Inserts some Users_Contact rows for the locally registered users
	 * who have added links to this particular contact information.
	 * Removes the links after successfully adding the Users_Contact rows.
	 * @method saveContactsFromLinks
	 * @static
	 * @param {array} $contactInfo An array of key => value pairs, where keys
	 *  can be "email", "mobile", the name of a platform, or any of the above
	 *  with optional "_hashed" suffix to indicate that the value has already been hashed.
	 * @param {string} $userId The id of the user who has verified these identifiers
	 * @throws {Users_Exception_NoSuchUser} if the user wasn't found in the database
	 */
	static function saveContactsFromLinks($contactInfo, $userId)
	{
		/**
		 * @event Users/saveContactsFromLinks {before}
		 */
		Q::event('Users/saveContactsFromLinks', array(), 'before');

		$user = Users_User::fetch($userId, true);
		$links = $contactInfo
			? Users::links($contactInfo)
			: array();

		$contacts = array();
		foreach ($links as $link) {
			$extraInfo = Q::json_decode($link->extraInfo, true);
			$firstName = Q::ifset($extraInfo, 'firstName', '');
			$lastName = Q::ifset($extraInfo, 'lastName', '');
			$fullName = $firstName
				? ($lastName ? "$firstName $lastName" : $firstName)
				: ($lastName ? $lastName : "");
			if (!empty($extraInfo['labels']) and is_array($extraInfo['labels'])) {
				foreach ($extraInfo['labels'] as $label) {
					// Insert the contacts one by one, so if an error occurs
					// we can continue right on inserting the rest.
					$contact = new Users_Contact();
					$contact->userId = $link->userId;
					$contact->contactUserId = $user->id;
					$contact->label = $label;
					$contact->nickname = $fullName;
					$contact->save(true);
					$link->remove(); // we don't need this link anymore

					// TODO: Think about porting this to Node
					// and setting a flag when done.
					// Perhaps we should send a custom message through socket.io
					// which would cause Users.js to add a notice to the interface
				}
			}
		}
		/**
		 * @event Users/saveContactsFromLinks {after}
		 * @param {array} contacts
		 */
		Q::event('Users/saveContactsFromLinks', @compact('contacts'), 'after');

		// TODO: Add a handler to this event in the Streams plugin, so that
		// we post this information to a stream on the hub, which will
		// update all its subscribers, who will also run saveContactsFromLinks
		// for their local users.
	}

	/**
	 * Get the email address or mobile number from the request, if it can be deduced.
	 * Note: it should still be tested for validity.
	 * @method requestedIdentifier
	 * @static
	 * @param {&string} [$type=null] The identifier's type will be filled here. Might be "email", "mobile", "facebook" etc.
	 * @return {string|null} The identifier, or null if one wasn't requested
	 */
	static function requestedIdentifier(&$type = null)
	{
		$identifier = null;
		$type = null;
		if (!empty($_REQUEST['identifier'])) {
			$identifier = $_REQUEST['identifier'];
			if (isset($identifier['app']['platform'])) {
				$type = $identifier['app']['platform'];
				$identifier = Q::ifset($identifier, 'identifier', null);
			} elseif (Q_Valid::email($identifier, $normalized)) {
				$type = 'email';
			} elseif (Q_Valid::phone($identifier, $normalized)) {
				$type = 'mobile';
			} elseif (Users_Web3::isValidAddress($identifier)) {
				$type = 'web3';
			}
		}
		if (!empty($_REQUEST['emailAddress'])) {
			$identifier = $_REQUEST['emailAddress'];
			Q_Valid::email($identifier, $normalized);
			$type = 'email';
		}
		if (!empty($_REQUEST['mobileNumber'])) {
			$identifier = $_REQUEST['mobileNumber'];
			Q_Valid::phone($identifier, $normalized);
			$type = 'mobile';
		}
		if (!empty($_REQUEST['walletAddress'])) {
			$identifier = $_REQUEST['walletAddress'];
			Users_Web3::isValidAddress($identifier, $normalized);
			$type = 'web3';
		}
		return isset($normalized) ? $normalized : $identifier;
	}

	static function termsLabel($for = 'register')
	{
		$terms_uri = Q_Config::get('Users', $for, 'terms', 'uri', null);
		$terms_label = Q_Config::get('Users', $for, 'terms', 'label', null);
		$terms_title = Q_Config::get('Users', $for, 'terms', 'title', null);
		if (!$terms_uri or !$terms_title or !$terms_label) {
			return null;
		}
		$terms_link = Q_Html::a(
			Q::interpolate($terms_uri, array('baseUrl' => Q_Request::baseUrl())),
			array('target' => '_blank'),
			Q::text($terms_title)
		);
		return Q::interpolate($terms_label, array('link' => $terms_link));
	}
	
	/**
	 * Get the url of a user's icon
	 * @param {string} [$icon] The contents of a user row's icon field
	 * @param {string|integer|boolean} [$basename=null] The last part after the slash, such as "50.png" or "50". Pass true to get the largest size. Setting it to false skips appending "/basename"
	 * @return {string} The stream's icon url
	 */
	static function iconUrl($icon, $basename = null)
	{
		if (empty($icon)) {
			return '';
		}
		$src = Q_Uri::interpolateUrl($icon);
		if (!Q_Valid::url($src) and mb_substr($icon, 0, 2) !== '{{') {
			$src = "{{Users}}/img/icons/$src";
		}
		$themedUrl = Q_Html::themedUrl($src);
		if ($basename !== false && Q_Image::shouldUseBasenames($themedUrl)) {
			if ($basename === null) {
				$basename = '40';
			}
			if ($basename === true) {
				$basename = Q_Image::largestSize('Users/icon');
			}
			if (strpos($basename, '.') === false) {
				$basename .= ".png";
			}
			$src .= "/$basename";
			return Q_Html::themedUrl($src);
		}
		return $themedUrl;
	}
	
	/**
	 * Checks whether one user can manage contacts of another user
	 * @static
	 * @param {string} $asUserId The user who would be doing the managing
	 * @param {string} $userId The user whose contacts they are
	 * @param {string} $label The label of the contacts that will be managed
	 * @param {boolean} [$throwIfNotAuthorized=false] Throw an exception if not authorized
	 * @param {boolean} [$readOnly=false] Whether we just want to know if the user can view the contacts
	 * @return {boolean} Whether a contact with this label is allowed to be managed
	 * @throws {Users_Exception_NotAuthorized}
	 */
	static function canManageContacts(
		$asUserId, 
		$userId, 
		$label, 
		$throwIfNotAuthorized = false,
		$readOnly = false
	) {
		if ($asUserId === false) {
			return true;
		}
		if (!isset($asUserId)) {
			$user = Users::loggedInUser();
			$asUserId = $user ? $user->id : '';
		}
		$authorized = false;
		$result = Q::event(
			"Users/canManageContacts",
			@compact('asUserId', 'userId', 'label', 'throwIfNotAuthorized', 'readOnly'),
			'before'
		);
		if ($result) {
			$authorized = $result;
		} else if ($asUserId === $userId) {
			if ($readOnly or substr($label, 0, 6) === 'Users/') {
				$authorized = true;
			}
		} else if ($readOnly) {
			$roles = array_merge(array(''), array_keys(Users::roles(
				$userId, null, array(), $asUserId
			)));
			foreach ($roles as $role) {
				if (Users_Label::canSeeLabel($role, $label)) {
					$authorized = true;
					break;
				}
			}
		}
		if (!$authorized and $throwIfNotAuthorized) {
			throw new Users_Exception_NotAuthorized();
		}
		return $authorized;
	}
	
	/**
	 * Checks whether one user can manage contact labels of another user
	 * @static
	 * @param {string|false} $asUserId The user who would be doing the managing.
	 *   If it equals false or Q::app() then the function always returns true.
	 * @param {string} $userId The user whose contact labels they are
	 * @param {string} $label The label to be managed. Pass empty string to test whether at least some labels can be managed.
	 * @param {boolean} $throwIfNotAuthorized Throw an exception if not authorized
	 * @param {boolean} $readOnly Whether we just want to know if the user can view the labels
	 * @return {boolean} Whether this label is allowed to be managed
	 * @throws {Users_Exception_NotAuthorized}
	 */
	static function canManageLabels(
		$asUserId, 
		$userId, 
		$label, 
		$throwIfNotAuthorized = false,
		$readOnly = false
	) {
		if ($asUserId === false || $asUserId === Q::app()) {
			return true;
		}
		$authorized = false;
		$roles = Users::roles($userId);
        
        $permissions = Users_Label::ofCommunity($userId);
		foreach ($roles as $role) {

			//$prefixes = Q_Config::get('Users', 'roles', $role->label, 'canManageLabels', array());
            $prefixes = Q::ifset($permissions, $role->label, 'canManageLabels', array());
			if ($prefixes) {
				if (!$label) {
					$authorized = true;
					break;
				}
				foreach ($prefixes as $prefix) {
					if (Q::startsWith($label, $prefix)) {
						$authorized = true;
						break;
					}
				}
			}
		}
		$result = Q::event(
			"Users/canManageLabels",
			@compact('asUserId', 'userId', 'label', 'throwIfNotAuthorized', 'readOnly'),
			'before'
		);
		if ($result) {
			$authorized = $result;
		} else if ($asUserId === $userId) {
			if ($readOnly or substr($label, 0, 6) === 'Users/') {
				$authorized = true;
			}
		}
		if (!$authorized and $throwIfNotAuthorized) {
			throw new Users_Exception_NotAuthorized();
		}
		return $authorized;
	}
	
	// Per-request cache. A class property, so persistent servers can reset it.
	protected static $capability_c = null;

	/**
	 * Get the capability object that will be sent in "Q.plugins.Users.capability" 
	 * It will be signed and used in some requests.
	 * @method capability
	 * @static
	 * @return {Q_Capability}
	 */
	static function capability()
	{
		if (!isset(self::$capability_c)) {
			$duration = Q_Config::expect('Users', 'capability', 'duration');
			$time = floor(Q::millisecondsStarted() / 1000);
			self::$capability_c = new Q_Capability(array(), array(), $time, $time + $duration);
		}
		return self::$capability_c;
	}
	
	static function hashing($identifier, $type = null)
	{
		// process the address first
		$identifier = trim($identifier);
		if (substr($type, -7) === '_hashed') {
			$hashed = $identifier;
			$ui_type = Q_Utils::normalize($type);
		} else {
			$type = Q_Utils::normalize($type); // backwards compatibility
			$parts = explode("_", $type);
			switch ($parts[0]) {
				case 'email':
					if (!Q_Valid::email($identifier, $normalized)) {
						throw new Q_Exception_WrongValue(
							array('field' => 'identifier', 'range' => 'email address')
						);
					}
					break;
				case 'mobile':
					if (!Q_Valid::phone($identifier, $normalized)) {
						throw new Q_Exception_WrongValue(
							array('field' => 'identifier', 'range' => 'phone number')
						);
					}
					break;
				case 'ios':
				case 'android':
				case 'web3':
					if (!is_string($identifier)) {
						throw new Q_Exception_WrongValue(
							array('field' => 'identifier', 'range' => 'string xid')
						);
					}
					$normalized = $identifier;
					break;
				default:
					$result = null;
					Q::event('Users/identifierType',
						@compact('type', 'identifier'), 'before', false, $result);
					$normalized = ($result !== null)
						? $result
						: Q_Utils::normalize($identifier);
					break;
			}
			$hashed = Q_Utils::hash($normalized);
			$ui_type = $type.'_hashed';
		}
		return array($hashed, $ui_type, substr($ui_type, 0, -7));
	}

	/**
	 * Verifies a signed payload
	 * @param {array} $payload Can be a multidimensional array
	 * @param {boolean} [lookInSession=false]
	 * @param {array} [$options]
	 * @param {string} [$options.sigField] By default, uses config Users/signatures/sigField
	 * @param {string} [$options.algorithm='sha256'] Indicates the hash algorithm. Later may also allow user to change the ECDSA curve, etc.
	 * @return {string|false|null} Returns null if sigField is null, or if lookInSession is true and $_SESSION['Users']['publicKey'] is missing.
	 *  Otherwise returns false if payload was not signed successfully,
	 *  If signed successfully, returns the public key used.
	 */
	static function verify($payload, $lookInSession = false, $options = array())
	{
		$sigField = Q::ifset($options, 'sigField', str_replace('.', '_', 
			Q_Config::get('Users', 'signatures', 'sigField', null)
		));
		if (!$sigField) {
			return null;
		}
		$publicKey = null;
		if ($lookInSession) {
			if (empty($_SESSION['Users']['publicKey'])) {
				return null;
			}
			$publicKey = $_SESSION['Users']['publicKey'];
		}
		if (empty($payload[$sigField])) {
			return false;
		}
		$sig = $payload[$sigField];
		unset($payload[$sigField]);
		
		if (empty($sig['signature'])) {
			return false;
		}
		if (!empty($sig['publicKey'])) {
			if ($publicKey && $publicKey !== $sig['publicKey']) {
				return false; // public key doesn't match
			}
			$publicKey = $sig['publicKey'];
		}
		$fields = empty($sig['fieldNames'])
			? $payload
			: Q::take($payload, $sig['fieldNames']);
		$serialized = Q_Utils::serialize($fields);
		$results = Q_Data::verify(
			$serialized,
			array($publicKey),
			array($sig['signature'])
		);
		if (empty($results[0]) || $results[0] !== true) {
			return false;
		}
		return $publicKey;
	}

	static function responseData($options = array())
	{
		$user = Q::ifset(Users::$cache, 'user', null);
		$emailAddress = Q::ifset(Users::$cache, 'emailAddress', null);
		$mobileNumber = Q::ifset(Users::$cache, 'mobileNumber', null);
		if (!$user) {
			return array();
		}
		if ($emailAddress) {
			$fields = array('e' => $emailAddress);
		} else if ($mobileNumber) {
			$fields = array('m' => $mobileNumber);
		} else if ($user->signedUpWith === 'mobile') {
			$fields = array('m' => $user->mobileNumberPending);
		} else if ($user->signedUpWith === 'email'
		or ($user->get('resend') === 'email')) {
			$fields = array('e' => $user->emailAddressPending);
		} else {
			$fields = array();
		}
		$results = array();
		if ($loggedInUser = Users::loggedInUser(false, false)) {
			$results['user'] = $loggedInUser->exportArray();
		}
		if ($user->shouldInterposeActivateDialog() and $fields) {
			if (!empty($options['setPassword'])) {
				$fields['p'] = 1;
			}
			$results['activateLink'] = Q_Uri::url("Users/activate?")
					. '?' . http_build_query($fields);
		}
		return $results;
	}

	/**
	 * Get a bunch of user ids in a given community,
	 * starting with contacts of the logged-in user (if any).
	 * Useful for passing to the Users/list tool, to render
	 * a list of users in a community.
	 * @method userIds
	 * @param {array} [$options=array()]
	 * @param {integer} [$options.limit=100] The maximum number to return
	 * @param {integer} [$options.offset=0] The offfset
	 * @param {string} [$options.communityId=null] The community from which to get stream participants, defaults to main community
	 * @param {string} [$options.experienceId='main'] Can be used to override the name of the experience
	 * @param {Users_User|false} [$options.userId=Users::loggedInUser()->id] The user, if any, whose contacts to get
	 * @param {boolean} [$options.includeUser=false] Whether to include the specified user in the list
	 * @param {boolean} [$options.includeCommunities=false] Whether to include community users
	 * @param {boolean} [$options.includeReverseContacts=false] Whether to show users who have you in their contacts already
	 * @param {boolean} [$options.includeFutureUsers=false] Whether to include users who have not yet signed in even once, but who have a custom icon at least
	 * @param {boolean} [$options.customIconsFirst=false] Whether to sort the non-contact users in a way to have the ones with custom photos be listed first.
	 */
	static function userIds($options = array())
	{
		$options = Q::take($options, array(
			'limit' => 100,
			'offset' => 0,
			'communityId' => null,
			'experienceId' => 'main',
			'userId' => null,
			'includeUser' => false,
			'includeCommunities' => false,
			'includeReverseContacts' => false,
			'includeFutureUsers' => false,
			'customIconsFirst' => false,
			'customIconsOnly' => false
		));
		if (isset($options['limit'])) {
			$maxLimit = Q_Config::get('Users', 'people', 'userIds', 'maxLimit', 1000);
			$options['limit'] = min($options['limit'], $maxLimit);
		}

		$user = Users::loggedInUser();
		if (!isset($options['userId'])) {
			$options['userId'] = $user ? $user->id : '';
		}
		if (!isset($options['communityId'])) {
			$options['communityId'] = Users::currentCommunityId(true);
		}
		$criteria = array(
			'p.publisherId' => $options['communityId'],
			'p.streamName' => "Streams/experience/".$options['experienceId'],
			'p.state' => 'participating'
		);
		if ($options['userId']) {
			$rows = Users_Contact::select('u.id, u.sessionCount, u.icon', 'c')
				->join(Streams_Participant::table(true, 'p'), array(
					'c.userId' => 'p.userId'
				))->join(Users_User::table(true, 'u'), array(
					'c.contactUserId' => 'u.id'
				))->where(array('c.userId' => $options['userId']))
				->andWhere($criteria)
				// ->groupBy('u.id')
				->orderBy('c.label', false)
				->orderBy('u.sessionCount', false)
				->limit($options['limit'], $options['offset'])
				->fetchDbRows(null, '', 'id');
			if ($options['includeReverseContacts']) {
				$rows2 = Users_Contact::select('u.id, u.sessionCount, u.icon', 'c')
					->join(Streams_Participant::table(true, 'p'), array(
						'c.contactUserId' => 'p.userId'
					))->join(Users_User::table(true, 'u'), array(
						'c.userId' => 'u.id'
					))->where(array('c.contactUserId' => $options['userId']))
					->andWhere($criteria)
					// ->groupBy('u.id')
					->orderBy('c.label', false)
					->orderBy('u.sessionCount', false)
					->limit($options['limit'])
					->fetchDbRows(null, '', 'id');
				$rows = array_merge($rows, $rows2);
			}
		} else {
			$rows = array();
		}
		$contactsCount = count($rows);
		$m = 2;
		$o = 0;
		// try finding more up to 10 times
		for ($i=0; $i<10; ++$i) {
			if (!empty($options['customIconsOnly'])) {
				$temp = array();
				foreach ($rows as $uid => $row) {
					if (Users::isCustomIcon($row->icon)) {
						$temp[$uid] = $row;
					}
				}
				$rows = $temp;
			} elseif (!empty($options['customIconsFirst'])) {
				// sort array with custom icons first
				$temp = array();
				foreach ($rows as $uid => $row) {
					if (Users::isCustomIcon($row->icon)) {
						$temp[$uid] = $row;
					}
				}
				foreach ($rows as $uid => $row) {
					if (empty($temp[$uid])) {
						$temp[$uid] = $row;
					}
				}
				$rows = $temp;
			}

			// filter futureUsers and Community users and current user
			$includeFutureUsers = !empty($options['includeFutureUsers']);
			$includeCommunities = !empty($options['includeCommunities']);
			$temp = array();
			foreach ($rows as $uid => $row) {
				if ($row->sessionCount == 0
					&& (!$includeFutureUsers && !Users::isCustomIcon($row->icon))) {
					continue;
				}
				if ((!$includeCommunities && Users::isCommunityId($uid))) {
					continue;
				}
				if (empty($options['includeUser']) and $user and $uid === $options['userId']) {
					continue;
				}
				$temp[$uid] = $row;
			}
			$b = count($rows);
			$rows = $temp;
			$c = count($rows);
			if ($c) {
				$m = ceil($b/$c); // try to guess how many might be filtered in the next pass
			}
			if ($c >= $options['limit']) {
				break; // we got enough results to return
			}
			// get multiple times as many rows, since some may be removed
			$rows3 = Streams_Participant::select('u.id, u.sessionCount, u.icon', 'p')
				->join(Users_User::table(true, 'u'), array(
					'p.userId' => 'u.id'
				))->where($criteria)
				->orderBy('u.sessionCount', false)
				->orderBy('p.insertedTime', false)
				->groupBy('u.id')
				->limit(
					$options['limit'] * $m - $contactsCount,
					$o + max(0, $options['offset'] - $contactsCount)
				)->fetchDbRows(null, '', 'id');
			if (empty($rows3)) {
				continue; // no more userIds are coming by
			}
			$o += count($rows3);
			$rows = array_merge($rows, $rows3);
		}
		$userIds = array_slice(array_keys($rows), 0, $options['limit']);
		$userIds = Q::event('Users/filter/users', array(
			'from' => 'Users::userIds'
		), 'after', false, $userIds);
		return $userIds;
	}

	/**
	 * Call this method to update ids of one or more users.
	 * This should update them in many tables of the Users plugin.
	 * Also, other plugins can add a hook to create their own updates.
	 * @param {array} $updates pairs of (oldUserId => newUserId)
	 * @param {boolean} [$accumulateErrors=false] set to true to keep going
	 *  even if an update fails, accumulating errors
	 */
	static function updateUserIds(array $updates, $accumulateErrors = false)
	{
		$chunkSize = 100;
		$chunks = array_chunk($updates, $chunkSize, true);
		$transactionKey = Q_Utils::randomString(10);
		$errors = array();
		Users_User::begin(null, $transactionKey)->execute();
		// can be rolled back on any exception
		$fields = array(
			'Users' => array(
				'Contact' => array('userId', 'contactUserId'),
				'Device' => 'userId',
				'Email' => 'userId',
				'Mobile' => 'userId',
				'ExternalFrom' => 'userId',
				'ExternalTo' => 'userId',
				'Identify' => 'userId',
				'Label' => 'userId',
				'Link' => 'userId',
				'Permission' => 'userId',
				'Quota' => 'userId',
				'Session' => 'userId',
				'User' => 'id',
				'Vote' => 'userId',
				'Web3Transaction' => 'userId'
			)
		);
		foreach ($fields as $Connection => $f1) {
			foreach ($f1 as $Table => $fields) {
				if (!is_array($fields)) {
					$fields = array($fields);
				}
				$ClassName = $Connection . '_' . $Table;
				foreach ($fields as $i => $field) {
					foreach ($chunks as $chunk) {
						try {
							call_user_func(array($ClassName, 'update'))
							->set(array($field => $chunk))
							->where(array($field => array_keys($chunk)))
							->execute();
						} catch (Exception $e) {
							if ($accumulateErrors) {
								$errors[] = $e;
							} else {
								throw $e;
							}
						}
					}
				}
			}
		}
		$params = compact('updates', 'accumulateErrors', 'chunks', 'fields', 'chunks');
		$params['errors'] =& $errors;
		/**
		 * Gives any plugin or app a chance to update stream names in its own tables
		 * @event Users/updateUserIds
		 * @param {array} $updates an array of (oldUserId => newUserId)
		 * @param {boolean} [$accumulateErrors=false] if true, accumulate errors and keep going
		 * @param {boolean} [$errors=array()] reference to an array to push errors here
	 	 * @return {array} any errors that have accumulated, if accumulateErrors is true, otherwise empty array
		 */
		Q::event('Users/updateUserIds', $params, 'after');
		Users_User::commit($transactionKey)->execute();
		return $errors;
	}

	/**
	 * Get the secret token to send to telegram in secret_token parameter
	 * of setWebhook()
	 * @method secretToken
	 * @static
	 * @param {String} $platform The platform, found under config "Users"/"apps"
	 * @param {String} $appId The external appId, found in local/app.json under config "Users"/"apps"/platform
	 * @return {string}
	 * @throws {Q_Exception_MissingConfig}
	 */
	static function secretToken($platform, $appId)
	{
		list($appId, $info) = Users::appInfo($platform, $appId);
		$internalSecret = Q_Config::get(
            'Q', 'internal', 'secret', $appId
        );
		return "$platform-$appId-" . Q::ifset($info, 'secret', hash_hmac(
            'sha1', $platform, $internalSecret
        ));
	}

	private static function applyPreferredLanguage(Users_User $user, array $imported)
	{
		if (!empty($user->preferredLanguage)) {
			return;
		}
		if (!empty($imported['preferredLanguage'])) {
			$user->preferredLanguage = $imported['preferredLanguage'];
			return;
		}
		$languages = Q_Request::languages();
		if ($firstLanguage = reset($languages)) {
			$language = reset($firstLanguage);
			$list = array_keys(Q_Config::expect('Q', 'web', 'languages'));
			if (in_array(reset($firstLanguage), $list)) {
				$user->preferredLanguage = $language;
			}
		}
	}

	/**
	 * Call this method to return metas to pass to Q_Response::setMeta()
	 * @param {string} [$title]
	 * @param {string} [$description]
	 * @param {string} [$keywords]
	 * @return {array}
	 */
	static function metas($title = null, $description = null, $keywords = null)
	{
		$metas = array();
		$communityId = Users::communityId();
		$communityUser = Users_User::fetch($communityId);
		$text = Q_Text::get($communityId.'/content');
		$uri = Q_Dispatcher::uri();
		$action = $uri ? $uri->action : null;
		$communityName = Users::communityName(true);
		$emoji = json_decode('"\\ud83c\\udfc1"');
		if (!isset($title)) {
			$title = Q::ifset($text, $action, 'Title', Q::ifset($text, '*', 'Title', "$emoji{{1}}"));
			$title = Q::text($title, array($communityName));
		}
		if (!isset($description)) {
			$description = Q::ifset($text, $action, 'Description', Q::ifset($text, '*', 'Description', null));
			$description = Q::text($description, array($communityName));
		}
		if (!isset($keywords)) {
			$keywords = Q::ifset($text, $action, 'Keywords', Q::ifset($text, '*', 'Keywords', null));
			$keywords = Q::text($keywords, array($communityName));
		}
		$communityIcon = Q_Uri::interpolateUrl($communityUser->icon.'/400.png');
		$url = Q_Uri::url(Q_Dispatcher::uri());
		$metas = array(
			array('name' => 'name', 'value' => 'title', 'content' => $title),
			array('name' => 'property', 'value' => 'og:title', 'content' => $title),
			array('name' => 'property', 'value' => 'twitter:title', 'content' => $title),
			array('name' => 'name', 'value' => 'description', 'content' => $description),
			array('name' => 'property', 'value' => 'og:description', 'content' => $description),
			array('name' => 'property', 'value' => 'twitter:description', 'content' => $description),
			array('name' => 'name', 'value' => 'image', 'content' => $communityIcon),
			array('name' => 'property', 'value' => 'og:image', 'content' => $communityIcon),
			array('name' => 'property', 'value' => 'twitter:image', 'content' => $communityIcon),
			array('name' => 'property', 'value' => 'og:url', 'content' => $url),
			array('name' => 'property', 'value' => 'twitter:url', 'content' => $url),
			array('name' => 'property', 'value' => 'twitter:card', 'content' => 'summary_large_image'),
			array('name' => 'property', 'value' => 'og:type', 'content' => 'website'),
		);
		Q::event('Users/metas', array(), 'before', false, $metas);
		return $metas;
	}

	/**
	 * Gate a sensitive action behind out-of-band confirmation. If the action is
	 * configured under Users/sensitive, store it as a pending intent and deliver
	 * a confirmation link to the user, then return the token so the caller can
	 * stop. Otherwise returns false and the caller performs the action normally.
	 * The action is performed later by Users/after/Users_intent_complete, once
	 * the link is opened in the user's logged-in session.
	 * @method requireConfirmation
	 * @static
	 * @param {string} $action e.g. "Users/removeIdentifier"
	 * @param {array} $instructions parameters needed to perform it later
	 * @param {array} [$options]
	 *   @param {string} [$options.label] human phrase shown in the notice
	 * @return {string|false} the intent token if confirmation was sent, else false
	 */
	static function requireConfirmation($action, $instructions = array(), $options = array())
	{
		if (!Q_Config::get('Users', 'sensitive', $action, false)) {
			return false;
		}
		$user = Users::loggedInUser(true);
		$secret = bin2hex(random_bytes(16));
		$intent = new Users_Intent();
		$intent->token = Users::db()->uniqueId(Users_Intent::table(), 'token');
		$intent->action = $action;
		$intent->userId = $user->id;
		$intent->sessionId = Q_Session::id();
		$instructions['secret'] = hash('sha256', $secret);
		$instructions['label'] = Q::ifset($options, 'label', $action);
		$intent->instructions = Q::json_encode($instructions);
		$intent->startTime = new Db_Expression('CURRENT_TIMESTAMP');
		$intent->endTime = new Db_Expression('CURRENT_TIMESTAMP + INTERVAL 3600 SECOND');
		$intent->save();
		$url = Q_Request::baseUrl() . '/Users/intent?approve=' . urlencode($intent->token)
			. '&s=' . urlencode($secret);
		// Deliver the confirmation to the user's OWN verified out-of-band channels
		// (email, mobile) -- not an auto-picked push device, which could be the
		// very device under attack. Copy/subject come from text/Users/deliver.
		$text = Q_Text::get('Users/deliver');
		$fields = array_merge(array('label' => $instructions['label'], 'url' => $url),
			is_array($text) ? $text : array());
		$subject = array('Users/deliver', array('confirm', 'Subject'));
		$sent = false;
		if ($user->emailAddress) {
			try {
				$email = new Users_Email(array('address' => $user->emailAddress));
				$email->sendMessage($subject, 'Users/email/confirm.handlebars', $fields);
				$sent = true;
			} catch (\Throwable $e) { Q::log("Users::requireConfirmation email: " . $e->getMessage()); }
		}
		if ($user->mobileNumber) {
			try {
				$mobile = new Users_Mobile(array('number' => $user->mobileNumber));
				$mobile->sendMessage('Users/mobile/confirm.handlebars', $fields);
				$sent = true;
			} catch (\Throwable $e) { Q::log("Users::requireConfirmation mobile: " . $e->getMessage()); }
		}
		if (!$sent and !$user->emailAddress and !$user->mobileNumber) {
			// No verified channel to prove control on, so the change can't be gated.
			$intent->remove();
			throw new Q_Exception(
				"To confirm this change, add a verified email or phone number first.",
				array('emailAddress', 'mobileNumber')
			);
		}
		return $intent->token;
	}

	/**
	 * Tell a user that an external account was connected to theirs, with a link
	 * to undo it. Uses their email, mobile number and devices, never the
	 * external account which was just connected.
	 * @method notifyConnected
	 * @static
	 * @param {Users_User} $user
	 * @param {string} $platformApp
	 * @param {Users_ExternalFrom} $externalFrom
	 * @return {string} the link to undo the connection
	 */
	static function notifyConnected($user, $platformApp, $externalFrom)
	{
		$xid = $externalFrom->xid;
		$account = "$platformApp $xid";
		if ($name = $externalFrom->get('accountName', null)) {
			$account .= " ($name)";
		}
		$intent = new Users_Intent();
		$intent->token = Users::db()->uniqueId(Users_Intent::table(), 'token');
		$intent->action = 'Users/disconnect';
		$intent->userId = $user->id;
		$intent->sessionId = '';
		$intent->instructions = Q::json_encode(array(
			'platformApp' => $platformApp, 'xid' => $xid,
			'sessionId' => Q_Session::id(), 'account' => $account
		));
		$intent->startTime = new Db_Expression('CURRENT_TIMESTAMP');
		$intent->endTime = new Db_Expression('CURRENT_TIMESTAMP + INTERVAL 604800 SECOND');
		$intent->save();
		$url = Q_Request::baseUrl() . '/Users/intent?disconnect=' . urlencode($intent->token);
		// Notify on the user's own verified channels (email, mobile, devices) -
		// NEVER the external account that was just connected. Copy and subject
		// come from text/Users/deliver, templates are handlebars.
		$text = Q_Text::get('Users/deliver');
		$fields = array_merge(compact('account', 'url'), is_array($text) ? $text : array());
		$subject = array('Users/deliver', array('connected', 'Subject'));
		if ($user->emailAddress) {
			try {
				$email = new Users_Email(array('address' => $user->emailAddress));
				$email->sendMessage($subject, 'Users/email/connected.handlebars', $fields);
			} catch (\Throwable $e) {
				Q::log("Users::notifyConnected email: " . $e->getMessage());
			}
		}
		if ($user->mobileNumber) {
			try {
				$mobile = new Users_Mobile(array('number' => $user->mobileNumber));
				$mobile->sendMessage('Users/mobile/connected.handlebars', $fields);
			} catch (\Throwable $e) {
				Q::log("Users::notifyConnected mobile: " . $e->getMessage());
			}
		}
		foreach (Users_Device::select()->where(array('userId' => $user->id))->fetchDbRows() as $device) {
			try {
				$device->pushNotification(array('alert' => array(
					'title' => Q::ifset($fields, 'connected', 'Subject', 'Account connected'),
					'body' => $account
				), 'url' => $url));
			} catch (\Throwable $e) { /* one bad device should not stop the rest */ }
		}
		Q::event('Users/connected', compact('user', 'platformApp', 'xid', 'url'), 'after');
		return $url;
	}

	/**
	 * Remove an external account from a user
	 * @method disconnect
	 * @static
	 * @param {string} $userId
	 * @param {string} $platformApp of the form "$platform_$appId"
	 * @param {string} $xid
	 * @param {string} [$sessionId] a session to end, such as the one which connected it
	 */
	static function disconnect($userId, $platformApp, $xid, $sessionId = null)
	{
		$user = Users_User::fetch($userId, true);
		list($platform) = explode('_', $platformApp, 2);
		if ($user->getXid($platformApp) === (string)$xid) {
			$user->clearXid($platformApp);
			$user->save();
		}
		if ($ui = self::identify($platformApp, $xid, null)) {
			if ($ui->userId === $userId) {
				$ui->remove();
			}
		}
		Users_ExternalFrom::delete()->where(array(
			'platform' => $platform, 'userId' => $userId, 'xid' => $xid
		))->execute();
		if ($sessionId) {
			Users_Session::delete()->where(array('id' => $sessionId))->execute();
		}
	}

	/**
	 * Deliver a message view template by rendering it with Q::view()
	 * and then using various delivery methods from "Users"/"deliver" config.
	 * Default text can be set in "Q"/"text"
	 * @method deliver
	 * @param {string} $module The module defining the view templates
	 * @param {string} $event The event to search templates for
	 * @param {array} [$fields] Any additional fields to pass to the template
	 *   and use for the subjects of emails, etc.
	 * @param {string|array} $text Override name of additional text to pass to the template.
	 *   By default, it is "$module/deliver"
	 * @param {boolean} [$usePending=false] Pass true to deliver to emails and mobile numbers
	 *   even pending verification. Note that this can be abused to spam random people who never opted in.
	 * @return {boolean} Whether it was sent
	 */
	static function deliver($userId, $module, $event, $fields = array(), $text = null, $usePending = false)
	{
		try {
			if (!isset($text)) {
				$text = "$module/deliver";
			}
			if (is_string($text)) {
				$text = Q_Text::get($text);
			}
			if (is_array($text)) {
				$fields = array_merge($fields, $text);
			}
		} catch (Exception $e) {

		}
		$user = $userId instanceof Users_User ? $userId : Users_User::fetch($userId, true);
		$userId = $user->id;

		// $xids = $user->getAllXids();
		$externalFrom = null;
		$rows = Users_ExternalFrom::select()->where(compact('userId'))->fetchDbRows();
		foreach ($rows as $ef) {
			if ($ef->platform === 'Qbix' or $ef->platform === 'Q') {
				// TODO: check deliverability in the future
				continue;
			}
			if ($ef->canPushNotifications()) {
				$externalFrom = $ef;
				break;
			}
		}

		$device = null;
		if ($externalFrom) {
			$to = $externalFrom->platform;
			$destination = $externalFrom;
		} else {
			$rows = Users_Device::select()->where(compact('userId'))->fetchDbRows();
			foreach ($rows as $d) {
				// TODO: check deliverability in the future
				$device = $d;
				break;
			}
			if ($device) {
				$to = 'device';
				$destination = $device;
			} else if ($user->mobileNumber) {
				$to = 'mobile';
				$destination = $user->mobileNumber;
			} else if ($user->emailAddress) {
				$to = 'email';
				$destination = $user->emailAddress;
			} else if ($usePending and $user->mobileNumberPending) {
				$to = 'mobile';
				$destination = $user->mobileNumberPending;
			} else if ($usePending and $user->emailAddressPending) {
				$to = 'email';
				$destination = $user->emailAddressPending;
			}
		}

		if (!isset($to)) {
			return false;
		}
		$viewName = "$module/$to/$event.php";
		if (!Q::realPath("views" . DS . $viewName)) {
			$viewName = "$module/$to/$event.handlebars";
		}

		if ($to === 'email') {
			$defaultSubject = ucfirst($module) . ': ' . $event;
			$subject = Q::ifset($text, $event, 'Subject', $defaultSubject);
			$email = new Users_Email(array('address' => $destination));
			$email->sendMessage($subject, $viewName, $fields);
			return true;
		} else if ($to === 'mobile') {
			$mobile = new Users_Mobile(array('number' => $destination));
			$mobile->sendMessage($viewName, $fields);
			return true;
		} else if ($to === 'device') {
			$alert = Q::view($viewName, $fields);
			$device->pushNotification(compact('alert'));
			return true;
		} else if ($externalFrom) {
			$alert = Q::view($viewName, $fields);
			$externalFrom->pushNotification(compact('alert'));
			return true;
		}
		return false;
	}

	/**
	 * @property $logoutFetch
	 * @type boolean
	 */
	public static $logoutFetch = array();
	/**
	 * @property $loggedOut
	 * @type boolean
	 */
	public static $loggedOut;
	/**
	 * @property $intent
	 * @type Users_Intent
	 * @default null
	 */
	public static $intent = null;
	/**
	 * @property $cache
	 * @type array
	 * @default array()
	 */
	public static $cache = array();

	/* * * */
};

// Facebook SDK and polyfills moved to the Facebook plugin.
