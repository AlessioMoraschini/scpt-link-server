<?php
/*
 * SCPT Link Server - housekeeping (expired pipes, messages, forgotten addresses). Run it from cron every 10-15 minutes:
 *   php /path/to/standalone/cron.php
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
require __DIR__ . '/bootstrap.php';
$app = scptLinkBoot();
$app['api']->maintenance();
echo "done\n";
