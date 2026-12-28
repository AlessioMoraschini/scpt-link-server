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
	add_submenu_page('scpt-link', 'SCPT Link people', 'People', 'manage_options', 'scpt-link-people', 'scpt_link_page_people');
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
	scpt_link_diary_controls();
	$part = add_query_arg(array('action' => 'scpt_link_dashboard', 'days' => $days, '_ajax_nonce' => wp_create_nonce('scpt_link_dashboard')), admin_url('admin-ajax.php'));
	echo ScptLink\Dashboard::live(scpt_link_dashboard_html($days), $part, scpt_link_config()->int('dashboard_refresh'));
	echo '</div>';
}

function scpt_link_dashboard_html($days) {
	return ScptLink\Dashboard::render(scpt_link_store(), scpt_link_config(), time(), $days, admin_url('admin.php?page=scpt-link'), false);
}

/** The dashboard alone, for the page that keeps itself up to date */
add_action('wp_ajax_scpt_link_dashboard', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed', '', array('response' => 403));
	}
	check_ajax_referer('scpt_link_dashboard');
	nocache_headers();
	header('Content-Type: text/html; charset=utf-8');
	echo scpt_link_dashboard_html(isset($_GET['days']) ? (int) $_GET['days'] : 7);
	exit;
});

/** Turns the connection diary on for a while, off, or empties it */
function scpt_link_diary_controls() {
	$until = scpt_link_config()->int('diary_until');
	$on = $until > time();
	if (scpt_link_config()->int('diary_keep') === 0) {
		echo '<p><strong>Connection diary:</strong> never kept (see Settings), so nothing is written.</p>';
		return;
	}
	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:10px 0"><input type="hidden" name="action" value="scpt_link_diary">';
	wp_nonce_field('scpt_link_diary');
	echo '<strong>Connection diary:</strong> ' . ($on ? ($until >= SCPT_LINK_NO_END ? 'on until you turn it off ' : 'on until ' . esc_html(gmdate('M j H:i', $until)) . ' UTC ') : 'off ');
	foreach ($on ? array('off' => 'Turn off') : array('day' => 'Turn on for 24 hours', 'week' => 'Turn on for 7 days', 'always' => 'Turn on until I turn it off') as $value => $label) {
		echo '<button class="button" name="diary" value="' . $value . '">' . $label . '</button> ';
	}
	echo '<button class="button" name="diary" value="clear">Delete its lines</button> <a href="#diary">See it</a></form>';
}

add_action('admin_post_scpt_link_diary', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	check_admin_referer('scpt_link_diary');
	$do = isset($_POST['diary']) ? sanitize_key(wp_unslash($_POST['diary'])) : '';
	if ($do === 'clear') {
		scpt_link_store()->diary()->clear();
	} elseif (in_array($do, array('day', 'week', 'always', 'off'), true)) {
		$settings = scpt_link_settings();
		$settings['diary_until'] = $do === 'off' ? 0 : ($do === 'always' ? SCPT_LINK_NO_END : time() + ($do === 'day' ? 1 : 7) * 86400);
		update_option('scpt_link_settings', $settings, false);
	}
	wp_safe_redirect(admin_url('admin.php?page=scpt-link'));
	exit;
});

