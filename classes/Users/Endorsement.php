<?php
/**
 * @module Users
 */

/**
 * Endorsement-based role management.
 *
 * Lets users endorse others for roles. When the number of qualifying
 * endorsers reaches a configured threshold, the role is auto-granted.
 * When endorsers lose their qualifying role, downstream roles are
 * recounted and revoked if the threshold is no longer met (cascade).
 *
 * Uses Users_Referred rows with referredAction='Users/endorse' — no new
 * database table. The threshold config lives in the app's config under
 * Users/endorsement/thresholds.
 *
 * @class Users_Endorsement
 */
class Users_Endorsement
{
	/**
	 * Guard against re-entrant cascade processing.
	 * @var boolean
	 */
	static $cascading = false;

	/**
	 * Endorse a user for a role within a community.
	 *
	 * The endorser must currently hold the requiredLabel for the target
	 * role (from the threshold config). Creates a Users_Referred row
	 * with referredAction='Users/endorse'. Fires the Users/Endorsement/endorse
	 * {after} event (Streams registers a handler to post audit messages).
	 * Then recounts endorsements for the endorsee's target role.
	 *
	 * @method endorse
	 * @static
	 * @param {string} $communityId The community where the endorsement applies
	 * @param {string} $endorserId The user doing the endorsing
	 * @param {string} $endorseeId The user being endorsed
	 * @param {string} $targetLabel The role label being endorsed for (e.g. 'Panel/signers')
	 * @return {Users_Referred|null} The created/updated row, or null on failure
	 */
	static function endorse($communityId, $endorserId, $endorseeId, $targetLabel)
	{
		$config = self::thresholdConfig($targetLabel);
		if (!$config) {
			throw new Q_Exception("No endorsement threshold configured for $targetLabel");
		}

		$requiredLabel = $config['requiredLabel'];
		if (!Users::roles($communityId, $requiredLabel, array(), $endorserId)) {
			throw new Users_Exception_NotAuthorized();
		}

		// Create or update the Users_Referred row
		$referred = new Users_Referred(array(
			'userId' => $endorseeId,
			'toCommunityId' => $communityId,
			'referredByUserId' => $endorserId
		));
		$isNew = !$referred->retrieve();
		$referred->points = 1;
		$referred->setExtra('referredAction', 'Users/endorse');
		$referred->setExtra('referredType', $targetLabel);
		$referred->setExtra('endorserLabel', $requiredLabel);
		$referred->setExtra('endorsedAt', date('c'));
		$referred->save($isNew ? false : true);

		$count = self::countQualifying($communityId, $endorseeId, $targetLabel);

		/**
		 * @event Users/Endorsement/endorse {after}
		 * @param {string} communityId
		 * @param {string} endorserId
		 * @param {string} endorseeId
		 * @param {string} targetLabel
		 * @param {string} requiredLabel
		 * @param {integer} endorsementCount
		 * @param {integer} threshold
		 */
		Q::event('Users/Endorsement/endorse',
			@compact('communityId', 'endorserId', 'endorseeId', 'targetLabel',
				'requiredLabel', 'count', 'config'),
			'after'
		);

		// Recount and possibly grant
		self::recount($communityId, $endorseeId, $targetLabel);

		return $referred;
	}

