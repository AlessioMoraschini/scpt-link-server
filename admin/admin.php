<?php
/*
 * SCPT Link Server - WordPress admin: dashboard and settings. Only administrators (manage_options).
 */

if (!defined('ABSPATH')) {
	exit;
}

add_action('admin_menu', function () {
	add_menu_page('SCPT Link', 'SCPT Link', 'manage_options', 'scpt-link', 'scpt_link_page_dashboard', 'dashicons-share-alt2', 80);
	add_submenu_page('scpt-link', 'SCPT Link dashboard', 'Dashboard', 'manage_options', 'scpt-link', 'scpt_link_page_dashboard');
	add_submenu_page('scpt-link', 'SCPT Link settings', 'Settings', 'manage_options', 'scpt-link-settings', 'scpt_link_page_settings');
});

function scpt_link_page_dashboard() {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	$days = isset($_GET['days']) ? (int) $_GET['days'] : 7;
	echo '<div class="wrap"><h1>SCPT Link Server</h1>';
	if (!ScptLink\Crypto::haveOpenssl()) {
		echo '<div class="notice notice-error"><p>The PHP OpenSSL extension is missing: signatures cannot be checked and nobody can register. Ask your host to enable it.</p></div>';
	}
	echo '<p>Address for ScreepT (Chat &gt; Settings &gt; Server): <code>' . esc_html(rest_url('scpt-link/v1')) . '</code></p>';
	echo ScptLink\Dashboard::render(scpt_link_store(), scpt_link_config(), time(), $days, admin_url('admin.php?page=scpt-link'), false);
	echo '</div>';
}

/** The settings the page edits: key => [label, kind, min, max, help] (kind: text, int, mb) */
function scpt_link_setting_fields() {
	return array(
		'server_name' => array('Server name', 'text', 1, 60, 'Shown to the apps.'),
		'access_code' => array('Access code', 'text', 0, 100, 'When set, the apps must send it: only people you gave it to can use the server. Leave empty for an open server.'),
		'trust_proxy_header' => array('Address header', 'text', 0, 40, 'Only behind a proxy/CDN that adds the real address in a header (e.g. X-Forwarded-For or CF-Connecting-IP). Empty = use the connection address. Never set it if the site is reached directly: anybody could forge the header.'),
		'max_users' => array('Maximum users', 'int', 10, 1000000, 'Registrations stop at this number.'),
		'user_retention_days' => array('Forget inactive users after (days)', 'int', 1, 3650, 'Their user name, key and settings are deleted.'),
		'ip_ttl' => array('Forget the sealed addresses after (seconds)', 'int', 60, 86400, 'Encrypted for each contact by the app; kept only while its owner keeps announcing it.'),
		'online_window' => array('Online window (seconds)', 'int', 60, 3600, 'A user is "online" when the last update is younger than this (apps update every 60 s).'),
		'pipe_wait_max' => array('Live chat wait (seconds)', 'int', 0, 25, 'How long a request waits for news. Each waiting person holds one PHP process: on a small shared host use 0-3 (more delay, more requests), on a good server up to 25.'),
		'mailbox_ttl_days_max' => array('Messages kept up to (days)', 'int', 1, 90, 'Sealed messages not picked up are deleted after this.'),
		'mailbox_total_max' => array('Message storage limit (MB)', 'mb', 1, 4096, 'Total size of the waiting messages.'),
		'rate_ip' => array('Requests per minute per address', 'int', 30, 100000, 'Above this the server answers "too many requests".'),
		'stats_retention_days' => array('Keep statistics (days)', 'int', 7, 3650, 'Hourly counters, no personal data.'),
	);
}

