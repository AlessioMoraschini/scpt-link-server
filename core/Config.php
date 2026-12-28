<?php
/*
 * SCPT Link Server - settings with their defaults. Anything missing or of the wrong type falls back to the default.
 */

namespace ScptLink;

final class Config {

	private static $defaults = array(
		// when not empty, every call but /v1/info must send it in the X-Scpt-Code header
		'access_code' => '',
		// who may use the server (see Access): 0 = who has access_code, 1 = also who has a personal code, 2 = only who has a personal code
		'access_mode' => 0,
		// the personal codes: hash of the code => name, created, expires (0 = never), off
		'access_people' => array(),
		// header that carries the client address behind a proxy/CDN (e.g. X-Forwarded-For); empty = the connection address
		'trust_proxy_header' => '',
		'server_name' => 'SCPT Link Server',
		'max_users' => 5000,
		// a user is "online" when its last presence update is younger than this (clients update every 60 s)
		'online_window' => 150,
		// the address of a user is forgotten when its presence is older than this
		'ip_ttl' => 600,
		// users not seen for this long are deleted, name included
		'user_retention_days' => 90,
		'stats_retention_days' => 120,
		'pipe_ttl' => 900,
		// requests that may use the database at the same moment, and chats through the server at the same time: above, "busy" (see Front)
		'requests_max' => 5,
		'pipes_max' => 40,
		'pipe_chunk_max' => 24576,
		'pipe_chunks_max' => 6000,
		'mailbox_blob_max' => 49152,
		// letters that wait: for one receiver from one sender, and of one sender in all (number, bytes)
		'mailbox_per_box_max' => 200,
		'mailbox_per_user_max' => 500,
		'mailbox_user_bytes_max' => 1048576,
		'mailbox_ttl_days_max' => 30,
		'mailbox_total_max' => 52428800,
		// requests per minute: any call from one address, presence updates and lookups of one user
		'rate_ip' => 600,
		'rate_presence' => 30,
		'rate_lookup' => 60,
		'rate_mail' => 90, // letters of one person a minute, and those for one contact
		'rate_mail_box' => 40,
		// invites by user name: sent in a minute by one user, waiting for one user
		'rate_invite' => 5,
		'invites_per_user_max' => 20,
		// the connection diary (see Diary) is written until this moment (Unix time); 0 = off
		'diary_until' => 0,
		// seconds a line of the diary is kept: 0 = never written, -1 = always
		'diary_keep' => 172800,
		// above this size (at most 500) the oldest lines make room for the new ones
		'diary_max_mb' => 500,
		// seconds between two updates of the dashboard while it is on screen; 0 = only when the page is loaded
		'dashboard_refresh' => 2,
	);

	private $values;

	public function __construct(array $values = array()) {
		$this->values = self::$defaults;
		foreach ($values as $key => $value) {
			if (array_key_exists($key, self::$defaults) && gettype($value) === gettype(self::$defaults[$key])) {
				$this->values[$key] = $value;
			}
		}
	}

	public function get($key) {
		return $this->values[$key];
	}

	public function int($key) {
		return (int) $this->values[$key];
	}

	public static function defaults() {
		return self::$defaults;
	}
}
