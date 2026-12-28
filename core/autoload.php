<?php
/*
 * SCPT Link Server - loads the core (no Composer needed).
 */

foreach (array('Db', 'PdoDb', 'Schema', 'Config', 'Access', 'Crypto', 'Diary', 'Store', 'Bell', 'Front', 'Api', 'Http', 'Dashboard', 'WpdbDb') as $scptLinkClass) {
	$scptLinkFile = __DIR__ . '/' . $scptLinkClass . '.php';
	if (is_file($scptLinkFile)) {
		require_once $scptLinkFile;
	}
}