function scpt_link_page_settings() {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	$cfg = scpt_link_config();
	$saved = isset($_GET['saved']);
	echo '<div class="wrap"><h1>SCPT Link settings</h1>';
	if ($saved) {
		echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
	}
	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
	echo '<input type="hidden" name="action" value="scpt_link_save">';
	wp_nonce_field('scpt_link_save');
	echo '<table class="form-table" role="presentation">';
	foreach (scpt_link_setting_fields() as $key => $f) {
		$value = $cfg->get($key);
		if ($f[1] === 'mb') {
			$value = (int) round($value / 1048576);
		}
		echo '<tr><th scope="row"><label for="scpt_' . esc_attr($key) . '">' . esc_html($f[0]) . '</label></th><td>';
		echo '<input id="scpt_' . esc_attr($key) . '" name="' . esc_attr($key) . '" type="' . ($f[1] === 'text' ? 'text' : 'number') . '" class="regular-text" value="' . esc_attr($value) . '"'
			. ($f[1] === 'text' ? ' maxlength="' . (int) $f[3] . '"' : ' min="' . (int) $f[2] . '" max="' . (int) $f[3] . '"') . ' autocomplete="off">';
		if ($key === 'access_code') {
			echo ' <label><input type="checkbox" name="generate_code" value="1"> generate a new random code</label>';
		}
		echo '<p class="description">' . esc_html($f[4]) . '</p></td></tr>';
	}
	echo '</table>';
	submit_button('Save settings');
	echo '</form>';
	echo '<h2>Hosting notes</h2><ul style="list-style:disc;margin-left:22px">'
		. '<li>The server relays live chats by short waiting requests: it works on ordinary shared hosting but every waiting person uses a PHP process for a few seconds.</li>'
		. '<li>If a security plugin or the host blocks the REST API for visitors, allow <code>/wp-json/scpt-link/v1/</code>.</li>'
		. '<li>Use HTTPS. Message contents are always encrypted by the apps; HTTPS also hides who talks to the server.</li>'
		. '<li>The server never stores a readable IP address: the apps send each contact their address encrypted for that contact only. Your web host\'s own access logs still contain the visitors\' addresses: see PRIVACY.md.</li></ul>';
	echo '<h2>Remove a person</h2><p>Deletes the record of one person (right to erasure): their key, names, contact list and sealed addresses. Enter a user name or a 32-digit handle.</p>';
	if (isset($_GET['erased'])) {
		echo '<div class="notice notice-' . ($_GET['erased'] === '1' ? 'success' : 'warning') . ' is-dismissible"><p>' . ($_GET['erased'] === '1' ? 'Removed.' : 'Nobody found.') . '</p></div>';
	}
	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="scpt_link_erase">';
	wp_nonce_field('scpt_link_erase');
	echo '<input name="who" type="text" class="regular-text" maxlength="32" autocomplete="off"> ';
	submit_button('Remove', 'secondary', 'submit', false);
	echo '</form>';
	echo '</div>';
}

add_action('admin_post_scpt_link_erase', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	check_admin_referer('scpt_link_erase');
	$who = isset($_POST['who']) ? strtolower(trim(sanitize_text_field(wp_unslash($_POST['who'])))) : '';
	$store = scpt_link_store();
	$user = preg_match('/^[0-9a-f]{32}$/', $who) ? $store->user($who) : ($who === '' ? null : $store->userByName($who));
	$done = $user !== null && $store->deleteUser($user['handle']);
	wp_safe_redirect(admin_url('admin.php?page=scpt-link-settings&erased=' . ($done ? '1' : '0')));
	exit;
});

/** Text proposed in Settings > Privacy > Policy guide for the site that runs this server */
add_action('admin_init', function () {
	if (!function_exists('wp_add_privacy_policy_content')) {
		return;
	}
	wp_add_privacy_policy_content('SCPT Link Server', wp_kses_post(
		'<h2>ScreepT chat server</h2>'
		. '<p>If you use the optional chat server of this site from the ScreepT application, we process: a pseudonymous public key and its identifier, the user name and display name you chose, a list of identifiers of the contacts you allow, when you were last online, your address encrypted so that only the contact it is meant for can read it (deleted after a few minutes without news), and end-to-end encrypted chat data held for a few minutes until the other person collects it. We cannot read messages or addresses. Technical counters are kept without identifiers. Our web host may log the network address of each request in its access logs.</p>'
		. '<p>Purpose: to let your contacts find and reach you. Legal basis: your request to use the service (Art. 6(1)(b) GDPR) and our legitimate interest in running it securely (Art. 6(1)(f)). Retention: records of people inactive for the configured number of days (90 by default) are deleted. You can delete your record at any time from ScreepT (turn the server off) or by asking us.</p>'
	));
});

add_action('admin_post_scpt_link_save', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	check_admin_referer('scpt_link_save');
	$out = array();
	foreach (scpt_link_setting_fields() as $key => $f) {
		$raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
		if ($f[1] === 'text') {
			$v = trim(sanitize_text_field($raw));
			if ($key === 'trust_proxy_header' && !preg_match('/^[A-Za-z0-9-]{0,40}$/', $v)) {
				$v = '';
			}
			$out[$key] = function_exists('mb_substr') ? mb_substr($v, 0, $f[3]) : substr($v, 0, $f[3]);
			if ($key === 'server_name' && $out[$key] === '') {
				$out[$key] = 'SCPT Link Server';
			}
		} else {
			$n = (int) $raw;
			$n = max($f[2], min($f[3], $n));
			$out[$key] = $f[1] === 'mb' ? $n * 1048576 : $n;
		}
	}
	if (!empty($_POST['generate_code'])) {
		$out['access_code'] = wp_generate_password(32, false, false);
	}
	update_option('scpt_link_settings', $out, false);
	wp_safe_redirect(admin_url('admin.php?page=scpt-link-settings&saved=1'));
	exit;
});