/** Personal access codes: who may use the server, one by one */
function scpt_link_page_people() {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	$cfg = scpt_link_config();
	$people = $cfg->get('access_people');
	$mode = $cfg->int('access_mode');
	$now = time();
	echo '<div class="wrap"><h1>SCPT Link people</h1>';
	$fresh = get_transient('scpt_link_new_code_' . get_current_user_id());
	if (is_array($fresh)) {
		delete_transient('scpt_link_new_code_' . get_current_user_id());
		echo '<div class="notice notice-success"><p>Code of <strong>' . esc_html($fresh[0]) . '</strong>: <code style="font-size:15px;user-select:all">' . esc_html($fresh[1]) . '</code></p>'
			. '<p>Copy it now: it is not kept and cannot be shown again. They write it in ScreepT, Chat &gt; Settings &gt; Server, together with the address <code>' . esc_html(rest_url('scpt-link/v1')) . '</code>.</p></div>';
	}
	if ($mode === ScptLink\Access::SHARED) {
		echo '<div class="notice notice-info"><p>Personal codes are <strong>not used yet</strong>: give them out first, then choose who may use the server here below.</p></div>';
	} elseif ($mode === ScptLink\Access::PEOPLE && ScptLink\Access::active($people, $now) === 0) {
		echo '<div class="notice notice-warning"><p><strong>Nobody can use the server:</strong> only personal codes are accepted and none is valid.</p></div>';
	}
	$form = function ($do, $key = '') {
		$html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline"><input type="hidden" name="action" value="scpt_link_people">'
			. '<input type="hidden" name="do" value="' . esc_attr($do) . '"><input type="hidden" name="key" value="' . esc_attr($key) . '">';
		return $html . wp_nonce_field('scpt_link_people', '_wpnonce', true, false);
	};
	echo '<h2>Who may use the server</h2>' . $form('mode') . '<select name="mode">';
	$modes = array(
		ScptLink\Access::SHARED => $cfg->get('access_code') === '' ? 'Everybody (no code is set)' : 'Who has the code of the server',
		ScptLink\Access::BOTH => 'Who has the code of the server or a personal one (to move people over)',
		ScptLink\Access::PEOPLE => 'Only the people listed here',
	);
	foreach ($modes as $value => $label) {
		echo '<option value="' . (int) $value . '"' . selected($value, $mode, false) . '>' . esc_html($label) . '</option>';
	}
	echo '</select> <button class="button">Save</button></form>';
	echo '<h2>Add a person</h2>' . $form('add') . '<input name="name" type="text" class="regular-text" maxlength="60" required placeholder="Name or note, only for you" autocomplete="off"> '
		. '<select name="days"><option value="0">No end</option><option value="30">30 days</option><option value="90">90 days</option><option value="365">1 year</option></select> <button class="button button-primary">Make a code</button></form>';
	echo '<h2>People (' . count($people) . ')</h2>';
	if (!$people) {
		echo '<p>Nobody yet.</p></div>';
		return;
	}
	echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Name</th><th>Made on</th><th>Ends</th><th>State</th><th></th></tr></thead><tbody>';
	$states = array('ok' => 'Valid', 'code_off' => 'Turned off', 'code_expired' => 'Expired');
	foreach ($people as $key => $p) {
		$state = ScptLink\Access::state($p, $now);
		echo '<tr><td>' . esc_html($p['name']) . '</td><td>' . esc_html(gmdate('Y-m-d', $p['created'])) . '</td><td>' . ($p['expires'] ? esc_html(gmdate('Y-m-d', $p['expires'])) : 'never') . '</td><td>' . $states[$state] . '</td><td>'
			. $form($p['off'] ? 'on' : 'off', $key) . '<button class="button">' . ($p['off'] ? 'Turn on' : 'Turn off') . '</button></form> '
			. ($state === 'code_expired' ? $form('extend', $key) . '<button class="button">One more year</button></form> ' : '')
			. $form('renew', $key) . '<button class="button" onclick="return confirm(\'The old code stops working. Make a new one?\')">New code</button></form> '
			. $form('remove', $key) . '<button class="button button-link-delete" onclick="return confirm(\'Remove this person? Their code stops working.\')">Remove</button></form></td></tr>';
	}
	echo '</tbody></table><p class="description">A code turned off is refused at the next call, a few seconds. It says who may come in, not who they are: whoever has the code can use it, on more than one device too.</p></div>';
}

