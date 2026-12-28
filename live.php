<?php
/*
 * SCPT Link Server - the entry point the apps use most: it answers what it can by itself and otherwise loads only the database part
 * of WordPress, no other plugin and no theme.   https://site/wp-content/plugins/scpt-link-server/live.php?r=/v1/info
 * What it needs to know comes from uploads/scpt-link/gate.php, written by the plugin; without that file (plugin turned off) it is shut.
 */

@ini_set('display_errors', '0');
define('SCPT_LINK_GATE', true);
$scptData = dirname(__DIR__, 2) . '/uploads/scpt-link';
$scptGate = is_file($scptData . '/gate.php') ? include $scptData . '/gate.php' : null;
require __DIR__ . '/core/autoload.php';
if (!is_array($scptGate)) {
	ScptLink\Http::send(404, array('error' => 'not_ready', 'message' => 'The server is turned off'));
	exit;
}
$scptRoute = isset($_GET['r']) && is_string($_GET['r']) ? $_GET['r'] : '/';
$scptHeaders = ScptLink\Http::headers($_SERVER);
$scptConfig = new ScptLink\Config($scptGate['settings']);
$scptFront = new ScptLink\Front($scptConfig, $scptGate['dir'] === '' ? '' : $scptData, $scptGate['fast']);
$scptAnswer = $scptFront->answer($_SERVER['REQUEST_METHOD'], $scptRoute, $_GET, $scptHeaders, time(),
	ScptLink\Http::clientIp($_SERVER, $scptConfig->get('trust_proxy_header')));
if ($scptAnswer === null) {
	define('SHORTINIT', true);
	define('DONOTCACHEPAGE', true);
	require dirname(__DIR__, 3) . '/wp-load.php';
	$scptApi = new ScptLink\Api(new ScptLink\Store(new ScptLink\WpdbDb($GLOBALS['wpdb']), $scptGate['prefix'], $scptConfig), $scptConfig);
	$scptApi->setBell($scptFront->bell());
	$scptRaw = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) file_get_contents('php://input', false, null, 0, ScptLink\Http::MAX_BODY + 1) : '';
	// WordPress adds slashes to $_GET: only digits are read from it
	$scptAnswer = $scptApi->handle($_SERVER['REQUEST_METHOD'], $scptRoute, $_GET, ScptLink\Http::body($scptRaw), $scptHeaders,
		ScptLink\Http::clientIp($_SERVER, $scptConfig->get('trust_proxy_header')));
}
ScptLink\Http::send($scptAnswer[0], $scptAnswer[1]);
