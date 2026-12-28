<?php
/*
 * Plugin Name: SCPT Link Server
 * Description: Meeting point for ScreepT secure chat: finds contacts by name and current address, relays live encrypted chats and keeps sealed messages for contacts who are offline. It cannot read anything. Dashboard with online users and statistics.
 * Version: 0.1.3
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
define('SCPT_LINK_DB_VERSION', '3');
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
	return new ScptLink\Api(scpt_link_store(), scpt_link_config());
}

function scpt_link_install() {
	scpt_link_store()->install();
	update_option('scpt_link_db_version', SCPT_LINK_DB_VERSION);
	if (!wp_next_scheduled('scpt_link_maintenance')) {
		wp_schedule_event(time() + 300, 'hourly', 'scpt_link_maintenance');
	}
}

register_activation_hook(__FILE__, 'scpt_link_install');

register_deactivation_hook(__FILE__, function () {
	wp_clear_scheduled_hook('scpt_link_maintenance');
});

// Plugin updated by uploading the files (no activation): bring the tables up to date
add_action('plugins_loaded', function () {
	if (get_option('scpt_link_db_version') !== SCPT_LINK_DB_VERSION) {
		scpt_link_install();
	}
});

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
	if ($status === 429) {
		$response->header('Retry-After', '30');
	}
	return $response;
}
