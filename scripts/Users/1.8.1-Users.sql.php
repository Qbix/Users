<?php

/**
 * Users plugin 1.8.1 — bind an intent to the first session that accepts it.
 *
 * Adds intent.acceptedBySessionId. A completed intent may then be accepted
 * again only by the session that first claimed it (anti-replay), while the
 * same deterministic Telegram session -- shared by the bot /start and the
 * Mini App for one (appId, xid) -- keeps working across its two steps.
 */
function Users_1_8_1_addAcceptedBySessionId()
{
	$db = Users::db();
	$table = Users_Intent::table();
	switch ($db->dbms()) {
		case 'mysql':
			$db->rawQuery("ALTER TABLE $table ADD COLUMN `acceptedBySessionId` varbinary(255) DEFAULT NULL")->execute();
			$db->rawQuery("CREATE INDEX `acceptedBySessionId` ON $table (`acceptedBySessionId`)")->execute();
			break;
		case 'postgres':
			$db->rawQuery("ALTER TABLE $table ADD COLUMN acceptedBySessionId BYTEA DEFAULT NULL")->execute();
			$db->rawQuery("CREATE INDEX IF NOT EXISTS idx_acceptedBySessionId ON $table (acceptedBySessionId)")->execute();
			break;
		default: // sqlite
			$db->rawQuery("ALTER TABLE $table ADD COLUMN acceptedBySessionId TEXT DEFAULT NULL")->execute();
			$db->rawQuery("CREATE INDEX IF NOT EXISTS idx_acceptedBySessionId ON $table (acceptedBySessionId)")->execute();
			break;
	}
	echo "Added acceptedBySessionId to the intent table" . PHP_EOL;
}

Users_1_8_1_addAcceptedBySessionId();
