<?php
/*
 * SCPT Link Server - builds the server objects from config.php. Used by index.php, admin.php and cron.php.
 */

require __DIR__ . '/../core/autoload.php';

function scptLinkConf() {
	$file = __DIR__ . '/config.php';
	if (!is_file($file)) {
		throw new RuntimeException('config.php is missing: copy config.sample.php');
	}
	return require $file;
}

function scptLinkBoot($conf = null) {
	$conf = $conf === null ? scptLinkConf() : $conf;
	$d = $conf['db'];
	$pdo = new PDO($d['dsn'], isset($d['user']) ? $d['user'] : null, isset($d['password']) ? $d['password'] : null);
	$db = new ScptLink\PdoDb($pdo);
	$cfg = new ScptLink\Config(isset($conf['settings']) ? $conf['settings'] : array());
	$store = new ScptLink\Store($db, isset($d['prefix']) ? $d['prefix'] : 'scpt_', $cfg);
	if (!is_file(__DIR__ . '/data/.installed-5')) {
		$store->install();
		if (!is_dir(__DIR__ . '/data')) {
			mkdir(__DIR__ . '/data', 0750, true);
		}
		file_put_contents(__DIR__ . '/data/.installed-5', date('c'));
	}
	return array('api' => new ScptLink\Api($store, $cfg), 'store' => $store, 'cfg' => $cfg, 'conf' => $conf);
}
