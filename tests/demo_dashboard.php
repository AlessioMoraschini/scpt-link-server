<?php
/*
 * Writes a sample dashboard with made-up data, to look at the layout:
 *   php -d extension=openssl tests/demo_dashboard.php out.html [days]
 */
require __DIR__ . '/../core/autoload.php';
$db = ScptLink\PdoDb::sqlite(':memory:');
$cfg = new ScptLink\Config();
$store = new ScptLink\Store($db, 'd_', $cfg);
$store->install();
$now = 1800000000;
mt_srand(7);
for ($h = 30 * 24; $h >= 0; $h--) {
	$t = $now - $h * 3600;
	$hourOfDay = (int) gmdate('G', $t);
	$load = max(0, sin(($hourOfDay - 6) / 24 * 2 * M_PI)) * (1 + (30 * 24 - $h) / 400);
	$store->bump('req', (int) (400 * $load) + mt_rand(0, 20), $t);
	$store->bump('presence', (int) (60 * $load) + mt_rand(0, 5), $t);
	$store->bump('pipe_new', (int) (9 * $load) + mt_rand(0, 2), $t);
	$store->bump('pipe_bytes', (int) (3000000 * $load) + mt_rand(0, 9000), $t);
	$store->bump('mb_put', (int) (14 * $load), $t);
	$store->peak('online_max', (int) (26 * $load) + 2, $t);
}
for ($i = 0; $i < 14; $i++) {
	$store->saveUser(array('handle' => md5("u$i"), 'pubkey' => 'k', 'username' => $i % 3 ? 'user' . $i : null, 'name' => $i % 2 ? 'Person ' . $i : '',
		'app' => 'ScreepT 0.9.' . (118 + $i % 3), 'allow' => '', 'sig_ts' => 1), $now - $i * $i * 60);
}
file_put_contents($argv[1], '<!doctype html><meta charset="utf-8"><body style="font-family:Segoe UI,sans-serif;margin:20px">'
	. ScptLink\Dashboard::render($store, $cfg, $now, isset($argv[2]) ? (int) $argv[2] : 7, '#', false));
echo "written\n";
