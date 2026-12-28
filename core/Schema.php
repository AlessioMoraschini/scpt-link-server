<?php
/*
 * SCPT Link Server - tables. Times are unix seconds (UTC). Blobs are stored as base64 text so every driver and
 * character set treats them the same.
 */

namespace ScptLink;

final class Schema {

	const VERSION = 1;

	/** Names of the tables with the prefix applied */
	public static function names($prefix) {
		$names = array();
		foreach (array('users', 'pipes', 'pipe_state', 'letters', 'sealed', 'invites', 'calls', 'rate', 'stats', 'diary', 'diary_meet', 'diary_salt') as $n) {
			$names[$n] = $prefix . $n;
		}
		return $names;
	}

	/** @return string[] CREATE statements, safe to run again */
	public static function statements($prefix, $driver, $charset = 'utf8mb4') {
		$t = self::names($prefix);
		$sqlite = $driver === 'sqlite';
		$id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
		$long = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
		$tail = $sqlite ? '' : " ENGINE=InnoDB DEFAULT CHARSET=$charset";
		$s = array();
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['users']} (
			handle VARCHAR(32) NOT NULL PRIMARY KEY,
			pubkey VARCHAR(160) NOT NULL,
			username VARCHAR(32) NULL,
			name VARCHAR(80) NOT NULL DEFAULT '',
			app VARCHAR(40) NOT NULL DEFAULT '',
			allow_list TEXT NOT NULL,
			sig_ts BIGINT NOT NULL DEFAULT 0,
			first_seen BIGINT NOT NULL,
			last_seen BIGINT NOT NULL,
			updates INT NOT NULL DEFAULT 0
		)$tail";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['sealed']} (
			owner VARCHAR(32) NOT NULL,
			for_handle VARCHAR(32) NOT NULL,
			box VARCHAR(400) NOT NULL,
			expires BIGINT NOT NULL,
			PRIMARY KEY (owner, for_handle)
		)$tail";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['invites']} (
			for_handle VARCHAR(32) NOT NULL,
			owner VARCHAR(32) NOT NULL,
			box TEXT NOT NULL,
			created BIGINT NOT NULL,
			expires BIGINT NOT NULL,
			PRIMARY KEY (for_handle, owner)
		)$tail";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['calls']} (
			owner VARCHAR(32) NOT NULL,
			for_handle VARCHAR(32) NOT NULL,
			at BIGINT NOT NULL,
			PRIMARY KEY (owner, for_handle)
		)$tail";
		$s[] = "CREATE UNIQUE INDEX IF NOT EXISTS {$t['users']}_username ON {$t['users']} (username)";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['users']}_seen ON {$t['users']} (last_seen)";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['pipes']} (
			token VARCHAR(64) NOT NULL,
			side INT NOT NULL,
			seq INT NOT NULL,
			data $long NOT NULL,
			created BIGINT NOT NULL,
			PRIMARY KEY (token, side, seq)
		)$tail";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['pipes']}_created ON {$t['pipes']} (created)";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['pipe_state']} (
			token VARCHAR(64) NOT NULL PRIMARY KEY,
			created BIGINT NOT NULL,
			last_activity BIGINT NOT NULL,
			seen0 BIGINT NOT NULL DEFAULT 0,
			seen1 BIGINT NOT NULL DEFAULT 0,
			closed0 INT NOT NULL DEFAULT 0,
			closed1 INT NOT NULL DEFAULT 0,
			chunks INT NOT NULL DEFAULT 0,
			bytes BIGINT NOT NULL DEFAULT 0
		)$tail";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['pipe_state']}_activity ON {$t['pipe_state']} (last_activity)";
		$s[] = "DROP TABLE IF EXISTS {$prefix}mailbox"; // before 0.1.5; no app ever left anything there
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['letters']} (
			id $id,
			drop_id VARCHAR(64) NOT NULL,
			tag VARCHAR(32) NOT NULL,
			owner VARCHAR(32) NOT NULL,
			data $long NOT NULL,
			size INT NOT NULL,
			expires BIGINT NOT NULL
		)$tail";
		$s[] = "CREATE UNIQUE INDEX IF NOT EXISTS {$t['letters']}_drop ON {$t['letters']} (drop_id, tag)";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['letters']}_owner ON {$t['letters']} (owner, size)";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['letters']}_expires ON {$t['letters']} (expires)";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['rate']} (
			k VARCHAR(80) NOT NULL,
			mn BIGINT NOT NULL,
			n INT NOT NULL DEFAULT 0,
			PRIMARY KEY (k, mn)
		)$tail";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['stats']} (
			hr BIGINT NOT NULL,
			metric VARCHAR(24) NOT NULL,
			val BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (hr, metric)
		)$tail";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['diary']} (
			k VARCHAR(32) NOT NULL PRIMARY KEY,
			first BIGINT NOT NULL,
			last BIGINT NOT NULL,
			who VARCHAR(8) NOT NULL DEFAULT '',
			what VARCHAR(16) NOT NULL,
			result VARCHAR(32) NOT NULL,
			detail VARCHAR(80) NOT NULL DEFAULT '',
			n INT NOT NULL DEFAULT 1
		)$tail";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['diary_meet']} (
			id $id,
			who VARCHAR(8) NOT NULL,
			started BIGINT NOT NULL,
			last BIGINT NOT NULL,
			came0 BIGINT NOT NULL DEFAULT 0,
			came1 BIGINT NOT NULL DEFAULT 0,
			sent0 INT NOT NULL DEFAULT 0,
			sent1 INT NOT NULL DEFAULT 0,
			bytes BIGINT NOT NULL DEFAULT 0,
			closed INT NOT NULL DEFAULT -1
		)$tail";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['diary']}_last ON {$t['diary']} (last)";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['diary_meet']}_last ON {$t['diary_meet']} (last)";
		$s[] = "CREATE INDEX IF NOT EXISTS {$t['diary_meet']}_who ON {$t['diary_meet']} (who, last)";
		$s[] = "CREATE TABLE IF NOT EXISTS {$t['diary_salt']} (
			dy BIGINT NOT NULL PRIMARY KEY,
			secret VARCHAR(32) NOT NULL
		)$tail";
		if (!$sqlite) {
			// MySQL has no CREATE INDEX IF NOT EXISTS: the indexes are created and an existing one is not an error
			foreach ($s as $i => $sql) {
				if (strpos($sql, 'CREATE UNIQUE INDEX IF NOT EXISTS') === 0 || strpos($sql, 'CREATE INDEX IF NOT EXISTS') === 0) {
					$s[$i] = str_replace('INDEX IF NOT EXISTS', 'INDEX', $sql);
				}
			}
		}
		return $s;
	}

	/** Creates the tables; on MySQL an index that already exists is skipped */
	public static function install(Db $db, $prefix, $charset = 'utf8mb4') {
		foreach (self::statements($prefix, $db->driver(), $charset) as $sql) {
			try {
				$db->exec($sql);
			} catch (\Exception $e) {
				$isIndex = strpos($sql, 'INDEX') !== false && strpos($sql, 'CREATE TABLE') === false;
				if (!$isIndex || stripos($e->getMessage(), 'Duplicate key name') === false) {
					throw $e;
				}
			}
		}
	}
}
