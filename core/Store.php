<?php
/*
 * SCPT Link Server - every query of the server. Plain SQL, common to MySQL/MariaDB and SQLite, always with placeholders;
 * numbers that go in LIMIT are cast to int and written in the statement (emulated prepares quote bound values).
 */

namespace ScptLink;

final class Store {

	/** @var Db */
	private $db;
	/** @var array table names */
	private $t;
	/** @var Config */
	private $cfg;

	public function __construct(Db $db, $prefix, Config $cfg) {
		$this->db = $db;
		$this->t = Schema::names($prefix);
		$this->cfg = $cfg;
	}

	public function install() {
		Schema::install($this->db, substr($this->t['users'], 0, -strlen('users')));
	}

	// ----------------------------------------------------------------------------------------------- users

	public function diary() {
		return new Diary($this->db, $this->t, $this->cfg);
	}

	public function user($handle) {
		$rows = $this->db->all("SELECT * FROM {$this->t['users']} WHERE handle = ?", array($handle));
		return $rows ? $rows[0] : null;
	}

	/** Capital letters are kept as written but do not make another name: "Mario" and "mario" are the same person */
	public function userByName($username) {
		$rows = $this->db->all("SELECT * FROM {$this->t['users']} WHERE LOWER(username) = ?", array(strtolower($username)));
		return $rows ? $rows[0] : null;
	}

