<?php
/**
 * @module Users
 */

use Google\Service\ShoppingContent\ReturnAddress;

/**
 * Class representing 'Contact' rows in the 'Users' database
 * You can create an object of this class either to
 * access its non-static methods, or to actually
 * represent a contact row in the Users database.
 *
 * @class Users_Contact
 * @extends Base_Users_Contact
 */
class Users_Contact extends Base_Users_Contact
{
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
	 * Add contact with one or more labels
	 * @method addContact
	 * @static
	 * @param {string} $userId
	 *  The id of the user whose contact will be added
	 * @param {string|array} $label
	 *  The label of the contact. This can be a string or an array of strings, in which case
	 *  multiple contact rows are saved.
	 * @param {string} $contactUserId
	 *  The id of the user who is the contact
	 * @param {string} [$nickname='']
	 *  Optional nickname to assign to the contact
	 * @param {string} [$asUserId=null] The user to do this operation as.
	 *   Defaults to the logged-in user. Pass false to skip access checks.
	 * @param boolean [$unlessExists=false] If true, skips adding contact if it already exists
	 *   in the database.
	 * @param boolean [$skipAccess=false] If true skip check canManageContacts
	 * @throws {Q_Exception_RequiredField}
	 *	if $label is missing
	 * @return {array} Array of contacts that are saved
	 */
	static function addContact(
		$userId,
		$label,
		$contactUserId,
		$nickname = '',
		$asUserId = null,
		$unlessExists = false,
		$skipAccess = false)
	{
		foreach (array('userId', 'label', 'contactUserId') as $field) {
			if (empty($$field)) {
				throw new Q_Exception_RequiredField($field);
			}
		}
		$userId = $userId ?: Users::loggedInUser(true)->id;
		$canAddContact = Q::event('Users/Contact/addContact',
			@compact('userId', 'asUserId', 'contactUserId', 'label', 'skipAccess'),
			'before'
		);
		if (!$skipAccess && $canAddContact !== true) {
			Users::canManageContacts($asUserId, $userId, $label, true);
		}
		Users_User::fetch($userId, true);
		Users_User::fetch($contactUserId, true);
		$labels = is_array($label) ? $label : array($label);
		// Insert the contacts one by one to trigger the hooks
		$contacts = array();
		foreach ($labels as $l) {
			$contact = new Users_Contact();
			$contact->userId = $userId;
			$contact->label = $l;
			$contact->contactUserId = $contactUserId;
			if ($contact->retrieve() and $unlessExists) {
				$contacts[] = $contact;
				continue;
			}
			$contact->nickname = isset($nickname) ? $nickname : '';
			$contact->save(true);
			$contacts[] = $contact;
		}
		// Update the Users_Field table
		if (in_array('Users/hidden', $labels)) {
			$s = new Users_Field(array(
				'userId' => $contactUserId,
				'name' => 'Users/hidden'
			));
			$s->retrieve();
			$hiddenFromUserIds = !empty($s->content) ? Q::json_decode($s->content, true) : array();
			if (!in_array($userId, $hiddenFromUserIds)) {
				$hiddenFromUserIds[] = $userId;
				$s->content = Q::json_encode($hiddenFromUserIds);
				$s->save();
			}
		}
		/**
		 * @event Users/Contact/addContact {after}
		 * @param {string} userId
		 * @param {string} contactUserId
		 * @param {string} label
		 * @param {string} asUserId
		 * @param {array} contacts
		 */
		Q::event('Users/Contact/addContact',
			@compact('userId', 'contactUserId', 'label', 'contacts', 'asUserId'),
			'after'
		);
		return $contacts;
	}

	/**
	 * Update a particular contact with a given userId, label, contactId.
	 * @method updateContact
	 * @static
	 * @param {string} $userId
	 * @param {string} $label
	 * @param {string} $contactUserId
	 * @param {array} $updates should be an array with only one key: "nickname"
	 * @param {string} [$asUserId=null] The user to do this operation as.
	 *   Defaults to the logged-in user. Pass false to skip access checks.
	 * @throws {Users_Exception_NotAuthorized}
	 * @return {Db_Query_Mysql}
	 */
	static function updateContact($userId, $label, $contactUserId, $updates, $asUserId = null)
	{
		foreach (array('userId', 'label', 'contactUserId', 'updates') as $field) {
			if (empty($$field)) {
				throw new Q_Exception_RequiredField(@compact($field));
			}
		}
		Users::canManageContacts($asUserId, $userId, $label, true);
		$contact = new Users_Contact();
		$contact->userId = $userId;
		$contact->label = $label;
		$contact->contactUserId = $contactUserId;
		if (!$contact->retrieve()) {
			throw new Q_Exception_MissingRow(array(
				'table' => 'Users_Contact',
				'criteria' => Q::json_encode($contact->fields)
			));
		}
		if (isset($updates['nickname'])) {
			$contact->nickname = $updates['nickname'];
		}
		$contact->save();
		return $contact;
	}

