<?php
/**
 * @module Users
 */
/**
 * Class representing a WebAuthn/passkey credential: the server stores only the
 * public key and metadata; the private key never leaves the authenticator.
 * @class Users_Passkey
 * @extends Db_Row
 */
class Users_Passkey extends Db_Row
{
	function setUp()
	{
		$this->setDb(self::db());
		$this->setTable(self::table());
		$this->setPrimaryKey(array('credentialId'));
	}
	static function db()
	{
		return Db::connect('Users');
	}
	static function table($with_db_name = true, $alias = null)
	{
		$conn = Db::getConnection('Users');
		$prefix = empty($conn['prefix']) ? '' : $conn['prefix'];
		$table_name = $prefix . 'passkey';
		if (!$with_db_name) {
			return $table_name;
		}
		$db = Db::connect('Users');
		$a = isset($alias) ? ' '.$alias : '';
		return $db->dbName().'.'.$table_name.$a;
	}
	static function select($fields = '*', $alias = null)
	{
		$q = self::db()->select($fields, self::table(true, $alias));
		$q->className = 'Users_Passkey';
		return $q;
	}
	static function fieldNames()
	{
		return array(
			'credentialId','userId','publicKey','signCount','aaguid','transports',
			'rpId','backupEligible','backupState','uv','nickname','secretMechanism',
			'prfSalt','wrappedKey','insertedTime','updatedTime','lastUsedTime'
		);
	}
	static function insert($fields = array(), $alias = null)
	{
		$q = self::db()->insert(self::table(true, $alias), $fields);
		$q->className = 'Users_Passkey';
		return $q;
	}
	static function update($alias = null)
	{
		$q = self::db()->update(self::table(true, $alias));
		$q->className = 'Users_Passkey';
		return $q;
	}
	static function delete($alias = null)
	{
		$q = self::db()->delete(self::table(true, $alias));
		$q->className = 'Users_Passkey';
		return $q;
	}
}
