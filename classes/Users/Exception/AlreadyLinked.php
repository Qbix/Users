<?php

/**
 * @module Users
 */
class Users_Exception_AlreadyLinked extends Q_Exception
{
	/**
	 * An exception raised when a platform account is already linked to another user
	 * @class Users_Exception_AlreadyLinked
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $platform
	 * @param {string} $xid
	 */
};

Q_Exception::add(
	'Users_Exception_AlreadyLinked',
	'This {{platform}} account is already linked to another user'
);