	/**
	 * Remove contact from label
	 * @method removeContact
	 * @static
	 * @param {string} $userId
	 * @param {string} $label
	 * @param {string} $contactUserId
	 * @param {string} [$asUserId=null] The user to do this operation as.
	 *   Defaults to the logged-in user. Pass false to skip access checks.
	 * @param {boolean} [$skipAccess=false] If true skip check canManageContacts
	 * @throws {Users_Exception_NotAuthorized}
	 * @return {Db_Query_Mysql}
	 */
	static function removeContact($userId, $label, $contactUserId, $asUserId = null, $skipAccess = false)
	{
		foreach (array('userId', 'label', 'contactUserId') as $field) {
			if (empty($$field)) {
				throw new Q_Exception_RequiredField(array(
					'field' => $field
				));
			}
		}
		$canRemoveContact = Q::event('Users/Contact/removeContact',
			@compact('userId', 'contactUserId', 'label', 'asUserId', 'skipAccess'),
			'before'
		);
		if (!$skipAccess && $canRemoveContact !== true) {
			Users::canManageContacts($asUserId, $userId, $label, true);
		}
		$contact = new Users_Contact();
		$contact->userId = $userId;
		$contact->label = $label;
		$contact->contactUserId = $contactUserId;
		$removed = $contact->remove();
		if ($removed) {
			// Update the Users_Field table
			if ($label === 'Users/hidden') {
				$s = new Users_Field(array(
					'userId' => $contactUserId,
					'name' => 'Users/hidden'
				));
				$s->retrieve();
				$hiddenFromUserIds = !empty($s->content) ? Q::json_decode($s->content, true) : array();
				$hiddenFromUserIds = array_diff($hiddenFromUserIds, array($userId));
				$s->content = Q::json_encode($hiddenFromUserIds);
				$s->save();
			}
		}
		/**
		 * @event Users/Contact/removeContact {after}
		 * @param {string} userId
		 * @param {string} label
		 * @param {string} contactUserId
		 * @param {string} asUserId
		 * @param {boolean} removed
		 */
		Q::event('Users/Contact/removeContact',
			@compact('userId', 'label', 'contactUserId', 'asUserId', 'removed'),
			'after'
		);
		return $removed;
	}

	/**
	 * Retrieve array of contacts of userId under various labels.
	 * Now supports externalLabels of the form "<<< {{platform}}_{{appId}}/{{suffix}}"
	 * @method fetch
	 * @static
	 * @param {string} $userId The user whose contacts to fetch
	 * @param {string|array|Db_Range|Db_Expression} $labels Optionally filter contacts by label
	 * @param {array} [$options=array()]
	 * @param {integer} [$options.limit=false]
	 * @param {integer} [$options.offset=0]
	 * @param {boolean} [$options.skipAccess] whether to skip access checks
	 * @param {string} [$options.asUserId] the user to do access checks as
	 * @param {string|array} [$options.contactUserId=null] Optionally filter by contactUserId
	 * @return {array} array of Users_Contact rows
	 */
	static function fetch($userId, $labels = null, $options = array())
	{
		if (empty($userId)) {
			throw new Q_Exception_RequiredField(array('field' => 'userId'));
		}
		// The access check runs whether or not $labels was supplied. It used to
		// be conditioned on `and $labels`, which made the filter the
		// authorization: omitting "labels" from the HTTP query
		// (Users/contact?userId=<community>&Q.slotNames=contacts) skipped
		// canManageContacts entirely and returned every contact row of that
		// user -- for a community, its whole membership with each person's
		// label -- to any caller, logged in or not. A request for everything
		// cannot be more privileged than a request for one label of it.
		if (empty($options['skipAccess'])) {
			$asUserId = Q::ifset($options, 'asUserId', null);
			if (!$asUserId) {
				$liu = Users::loggedInUser();
				$asUserId = $liu ? $liu->id : '';
			}
			if (is_string($labels)) {
				$labels = array($labels);
			}
			if (is_array($labels) and $labels) {
				// check ability to fetch specific labels
				foreach ($labels as $label) {
					Users::canManageContacts($asUserId, $userId, $label, true, true);
				}
			} else {
				// No label filter, or one this method cannot enumerate (a
				// Db_Range or Db_Expression): check with a null label, which
				// canManageContacts already handles -- its readOnly path
				// authorizes asUserId === userId, and the Streams handler falls
				// back to the publisher's Streams/contacts stream.
				Users::canManageContacts($asUserId, $userId, null, true, true);
			}
		}
		$limit = isset($options['limit']) ? $options['limit'] : null;
		$offset = isset($options['offset']) ? $options['offset'] : 0;

		$criteria = compact('userId');
		if (isset($options['contactUserId'])) {
			$criteria['contactUserId'] = $options['contactUserId'];
		}

		if ($labels) {
			if (is_string($labels) and substr($labels, -1) === '/') {
				$labels = new Db_Range($labels, true, false, true);
			}
			$criteria['label'] = $labels; // can be array, string, or range
		}

		$query = Users_Contact::select()->where($criteria);
		if ($limit) {
			$query = $query->limit($limit, $offset);
		}
		$nativeContacts = $query->fetchDbRows();

		$results = Users_ExternalTo::fetchXidsByLabels($userId, $labels, $options, $userIdsByXids);
		$externalContacts = array();
		foreach ($results as $platform => $platformResults) {
			foreach ($platformResults as $appId => $platformAppResults) {
				$contactUserIds = array();
				foreach ($platformAppResults as $label => $contactXids) {
					$foundUserIds = array();
					$remainingXids = array();
					foreach ($contactXids as $contactXid) {
						if (isset($userIdsByXids[$platform][$appId][$contactXid])) {
							$foundUserIds[] = $userIdsByXids[$platform][$appId][$contactXid];
						} else {
							if ($secondAppId = Users_ExternalTo::secondAppId($platform, $appId)
							and isset($userIdsByXids[$platform][$secondAppId][$contactXid])) {
								$foundUserIds[] = $userIdsByXids[$platform][$secondAppId][$contactXid];
							} else {
								$remainingXids[] = $contactXid;
							}
						}
					}
					$remainingUserIds = Users_User::idsFromPlatformXids(
						$platform,
						$appId,
						$remainingXids,
						true
					);
					$contactUserIds[$label] = array_merge($foundUserIds, $remainingUserIds);
				}
				foreach ($contactUserIds as $label => $cids) {
					foreach ($cids as $contactUserId) {
						$externalContacts[] = new Users_Contact(compact(
							'userId', 'label', 'contactUserId'
						));
					}
				}
			}
		}
		return array_merge($nativeContacts, $externalContacts);
	}

