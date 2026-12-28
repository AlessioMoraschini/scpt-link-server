<?php
/*
 * SCPT Link Server - removes the tables and settings when the plugin is deleted from the WordPress admin.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

global $wpdb;
foreach (array('users', 'pipes', 'pipe_state', 'mailbox', 'letters', 'sealed', 'invites', 'calls', 'rate', 'stats', 'diary', 'diary_meet', 'diary_salt') as $table) {
	$wpdb->query('DROP TABLE IF EXISTS `' . $wpdb->prefix . 'scpt_' . $table . '`');
}
$dir = WP_CONTENT_DIR . '/uploads/scpt-link';
foreach (array('/pipes', '/slots', '/mail', '') as $sub) {
	foreach ((array) glob($dir . $sub . '/{,.}[!.]*', GLOB_BRACE) as $file) {
		if (is_file($file)) {
			@unlink($file);
		}
	}
	@rmdir($dir . $sub);
}
delete_option('scpt_link_settings');
delete_option('scpt_link_db_version');
wp_clear_scheduled_hook('scpt_link_maintenance');