	/**
	 * Withdraw an endorsement.
	 *
	 * Removes the Users_Referred row for this endorser/endorsee/role
	 * combination. Fires the Users/Endorsement/withdraw {after} event and recounts.
	 *
	 * @method withdraw
	 * @static
	 * @param {string} $communityId
	 * @param {string} $endorserId
	 * @param {string} $endorseeId
	 * @param {string} $targetLabel
	 * @return {boolean} Whether a row was removed
	 */
	static function withdraw($communityId, $endorserId, $endorseeId, $targetLabel)
	{
		$referred = new Users_Referred(array(
			'userId' => $endorseeId,
			'toCommunityId' => $communityId,
			'referredByUserId' => $endorserId
		));
		if (!$referred->retrieve()) {
			return false;
		}

		// Verify this is an endorsement row
		if ($referred->getExtra('referredAction') !== 'Users/endorse'
			|| $referred->getExtra('referredType') !== $targetLabel
		) {
			return false;
		}

		// Check endorsement-managed status BEFORE removing the row.
		// recount() refuses to revoke when endorsementRows() is empty
		// (to protect manual grants). If this was the last endorsement
		// row, we'd remove it and then recount would see zero rows and
		// skip revocation. So we record the pre-removal count.
		$wasEndorsementManaged = count(
			self::endorsementRows($communityId, $endorseeId, $targetLabel)
		) > 0;

		$referred->remove();

		$config = self::thresholdConfig($targetLabel);
		$count = self::countQualifying($communityId, $endorseeId, $targetLabel);

		/**
		 * @event Users/Endorsement/withdraw {after}
		 * @param {string} communityId
		 * @param {string} endorserId
		 * @param {string} endorseeId
		 * @param {string} targetLabel
		 * @param {integer} endorsementCount
		 * @param {integer} threshold
		 */
		Q::event('Users/Endorsement/withdraw',
			@compact('communityId', 'endorserId', 'endorseeId', 'targetLabel',
				'count', 'config'),
			'after'
		);

		// If the role was endorsement-managed and we're now below
		// threshold, revoke directly — recount's endorsementRows()
		// check would skip it because the rows may be gone.
		if ($wasEndorsementManaged && $config) {
			$hasRole = !empty(Users::roles($communityId, $targetLabel, array(), $endorseeId));
			if ($count < $config['count'] && $hasRole) {
				$reason = array(
					'type' => 'endorsement_lost',
					'targetLabel' => $targetLabel,
					'endorsementCount' => $count,
					'threshold' => $config['count']
				);
				Users_Contact::removeContact(
					$communityId, $targetLabel, $endorseeId,
					false, true
				);

				/**
				 * @event Users/Endorsement/revoke {after}
				 * @param {string} communityId
				 * @param {string} endorseeId
				 * @param {string} targetLabel
				 * @param {integer} endorsementCount
				 * @param {integer} threshold
				 * @param {array} reason
				 */
				Q::event('Users/Endorsement/revoke',
					@compact('communityId', 'endorseeId', 'targetLabel',
						'count', 'config', 'reason'),
					'after'
				);
				return true;
			}
		}

		self::recount($communityId, $endorseeId, $targetLabel);

		return true;
	}

	/**
	 * Recount qualifying endorsers for a user's target role.
	 *
	 * Queries all Users_Referred endorsement rows for this user+community+role.
	 * For each, checks if the endorser still holds the required label.
	 * If qualifying count >= threshold and user doesn't have the role, grants it.
	 * If qualifying count < threshold and user has the role (endorsed, not manual),
	 * revokes it.
	 *
	 * @method recount
	 * @static
	 * @param {string} $communityId
	 * @param {string} $endorseeId
	 * @param {string} $targetLabel
	 * @return {integer} Number of qualifying endorsers
	 */
	static function recount($communityId, $endorseeId, $targetLabel)
	{
		$config = self::thresholdConfig($targetLabel);
		if (!$config) {
			return 0;
		}

		$count = self::countQualifying($communityId, $endorseeId, $targetLabel);
		$threshold = $config['count'];
		$hasRole = !empty(Users::roles($communityId, $targetLabel, array(), $endorseeId));

		if ($count >= $threshold && !$hasRole) {
			// Grant the role
			$reason = array(
				'type' => 'endorsement_threshold',
				'targetLabel' => $targetLabel,
				'endorsementCount' => $count,
				'threshold' => $threshold
			);
			Users_Contact::addContact(
				$communityId, $targetLabel, $endorseeId,
				'', false, false, true // skipAccess = true
			);

			/**
			 * @event Users/Endorsement/grant {after}
			 * @param {string} communityId
			 * @param {string} endorseeId
			 * @param {string} targetLabel
			 * @param {integer} endorsementCount
			 * @param {integer} threshold
			 * @param {array} reason
			 */
			Q::event('Users/Endorsement/grant',
				@compact('communityId', 'endorseeId', 'targetLabel',
					'count', 'threshold', 'reason'),
				'after'
			);
		} elseif ($count < $threshold && $hasRole) {
			// Only revoke if this role was endorsement-granted (not manual).
			// A role is endorsement-managed if there are ANY Users_Referred
			// endorsement rows for it (even if they're below threshold now).
			// If there are zero endorsement rows, the role was manual and
			// we don't touch it.
			$totalEndorsementRows = self::endorsementRows($communityId, $endorseeId, $targetLabel);
			if (count($totalEndorsementRows) > 0) {
				$reason = array(
					'type' => 'endorsement_lost',
					'targetLabel' => $targetLabel,
					'endorsementCount' => $count,
					'threshold' => $threshold
				);
				Users_Contact::removeContact(
					$communityId, $targetLabel, $endorseeId,
					false, true // asUserId=false (system), skipAccess=true
				);

				/**
				 * @event Users/Endorsement/revoke {after}
				 * @param {string} communityId
				 * @param {string} endorseeId
				 * @param {string} targetLabel
				 * @param {integer} endorsementCount
				 * @param {integer} threshold
				 * @param {array} reason
				 */
				Q::event('Users/Endorsement/revoke',
					@compact('communityId', 'endorseeId', 'targetLabel',
						'count', 'threshold', 'reason'),
					'after'
				);
			}
		}

		return $count;
	}