	/**
	 * Check if a contact with this primary key exists, and return it if so
	 * @method fetchOne
	 * @static
	 * @param {string} $userId
	 * @param {string} $label
	 * @param {string} $contactId
	 * @return {Db_Row|false}
	 */
	static function fetchOne($userId, $label, $contactId, $throwIfMissing = false)
	{
		if (!$userId or !$contactId) {
			return null;
		}
		if ($userId instanceof Users_User) {
			$userId = $userId->id;
		}
		if ($contactId instanceof Users_User) {
			$contactId = $contactId->id;
		}
		$contact = new Users_Contact();
		$contact->userId = $userId;
		$contact->label = $label;
		$contact->contactUserId = $contactId;
		$result = $contact->retrieve();
		if (!$result and $throwIfMissing) {
			throw new Q_Exception_MissingRow(array(
				'table' => 'contact',
				'criteria' => "userId $userId, label $label, contactId $contactId"
			));
		}
		return $result;
	}

	/**
	 * Retrieve user IDs for contacts
	 *
	 * @method fetchUserIds
	 * @static
	 * @param {string} $userId The userId to which the contacts are related
	 * @param {array} [$options=array()]
	 * @param {string} [$options.platform] You can pass the name of a platform to skip users who don't have an xid on this platform
	 * @return {array}
	 */
	static function fetchUserIds($userId, $options = array())
	{
		$limit = isset($options['limit']) ? $options['limit'] : null;
		$platform = isset($options['platform']) ? $options['platform'] : null;
		if ($platform) {
			$q = Users_Contact::select('contactUserId', 'c')
			->select('e.xid')
			->join(Users_ExternalTo::table(true, 'e'), array(
				'e.userId' => 'c.contactUserId'
			), 'INNER')->where(array(
				'e.platform' => $platform
			));
		} else {
			$q = Users_Contact::select('contactUserId');
		}
		$userIds = $q->where(array(
				'userId' => $userId
			))->groupBy('contactUserId')
			->limit($limit)
			->execute()
			->fetchAll(PDO::FETCH_COLUMN, 0);
		$userIds = Q::event('Users/filter/users', array(
			'from' => 'Users_Contact::fetchUserIds'
		), 'after', false, $userIds);
		return $userIds;
	}

	/**
	 * Returns the fields and values we can export.
	 * Let only the logged-in user see all the fields of their contacts,
	 * or their role in a community.
	 * @method exportArray
	 * @return {array}
	 */
	function exportArray($options = null)
	{
		$loggedInUser = Users::loggedInUser(false, false);
		$loggedInUserId = Q::ifset($loggedInUser, "id", null);
		$authorized = false;

		if (in_array($loggedInUserId, [$this->userId, $this->contactUserId])) {
			$authorized = true;
		} elseif (Users::isCommunityId($this->userId)) {
			$can = Users_Label::can($this->userId, $loggedInUserId);
			$authorized = in_array($this->label, $can['see']);
		}

		return $authorized ? $this->fields : array('@NotAuthorized' => true);
	}

	/* * * */
	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @param {array} $array
	 * @return {Users_Contact} Class instance
	 */
	static function __set_state(array $array) {
		$result = new Users_Contact();
		foreach($array as $k => $v)
			$result->$k = $v;
		return $result;
	}
};
