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

	/** @return array|null the answer when nothing waits after {@code $after}, null when the database must be asked */
	public function quiet($token, $side, $after, $now) {
		if ($this->dir === '' || $this->age($this->file($token, 'd' . $side), $now) >= self::REFRESH) {
			return null;
		}
		$other = $this->read($token, 1 - $side);
		$closed = substr($other, -1) === 'c';
		if (($closed && $after > 0) || (!$closed && (int) $other > $after)) {
			return null;
		}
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

	public function cleanup($now, $ttl) {
		foreach ($this->dir === '' ? array() : (array) glob($this->dir . '/pipes/*.*') as $file) {
			if ($this->age($file, $now) > $ttl) {
				@unlink($file);
			}
		}
	}
}
