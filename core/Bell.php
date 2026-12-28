<?php
/*
 * SCPT Link Server - says whether something new waits in a pipe without opening the database: a few tiny files, rewritten when a
 * chunk is left and looked at by every poll. They hold numbers only; their names are hashes of the pipe's token.
 */

namespace ScptLink;

final class Bell {

	/** Every so many seconds a poll goes through to the database, which keeps the pipe alive there and deletes what was read */
	const REFRESH = 12;
	const PEER_GONE = 40;

	private $dir;

	/** @param string $dir a folder of ours that can be written, or '' when there is none: then every poll reads the database */
	public function __construct($dir) {
		$this->dir = $dir;
	}

	public function works() {
		return $this->dir !== '';
	}

	private function file($token, $kind) {
		return $this->dir . '/pipes/' . sha1($token) . '.' . $kind;
	}

	private function age($file, $now) {
		clearstatcache(true, $file);
		$at = @filemtime($file);
		return $at === false ? PHP_INT_MAX : max(0, $now - $at);
	}

	/** This side left the chunk {@code $seq}, or closed */
	public function ring($token, $side, $seq, $closed = false) {
		if ($this->dir !== '') {
			@file_put_contents($this->file($token, 's' . $side), $seq . ($closed ? 'c' : ''), LOCK_EX);
		}
	}

	public function close($token, $side) {
		$this->ring($token, $side, (int) $this->read($token, $side), true);
	}

	private function read($token, $side) {
		return (string) @file_get_contents($this->file($token, 's' . $side));
	}

	/** This side has just polled through the database: it begins again if it had closed */
	public function entered($token, $side, $now) {
		if ($this->dir === '') {
			return;
		}
		if (substr($this->read($token, $side), -1) === 'c') {
			$this->ring($token, $side, 0);
		}
		@touch($this->file($token, 'd' . $side), $now);
		@touch($this->file($token, 'p' . $side), $now);
	}

	/** The database has to be told now and then that this side is still here */
	private function due($token, $side, $now) {
		return $this->age($this->file($token, 'd' . $side), $now) >= self::REFRESH;
	}

	private static function waits($other, $after) {
		$closed = substr($other, -1) === 'c';
		return ($closed && $after > 0) || (!$closed && (int) $other > $after);
	}

	/** @return array|null the answer when nothing waits after {@code $after}, null when the database must be asked */
	public function quiet($token, $side, $after, $now) {
		if ($this->dir === '' || $this->due($token, $side, $now)) {
			return null;
		}
		$other = $this->read($token, 1 - $side);
		if (self::waits($other, $after)) {
			return null;
		}
		$closed = substr($other, -1) === 'c';
		@touch($this->file($token, 'p' . $side), $now);
		// closed before anything was read = an earlier attempt: the next one is waited for
		return array('chunks' => array(), 'peer' => !$closed && $this->age($this->file($token, 'p' . (1 - $side)), $now) < self::PEER_GONE, 'closed' => false,
			'next' => $this->pace());
	}

	/** Milliseconds between two polls: longer with a crowd, so that all of them together stay within about 80 a second (each one takes a few milliseconds) */
	public function pace() {
		$pipes = $this->dir === '' ? 0 : (int) @file_get_contents($this->dir . '/crowd');
		return max(500, min(3000, $pipes * 2 * 12));
	}

	public function crowd($pipes) {
		if ($this->dir !== '') {
			@file_put_contents($this->dir . '/crowd', (string) $pipes, LOCK_EX);
		}
	}

	/** The devices that are here, told by the presence updates */
	public function people($online) {
		if ($this->dir !== '') {
			@file_put_contents($this->dir . '/people', (string) $online, LOCK_EX);
		}
	}

	// ----------------------------------------------------------------------------- letters and everything together

	private function mailFile($drop) {
		return $this->dir . '/mail/' . sha1($drop);
	}

	public function mailLeft($drop) {
		if ($this->dir !== '') {
			@touch($this->mailFile($drop));
		}
	}

	/**
	 * Before looking in the database: what is left meanwhile puts the file back, and nothing gets lost
	 *
	 * @return bool whether it was marked: only those may be marked again, or who asks for invented boxes would fill the disk with files
	 */
	public function mailTaken($drop) {
		return $this->dir !== '' && @unlink($this->mailFile($drop));
	}

	public function hasMail($drop) {
		return $this->dir === '' || is_file($this->mailFile($drop));
	}

	/**
	 * One question for all the chats of a device: which of its pipes and drops have something new. No database.
	 * 'due' holds the pipes (token => side) of which the database has to be told that they live.
	 *
	 * @param string $pipes token/side/after, comma separated
	 * @param string $mail  drops, comma separated
	 * @return array|null null when the question is not written well
	 */
	public function news($pipes, $mail, $now) {
		$list = $pipes === '' ? array() : explode(',', $pipes);
		$drops = $mail === '' ? array() : explode(',', $mail);
		if (count($list) > 100 || count($drops) > 200) {
			return null;
		}
		$out = array('pipes' => array(), 'mail' => array(), 'next' => $this->every(), 'due' => array());
		foreach ($list as $i => $p) {
			if (!preg_match('#^([0-9a-f]{64})/([01])/([0-9]{1,10})$#', $p, $m)) {
				return null;
			}
			if (self::waits($this->read($m[1], 1 - (int) $m[2]), (int) $m[3])) {
				$out['pipes'][] = $i;
			} elseif ($this->due($m[1], (int) $m[2], $now)) {
				$out['due'][$i] = array($m[1], (int) $m[2]);
			} else {
				@touch($this->file($m[1], 'p' . $m[2]), $now);
			}
		}
		foreach ($drops as $i => $drop) {
			if (!preg_match('/^[0-9a-f]{64}$/', $drop)) {
				return null;
			}
			if ($this->hasMail($drop)) {
				$out['mail'][] = $i;
			}
		}
		return $out;
	}

	/** Milliseconds between two of those questions: all the devices together stay within about 25 a second */
	private function every() {
		return max(1000, min(15000, (int) @file_get_contents($this->dir . '/people') * 40));
	}

	public function cleanup($now, $ttl, $mailDays = 30) {
		if ($this->dir === '') {
			return;
		}
		foreach (array('/pipes/*.*' => $ttl, '/mail/*' => $mailDays * 86400) as $files => $most) {
			foreach ((array) glob($this->dir . $files) as $file) {
				if ($this->age($file, $now) > $most) {
					@unlink($file);
				}
			}
		}
	}
}
