<?php
/*
 * SCPT Link Server - dashboard of the standalone server. HTTP Basic: any user name, the password is 'admin_key' of config.php.
 */

require __DIR__ . '/bootstrap.php';

$app = scptLinkBoot();
$key = isset($app['conf']['admin_key']) ? (string) $app['conf']['admin_key'] : '';
$given = isset($_SERVER['PHP_AUTH_PW']) ? (string) $_SERVER['PHP_AUTH_PW'] : '';
if ($key === '' || !hash_equals($key, $given)) {
	header('WWW-Authenticate: Basic realm="SCPT Link"');
	http_response_code(401);
	echo $key === '' ? 'The dashboard is off (admin_key is empty).' : 'Authentication required.';
	exit;
}
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
$nonce = bin2hex(random_bytes(12));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; connect-src 'self'; script-src 'nonce-$nonce'");
$days = isset($_GET['days']) ? (int) $_GET['days'] : 7;
$self = basename($_SERVER['SCRIPT_NAME']);
$page = ScptLink\Dashboard::render($app['store'], $app['cfg'], time(), $days, $self, true);
if (isset($_GET['part'])) {
	header('Content-Type: text/html; charset=utf-8');
	echo $page;
	exit;
}
echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>SCPT Link Server</title></head>'
	. '<body style="font-family:system-ui,sans-serif;margin:20px;background:Canvas;color:CanvasText;color-scheme:light dark"><h1 style="font-size:20px">SCPT Link Server</h1>'
	. ScptLink\Dashboard::live($page, $self . '?part=1&days=' . $days, $app['cfg']->int('dashboard_refresh'), $nonce)
	. '</body></html>';