	/**
	 * Recheck endorsements where this user is the endorser.
	 *
	 * Called when a user gains a role — they might now be a qualifying
	 * endorser for someone they previously endorsed. Finds all
	 * endorsement rows where this user is the endorser and the
	 * threshold config requires the gained label. Recounts each.
	 *
	 * @method recheckAsEndorser
	 * @static
	 * @param {string} $communityId
	 * @param {string} $userId The user who just gained a role
	 * @param {string} $gainedLabel The label they gained
	 */
	static function recheckAsEndorser($communityId, $userId, $gainedLabel)
	{
		$thresholds = Q_Config::get('Users', 'endorsement', 'thresholds', array());
		$targetLabels = array();
		foreach ($thresholds as $label => $cfg) {
			if (Q::ifset($cfg, 'requiredLabel', '') === $gainedLabel) {
				$targetLabels[] = $label;
			}
		}
		if (!$targetLabels) {
			return;
		}

		// Find all endorsement rows by this user for matching target labels
		$rows = self::endorsementRowsByEndorser($communityId, $userId, $targetLabels);
		$seen = array();
		foreach ($rows as $row) {
			$targetLabel = $row->getExtra('referredType');
			$key = $row->userId . '/' . $targetLabel;
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			self::recount($communityId, $row->userId, $targetLabel);
		}
	}

	/**
	 * Cascade revocation when a user loses a role.
	 *
	 * Finds all endorsement rows where this user is the endorser and
	 * the threshold config's requiredLabel matches the lost label.
	 * Recounts each endorsee. If a recount revokes a role, that
	 * person's endorsees are added to the processing queue.
	 *
	 * Uses a queue (not recursion) and a static guard to prevent
	 * re-entrant processing from the removeContact hooks.
	 *
	 * @method cascade
	 * @static
	 * @param {string} $communityId
	 * @param {string} $userId The user who just lost a role
	 * @param {string} $lostLabel The label they lost
	 */
	static function cascade($communityId, $userId, $lostLabel)
	{
		if (self::$cascading) {
			return; // A cascade is already in progress. The running BFS
			// covers all downstream endorsees, so a second trigger
			// in the same request is safely skipped.
		}
		if (!Q_Config::get('Users', 'endorsement', 'cascadeOnRevoke', false)) {
			return;
		}

		self::$cascading = true;

		try {
			// Find target labels where requiredLabel matches the lost label
			$thresholds = Q_Config::get('Users', 'endorsement', 'thresholds', array());
			$targetLabels = array();
			foreach ($thresholds as $label => $cfg) {
				if (Q::ifset($cfg, 'requiredLabel', '') === $lostLabel) {
					$targetLabels[] = $label;
				}
			}

			if (!$targetLabels) {
				return;
			}

			// Build initial queue: endorsees of the user who lost the role
			$queue = array(); // array of [endorseeId, targetLabel]
			$rows = self::endorsementRowsByEndorser($communityId, $userId, $targetLabels);
			foreach ($rows as $row) {
				$targetLabel = $row->getExtra('referredType');
				if ($targetLabel) {
					$queue[] = array($row->userId, $targetLabel);
				}
			}

			$affectedCount = count($queue);

			/**
			 * @event Users/Endorsement/cascade {after}
			 * @param {string} communityId
			 * @param {string} triggerUserId
			 * @param {string} triggerLabel
			 * @param {integer} affectedCount
			 */
			Q::event('Users/Endorsement/cascade',
				@compact('communityId', 'userId', 'lostLabel', 'affectedCount'),
				'after'
			);

			// Process queue — breadth-first
			$processed = array();
			while (!empty($queue)) {
				list($endorseeId, $targetLabel) = array_shift($queue);
				$key = $endorseeId . '/' . $targetLabel;
				if (isset($processed[$key])) {
					continue;
				}
				$processed[$key] = true;

				$hadRole = !empty(Users::roles($communityId, $targetLabel, array(), $endorseeId));
				self::recount($communityId, $endorseeId, $targetLabel);
				$hasRole = !empty(Users::roles($communityId, $targetLabel, array(), $endorseeId));

				// If recount caused a revocation, this person's endorsees
				// may also need rechecking
				if ($hadRole && !$hasRole) {
					// Find what $targetLabel is a requiredLabel for
					$downstreamLabels = array();
					foreach ($thresholds as $dl => $cfg) {
						if (Q::ifset($cfg, 'requiredLabel', '') === $targetLabel) {
							$downstreamLabels[] = $dl;
						}
					}
					if ($downstreamLabels) {
						$downstream = self::endorsementRowsByEndorser(
							$communityId, $endorseeId, $downstreamLabels
						);
						foreach ($downstream as $drow) {
							$dt = $drow->getExtra('referredType');
							if ($dt) {
								$queue[] = array($drow->userId, $dt);
							}
						}
					}
				}
			}
		} finally {
			self::$cascading = false;
		}
	}

