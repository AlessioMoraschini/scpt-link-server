<?php
/*
 * SCPT Link Server - who may use it: everybody, who has the code of the server, or the people on the list, each with their own code.
 * The list is part of the settings, so it is read at the door without the database. Only the hash of a code is kept: the code
 * itself is shown once, when it is made.
 */

namespace ScptLink;

final class Access {

	/** Values of access_mode: the one code of the server (open when there is none), that code or a personal one, only personal ones */
	const SHARED = 0;
	const BOTH = 1;
	const PEOPLE = 2;

	const PEOPLE_MAX = 1000;

	public static function required(Config $cfg) {
		return $cfg->int('access_mode') !== self::SHARED || $cfg->get('access_code') !== '';
	}

	/** @return string 'ok', or why not: 'code_missing', 'code_wrong', 'code_off', 'code_expired' */
	public static function check(Config $cfg, array $headers, $now) {
		if (!self::required($cfg)) {
			return 'ok';
		}
		$sent = isset($headers['x-scpt-code']) ? (string) $headers['x-scpt-code'] : '';
		if ($sent === '') {
			return 'code_missing';
		}
		$mode = $cfg->int('access_mode');
		$shared = $cfg->get('access_code');
		if ($mode !== self::PEOPLE && $shared !== '' && hash_equals($shared, $sent)) {
			return 'ok';
		}
		$people = $cfg->get('access_people');
		$key = self::hash($sent);
		if ($mode === self::SHARED || !isset($people[$key]) || !is_array($people[$key])) {
			return 'code_wrong';
		}
		return self::state($people[$key], $now);
	}

	/** @return string 'ok', 'code_off' or 'code_expired' */
	public static function state(array $person, $now) {
		if (!empty($person['off'])) {
			return 'code_off';
		}
		return !empty($person['expires']) && $now >= (int) $person['expires'] ? 'code_expired' : 'ok';
	}

	/** Name under which a code is kept. The codes are long and random: a plain hash cannot be turned back. */
	public static function hash($code) {
		return hash('sha256', 'scpt-code|' . $code);
	}

	/** How many can come in now with a code of their own */
	public static function active(array $people, $now) {
		$n = 0;
		foreach ($people as $p) {
			$n += is_array($p) && self::state($p, $now) === 'ok' ? 1 : 0;
		}
		return $n;
	}

	/** Adds a person. @return string the code, to be shown once; '' when the list is full */
	public static function add(array &$people, $name, $now, $days = 0) {
		if (count($people) >= self::PEOPLE_MAX) {
			return '';
		}
		$code = bin2hex(random_bytes(16));
		$people[self::hash($code)] = array('name' => (string) $name, 'created' => (int) $now, 'expires' => $days > 0 ? $now + $days * 86400 : 0, 'off' => 0);
		return $code;
	}

	/** Another code for the same person: the old one stops working. @return string the new code, '' when there is nobody */
	public static function renew(array &$people, $key) {
		if (!isset($people[$key])) {
			return '';
		}
		$code = bin2hex(random_bytes(16));
		$people[self::hash($code)] = $people[$key];
		unset($people[$key]);
		return $code;
	}
}
