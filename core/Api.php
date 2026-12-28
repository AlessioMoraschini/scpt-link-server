<?php
/*
 * SCPT Link Server - the protocol (see docs/PROTOCOL.md). Pure logic: no globals, no output, no WordPress. The adapters
 * (standalone/index.php, the WordPress plugin) turn a real request into handle() and the answer into a real response.
 *
 * The server only routes: it sees public keys, names the users chose, addresses, opaque ciphertext and sizes. It holds no
 * key and cannot read a message.
 */

namespace ScptLink;

final class Api {

	const PROTOCOL = 1;
	const VERSION = '0.1.4';
	/** Signed requests older/newer than this (milliseconds) are refused */
	const CLOCK_SKEW_MS = 300000;

	/** @var Store */
	private $store;
	/** @var Config */
	private $cfg;
	private $clock;
	private $bell;
	private $autoCleanup = true;
	/** For the diary: who calls (a handle or a token) and a detail in words of ours */
	private $who = '';
	private $detail = '';
	private $result = 'ok';

	public function __construct(Store $store, Config $cfg, $clock = null) {
		$this->store = $store;
		$this->cfg = $cfg;
		$this->clock = $clock;
		$this->bell = new Bell('');
	}

	/** Where to say that something new waits in a pipe, so that polls without news need no database */
	public function setBell(Bell $bell) {
		$this->bell = $bell;
	}

	/** Tests drive the maintenance by hand */
	public function setAutoCleanup($on) {
		$this->autoCleanup = (bool) $on;
	}

	public function now() {
		return $this->clock === null ? time() : (int) call_user_func($this->clock);
	}

	/** Answers a call and, while the diary is on, writes how it went; the diary never stops an answer */
	public function handle($method, $route, array $query, array $body, array $headers, $ip) {
		$this->who = '';
		$this->detail = '';
		$this->result = 'ok';
		$answer = $this->answer($method, $route, $query, $body, $headers, $ip);
		try {
			$now = $this->now();
			$diary = $this->store->diary();
			if ($diary->isOn($now)) {
				$what = preg_match('#^/?v1/(info|presence|lookup|invite|forget|pipe|mailbox)(/|$)#', $route, $m) ? $m[1] : 'other';
				if ($answer[0] >= 400) {
					$diary->line($this->who, $what, $this->result === 'ok' ? $answer[1]['error'] : $this->result, $this->detail, $now);
				} elseif ($what === 'presence' || $what === 'lookup') {
					$diary->line($this->who, $what, $this->result, $this->detail, $now);
				} elseif ($what === 'pipe' && preg_match('#/([0-9a-f]{64})/([01])(/close)?/?$#', $route, $m)) {
					$bytes = strtoupper($method) === 'POST' && isset($body['data']) && empty($answer[1]['dup']) ? (int) (strlen($body['data']) * 3 / 4) : 0;
					$diary->meeting($m[1], (int) $m[2], $bytes, isset($m[3]), $now);
				}
			}
		} catch (\Throwable $e) {
			// the diary is a help for the operator, nothing more
		}
		return $answer;
	}

