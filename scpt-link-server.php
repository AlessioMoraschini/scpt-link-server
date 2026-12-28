<?php
/*
 * Plugin Name: SCPT Link Server
 * Description: Meeting point for ScreepT secure chat: finds contacts by name and current address, relays live encrypted chats and keeps sealed messages for contacts who are offline. It cannot read anything. Dashboard with online users and statistics.
 * Version: 0.1.6
 * Requires PHP: 7.2
 * Requires at least: 5.2
 * Author: AM-Design-Development
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
	exit;
}

define('SCPT_LINK_PLUGIN_FILE', __FILE__);
define('SCPT_LINK_DB_VERSION', '5');
/** The diary turned on without an end (Unix time, year 2100) */
define('SCPT_LINK_NO_END', 4102444800);

require_once __DIR__ . '/core/autoload.php';
require_once __DIR__ . '/admin/admin.php';

/** Prefix of the plugin's tables in this site's database */
function scpt_link_prefix() {
	global $wpdb;
	return $wpdb->prefix . 'scpt_';
}

function scpt_link_settings() {
	$saved = get_option('scpt_link_settings', array());
	return is_array($saved) ? $saved : array();
}

function scpt_link_config() {
	return new ScptLink\Config(scpt_link_settings());
}

function scpt_link_store() {
	global $wpdb;
	return new ScptLink\Store(new ScptLink\WpdbDb($wpdb), scpt_link_prefix(), scpt_link_config());
}

function scpt_link_api() {
	$api = new ScptLink\Api(scpt_link_store(), scpt_link_config());
	$api->setBell(scpt_link_front()->bell());
	return $api;
}

/** The folder of the small files that keep the server light; live.php looks for it there */
function scpt_link_dir() {
	return WP_CONTENT_DIR . '/uploads/scpt-link';
}

/** What live.php and the first lines of a request need, without the database; null before it is written */
function scpt_link_gate() {
	defined('SCPT_LINK_GATE') || define('SCPT_LINK_GATE', true);
	$file = scpt_link_dir() . '/gate.php';
	$gate = is_file($file) ? include $file : null;
	return is_array($gate) ? $gate : null;
}

function scpt_link_front() {
	static $front = null; // it holds the place of this request until the end
	if ($front === null) {
		$gate = scpt_link_gate();
		$front = new ScptLink\Front(scpt_link_config(), $gate === null || $gate['dir'] === '' ? '' : scpt_link_dir(), $gate === null ? '' : $gate['fast']);
	}
	return $front;
}

/** Writes the settings where they can be read before WordPress is loaded. Again at every change of them. */
function scpt_link_write_gate() {
	$dir = ScptLink\Front::prepare(scpt_link_dir());
	$usual = WP_CONTENT_DIR . '/plugins/' . basename(__DIR__) . '/live.php';
	$fast = is_file(dirname(WP_CONTENT_DIR) . '/wp-load.php') && is_file($usual) && !is_multisite()
		? (string) parse_url(content_url('plugins/' . basename(__DIR__) . '/live.php'), PHP_URL_PATH) : ''; // the path only: always the site the app already talks to
	$file = scpt_link_dir() . '/gate.php';
	$text = "<?php\nif (!defined('SCPT_LINK_GATE')) {\n\texit;\n}\nreturn "
		. var_export(array('dir' => $dir, 'fast' => $fast, 'prefix' => scpt_link_prefix(), 'settings' => scpt_link_settings()), true) . ";\n";
	$new = scpt_link_dir() . '/gate-new.php'; // it ends in .php: it holds the access code and must never be served as text
	@unlink($file . '.new'); // as it was called in 0.1.4
	if (@file_put_contents($new, $text, LOCK_EX) === strlen($text)) {
		@chmod($new, 0640);
		@rename($new, $file);
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($file, true);
		}
	}
}

add_action('add_option_scpt_link_settings', 'scpt_link_write_gate');
add_action('update_option_scpt_link_settings', 'scpt_link_write_gate');

function scpt_link_install() {
	scpt_link_store()->install();
	update_option('scpt_link_db_version', SCPT_LINK_DB_VERSION);
	scpt_link_write_gate();
	if (!wp_next_scheduled('scpt_link_maintenance')) {
		wp_schedule_event(time() + 300, 'hourly', 'scpt_link_maintenance');
	}
}

register_activation_hook(__FILE__, 'scpt_link_install');

register_deactivation_hook(__FILE__, function () {
	@unlink(scpt_link_dir() . '/gate.php'); // shuts live.php
	wp_clear_scheduled_hook('scpt_link_maintenance');
});

// Plugin updated by uploading the files (no activation): bring the tables up to date
add_action('plugins_loaded', function () {
	if (get_option('scpt_link_db_version') !== SCPT_LINK_DB_VERSION) {
		scpt_link_install();
	} elseif (is_admin() && scpt_link_gate() === null) {
		scpt_link_write_gate();
	}
}, 1);

// Who has no code, polls without news and what is too much are answered here: no other plugin, theme or query is loaded for them
add_action('plugins_loaded', function () {
	$uri = isset($_SERVER['REQUEST_URI']) ? rawurldecode($_SERVER['REQUEST_URI']) : '';
	if (!preg_match('#[/=]scpt-link(/v1/[A-Za-z0-9/]+)#', $uri, $m) || strpos($uri, 'live.php') !== false) {
		return;
	}
	$answer = scpt_link_front()->answer($_SERVER['REQUEST_METHOD'], $m[1], $_GET, ScptLink\Http::headers($_SERVER), time(),
		ScptLink\Http::clientIp($_SERVER, scpt_link_config()->get('trust_proxy_header')), array('ScptLink\Http', 'read'));
	if ($answer !== null) {
		ScptLink\Http::send($answer[0], $answer[1]);
		exit;
	}
}, 2);

add_action('scpt_link_maintenance', function () {
	scpt_link_api()->maintenance();
});

// ------------------------------------------------------------------------------------------ the protocol over REST
// https://site/wp-json/scpt-link/v1/info ... the whole protocol lives under this one route and is answered by ScptLink\Api.

add_action('rest_api_init', function () {
	register_rest_route('scpt-link/v1', '/(?P<path>.+)', array(
		'methods' => array('GET', 'POST'),
		'callback' => 'scpt_link_rest',
		'permission_callback' => '__return_true',
	));
});

function scpt_link_rest(WP_REST_Request $request) {
	$headers = array();
	foreach ($request->get_headers() as $name => $value) {
		$headers[str_replace('_', '-', strtolower($name))] = is_array($value) ? (string) reset($value) : (string) $value;
	}
	$config = scpt_link_config();
	$raw = $request->get_method() === 'POST' ? (string) $request->get_body() : '';
	list($status, $body) = scpt_link_api()->handle(
		$request->get_method(),
		'/v1/' . $request['path'],
		$request->get_query_params(),
		ScptLink\Http::body($raw),
		$headers,
		ScptLink\Http::clientIp($_SERVER, $config->get('trust_proxy_header'))
	);
	$response = new WP_REST_Response($body, $status);
	$response->header('Cache-Control', 'no-store');
	$response->header('X-Content-Type-Options', 'nosniff');
	if ($status === 429 || $status === 503) {
		$response->header('Retry-After', $status === 503 ? (string) ScptLink\Front::BUSY_RETRY : '30');
	}
	return $response;
}
