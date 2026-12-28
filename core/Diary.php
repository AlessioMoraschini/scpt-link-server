<?php
/*
 * SCPT Link Server - the connection diary: why people do not reach each other, for whoever runs the server. Off unless turned on, until
 * the moment in the setting diary_until.
 *
 * No address, name, user name, key, handle, token or content is written. A person or a meeting is a short code made with a random
 * secret of the day, which is deleted the day after: lines of one day can be put together, those of two days cannot.
 * Lines are deleted after the time in the settings (diary_keep) and, when they take too much room (diary_max_mb), from the oldest.
 */

namespace ScptLink;

final class Diary {

	/** The same event of the same person within this time is one line with a count */
	const GROUP = 600;
	/** What a line takes in the database, indexes included, estimated high */
	const LINE_BYTES = 500;
	const LIMIT_MB = 500;
	/** The room is measured once every so many new lines */
	const MEASURE_EVERY = 200;
	/** A side that says nothing for this long has gone: what comes later is another meeting */
	const SILENCE = 60;

	private $db;
	private $t;
	private $cfg;

	public function __construct(Db $db, array $tables, Config $cfg) {
		$this->db = $db;
		$this->t = $tables;
		$this->cfg = $cfg;
	}

	public function isOn($now) {
		return $this->cfg->int('diary_until') > $now && $this->cfg->int('diary_keep') !== 0;
	}

	/** Lines older than this are not shown and are deleted; 0 = none */
	private function oldest($now) {
		$keep = $this->cfg->int('diary_keep');
		return $keep < 0 ? 0 : $now - $keep;
	}

	/** How long lines are kept, in words */
	public static function keepText($seconds, $italian = false) {
		if ($seconds < 0) {
			return $italian ? 'fino a cancellazione manuale' : 'until they are deleted by hand';
		}
		if ($seconds < 172800) {
			return max(1, intdiv($seconds, 3600)) . ($seconds < 7200 ? ($italian ? ' ora' : ' hour') : ($italian ? ' ore' : ' hours'));
		}
		return intdiv($seconds, 86400) . ($italian ? ' giorni' : ' days');
	}

	/** Deletes the oldest lines when there are more than the room allows, a tenth more than needed so that it is not done at every line */
	public function trim() {
		$max = max(10, (int) (max(1, min(self::LIMIT_MB, $this->cfg->int('diary_max_mb'))) * 1048576 / self::LINE_BYTES));
		$this->trimTo((int) ($max * 0.75), (int) ($max * 0.25));
	}

	/** @param int $lines calls and errors, @param int $meetings meetings that may stay */
	public function trimTo($lines, $meetings) {
		foreach (array('diary' => $lines, 'diary_meet' => $meetings) as $n => $max) {
			$rows = $this->db->all("SELECT COUNT(*) AS c FROM {$this->t[$n]}");
			$excess = (int) $rows[0]['c'] - $max;
			if ($excess > 0) {
				$rows = $this->db->all("SELECT last FROM {$this->t[$n]} ORDER BY last LIMIT 1 OFFSET " . min((int) $rows[0]['c'] - 1, $excess + intdiv($max, 10)));
				$this->db->exec("DELETE FROM {$this->t[$n]} WHERE last < ?", array((int) $rows[0]['last']));
			}
		}
	}

	private function added() {
		if (mt_rand(1, self::MEASURE_EVERY) === 1) {
			$this->trim();
		}
	}

	/** Four letters and digits for a handle or a token, different every day */
	public function code($secretThing, $now) {
		$day = (int) gmdate('Ymd', $now);
		$rows = $this->db->all("SELECT secret FROM {$this->t['diary_salt']} WHERE dy = ?", array($day));
		if (!$rows) {
			$this->db->exec("DELETE FROM {$this->t['diary_salt']} WHERE dy <> ?", array($day));
			$this->db->insertIgnore($this->t['diary_salt'], array('dy' => $day, 'secret' => bin2hex(random_bytes(16))));
			$rows = $this->db->all("SELECT secret FROM {$this->t['diary_salt']} WHERE dy = ?", array($day));
		}
		return substr(hash_hmac('sha256', $secretThing, $rows[0]['secret']), 0, 6);
	}

	/**
	 * @param string $who    handle or token of the caller, '' when not known; only its code of the day is kept
	 * @param string $what   the call: presence, lookup, pipe...
	 * @param string $result 'ok' or the code of an error
	 * @param string $detail words of ours, never something the caller sent
	 */
	public function line($who, $what, $result, $detail, $now) {
		$code = $who === '' ? '' : $this->code($who, $now);
		$start = intdiv($now, self::GROUP) * self::GROUP;
		$k = substr(hash('sha256', implode('|', array($start, $code, $what, $result, $detail))), 0, 32);
		if ($this->db->exec("UPDATE {$this->t['diary']} SET n = n + 1, last = ? WHERE k = ?", array($now, $k)) > 0) {
			return;
		}
		$this->db->insertIgnore($this->t['diary'], array('k' => $k, 'first' => $now, 'last' => $now, 'who' => $code, 'what' => $what,
			'result' => substr($result, 0, 32), 'detail' => substr($detail, 0, 80), 'n' => 1));
		$this->added();
	}

