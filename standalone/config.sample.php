<?php
/*
 * SCPT Link Server - settings of the standalone server. Copy to config.php (never publish it).
 * Every key of ScptLink\Config::defaults() may be added to 'settings'.
 */

return array(
	// SQLite needs no setup: the file must be in a folder the web server can write and nobody can download.
	'db' => array(
		'dsn' => 'sqlite:' . __DIR__ . '/data/scpt-link.sqlite',
		// for MySQL/MariaDB:  'dsn' => 'mysql:host=localhost;dbname=scpt;charset=utf8mb4', 'user' => '...', 'password' => '...',
		'user' => null,
		'password' => null,
		'prefix' => 'scpt_',
	),
	// password of admin.php (HTTP Basic, any user name); empty = the dashboard is off
	'admin_key' => '',
	'settings' => array(
		'server_name' => 'SCPT Link Server',
		// 'access_code' => 'a long random string',
		// personal codes (php standalone/person.php "Mario" makes a line):  'access_mode' => 2, 'access_people' => array( ... ),
		// 'trust_proxy_header' => 'X-Forwarded-For',
	),
);