add_action('admin_post_scpt_link_people', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	check_admin_referer('scpt_link_people');
	$do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
	$key = isset($_POST['key']) ? sanitize_key(wp_unslash($_POST['key'])) : '';
	$settings = scpt_link_settings();
	$people = scpt_link_config()->get('access_people');
	$name = isset($_POST['name']) ? trim(sanitize_text_field(wp_unslash($_POST['name']))) : '';
	$code = '';
	if ($do === 'mode' && isset($_POST['mode']) && in_array((int) $_POST['mode'], array(0, 1, 2), true)) {
		$settings['access_mode'] = (int) $_POST['mode'];
	} elseif ($do === 'add' && $name !== '') {
		$name = function_exists('mb_substr') ? mb_substr($name, 0, 60) : substr($name, 0, 60);
		$code = ScptLink\Access::add($people, $name, time(), isset($_POST['days']) ? max(0, min(3650, (int) $_POST['days'])) : 0);
	} elseif (isset($people[$key])) {
		$name = $people[$key]['name'];
		if ($do === 'on' || $do === 'off') {
			$people[$key]['off'] = $do === 'off' ? 1 : 0;
		} elseif ($do === 'extend') {
			$people[$key]['expires'] = time() + 365 * 86400;
		} elseif ($do === 'renew') {
			$code = ScptLink\Access::renew($people, $key);
		} elseif ($do === 'remove') {
			unset($people[$key]);
		}
	}
	$settings['access_people'] = $people;
	update_option('scpt_link_settings', $settings, false);
	if ($code !== '') {
		set_transient('scpt_link_new_code_' . get_current_user_id(), array($name, $code), 120);
	}
	wp_safe_redirect(admin_url('admin.php?page=scpt-link-people'));
	exit;
});

