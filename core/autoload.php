<?php
/*
 * SCPT Link Server - loads the core (no Composer needed).
 */

foreach (array('Db', 'PdoDb', 'Schema', 'Config', 'Crypto', 'Diary', 'Store', 'Api', 'Http', 'Dashboard', 'WpdbDb') as $scptLinkClass) {
	$scptLinkFile = __DIR__ . '/' . $scptLinkClass . '.php';
	if (is_file($scptLinkFile)) {
		require_once $scptLinkFile;
	}
}