	/** Side 0 or 1 called the pipe; $bytes = what it sent (0 = it only listened), $closing = it left */
	public function meeting($token, $side, $bytes, $closing, $now) {
		$code = $this->code($token, $now);
		$rows = $this->db->all("SELECT id FROM {$this->t['diary_meet']} WHERE who = ? AND closed = -1 AND last >= ? ORDER BY id DESC LIMIT 1",
			array($code, $now - self::SILENCE));
		if (!$rows) {
			if ($closing) {
				return; // the second one that leaves: the meeting is over already
			}
			$this->db->exec("INSERT INTO {$this->t['diary_meet']} (who, started, last) VALUES (?, ?, ?)", array($code, $now, $now));
			$id = $this->db->lastInsertId();
			$this->added();
		} else {
			$id = $rows[0]['id'];
		}
		$side = $side === 1 ? 1 : 0;
		$this->db->exec("UPDATE {$this->t['diary_meet']} SET last = ?, came$side = CASE WHEN came$side = 0 THEN ? ELSE came$side END, sent$side = sent$side + ?,
			bytes = bytes + ?, closed = ? WHERE id = ?", array($now, $now, $bytes > 0 ? 1 : 0, $bytes, $closing ? $side : -1, $id));
	}

	public function cleanup($now) {
		$this->db->exec("DELETE FROM {$this->t['diary']} WHERE last < ?", array($this->oldest($now)));
		$this->db->exec("DELETE FROM {$this->t['diary_meet']} WHERE last < ?", array($this->oldest($now)));
		$this->trim();
		$this->db->exec("DELETE FROM {$this->t['diary_salt']} WHERE dy <> ?", array((int) gmdate('Ymd', $now)));
	}

	public function clear() {
		foreach (array('diary', 'diary_meet', 'diary_salt') as $n) {
			$this->db->exec("DELETE FROM {$this->t[$n]}");
		}
	}

	public function lines($now) {
		return $this->db->all("SELECT * FROM {$this->t['diary']} WHERE last >= ? ORDER BY last DESC, first DESC LIMIT 200", array($this->oldest($now)));
	}

	public function meetings($now) {
		return $this->db->all("SELECT * FROM {$this->t['diary_meet']} WHERE last >= ? ORDER BY id DESC LIMIT 100", array($this->oldest($now)));
	}

	/** What happened in a meeting, as far as the server can tell from who came and how many pieces passed */
	public static function verdict(array $m, $now) {
		$over = (int) $m['closed'] !== -1 || (int) $m['last'] < $now - self::SILENCE;
		$sent0 = (int) $m['sent0'];
		$sent1 = (int) $m['sent1'];
		if ((int) $m['came0'] === 0 || (int) $m['came1'] === 0) {
			$who = (int) $m['came0'] === 0 ? 'the answering side' : 'the calling side';
			return $over ? 'Only ' . $who . ' came: the other one never arrived' : 'Waiting: only ' . $who . ' is here';
		}
		// after the check of the keys the two sides send greeting, name and settings: from the third piece each they are talking
		if ($sent0 >= 3 && $sent1 >= 3) {
			return $over ? 'Connected, then ended' : 'Connected';
		}
		if (!$over) {
			return 'Both here, checking the keys';
		}
		if ($sent0 === 0) {
			return 'Both came, but the calling side sent nothing';
		}
		return $sent1 === 0 ? 'The answering side did not recognise the caller, or stopped' : 'Stopped while checking the keys';
	}

	/** Plain words for the results, with what to do */
	public static function explain($what, $result) {
		$words = array(
			'busy' => 'Too many chats at the same time (see Settings): the app tries again by itself',
			'code_missing' => 'The app sends no access code: write it in its server settings',
			'code_wrong' => 'The access code in the app is not one of this server',
			'code_off' => 'The personal access code was turned off by the operator',
			'code_expired' => 'The personal access code has expired',
			'rate_limited' => 'Too many requests in a minute: see "Requests per minute" in the settings',
			'clock' => 'The clock of that device is wrong',
			'username_taken' => 'The user name chosen belongs to somebody else',
			'bad_username' => 'The user name is not valid (3-24 characters: a-z A-Z 0-9 . _ -)',
			'bad_signature' => 'The signature is not valid, or the device had not announced itself first',
			'stale' => 'A newer update was already here: two copies of the same chat may be open',
			'full' => 'The server reached the maximum number of users',
			'unknown' => 'The contact looked for has never been on this server',
			'not_listed' => 'The contact looked for has not turned the server on for this chat',
			'offline' => 'The contact looked for is on this server, but not now',
			'online' => 'The contact looked for is online: a meeting should follow',
			'unknown_user' => 'Nobody with that name can be invited here',
			'no_name' => 'Who invites by name needs a user name too',
			'invites_full' => 'Too many invites are already waiting for that person',
			'pipe_full' => 'That meeting carried too much data: the apps open a new one',
			'server_error' => 'An error of this server: the detail says where',
			'not_found' => 'A call this server does not know',
		);
		if ($result === 'ok') {
			return $what === 'presence' ? 'The device announced itself' : 'Done';
		}
		return isset($words[$result]) ? $words[$result] : 'Refused: ' . str_replace('_', ' ', $result);
	}
}
