<?php
/*
 * SCPT Link Server - the door: decides what it can before WordPress and the database are loaded, so that the server never takes more
 * than a small, fixed part of the site. Who has no access code is refused here, polls without news are answered here, and only a few
 * requests at the same time go further: the others are told that the server is busy.
 */

namespace ScptLink;

final class Front {

	/** Refused calls that go through to the statistics and the diary: one every so many seconds, the others leave no trace */
	const DENIED_SAMPLE = 10;
	const BUSY_RETRY = 3;

	private $cfg;
	private $dir;
	private $fast;
	private $slot;
	private $body = array();

	/**
	 * @param string $dir  folder of ours for the small files; '' = none (no limit of simultaneous requests, no polls without database)
	 * @param string $fast address of the entry point that skips the rest of WordPress, '' when there is none
	 */
	public function __construct(Config $cfg, $dir, $fast = '') {
		$this->cfg = $cfg;
		$this->dir = $dir;
		$this->fast = $fast;
	}

	/** Makes the folder; '' when it cannot be used */
	public static function prepare($dir) {
		foreach (array($dir . '/pipes', $dir . '/slots', $dir . '/mail') as $d) {
			if (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d)) {
				return '';
			}
		}
		if (!is_file($dir . '/index.php')) {
			@file_put_contents($dir . '/index.php', "<?php\n");
			@file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n");
		}
		$h = @fopen($dir . '/slots/0', 'c');
		$taken = 0;
		if (!$h || !flock($h, LOCK_EX | LOCK_NB, $taken)) {
			return $taken ? $dir : ''; // taken by a request: so locks work
		}
		$other = @fopen($dir . '/slots/0', 'c');
		$refused = $other && !flock($other, LOCK_EX | LOCK_NB); // on some network disks a lock stops nobody
		if ($other) {
			fclose($other);
		}
		fclose($h);
		return $refused ? $dir : '';
	}

	public function bell() {
		return new Bell($this->dir);
	}

	/** What the caller sent, read by answer() */
	public function body() {
		return $this->body;
	}

	/**
	 * @param callable|null $read gives the decoded body; called only for who has the code, and before a place is taken: who sends slowly keeps nobody out
	 * @return array|null [int status, array body] when the request ends here; null when the Api has to answer it
	 */
	public function answer($method, $route, array $query, array $headers, $now, $ip = '', $read = null) {
		$method = strtoupper($method);
		$route = '/' . trim($route, '/');
		if ($route === '/v1/info' && $method === 'GET') {
			// their own address, for who opens a port or starts a relay and has to tell it to somebody; it is not kept
			return array(200, self::info($this->cfg, $this->fast, $now) + array('seen' => (string) $ip));
		}
		$code = $this->cfg->get('access_code');
		$known = $code === '' || hash_equals($code, isset($headers['x-scpt-code']) ? (string) $headers['x-scpt-code'] : '');
		if (!$known && !$this->sampled($now)) {
			return self::closed();
		}
		if ($method === 'GET' && preg_match('#^/v1/pipe/([0-9a-f]{64})/([01])$#', $route, $m) && isset($query['after']) && ctype_digit((string) $query['after'])) {
			$quiet = $this->bell()->quiet($m[1], (int) $m[2], (int) $query['after'], $now);
			if ($quiet !== null) {
				return array(200, $quiet);
			}
		}
		if ($known && $method === 'POST' && $read !== null) {
			$this->body = call_user_func($read);
			$b = $this->body;
			if ($route === '/v1/news' && $this->dir !== '') {
				$news = $this->bell()->news(isset($b['pipes']) && is_string($b['pipes']) ? $b['pipes'] : '', isset($b['mail']) && is_string($b['mail']) ? $b['mail'] : '', $now);
				if ($news === null) {
					return array(400, array('error' => 'bad_request', 'message' => 'pipes and mail are lists'));
				}
				if (!$news['due']) {
					unset($news['due']);
					return array(200, $news);
				} // else the Api tells the database, for all of them together
			}
		}
		return $this->enter() ? null : self::busy();
	}

	public static function closed() {
		return array(401, array('error' => 'access_code', 'message' => 'A valid access code is needed'));
	}

	public static function busy() {
		return array(503, array('error' => 'busy', 'message' => 'The server is busy: try again in a moment', 'retry' => self::BUSY_RETRY));
	}

	private function sampled($now) {
		$file = $this->dir . '/denied';
		if ($this->dir === '' || $now - (int) @filemtime($file) < self::DENIED_SAMPLE) {
			return $this->dir === '';
		}
		return @touch($file, $now);
	}

	/** Takes one of the few places; the system gives it back when the request ends, however it ends */
	private function enter() {
		if ($this->dir === '') {
			return true;
		}
		$places = max(1, $this->cfg->int('requests_max'));
		$first = mt_rand(0, $places - 1);
		for ($i = 0; $i < $places; $i++) {
			$h = @fopen($this->dir . '/slots/' . ($first + $i) % $places, 'c');
			if ($h === false) {
				return true; // the folder went away: better a server without limit than none
			}
			if (flock($h, LOCK_EX | LOCK_NB)) {
				$this->slot = $h;
				return true;
			}
			fclose($h);
		}
		return false;
	}

	public static function info(Config $cfg, $fast, $now) {
		return array(
			'name' => $cfg->get('server_name'),
			'proto' => Api::PROTOCOL,
			'version' => Api::VERSION,
			'time' => $now,
			'code_required' => $cfg->get('access_code') !== '',
			'signatures' => Crypto::haveOpenssl(),
			'features' => array('directory', 'pipe', 'invites', 'contacts', 'letters', 'news'),
			'limits' => array(
				'pipe_chunk_max' => $cfg->int('pipe_chunk_max'),
				'pipe_wait_max' => 0, // no request ever waits: each one would hold a PHP process of the site
				'mailbox_blob_max' => $cfg->int('mailbox_blob_max'),
				'mailbox_ttl_days_max' => $cfg->int('mailbox_ttl_days_max'),
				'online_window' => $cfg->int('online_window'),
			),
		) + ($fast === '' ? array() : array('fast' => $fast));
	}
}
