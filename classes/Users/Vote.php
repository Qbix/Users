<?php
/**
 * @module Users
 */
/**
 * Class representing 'Vote' rows in the 'Users' database
 * You can create an object of this class either to
 * access its non-static methods, or to actually
 * represent a vote row in the Users database.
 *
 * @class Users_Vote
 * @extends Base_Users_Vote
 */
class Users_Vote extends Base_Users_Vote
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
	 * Calculates total votes. A vote that already exists in the table is an update of that vote:
	 * the old value and weight come out of the total and the new ones go in, and the vote count stays.
	 * This holds whichever fields changed, so that changing only the value of a vote works.
	 * @method beforeSave
	 * @param {array} $modifiedFields
	 * @return {array}
	 */
	function beforeSave($modifiedFields)
	{
		$total = new Users_Total();
		$total->forType = $this->forType;
		$total->forId = $this->forId;
		if (!$total->retrieve(null, array("begin" => true))) {
			$total->weightTotal = 0;
			$total->voteCount = 0;
			$total->value = 0;
		}
		$total->set('transaction', true);

		// When a row is saved after being retrieved, the modified fields hold only what changed,
		// so the key comes from the row itself.
		$vote = new Users_Vote();
		$vote->userId = $this->userId;
		$vote->forType = $this->forType;
		$vote->forId = $this->forId;
		$weightTotal = $total->weightTotal;
		if ($vote->retrieve('*', false, array('ignoreCache' => true))) {
			$weight = isset($modifiedFields['weight']) ? $modifiedFields['weight'] : $vote->weight;
			$value = isset($modifiedFields['value']) ? $modifiedFields['value'] : $vote->value;
			if (!$total->voteCount) {
				// something is wrong
				$total->voteCount = 1;
			}
			$total->weightTotal += ($weight - $vote->weight);
			if (!$total->weightTotal) {
				throw new Q_Exception_BadValue(array(
					'internal' => 'Users_Vote_Total table', 
					'problem' => 'weight is 0'
				));
			}
			$total->value = 
				($total->value * $weightTotal 
					- $vote->value * $vote->weight 
					+ $value * $weight)
				/ ($total->weightTotal);
		} else {
			if (!isset($modifiedFields['weight'])) {
				$modifiedFields['weight'] = 1;
			}
			$total->weightTotal += $modifiedFields['weight'];
			$total->voteCount += 1;
			$total->value = ($total->value * $weightTotal + $modifiedFields['value'] * $modifiedFields['weight'])
				/ ($total->weightTotal);
		}
	
		$this->set('total', $total);
		return parent::beforeSave($modifiedFields);
	}

	/**
	 * Cast a vote, or change the one this user already cast for the same thing. A second vote
	 * replaces the first one, and the totals follow: the vote count stays the same and the average
	 * moves by the difference.
	 * @method cast
	 * @static
	 * @param {string} $userId The voter
	 * @param {string} $forType The type of thing voted for
	 * @param {string} $forId Identifies the thing among others of its type
	 * @param {integer|float} $value The vote, such as a rating
	 * @param {array} [$options=array()]
	 * @param {integer|float} [$options.weight] Weight of this vote in the total. Defaults to the weight of the
	 *  vote being replaced, or 1.
	 * @return {Users_Vote} The vote as stored. get('existed') tells whether there was one before,
	 *  and get('previous') holds the value it replaced, if any.
	 */
	static function cast($userId, $forType, $forId, $value, $options = array())
	{
		$vote = new Users_Vote();
		$vote->userId = $userId;
		$vote->forType = $forType;
		$vote->forId = $forId;
		$existed = $vote->retrieve('*', false, array('ignoreCache' => true));
		$previous = $existed ? $vote->value : null;
		$weight = Q::ifset($options, 'weight', null);
		$vote->set('existed', $existed);
		if ($existed and $previous == $value and (!isset($weight) or $weight == $vote->weight)) {
			$vote->set('previous', $previous);
			return $vote; // nothing to change
		}
		$vote->value = $value;
		if (isset($weight)) {
			$vote->weight = $weight;
		}
		$vote->save();
		$vote->set('previous', $previous);
		return $vote;
	}

	/**
	 * Updates total votes in Total table
	 * @method afterSaveExecute
	 * @param {Db_Result} $result
	 * @param {Db_Query} $query
	 * @param {array} $modifiedFields
	 * @param {array} $where
	 * @return {Db_Result}
	 */
	function afterSaveExecute($result, $query, $modifiedFields, $where)
	{
		$total = $this->get('total', false);
		if (!$total) return;
		
		if ($total->get('transaction', false)) {
			$total->save(true, true); // this commits the transaction
		} else {
			$total->save(true); // this simply saves the total
		}
		return $result;
	}
	
	/**
	 * Calculates total votes
	 * @method beforeRemove
	 * @param {array} $pk
	 * @return {boolean}
	 */
	function beforeRemove($pk)
	{	
		$vote = new Users_Vote();
		$vote->userId = $this->userId;
		$vote->forType = $this->forType;
		$vote->forId = $this->forId;
		if ($vote->retrieve()) {
			$total = new Users_Total();
			$total->forType = $vote->forType;
			$total->forId = $vote->forId;
			if ($total->retrieve(null, array('begin' => true))) {
				$weightTotal = $total->weightTotal;
				$total->set('transaction', true);
				$total->weightTotal -= $vote->weight;
				if (!$total->weightTotal) {
					$total->value = 0;
				} else {
					$total->value = 
						($total->value * $weightTotal - $vote->value * $vote->weight)
						/ ($total->weightTotal);
				}
				$total->voteCount -= 1;
			} else {
				// something is wrong ... if there are votes, there should have been a total
				$total->weightTotal = 0;
				$total->voteCount = 0;
				$total->value = 0;
			}
			$this->set('total', $total);
		}
		return true;
	}
	
	/**
	 * Updates total votes in Total table
	 * @method afterRemoveExecute
	 * @param {Db_Result} $result
	 * @param {Db_Query} $query
	 * @return {Db_Result}
	 */
	function afterRemoveExecute($result, $query)
	{
		$total = $this->get('total', false);
		if (!$total) return $result;

		if ($total->get('transaction', false)) {
			$total->save(true, true); // this commits the transaction
		} else {
			$total->save(true); // this simply saves the total
		}
		return $result;
	}

	/**
	 * Save user activity as a vote
	 * @method saveActivity
	 * @param {String} $type forType column
	 * @param {String} $name
	 */
	static function saveActivity ($type, $name) {
		$user = Users::loggedInUser(false, false);
		if (!$user) {
			return;
		}
		$n = Q_Utils::normalize($name);

		$day = 60 * 60 * 24;
		$week = $day * 7;
		$month = date("t") * $day;
		$rows = array();
		foreach (@compact("day", "week", "month") as $period => $duration) {
			switch ($period) {
				case "day":
					$timestamp = strtotime("today");
					break;
				case "week":
					$timestamp = mktime(0, 0, 0, date("n"), date("j") - date("N") + 1);
					break;
				case "month":
					$timestamp = mktime(0, 0, 0, date("m"), 1);
					break;
				default:
					return;
			}

			$forId = "Users/activity/$n/$duration/$timestamp";

			$rows[] = array(
				'userId' => $user->id,
				'forType' => $type,
				'forId' => $forId,
				'value' => 1
			);
			$usersVote = new Users_Vote();
			$usersVote->userId = $user->id;
			$usersVote->forType = $type;
			$usersVote->forId = $forId;
			if (!$usersVote->retrieve(null, false, array("ignoreCache" => true))) {
				$usersVote->value = 1;
				try {
					$usersVote->save(true);
				} catch (Exception $e) {}
			}
		}
		// Users_Vote::insertManyAndExecute($rows, array(
		// 	'onDuplicateKeyUpdate' => array('value' => 1)
		// ));
	}

	/**
	 * Resolves the $user argument accepted by vote() and unvote() to a userId.
	 *
	 * These methods documented $user as a Users_User and did `$user->id` on it.
	 * Passing a plain id string — which is natural, and is what an app does when
	 * the voter has no account row (anonymous quiz respondents, imported
	 * ballots, batch jobs) — made PHP evaluate `$user->id` to null, so the row
	 * saved with an empty userId. Nothing threw, and the vote was silently
	 * orphaned from whoever cast it. Accept a string id as well, and refuse
	 * anything we cannot turn into one instead of writing a blank.
	 *
	 * @method userIdFromArgument
	 * @static
	 * @protected
	 * @param {Users_User|string|null} $user
	 * @return {string|false} the userId, or false if nobody is logged in
	 * @throws {Q_Exception_WrongType} if $user is neither a Users_User nor an id
	 */
	protected static function userIdFromArgument($user)
	{
		if (!isset($user) or $user === '') {
			$user = Users::loggedInUser(false, false);
			if (!$user) {
				return false;
			}
			return $user->id;
		}
		if ($user instanceof Users_User) {
			return $user->id;
		}
		if (is_string($user) or is_numeric($user)) {
			return (string)$user;
		}
		throw new Q_Exception_WrongType(array(
			'field' => 'user',
			'type' => 'a Users_User or a userId string'
		));
	}

	/**
	 * Saves votes by a user
	 * @static
	 * @method vote
	 * @param {String} type The forType column value
	 * @param {Array} ids An array of numbers or strings
	 * @param {Array} [values] An array of numeric values aligned with ids
	 * @param {Array} [weights] Optional array of weights aligned with ids (default = 1)
	 * @param {Users_User|string} [user] Optional user object or userId
	 *   (defaults to the logged-in user)
	 * @return {Array|false} Returns the array of Users_Vote objects saved,
	 *   or false if user was not logged in
	 */
	static function vote(
		$type,
		array $ids,
		array $values = array(),
		array $weights = array(),
		$user = null
	)
	{
		$userId = self::userIdFromArgument($user);
		if ($userId === false) {
			return false;
		}

		$votes = array();

		foreach ($ids as $i => $id) {
			if (!is_string($id) && !is_numeric($id)) {
				continue;
			}

			$vote = new Users_Vote();
			$vote->userId = $userId;
			$vote->forType = $type;
			$vote->forId = (string)$id;

			$vote->value =  array_key_exists($i, $values) ? $values[$i] : 1;
			$vote->weight = array_key_exists($i, $weights) ? $weights[$i] : 1;

			$vote->save(true);
			$votes[] = $vote;
		}

		return $votes;
	}

	/**
	 * Removes votes the user previously saved
	 * @static
	 * @method unvote
	 * @param {String} type The forType column value
	 * @param {Array} ids An array of numbers or strings
	 * @param {Users_User|string} [user] Optional user object or userId
	 *   (defaults to the logged-in user)
	 * @return {Array|false} Returns the array of Users_Vote objects removed,
	 *   or false if user was not logged in
	 */
	static function unvote(
		$type,
		array $ids,
		$user = null
	)
	{
		$userId = self::userIdFromArgument($user);
		if ($userId === false) {
			return false;
		}

		$votes = array();

		foreach ($ids as $id) {
			if (!is_string($id) && !is_numeric($id)) {
				continue;
			}

			$vote = new Users_Vote();
			$vote->userId = $userId;
			$vote->forType = $type;
			$vote->forId = (string)$id;

			// Only attempt remove if it exists (avoids unnecessary writes)
			if ($vote->retrieve()) {
				$vote->remove();
				$votes[] = $vote;
			}
		}

		return $votes;
	}

	/* * * */
	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @param {array} $array
	 * @return {Users_Vote} Class instance
	 */
	static function __set_state(array $array) {
		$result = new Users_Vote();
		foreach($array as $k => $v)
			$result->$k = $v;
		return $result;
	}
};