	// ------------------------------------------------------------------
	// Internal helpers
	// ------------------------------------------------------------------

	/**
	 * Get the threshold config for a target label.
	 *
	 * @method thresholdConfig
	 * @static
	 * @param {string} $targetLabel
	 * @return {array|null} Array with 'requiredLabel' and 'count', or null
	 */
	static function thresholdConfig($targetLabel)
	{
		$cfg = Q_Config::get('Users', 'endorsement', 'thresholds', $targetLabel, null);
		if (!$cfg || empty($cfg['requiredLabel']) || empty($cfg['count'])) {
			return null;
		}
		return $cfg;
	}

	/**
	 * Count qualifying endorsers for a user's target role.
	 *
	 * @method countQualifying
	 * @static
	 * @param {string} $communityId
	 * @param {string} $endorseeId
	 * @param {string} $targetLabel
	 * @return {integer}
	 */
	static function countQualifying($communityId, $endorseeId, $targetLabel)
	{
		$config = self::thresholdConfig($targetLabel);
		if (!$config) {
			return 0;
		}
		$rows = self::endorsementRows($communityId, $endorseeId, $targetLabel);
		$count = 0;
		foreach ($rows as $row) {
			$endorserId = $row->referredByUserId;
			if (Users::roles($communityId, $config['requiredLabel'], array(), $endorserId)) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * Get all endorsement rows for a user+community+targetLabel.
	 *
	 * @method endorsementRows
	 * @static
	 * @param {string} $communityId
	 * @param {string} $endorseeId
	 * @param {string} $targetLabel
	 * @return {array} Array of Users_Referred rows
	 */
	static function endorsementRows($communityId, $endorseeId, $targetLabel)
	{
		$allRows = Users_Referred::select()->where(array(
			'userId' => $endorseeId,
			'toCommunityId' => $communityId
		))->fetchDbRows();

		$result = array();
		foreach ($allRows as $row) {
			if ($row->getExtra('referredAction') === 'Users/endorse'
				&& $row->getExtra('referredType') === $targetLabel
			) {
				$result[] = $row;
			}
		}
		return $result;
	}

	/**
	 * Get endorsement rows where a user is the endorser, for given target labels.
	 *
	 * @method endorsementRowsByEndorser
	 * @static
	 * @param {string} $communityId
	 * @param {string} $endorserId
	 * @param {array} $targetLabels
	 * @return {array} Array of Users_Referred rows
	 */
	static function endorsementRowsByEndorser($communityId, $endorserId, $targetLabels)
	{
		$allRows = Users_Referred::select()->where(array(
			'referredByUserId' => $endorserId,
			'toCommunityId' => $communityId
		))->fetchDbRows();

		$result = array();
		foreach ($allRows as $row) {
			if ($row->getExtra('referredAction') === 'Users/endorse'
				&& in_array($row->getExtra('referredType'), $targetLabels)
			) {
				$result[] = $row;
			}
		}
		return $result;
	}
}