	public function countUsers() {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['users']}");
		return (int) $rows[0]['c'];
	}

	public function onlineCount($now) {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['users']} WHERE last_seen >= ?",
			array($now - $this->cfg->int('online_window')));
		return (int) $rows[0]['c'];
	}

	public function activeSince($since) {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['users']} WHERE last_seen >= ?", array($since));
		return (int) $rows[0]['c'];
	}

	/**
	 * Creates or updates one user. Fields: handle, pubkey, username (string|null), name, app, allow, sig_ts.
	 *
	 * @return string 'created', 'updated', 'username_taken' or 'full'
	 */
	public function saveUser(array $u, $now) {
		$existing = $this->user($u['handle']);
		if ($u['username'] !== null) {
			$owner = $this->userByName($u['username']);
			if ($owner !== null && $owner['handle'] !== $u['handle']) {
				return 'username_taken';
			}
		}
		if ($existing === null) {
			if ($this->countUsers() >= $this->cfg->int('max_users')) {
				return 'full';
			}
			$inserted = $this->db->insertIgnore($this->t['users'], array(
				'handle' => $u['handle'], 'pubkey' => $u['pubkey'], 'username' => $u['username'], 'name' => $u['name'],
				'app' => $u['app'], 'allow_list' => $u['allow'],
				'sig_ts' => $u['sig_ts'], 'first_seen' => $now, 'last_seen' => $now, 'updates' => 1,
			));
			if ($inserted) {
				return 'created';
			}
			// lost a race: either the handle appeared meanwhile, or the name was taken between the check and the insert
			if ($this->user($u['handle']) === null) {
				return 'username_taken';
			}
		}
		try {
			$this->db->exec("UPDATE {$this->t['users']} SET username = ?, name = ?, app = ?, allow_list = ?,
				sig_ts = ?, last_seen = ?, updates = updates + 1 WHERE handle = ?",
				array($u['username'], $u['name'], $u['app'], $u['allow'], $u['sig_ts'], $now, $u['handle']));
		} catch (\Exception $e) {
			$owner = $u['username'] === null ? null : $this->userByName($u['username']);
			if ($owner !== null && $owner['handle'] !== $u['handle']) {
				return 'username_taken';
			}
			throw $e;
		}
		return 'updated';
	}

	/** Forgets the user entirely (name and key included) */
	public function deleteUser($handle) {
		$this->db->exec("DELETE FROM {$this->t['sealed']} WHERE owner = ?", array($handle));
		$this->db->exec("DELETE FROM {$this->t['invites']} WHERE owner = ? OR for_handle = ?", array($handle, $handle));
		$this->db->exec("DELETE FROM {$this->t['calls']} WHERE owner = ? OR for_handle = ?", array($handle, $handle));
		return $this->db->exec("DELETE FROM {$this->t['users']} WHERE handle = ?", array($handle)) > 0;
	}

	public function usersList($limit) {
		return $this->db->all("SELECT handle, username, name, app, first_seen, last_seen, updates FROM {$this->t['users']}
			ORDER BY last_seen DESC LIMIT " . (int) $limit);
	}

	/** Replaces the sealed addresses of {@code $owner}: for_handle => blob (the server cannot read them) */
	public function setSealed($owner, array $blobs, $expires) {
		$this->db->exec("DELETE FROM {$this->t['sealed']} WHERE owner = ?", array($owner));
		foreach ($blobs as $for => $blob) {
			$this->db->insertIgnore($this->t['sealed'], array('owner' => $owner, 'for_handle' => $for, 'box' => $blob, 'expires' => $expires));
		}
	}

	/** The sealed address {@code $owner} left for {@code $for}, or null */
	public function sealedFor($owner, $for, $now) {
		$rows = $this->db->all("SELECT box FROM {$this->t['sealed']} WHERE owner = ? AND for_handle = ? AND expires >= ?", array($owner, $for, $now));
		return $rows ? $rows[0]['box'] : null;
	}

	/** Replaces the contacts {@code $owner} is looking for and cannot reach: they learn it with their next presence update */
	public function setCalls($owner, array $handles, $now) {
		$this->db->exec("DELETE FROM {$this->t['calls']} WHERE owner = ?", array($owner));
		foreach ($handles as $for) {
			$this->db->insertIgnore($this->t['calls'], array('owner' => $owner, 'for_handle' => $for, 'at' => $now));
		}
	}

	/**
	 * What {@code $me} may know of these people, in three queries however many they are. Who does not list {@code $me} is left out, as
	 * if it did not exist.
	 */
	public function contactsOf($me, array $handles, $now) {
		$out = array();
		if (!$handles) {
			return $out;
		}
		$in = implode(', ', array_fill(0, count($handles), '?'));
		foreach ($this->db->all("SELECT handle, allow_list, last_seen FROM {$this->t['users']} WHERE handle IN ($in)", $handles) as $u) {
			if (in_array($me, explode(',', $u['allow_list']), true)) {
				$out[$u['handle']] = array('handle' => $u['handle'], 'online' => (int) $u['last_seen'] >= $now - $this->cfg->int('online_window'),
					'last_seen' => (int) $u['last_seen']);
			}
		}
		$args = array_merge($handles, array($me, $now));
		foreach ($this->db->all("SELECT owner, box FROM {$this->t['sealed']} WHERE owner IN ($in) AND for_handle = ? AND expires >= ?", $args) as $r) {
			if (isset($out[$r['owner']])) {
				$out[$r['owner']]['sealed'] = $r['box'];
			}
		}
		$args = array_merge($handles, array($me, $now - $this->cfg->int('online_window')));
		foreach ($this->db->all("SELECT owner, at FROM {$this->t['calls']} WHERE owner IN ($in) AND for_handle = ? AND at >= ?", $args) as $r) {
			if (isset($out[$r['owner']])) {
				$out[$r['owner']]['called'] = max(0, $now - (int) $r['at']);
			}
		}
		return array_values($out);
	}

	/**
	 * Keeps a sealed invite until its receiver picks it up; another one of the same sender takes its place.
	 *
	 * @return bool false when too many are waiting for that person
	 */
	public function putInvite($owner, $for, $blob, $now, $expires) {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['invites']} WHERE for_handle = ? AND owner <> ? AND expires >= ?", array($for, $owner, $now));
		if ((int) $rows[0]['c'] >= $this->cfg->int('invites_per_user_max')) {
			return false;
		}
		$this->dropInvite($owner, $for);
		$this->db->insertIgnore($this->t['invites'], array('for_handle' => $for, 'owner' => $owner, 'box' => $blob, 'created' => $now, 'expires' => $expires));
		return true;
	}

	public function dropInvite($owner, $for) {
		$this->db->exec("DELETE FROM {$this->t['invites']} WHERE owner = ? AND for_handle = ?", array($owner, $for));
	}

	/** The invites waiting for that person, with who sent them */
	public function invitesFor($handle, $now) {
		return $this->db->all("SELECT i.owner, i.box, u.username, u.name FROM {$this->t['invites']} i JOIN {$this->t['users']} u ON u.handle = i.owner
			WHERE i.for_handle = ? AND i.expires >= ? ORDER BY i.created", array($handle, $now));
	}

	// ------------------------------------------------------------------------------------------- counters

	/** One more request in this minute for the key; true while it stays within the limit */
	public function hit($key, $now, $limit) {
		$minute = intdiv($now, 60);
		$k = substr($key, 0, 80);
		if ($this->db->exec("UPDATE {$this->t['rate']} SET n = n + 1 WHERE k = ? AND mn = ?", array($k, $minute)) === 0) {
			if (!$this->db->insertIgnore($this->t['rate'], array('k' => $k, 'mn' => $minute, 'n' => 1))) {
				$this->db->exec("UPDATE {$this->t['rate']} SET n = n + 1 WHERE k = ? AND mn = ?", array($k, $minute));
			}
		}
		$rows = $this->db->all("SELECT n FROM {$this->t['rate']} WHERE k = ? AND mn = ?", array($k, $minute));
		return !$rows || (int) $rows[0]['n'] <= $limit;
	}

	public function bump($metric, $by, $now) {
		$hour = intdiv($now, 3600) * 3600;
		if ($this->db->exec("UPDATE {$this->t['stats']} SET val = val + ? WHERE hr = ? AND metric = ?", array($by, $hour, $metric)) === 0) {
			if (!$this->db->insertIgnore($this->t['stats'], array('hr' => $hour, 'metric' => $metric, 'val' => $by))) {
				$this->db->exec("UPDATE {$this->t['stats']} SET val = val + ? WHERE hr = ? AND metric = ?", array($by, $hour, $metric));
			}
		}
	}

	/** Keeps the highest value seen in the hour (used for the number of people online) */
	public function peak($metric, $value, $now) {
		$hour = intdiv($now, 3600) * 3600;
		if ($this->db->exec("UPDATE {$this->t['stats']} SET val = ? WHERE hr = ? AND metric = ? AND val < ?",
				array($value, $hour, $metric, $value)) === 0) {
			$this->db->insertIgnore($this->t['stats'], array('hr' => $hour, 'metric' => $metric, 'val' => $value));
		}
	}

	/** @return array[] rows hr, metric, val since the given time */
	public function statsSince($since) {
		return $this->db->all("SELECT hr, metric, val FROM {$this->t['stats']} WHERE hr >= ? ORDER BY hr", array(intdiv($since, 3600) * 3600));
	}

	// ----------------------------------------------------------------------------------------------- pipes

	public function pipeState($token) {
		$rows = $this->db->all("SELECT * FROM {$this->t['pipe_state']} WHERE token = ?", array($token));
		return $rows ? $rows[0] : null;
	}

	/** Marks this side as present; true when the pipe did not exist before */
	public function pipeTouch($token, $side, $now) {
		$isNew = $this->db->insertIgnore($this->t['pipe_state'], array('token' => $token, 'created' => $now, 'last_activity' => $now));
		$this->db->exec("UPDATE {$this->t['pipe_state']} SET seen$side = ?, last_activity = ? WHERE token = ?", array($now, $now, $token));
		return $isNew;
	}

	/**
	 * Like pipeTouch, for a request that comes from the client: a side that had closed starts again from nothing. The two sides
	 * always meet with the same token until they succeed, so what a failed attempt left must not stop the next one.
	 */
	public function pipeEnter($token, $side, $now) {
		$isNew = $this->pipeTouch($token, $side, $now);
		$state = $this->pipeState($token);
		if ($state !== null && (int) $state['closed' . $side] === 1) {
			$this->pipeClear($token, $side);
			$this->db->exec("UPDATE {$this->t['pipe_state']} SET closed$side = 0 WHERE token = ?", array($token));
		}
		return $isNew;
	}

	private function pipeClear($token, $side) {
		$this->db->exec("DELETE FROM {$this->t['pipes']} WHERE token = ? AND side = ?", array($token, $side));
	}

	/** false when that chunk was already there (a retry) */
	public function pipePut($token, $side, $seq, $data, $now) {
		if ($seq === 1) {
			// another first chunk: this side begins again without having closed (the app was killed, the network went away)
			$first = $this->db->all("SELECT data FROM {$this->t['pipes']} WHERE token = ? AND side = ? AND seq = 1", array($token, $side));
			if (!$first || $first[0]['data'] !== $data) {
				$this->pipeClear($token, $side);
			}
		}
		$inserted = $this->db->insertIgnore($this->t['pipes'], array('token' => $token, 'side' => $side, 'seq' => $seq, 'data' => $data, 'created' => $now));
		if ($inserted) {
			$this->db->exec("UPDATE {$this->t['pipe_state']} SET chunks = chunks + 1, bytes = bytes + ? WHERE token = ?", array(strlen($data), $token));
		}
		return $inserted;
	}

	public function pipeChunks($token, $fromSide, $after, $limit) {
		return $this->db->all("SELECT seq, data FROM {$this->t['pipes']} WHERE token = ? AND side = ? AND seq > ? ORDER BY seq LIMIT " . (int) $limit,
			array($token, $fromSide, $after));
	}

	public function pipeAck($token, $fromSide, $upto) {
		$this->db->exec("DELETE FROM {$this->t['pipes']} WHERE token = ? AND side = ? AND seq <= ?", array($token, $fromSide, $upto));
	}

	public function pipeClose($token, $side, $now) {
		$this->db->exec("UPDATE {$this->t['pipe_state']} SET closed$side = 1, last_activity = ? WHERE token = ?", array($now, $token));
	}

	/** Chats where both sides are there: an invite that waits, or somebody who waits alone, takes no room */
	public function pipesActive($now) {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['pipe_state']} WHERE seen0 >= ? AND seen1 >= ? AND closed0 = 0 AND closed1 = 0",
			array($now - 60, $now - 60));
		return (int) $rows[0]['c'];
	}

	// --------------------------------------------------------------------------------------------- mailbox

	/** @return int|string id of the message, or 'box_full' / 'server_full' */
	public function mailPut($drop, $data, $now, $expires) {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['mailbox']} WHERE drop_id = ?", array($drop));
		if ((int) $rows[0]['c'] >= $this->cfg->int('mailbox_per_box_max')) {
			return 'box_full';
		}
		if ($this->mailBytes() + strlen($data) > $this->cfg->int('mailbox_total_max')) {
			return 'server_full';
		}
		$this->db->exec("INSERT INTO {$this->t['mailbox']} (drop_id, data, size, created, expires) VALUES (?, ?, ?, ?, ?)",
			array($drop, $data, strlen($data), $now, $expires));
		return $this->db->lastInsertId();
	}

	public function mailList($drop, $after, $limit, $now) {
		return $this->db->all("SELECT id, data, created FROM {$this->t['mailbox']} WHERE drop_id = ? AND id > ? AND expires >= ?
			ORDER BY id LIMIT " . (int) $limit, array($drop, $after, $now));
	}

	public function mailAck($drop, $upto) {
		return $this->db->exec("DELETE FROM {$this->t['mailbox']} WHERE drop_id = ? AND id <= ?", array($drop, $upto));
	}

	public function mailBytes() {
		$rows = $this->db->all("SELECT COALESCE(SUM(size), 0) AS s FROM {$this->t['mailbox']}");
		return (int) $rows[0]['s'];
	}

	public function mailCount() {
		$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t['mailbox']}");
		return (int) $rows[0]['c'];
	}

	// ---------------------------------------------------------------------------------------- maintenance

	public function cleanup($now) {
		$this->db->exec("DELETE FROM {$this->t['pipes']} WHERE created < ?", array($now - $this->cfg->int('pipe_ttl')));
		$this->db->exec("DELETE FROM {$this->t['pipe_state']} WHERE last_activity < ?", array($now - $this->cfg->int('pipe_ttl')));
		$this->db->exec("DELETE FROM {$this->t['mailbox']} WHERE expires < ?", array($now));
		$this->db->exec("DELETE FROM {$this->t['rate']} WHERE mn < ?", array(intdiv($now, 60) - 60));
		$this->db->exec("DELETE FROM {$this->t['sealed']} WHERE expires < ?", array($now));
		$this->db->exec("DELETE FROM {$this->t['invites']} WHERE expires < ?", array($now));
		$this->db->exec("DELETE FROM {$this->t['calls']} WHERE at < ?", array($now - $this->cfg->int('online_window')));
		$this->db->exec("DELETE FROM {$this->t['users']} WHERE last_seen < ?", array($now - $this->cfg->int('user_retention_days') * 86400));
		$this->db->exec("DELETE FROM {$this->t['stats']} WHERE hr < ?", array($now - $this->cfg->int('stats_retention_days') * 86400));
		$this->diary()->cleanup($now);
	}
}