/** The settings the page edits: key => [label, kind, min, max, help] (kind: text, int, mb, or choice with the options in place of min) */
function scpt_link_setting_fields() {
	return array(
		'server_name' => array('Server name', 'text', 1, 60, 'Shown to the apps.'),
		'access_code' => array('Access code', 'text', 0, 100, 'When set, the apps must send it: only people you gave it to can use the server. Leave empty for an open server. To give each person their own code see SCPT Link > People.'),
		'trust_proxy_header' => array('Address header', 'text', 0, 40, 'Only behind a proxy/CDN that adds the real address in a header (CF-Connecting-IP with Cloudflare, or X-Forwarded-For: its last address is used). Empty = use the connection address. Never set it if the site is reached directly: anybody could forge the header.'),
		'max_users' => array('Maximum users', 'int', 10, 1000000, 'Registrations stop at this number.'),
		'user_retention_days' => array('Forget inactive users after (days)', 'int', 1, 3650, 'Their user name, key and settings are deleted.'),
		'ip_ttl' => array('Forget the sealed addresses after (seconds)', 'int', 60, 86400, 'Encrypted for each contact by the app; kept only while its owner keeps announcing it.'),
		'online_window' => array('Online window (seconds)', 'int', 60, 3600, 'A user is "online" when the last update is younger than this (apps update every 60 s).'),
		'requests_max' => array('Requests at the same moment', 'int', 1, 100, 'The most PHP processes with a database connection the chat may use together. Above this the apps are told "busy" and try again by themselves; the rest is for your site. On a small shared host keep 3-6.'),
		'pipes_max' => array('Chats through the server at the same time', 'int', 1, 1000, 'New ones wait when they are too many, those already open go on. Chats that connect directly do not count.'),
		'mailbox_ttl_days_max' => array('Messages kept up to (days)', 'int', 1, 90, 'Sealed messages not picked up are deleted after this.'),
		'mailbox_total_max' => array('Message storage limit (MB)', 'mb', 1, 4096, 'Total size of the waiting messages.'),
		'rate_ip' => array('Requests per minute per address', 'int', 30, 100000, 'Above this the server answers "too many requests".'),
		'stats_retention_days' => array('Keep statistics (days)', 'int', 7, 3650, 'Hourly counters, no personal data.'),
		'diary_keep' => array('Keep the connection diary', 'choice', array(0 => 'Never (nothing is written)', 3600 => '1 hour', 21600 => '6 hours', 86400 => '24 hours', 172800 => '2 days', 604800 => '7 days',
			2592000 => '30 days', 7776000 => '90 days', -1 => 'Always'), 0, 'Errors and outcomes of the connections, without personal data. Older lines are deleted. It is turned on from the dashboard.'),
		'diary_max_mb' => array('Connection diary size limit (MB)', 'int', 1, 500, 'Above this (estimated) size the oldest lines make room for the new ones, also with "Always".'),
		'dashboard_refresh' => array('Update the dashboard every', 'choice', array(0 => 'Never (only when I load the page)', 1 => '1 second', 2 => '2 seconds', 5 => '5 seconds', 10 => '10 seconds', 30 => '30 seconds', 60 => '1 minute'), 0,
			'Only while the page is in sight. Every update is a request to this site: on a small shared host prefer 5 seconds or more.'),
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
		if ($f[1] === 'choice') {
			echo '<select id="scpt_' . esc_attr($key) . '" name="' . esc_attr($key) . '">';
			foreach ($f[2] as $option => $label) {
				echo '<option value="' . (int) $option . '"' . selected((int) $option, (int) $value, false) . '>' . esc_html($label) . '</option>';
			}
			echo '</select><p class="description">' . esc_html($f[4]) . '</p></td></tr>';
			continue;
		}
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
		. '<li>No request ever waits on the server: the apps ask often (twice a second while people write, less when they do not) and most of those questions are answered without WordPress and without the database.</li>'
		. '<li>' . (scpt_link_gate() === null || scpt_link_gate()['dir'] === '' ? '<strong>The protection of the site is off:</strong> <code>' . esc_html(scpt_link_dir()) . '</code> cannot be written or this host has no file locks. The server works, but without a limit of simultaneous requests: keep the access code on.' : 'The protection of the site is on: calls without the access code are refused before the database is opened, and at most ' . scpt_link_config()->int('requests_max') . ' requests at once go further.') . '</li>'
		. '<li>' . (scpt_link_gate() === null || scpt_link_gate()['fast'] === '' ? 'The fast entry point cannot be used here: every call loads WordPress.' : 'The apps use the fast entry point: <code>' . esc_html(scpt_link_gate()['fast']) . '</code>. If a security plugin blocks PHP files in the plugins folder they go back to the REST API, which weighs more.') . '</li>'
		. '<li>No plugin can stop a flood of requests big enough to fill the host: for that put a service such as Cloudflare in front of the site, or this server on another hosting (the address can be changed in the apps).</li>'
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

/**
 * The privacy text for the people who use this server, filled with this site's data and settings (retention, times). English,
 * or Italian when the site is in Italian. Shown in Settings > Privacy > Policy guide and by the shortcode [scpt_link_privacy].
 */
function scpt_link_policy_html() {
	$cfg = scpt_link_config();
	$name = esc_html(get_bloginfo('name'));
	$mail = esc_html(get_option('admin_email'));
	$users = (int) $cfg->int('user_retention_days');
	$minutes = max(1, (int) round($cfg->int('ip_ttl') / 60));
	$pipe = max(1, (int) round($cfg->int('pipe_ttl') / 60));
	$stats = (int) $cfg->int('stats_retention_days');
	$letters = (int) $cfg->int('mailbox_ttl_days_max');
	$diary = $cfg->int('diary_keep');
	$people = count($cfg->get('access_people')) > 0;
	if (strpos(get_locale(), 'it') === 0) {
		return '<h3>Server chat di ScreepT</h3>'
			. '<p>Titolare del trattamento: ' . $name . ' (contatto: ' . $mail . '). Questo server &egrave; opzionale: chi usa ScreepT lo sceglie, chat per chat. Le chat lasciate su &laquo;solo diretto&raquo; non lo contattano.</p>'
			. '<p><strong>Dati trattati per le chat che lo usano:</strong> identificativo della chiave pubblica; nome utente e nome visualizzato scelti dall&rsquo;utente; elenco degli identificativi dei contatti consentiti; inviti mandati per nome utente, cifrati per chi li riceve, fino al ritiro o per un giorno; orario dell&rsquo;ultimo accesso e numero di aggiornamenti; l&rsquo;indirizzo dell&rsquo;utente, <em>cifrato dall&rsquo;applicazione in modo che solo il contatto destinatario possa leggerlo</em> (dimenticato dopo circa ' . $minutes . ' minuti senza aggiornamenti); dati di chat cifrati da un estremo all&rsquo;altro, conservati al massimo ' . $pipe . ' minuti finch&eacute; l&rsquo;altra persona non li ritira; messaggi per chi &egrave; assente, sigillati dall&rsquo;applicazione, finch&eacute; il destinatario non li riceve e comunque al massimo ' . $letters . ' giorni. Contatori statistici orari senza identificativi (' . $stats . ' giorni). ' . ($people ? 'Per chi ha un codice di accesso personale: il nome o la nota scritti dal gestore e le date del codice, fino alla rimozione; il server non registra quale chiave usa quale codice. ' : '') . ($diary === 0 ? '' : 'Solo quando il gestore lo accende per risolvere un problema, un diario tecnico degli esiti dei collegamenti, senza indirizzi, nomi, identificativi o contenuti, con codici che cambiano ogni giorno (conservazione: ' . ScptLink\Diary::keepText($diary, true) . ').') . ' Il server non pu&ograve; leggere messaggi n&eacute; indirizzi. Il fornitore di hosting pu&ograve; registrare l&rsquo;indirizzo di rete di ogni richiesta nei propri log di accesso.</p>'
			. '<p><strong>Finalit&agrave; e base giuridica:</strong> permettere ai contatti di trovarsi e raggiungersi (richiesta dell&rsquo;utente, art. 6.1.b GDPR) e gestire il servizio in sicurezza (legittimo interesse, art. 6.1.f). <strong>Conservazione:</strong> i record di chi non si collega da ' . $users . ' giorni sono cancellati. <strong>Diritti:</strong> l&rsquo;utente pu&ograve; cancellare il proprio record disattivando o cambiando il server in ScreepT, oppure scrivendo a ' . $mail . '; pu&ograve; chiedere accesso, rettifica, limitazione e opposizione, e proporre reclamo all&rsquo;autorit&agrave; di controllo (in Italia il Garante per la protezione dei dati personali).</p>';
	}
	return '<h3>ScreepT chat server</h3>'
		. '<p>Controller: ' . $name . ' (contact: ' . $mail . '). This server is optional: people who use ScreepT choose it chat by chat. Chats left on "direct only" never contact it.</p>'
		. '<p><strong>Data processed for chats that use it:</strong> the identifier of a public key; the user name and display name the person chose; the identifiers of the contacts they allow; invites sent by user name, encrypted for the receiver, until picked up or for one day; the time of the last visit and the number of updates; the person\'s address, <em>encrypted by the application so that only the intended contact can read it</em> (forgotten after about ' . $minutes . ' minutes without news); end-to-end encrypted chat data, kept at most ' . $pipe . ' minutes until the other person collects it; messages for who is away, sealed by the application, until the receiver has them and at most ' . $letters . ' days. Hourly statistical counters without identifiers (' . $stats . ' days). ' . ($people ? 'For who has a personal access code: the name or note written by the operator and the dates of the code, until removed; the server does not record which key uses which code. ' : '') . ($diary === 0 ? '' : 'Only while the operator turns it on to solve a problem, a technical diary of how connections went, without addresses, names, identifiers or content, with codes that change every day (kept: ' . ScptLink\Diary::keepText($diary) . ').') . ' The server cannot read messages or addresses. The hosting provider may log the network address of each request in its own access logs.</p>'
		. '<p><strong>Purpose and legal basis:</strong> letting contacts find and reach each other (the person\'s request, Art. 6(1)(b) GDPR) and running the service securely (legitimate interest, Art. 6(1)(f)). <strong>Retention:</strong> records of people who have not connected for ' . $users . ' days are deleted. <strong>Rights:</strong> a person can delete their record by turning the server off or changing it in ScreepT, or by writing to ' . $mail . '; they may ask for access, rectification, restriction and objection, and lodge a complaint with their data protection authority.</p>';
}

add_shortcode('scpt_link_privacy', function () {
	return scpt_link_policy_html();
});

/** Text proposed in Settings > Privacy > Policy guide for the site that runs this server */
add_action('admin_init', function () {
	if (function_exists('wp_add_privacy_policy_content')) {
		wp_add_privacy_policy_content('SCPT Link Server', wp_kses_post(scpt_link_policy_html()));
	}
});

add_action('admin_post_scpt_link_save', function () {
	if (!current_user_can('manage_options')) {
		wp_die('Not allowed');
	}
	check_admin_referer('scpt_link_save');
	$out = scpt_link_settings(); // what this page does not edit stays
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
		} elseif ($f[1] === 'choice') {
			$out[$key] = isset($f[2][(int) $raw]) && is_numeric($raw) ? (int) $raw : scpt_link_config()->int($key);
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
	if ($out['diary_keep'] === 0) {
		scpt_link_store()->diary()->clear();
	} else {
		scpt_link_store()->diary()->cleanup(time());
	}
	wp_safe_redirect(admin_url('admin.php?page=scpt-link-settings&saved=1'));
	exit;
});
