<?php
/*
 * SCPT Link Server - entry point of the standalone server.
 *   https://host/scpt/index.php/v1/info      (PATH_INFO)   or   https://host/scpt/index.php?r=/v1/info
 */

require __DIR__ . '/bootstrap.php';

try {
	$conf = scptLinkConf();
} catch (Exception $e) {
	ScptLink\Http::send(500, array('error' => 'not_configured', 'message' => 'The server is not configured'));
	exit;
}
$route = isset($_SERVER['PATH_INFO']) ? $_SERVER['PATH_INFO'] : (isset($_GET['r']) ? (string) $_GET['r'] : '/');
$query = $_GET;
unset($query['r']);
$cfg = new ScptLink\Config(isset($conf['settings']) ? $conf['settings'] : array());
$front = new ScptLink\Front($cfg, ScptLink\Front::prepare(__DIR__ . '/data'));
$answer = $front->answer($_SERVER['REQUEST_METHOD'], $route, $query, ScptLink\Http::headers($_SERVER), time(),
	ScptLink\Http::clientIp($_SERVER, $cfg->get('trust_proxy_header')));
if ($answer !== null) {
	ScptLink\Http::send($answer[0], $answer[1]);
	exit;
}
try {
	$app = scptLinkBoot($conf);
} catch (Exception $e) {
	ScptLink\Http::send(500, array('error' => 'not_configured', 'message' => 'The server is not configured'));
	exit;
}
$app['api']->setBell($front->bell());
$raw = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) file_get_contents('php://input', false, null, 0, ScptLink\Http::MAX_BODY + 1) : '';
list($status, $body) = $app['api']->handle(
	$_SERVER['REQUEST_METHOD'], $route, $query, ScptLink\Http::body($raw), ScptLink\Http::headers($_SERVER),
	ScptLink\Http::clientIp($_SERVER, $app['cfg']->get('trust_proxy_header')));
ScptLink\Http::send($status, $body);