	/**
	 * @param string $method  GET or POST
	 * @param string $route   path after the base, e.g. /v1/presence
	 * @param array  $query   query string values
	 * @param array  $body    decoded JSON body (empty when none)
	 * @param array  $headers lower-case name => value
	 * @param string $ip      address of the caller (the adapter decides how far to trust proxy headers)
	 * @return array [int status, array body]
	 */
	private function answer($method, $route, array $query, array $body, array $headers, $ip) {
		$method = strtoupper($method);
		$route = '/' . trim($route, '/');
		$now = $this->now();
		$ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
		if ($this->autoCleanup && mt_rand(1, 200) === 1) {
			$this->store->cleanup($now);
			$this->bell->cleanup($now, $this->cfg->int('pipe_ttl'));
		}
		try {
			if ($route === '/v1/info' && $method === 'GET') {
				return $this->info($now);
			}
			if ($this->cfg->get('access_code') !== '') {
				$sent = isset($headers['x-scpt-code']) ? (string) $headers['x-scpt-code'] : '';
				if (!hash_equals($this->cfg->get('access_code'), $sent)) {
					$this->store->bump('denied', 1, $now);
					$this->result = $sent === '' ? 'code_missing' : 'code_wrong';
					return $this->error(401, 'access_code', 'A valid access code is needed');
				}
			}
			if (!$this->store->hit('ip:' . substr(hash('sha256', 'scpt-rate|' . gmdate('Ymd') . '|' . $ip), 0, 24), $now, $this->cfg->int('rate_ip'))) {
				$this->store->bump('ratelimited', 1, $now);
				return $this->error(429, 'rate_limited', 'Too many requests');
			}
			$this->store->bump('req', 1, $now);
			if ($method === 'POST' && $route === '/v1/presence') {
				return $this->presence($body, $ip, $now);
			}
			if ($method === 'POST' && $route === '/v1/lookup') {
				return $this->lookup($body, $now);
			}
			if ($method === 'POST' && ($route === '/v1/invite' || $route === '/v1/invite/done')) {
				return $this->invite($body, $route === '/v1/invite/done', $now);
			}
			if ($method === 'POST' && $route === '/v1/forget') {
				return $this->forget($body, $now);
			}
			if (preg_match('#^/v1/pipe/([0-9a-f]{64})/([01])(/close)?$#', $route, $m)) {
				$token = $m[1];
				$side = (int) $m[2];
				$this->who = $token;
				if (isset($m[3]) && $m[3] !== '') {
					return $method === 'POST' ? $this->pipeClose($token, $side, $now) : $this->error(405, 'method', 'Use POST');
				}
				if ($method === 'POST') {
					return $this->pipePut($token, $side, $body, $now);
				}
				if ($method === 'GET') {
					return $this->pipePoll($token, $side, $query, $now);
				}
				return $this->error(405, 'method', 'Use GET or POST');
			}
			if (preg_match('#^/v1/mailbox/(put|get|ack)/([0-9a-f]{64})$#', $route, $m)) {
				if ($m[1] === 'put' && $method === 'POST') {
					return $this->mailPut($m[2], $body, $now);
				}
				if ($m[1] === 'get' && $method === 'GET') {
					return $this->mailGet($m[2], $query, $now);
				}
				if ($m[1] === 'ack' && $method === 'POST') {
					return $this->mailAck($m[2], $body);
				}
				return $this->error(405, 'method', 'Wrong method for this call');
			}
			return $this->error(404, 'not_found', 'Unknown call');
		} catch (\Throwable $e) {
			// never the message: it may quote what was sent
			$this->detail = basename(str_replace('\\', '/', get_class($e))) . ' ' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
			return $this->error(500, 'server_error', 'The server could not complete the request');
		}
	}

	/** Housekeeping, called by the adapters now and then (cron) */
	public function maintenance() {
		$this->store->cleanup($this->now());
		$this->bell->cleanup($this->now(), $this->cfg->int('pipe_ttl'));
	}

	// ---------------------------------------------------------------------------------------------- info

	private function info($now) {
		return array(200, Front::info($this->cfg, '', $now));
	}

	// ------------------------------------------------------------------------------------------- directory

