<?php
/*
 * SCPT Link Server - makes a personal access code for the standalone server:   php standalone/person.php "Mario"
 */

if (PHP_SAPI !== 'cli') {
	exit;
}
require __DIR__ . '/../core/autoload.php';
$people = array();
$code = ScptLink\Access::add($people, isset($argv[1]) ? $argv[1] : '', time());
echo "Code to give (it is not kept): $code\nLine for 'access_people' in config.php:\n";
foreach ($people as $key => $person) {
	echo "'$key' => array('name' => " . var_export($person['name'], true) . ", 'created' => {$person['created']}, 'expires' => 0, 'off' => 0),\n";
}