	private function presence(array $b, $ip, $now) {
		$der = Crypto::parseKey(isset($b['key']) ? $b['key'] : null);
		if ($der === null) {
			return $this->error(400, 'bad_key', 'The key must be an ECDSA P-256 public key');
		}
		$handle = Crypto::handleOf($der);
		if (!isset($b['handle']) || $b['handle'] !== $handle) {
			return $this->error(400, 'bad_handle', 'The handle must be derived from the key');
		}
		$this->who = $handle;
		$ts = $this->intOf(isset($b['ts']) ? $b['ts'] : null);
		$username = isset($b['username']) && is_string($b['username']) ? $b['username'] : '';
		$name = isset($b['name']) && is_string($b['name']) ? $b['name'] : '';
		$app = isset($b['app']) && is_string($b['app']) ? $b['app'] : '';
		$allow = isset($b['allow']) && is_string($b['allow']) ? $b['allow'] : '';
		$sealedText = isset($b['sealed']) && is_string($b['sealed']) ? $b['sealed'] : '';
		if ($ts === null) {
			return $this->error(400, 'bad_request', 'ts must be an integer');
		}
		if ($username !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,23}$/', $username)) {
			return $this->error(400, 'bad_username', 'A user name has 3-24 characters: a-z A-Z 0-9 . _ -');
		}
		if ($this->length($name) > 40 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
			return $this->error(400, 'bad_name', 'The name has at most 40 characters and no control characters');
		}
		if (strlen($app) > 40 || !preg_match('/^[A-Za-z0-9 ._-]*$/', $app)) {
			return $this->error(400, 'bad_app', 'Invalid application label');
		}
		$list = $allow === '' ? array() : explode(',', $allow);
		if (count($list) > 200 || count($list) !== count(array_unique($list))) {
			return $this->error(400, 'bad_allow', 'At most 200 distinct handles');
		}
		foreach ($list as $h) {
			if (!preg_match('/^[0-9a-f]{32}$/', $h)) {
				return $this->error(400, 'bad_allow', 'The allow list holds 32-digit hex handles');
			}
		}
		$this->detail = 'chats that use the server: ' . count($list) . ($username === '' ? '' : ', with a user name');
		// sealed = "handle:blob,handle:blob": the address of the sender for each contact, encrypted by the app for that contact only
		$sealed = array();
		foreach ($sealedText === '' ? array() : explode(',', $sealedText) as $entry) {
			$pair = explode(':', $entry, 2);
			if (count($pair) !== 2 || !in_array($pair[0], $list, true) || isset($sealed[$pair[0]]) || !preg_match('/^[A-Za-z0-9+\/=]{16,400}$/', $pair[1])) {
				return $this->error(400, 'bad_sealed', 'sealed holds handle:blob pairs for handles of the allow list');
			}
			$sealed[$pair[0]] = $pair[1];
		}
		// calling = the contacts the app is looking for and cannot reach
		$callingText = isset($b['calling']) && is_string($b['calling']) ? $b['calling'] : '';
		$calling = $callingText === '' ? array() : array_values(array_unique(explode(',', $callingText)));
		if (array_diff($calling, $list)) {
			return $this->error(400, 'bad_calling', 'calling holds handles of the allow list');
		}
		if (abs($now * 1000 - $ts) > self::CLOCK_SKEW_MS) {
			$this->detail = 'off by about ' . (int) round(abs($now * 1000 - $ts) / 60000) . ' minutes';
			return $this->error(400, 'clock', 'The time of the request is too far from the server time', array('time' => $now));
		}
		if (!$this->store->hit('pres:' . $handle, $now, $this->cfg->int('rate_presence'))) {
			$this->store->bump('ratelimited', 1, $now);
			return $this->error(429, 'rate_limited', 'Presence updates are limited');
		}
		$message = implode("\n", array('SCPT-LINK-PRESENCE-2', $handle, $ts, $username, $name, $app, hash('sha256', $allow), hash('sha256', $sealedText)));
		if (!Crypto::verify($der, $message, isset($b['sig']) ? $b['sig'] : null)) {
			$this->store->bump('denied', 1, $now);
			return $this->error(403, 'bad_signature', 'The signature does not match');
		}
		$existing = $this->store->user($handle);
		if ($existing !== null && $ts <= (int) $existing['sig_ts']) {
			return $this->error(409, 'stale', 'A newer update is already stored');
		}
		$result = $this->store->saveUser(array(
			'handle' => $handle,
			'pubkey' => $b['key'],
			'username' => $username === '' ? null : $username,
			'name' => $name,
			'app' => $app,
			'allow' => $allow,
			'sig_ts' => $ts,
		), $now);
		if ($result === 'username_taken') {
			return $this->error(409, 'username_taken', 'That user name belongs to somebody else');
		}
		if ($result === 'full') {
			return $this->error(503, 'full', 'The server cannot take more users');
		}
		$this->store->setSealed($handle, $sealed, $now + $this->cfg->int('ip_ttl'));
		$this->store->bump('presence', 1, $now);
		if ($result === 'created') {
			$this->store->bump('new_users', 1, $now);
		}
		$online = $this->store->onlineCount($now);
		if ($result === 'created' || mt_rand(1, 10) === 1) {
			$this->store->peak('online_max', $online, $now); // a sample is enough, and it is a write less for everybody
		}
		$out = array('ok' => true, 'handle' => $handle, 'created' => $result === 'created', 'seen' => $ip, 'time' => $now);
		if (!empty($b['contacts'])) {
			// everything the app would ask with one lookup for each contact, and how often to come back: less often when there is a crowd
			$this->store->setCalls($handle, $calling, $now);
			$out['contacts'] = $this->store->contactsOf($handle, $list, $now);
			$out['every'] = $online <= 200 ? 30 : 60;
		}
		foreach ($this->store->invitesFor($handle, $now) as $i) {
			$out['invites'][] = array('from' => $i['owner'], 'username' => (string) $i['username'], 'name' => $i['name'], 'blob' => $i['box']);
		}
		return array(200, $out);
	}

	private function lookup(array $b, $now) {
		$req = isset($b['req']) && is_string($b['req']) ? $b['req'] : '';
		$who = isset($b['who']) && is_string($b['who']) ? $b['who'] : '';
		$ts = $this->intOf(isset($b['ts']) ? $b['ts'] : null);
		if (!preg_match('/^[0-9a-f]{32}$/', $req) || $ts === null || !preg_match('/^([0-9a-f]{32}|[A-Za-z0-9][A-Za-z0-9._-]{2,23})$/', $who)) {
			return $this->error(400, 'bad_request', 'req, who and ts are needed');
		}
		if (abs($now * 1000 - $ts) > self::CLOCK_SKEW_MS) {
			$this->detail = 'off by about ' . (int) round(abs($now * 1000 - $ts) / 60000) . ' minutes';
			return $this->error(400, 'clock', 'The time of the request is too far from the server time', array('time' => $now));
		}
		$this->who = $req;
		if (!$this->store->hit('look:' . $req, $now, $this->cfg->int('rate_lookup'))) {
			$this->store->bump('ratelimited', 1, $now);
			return $this->error(429, 'rate_limited', 'Lookups are limited');
		}
		$me = $this->store->user($req);
		$der = $me === null ? null : Crypto::parseKey($me['pubkey']);
		$message = implode("\n", array('SCPT-LINK-LOOKUP-1', $req, $ts, $who));
		if ($der === null || !Crypto::verify($der, $message, isset($b['sig']) ? $b['sig'] : null)) {
			$this->store->bump('denied', 1, $now);
			return $this->error(403, 'bad_signature', 'Register first, then sign the lookup with the same key');
		}
		$this->store->bump('lookup', 1, $now);
		$target = preg_match('/^[0-9a-f]{32}$/', $who) ? $this->store->user($who) : $this->store->userByName($who);
		if ($target === null) {
			$this->result = 'unknown';
			return array(200, array('found' => false));
		}
		// only people the target lists (and the target itself) learn whether it is online: being on the server is a choice made per chat
		$allowed = $target['handle'] === $req || in_array($req, $target['allow_list'] === '' ? array() : explode(',', $target['allow_list']), true);
		$online = $allowed && (int) $target['last_seen'] >= $now - $this->cfg->int('online_window');
		$this->result = !$allowed ? 'not_listed' : ($online ? 'online' : 'offline');
		$this->detail = 'looks for ' . $this->diaryCode($target['handle'], $now);
		$out = array(
			'found' => true,
			'handle' => $target['handle'],
			'username' => $target['username'],
			'name' => $target['name'],
			'key' => $target['pubkey'],
			'online' => $online,
			'last_seen' => $allowed ? (int) $target['last_seen'] : 0,
		);
		$sealed = $this->store->sealedFor($target['handle'], $req, $now);
		if ($sealed !== null) {
			$out['sealed'] = $sealed;
		}
		return array(200, $out);
	}

	/**
	 * Leaves a sealed invite for somebody who chose a user name, or ($done) removes one that was received. The receiver gets it with the
	 * answer to its next presence update.
	 */
	private function invite(array $b, $done, $now) {
		$req = isset($b['req']) && is_string($b['req']) ? $b['req'] : '';
		$who = isset($b['who']) && is_string($b['who']) ? $b['who'] : '';
		$ts = $this->intOf(isset($b['ts']) ? $b['ts'] : null);
		$ttl = $done ? 0 : $this->intOf(isset($b['ttl']) ? $b['ttl'] : null);
		$blob = !$done && isset($b['blob']) && is_string($b['blob']) ? $b['blob'] : '';
		if (!preg_match('/^[0-9a-f]{32}$/', $req) || !preg_match('/^[0-9a-f]{32}$/', $who) || $ts === null
				|| (!$done && ($ttl === null || $ttl < 60 || $ttl > 86400 || strlen($blob) > 6000 || strlen($blob) < 40 || !$this->isBase64($blob)))) {
			return $this->error(400, 'bad_request', 'req and who are handles, ttl is 60-86400 seconds, blob is base64 up to 6000 characters');
		}
		if (abs($now * 1000 - $ts) > self::CLOCK_SKEW_MS) {
			$this->detail = 'off by about ' . (int) round(abs($now * 1000 - $ts) / 60000) . ' minutes';
			return $this->error(400, 'clock', 'The time of the request is too far from the server time', array('time' => $now));
		}
		$this->who = $req;
		$me = $this->store->user($req);
		$der = $me === null ? null : Crypto::parseKey($me['pubkey']);
		$message = $done ? array('SCPT-LINK-INVITE-DONE-1', $req, $ts, $who) : array('SCPT-LINK-INVITE-1', $req, $ts, $who, $ttl, hash('sha256', $blob));
		if ($der === null || !Crypto::verify($der, implode("\n", $message), isset($b['sig']) ? $b['sig'] : null)) {
			$this->store->bump('denied', 1, $now);
			return $this->error(403, 'bad_signature', 'Register first, then sign the invite with the same key');
		}
		if ($done) {
			$this->store->dropInvite($who, $req);
			return array(200, array('ok' => true));
		}
		if (!$this->store->hit('inv:' . $req, $now, $this->cfg->int('rate_invite'))) {
			$this->store->bump('ratelimited', 1, $now);
			return $this->error(429, 'rate_limited', 'Invites are limited');
		}
		if ($me['username'] === null) {
			return $this->error(403, 'no_name', 'Choose a user name first: who receives the invite must see who it is from');
		}
		$target = $this->store->user($who);
		if ($target === null || $target['username'] === null || $who === $req) {
			return $this->error(404, 'unknown_user', 'Nobody with that name can be invited');
		}
		if (!$this->store->putInvite($req, $who, $blob, $now, $now + $ttl)) {
			return $this->error(507, 'invites_full', 'Too many invites are waiting for that person');
		}
		$this->store->bump('invite', 1, $now);
		return array(201, array('ok' => true));
	}

	private function diaryCode($handle, $now) {
		try {
			$diary = $this->store->diary();
			return $diary->isOn($now) ? $diary->code($handle, $now) : '';
		} catch (\Throwable $e) {
			return '';
		}
	}

	private function forget(array $b, $now) {
		$der = Crypto::parseKey(isset($b['key']) ? $b['key'] : null);
		$ts = $this->intOf(isset($b['ts']) ? $b['ts'] : null);
		if ($der === null || $ts === null || abs($now * 1000 - $ts) > self::CLOCK_SKEW_MS) {
			return $this->error(400, 'bad_request', 'key and a current ts are needed');
		}
		$handle = Crypto::handleOf($der);
		if (!Crypto::verify($der, implode("\n", array('SCPT-LINK-FORGET-1', $handle, $ts)), isset($b['sig']) ? $b['sig'] : null)) {
			$this->store->bump('denied', 1, $now);
			return $this->error(403, 'bad_signature', 'The signature does not match');
		}
		return array(200, array('ok' => true, 'deleted' => $this->store->deleteUser($handle)));
	}

	// ----------------------------------------------------------------------------------------------- pipe

	private function pipePut($token, $side, array $b, $now) {
		$seq = $this->intOf(isset($b['seq']) ? $b['seq'] : null);
		$data = isset($b['data']) && is_string($b['data']) ? $b['data'] : '';
		if ($seq === null || $seq < 1 || $seq > 2147483647) {
			return $this->error(400, 'bad_seq', 'seq is an integer from 1');
		}
		if ($data === '' || !$this->isBase64($data)) {
			return $this->error(400, 'bad_data', 'data is base64');
		}
		if (strlen($data) > $this->cfg->int('pipe_chunk_max')) {
			return $this->error(413, 'too_large', 'The chunk is too large');
		}
		if ($this->noRoom($token, $now)) {
			return $this->busy();
		}
		if ($this->store->pipeEnter($token, $side, $now)) {
			$this->store->bump('pipe_new', 1, $now);
		}
		$state = $this->store->pipeState($token);
		if ($state !== null && (int) $state['chunks'] >= $this->cfg->int('pipe_chunks_max')) {
			return $this->error(429, 'pipe_full', 'This pipe carried too much; open a new one');
		}
		$inserted = $this->store->pipePut($token, $side, $seq, $data, $now);
		$this->bell->ring($token, $side, $seq);
		if ($inserted) {
			$this->store->bump('pipe_chunks', 1, $now);
			$this->store->bump('pipe_bytes', (int) (strlen($data) * 3 / 4) - substr_count(substr($data, -2), '='), $now);
		}
		return array(200, array('ok' => true, 'dup' => !$inserted));
	}

	private function pipePoll($token, $side, array $query, $now) {
		$after = $this->intOf(isset($query['after']) ? $query['after'] : 0);
		if ($after === null || $after < 0) {
			return $this->error(400, 'bad_request', 'after is an integer from 0');
		}
		if ($this->noRoom($token, $now)) {
			return $this->busy();
		}
		$other = 1 - $side;
		if ($this->store->pipeEnter($token, $side, $now)) {
			$this->store->bump('pipe_new', 1, $now);
		}
		$this->bell->entered($token, $side, $now);
		$this->bell->crowd($this->store->pipesActive($now));
		$this->store->pipeAck($token, $other, $after);
		$state = $this->store->pipeState($token);
		$rows = $this->store->pipeChunks($token, $other, $after, 64);
		$left = $state !== null && (int) $state['closed' . $other] === 1;
		$gone = $left && $after === 0; // it left before we read anything: an earlier attempt, so wait for the next one
		if ($gone) {
			$rows = array();
		}
		$chunks = array();
		foreach ($rows as $r) {
			$chunks[] = array('seq' => (int) $r['seq'], 'data' => $r['data']);
		}
		$seenOther = $state === null ? 0 : (int) $state['seen' . $other];
		return array(200, array(
			'chunks' => $chunks,
			'peer' => !$gone && $seenOther >= $now - Bell::PEER_GONE,
			'closed' => $left && !$gone && !$rows,
			'next' => $this->bell->pace(),
		));
	}

	/** A chat that begins when there are already too many: those that are there go on */
	private function noRoom($token, $now) {
		return $this->store->pipeState($token) === null && $this->store->pipesActive($now) >= $this->cfg->int('pipes_max');
	}

	private function busy() {
		$answer = Front::busy();
		$this->result = 'busy';
		return $answer;
	}

	private function pipeClose($token, $side, $now) {
		$this->store->pipeTouch($token, $side, $now);
		$this->store->pipeClose($token, $side, $now);
		$this->bell->close($token, $side);
		return array(200, array('ok' => true));
	}

	// -------------------------------------------------------------------------------------------- mailbox

	private function mailPut($drop, array $b, $now) {
		$blob = isset($b['blob']) && is_string($b['blob']) ? $b['blob'] : '';
		$days = $this->intOf(isset($b['ttl_days']) ? $b['ttl_days'] : 7);
		if ($blob === '' || !$this->isBase64($blob) || $days === null || $days < 1) {
			return $this->error(400, 'bad_request', 'blob is base64, ttl_days an integer from 1');
		}
		if (strlen($blob) > $this->cfg->int('mailbox_blob_max')) {
			return $this->error(413, 'too_large', 'The message is too large');
		}
		$days = min($days, $this->cfg->int('mailbox_ttl_days_max'));
		$id = $this->store->mailPut($drop, $blob, $now, $now + $days * 86400);
		if ($id === 'box_full' || $id === 'server_full') {
			return $this->error(507, $id, 'No room for this message');
		}
		$this->store->bump('mb_put', 1, $now);
		$this->store->bump('mb_bytes', strlen($blob), $now);
		return array(201, array('ok' => true, 'id' => $id));
	}

	private function mailGet($box, array $query, $now) {
		$after = $this->intOf(isset($query['after']) ? $query['after'] : 0);
		$limit = $this->intOf(isset($query['limit']) ? $query['limit'] : 50);
		if ($after === null || $after < 0 || $limit === null || $limit < 1) {
			return $this->error(400, 'bad_request', 'after and limit are integers');
		}
		$drop = hash('sha256', hex2bin($box));
		$items = array();
		foreach ($this->store->mailList($drop, $after, min($limit, 50), $now) as $r) {
			$items[] = array('id' => (int) $r['id'], 'ts' => (int) $r['created'], 'blob' => $r['data']);
		}
		if ($items) {
			$this->store->bump('mb_get', count($items), $now);
		}
		return array(200, array('items' => $items));
	}

	private function mailAck($box, array $b) {
		$upto = $this->intOf(isset($b['upto']) ? $b['upto'] : null);
		if ($upto === null || $upto < 0) {
			return $this->error(400, 'bad_request', 'upto is an integer');
		}
		$n = $this->store->mailAck(hash('sha256', hex2bin($box)), $upto);
		return array(200, array('ok' => true, 'removed' => $n));
	}

	// ---------------------------------------------------------------------------------------------- helpers

	/** int or digit string -> int; anything else null */
	private function intOf($v) {
		if (is_int($v)) {
			return $v;
		}
		if (is_string($v) && preg_match('/^-?[0-9]{1,18}$/', $v)) {
			return (int) $v;
		}
		return null;
	}

	private function isBase64($s) {
		return (bool) preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $s);
	}

	private function length($s) {
		return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
	}

	private function error($status, $code, $message, array $extra = array()) {
		return array($status, array_merge(array('error' => $code, 'message' => $message), $extra));
	}
}
