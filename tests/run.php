<?php
/*
 * SCPT Link Server - test runner (no framework). Needs the OpenSSL extension for the signatures:
 *   php -d extension=openssl tests/run.php
 */

require __DIR__ . '/../core/autoload.php';

use ScptLink\Api;
use ScptLink\Config;
use ScptLink\Crypto;
use ScptLink\PdoDb;
use ScptLink\Store;

if (!function_exists('openssl_sign')) {
	fwrite(STDERR, "OpenSSL is not loaded: run with  php -d extension=openssl tests/run.php\n");
	exit(2);
}

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = 0;

function check($ok, $label) {
	if ($ok) {
		$GLOBALS['passed']++;
	} else {
		$GLOBALS['failed']++;
		echo "FAIL: $label\n";
	}
}

function same($expected, $actual, $label) {
	$ok = $expected === $actual;
	check($ok, $label . ($ok ? '' : ' (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')'));
}

/** One test installation of the server with a clock we set by hand */
final class Rig {
	public $now = 1800000000;
	public $api;
	public $store;
	public $sleeps = 0;

	public function __construct(array $config = array()) {
		static $counter = 0;
		$counter++;
		$mysql = getenv('SCPT_TEST_MYSQL'); // host:port:user:password:database  (the database is created and emptied)
		if ($mysql) {
			list($host, $port, $user, $pass, $dbname) = explode(':', $mysql);
			if ($counter === 1) {
				$admin = new PDO("mysql:host=$host;port=$port", $user, $pass);
				$admin->exec("DROP DATABASE IF EXISTS `$dbname`");
				$admin->exec("CREATE DATABASE `$dbname` CHARACTER SET utf8mb4");
			}
			$db = new PdoDb(new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $user, $pass));
		} elseif (getenv('SCPT_TEST_WPDB')) {
			// the core through the WordPress adapter (FakeWpdb stands in for $wpdb); the schema is made by the PDO adapter
			require_once __DIR__ . '/FakeWpdb.php';
			$pdo = new PDO('sqlite::memory:');
			\ScptLink\Schema::install(new PdoDb($pdo), 't' . $counter . '_');
			$db = new \ScptLink\WpdbDb(new FakeWpdb($pdo));
		} else {
			$db = PdoDb::sqlite(':memory:');
		}
		$cfg = new Config($config);
		$this->store = new Store($db, 't' . $counter . '_', $cfg);
		if (!getenv('SCPT_TEST_WPDB')) {
			$this->store->install();
		}
		$self = $this;
		$this->api = new Api($this->store, $cfg, function () use ($self) {
			return $self->now;
		}, function ($ms) use ($self) {
			$self->sleeps++;
			$self->now += 1; // the fake clock moves while the server "waits"
		});
		$this->api->setAutoCleanup(false);
	}

	public function call($method, $route, array $body = array(), array $query = array(), array $headers = array(), $ip = '203.0.113.7') {
		list($status, $out) = $this->api->handle($method, $route, $query, $body, $headers, $ip);
		return array($status, $out);
	}
}

/** A user: a P-256 key like the Java client's, signing the same strings */
final class Person {
	public $key;
	public $der;
	public $handle;
	public $b64;

	public function __construct() {
		$this->key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
		$pem = openssl_pkey_get_details($this->key)['key'];
		$this->der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $pem));
		$this->b64 = base64_encode($this->der);
		$this->handle = Crypto::handleOf($this->der);
	}

	public function sign($message) {
		openssl_sign($message, $sig, $this->key, OPENSSL_ALGO_SHA256);
		return base64_encode($sig);
	}

	public function presence(Rig $rig, array $o = array()) {
		$o += array('username' => '', 'name' => '', 'app' => 'ScreepT 0.9.120', 'sealed' => '', 'allow' => '', 'ts' => $rig->now * 1000);
		$msg = implode("\n", array('SCPT-LINK-PRESENCE-2', $this->handle, $o['ts'], $o['username'], $o['name'], $o['app'], hash('sha256', $o['allow']), hash('sha256', $o['sealed'])));
		$body = array('key' => $this->b64, 'handle' => $this->handle, 'username' => $o['username'], 'name' => $o['name'], 'app' => $o['app'],
			'sealed' => $o['sealed'], 'allow' => $o['allow'], 'ts' => $o['ts'], 'sig' => $this->sign($msg));
		return $rig->call('POST', '/v1/presence', $body, array(), isset($o['headers']) ? $o['headers'] : array(), isset($o['ip']) ? $o['ip'] : '203.0.113.7');
	}

	public function lookup(Rig $rig, $who, array $o = array()) {
		$ts = isset($o['ts']) ? $o['ts'] : $rig->now * 1000;
		$body = array('req' => $this->handle, 'who' => $who, 'ts' => $ts, 'sig' => $this->sign(implode("\n", array('SCPT-LINK-LOOKUP-1', $this->handle, $ts, $who))));
		return $rig->call('POST', '/v1/lookup', $body);
	}
}

// ================================================================================================ info

$r = new Rig();
list($s, $o) = $r->call('GET', '/v1/info');
same(200, $s, 'info status');
same(1, $o['proto'], 'info protocol');
same(true, in_array('mailbox', $o['features'], true), 'info features');
same(1800000000, $o['time'], 'info time');
list($s, $o) = $r->call('GET', '/v1/nothing');
same(404, $s, 'unknown route');

// ======================================================================================== presence

$alice = new Person();
$bob = new Person();
$carolHandle = str_repeat('c', 32);
list($s, $o) = $alice->presence($r, array('username' => 'Alice', 'name' => 'Alice A.', 'allow' => $bob->handle));
same('bad_username', $o['error'], 'user names are lower case: nothing is rewritten under a signature');
list($s, $o) = $alice->presence($r, array('username' => 'alice', 'name' => 'Alice A.', 'allow' => $bob->handle));
same(200, $s, 'presence created');
same(true, $o['created'], 'presence created flag');
same('203.0.113.7', $o['seen'], 'presence returns the seen address');
same($alice->handle, $o['handle'], 'handle is the key hash');
$r->now += 60;
$blobForBob = base64_encode(str_repeat('x', 40));
list($s, $o) = $alice->presence($r, array('username' => 'alice', 'name' => 'Alice A.', 'allow' => $bob->handle, 'sealed' => $bob->handle . ':' . $blobForBob));
same(200, $s, 'presence updated');
same(false, $o['created'], 'second presence is an update');

list($s, $o) = $bob->presence($r, array('username' => 'alice'));
same(409, $s, 'user name taken by another key');
same('username_taken', $o['error'], 'username_taken code');
list($s, $o) = $bob->presence($r, array('username' => 'bob'));
same(200, $s, 'bob registers without publishing his address');

// bad inputs
$bad = $alice->presence($r, array('ts' => $r->now * 1000 - 400000));
same('clock', $bad[1]['error'], 'old timestamp is refused');
$fake = new Person();
$body = array('key' => $fake->b64, 'handle' => $alice->handle, 'ts' => $r->now * 1000, 'sig' => 'AAAA');
list($s, $o) = $r->call('POST', '/v1/presence', $body);
same('bad_handle', $o['error'], 'handle must come from the key');
list($s, $o) = $r->call('POST', '/v1/presence', array('key' => 'AAAA', 'handle' => 'x', 'ts' => 1));
same('bad_key', $o['error'], 'garbage key');
$body = array('key' => $alice->b64, 'handle' => $alice->handle, 'username' => '', 'name' => '', 'app' => 'x', 'allow' => '', 'ts' => $r->now * 1000 + 1000, 'sig' => $bob->sign('whatever'));
list($s, $o) = $r->call('POST', '/v1/presence', $body);
same(403, $s, 'a signature of another key is refused');
list($s, $o) = $alice->presence($r, array('ts' => ($r->now - 100) * 1000));
same(409, $s, 'replay of an older update is refused (stale)');
list($s, $o) = $alice->presence($r, array('name' => str_repeat('x', 41), 'ts' => $r->now * 1000 + 10));
same('bad_name', $o['error'], 'name too long');
list($s, $o) = $alice->presence($r, array('username' => 'a b', 'ts' => $r->now * 1000 + 11));
same('bad_username', $o['error'], 'user name with a space');
list($s, $o) = $alice->presence($r, array('allow' => 'zz', 'ts' => $r->now * 1000 + 12));
same('bad_allow', $o['error'], 'allow list must be hex handles');
list($s, $o) = $alice->presence($r, array('sealed' => $carolHandle . ':' . $blobForBob, 'allow' => $bob->handle, 'ts' => $r->now * 1000 + 13));
same('bad_sealed', $o['error'], 'a sealed address is only for a handle of the allow list');
list($s, $o) = $alice->presence($r, array('sealed' => $bob->handle . ':!!', 'allow' => $bob->handle, 'ts' => $r->now * 1000 + 14));
same('bad_sealed', $o['error'], 'a sealed address is base64');

// ============================================================================================ lookup

list($s, $o) = $bob->lookup($r, 'alice');
same(200, $s, 'lookup by user name');
same(true, $o['found'], 'alice found');
same($alice->handle, $o['handle'], 'lookup handle');
same($blobForBob, $o['sealed'], 'alice sealed her address for bob: bob gets the blob, nothing readable');
same(false, isset($o['ip']) || isset($o['port']), 'the server never returns a plain address');
same(true, $o['online'], 'alice is online');
$carol = new Person();
$carol->presence($r);
list($s, $o) = $carol->lookup($r, $alice->handle);
same(true, $o['found'], 'lookup by handle');
same(false, isset($o['sealed']), 'carol has no sealed address: nothing');
same(false, $o['online'], 'carol is not in the allow list: she does not learn that alice is online');
list($s, $o) = $alice->lookup($r, $bob->handle);
same(true, $o['found'] && !isset($o['sealed']), 'bob never published an address');
list($s, $o) = $alice->lookup($r, 'nobodyhere');
same(false, $o['found'], 'unknown name');
$stranger = new Person();
list($s, $o) = $stranger->lookup($r, 'alice');
same(403, $s, 'an unregistered key cannot look anyone up');
list($s, $o) = $bob->lookup($r, 'alice', array('ts' => ($r->now - 1000) * 1000));
same('clock', $o['error'], 'lookup with an old ts');
$body = array('req' => $bob->handle, 'who' => 'alice', 'ts' => $r->now * 1000, 'sig' => $alice->sign("SCPT-LINK-LOOKUP-1\n{$bob->handle}\n" . ($r->now * 1000) . "\nalice"));
list($s, $o) = $r->call('POST', '/v1/lookup', $body);
same(403, $s, 'bob cannot be impersonated by alice\'s key');
$r->now += 200;
list($s, $o) = $bob->lookup($r, 'alice');
same(false, $o['online'], 'alice is offline after the window');

// ============================================================================================ forget

$r->now += 1;
$ts = $r->now * 1000;
list($s, $o) = $r->call('POST', '/v1/forget', array('key' => $carol->b64, 'ts' => $ts, 'sig' => $carol->sign("SCPT-LINK-FORGET-1\n{$carol->handle}\n$ts")));
same(true, $o['deleted'], 'forget deletes the record');
same(null, $r->store->user($carol->handle), 'record is gone');
list($s, $o) = $r->call('POST', '/v1/forget', array('key' => $alice->b64, 'ts' => $ts, 'sig' => $carol->sign('x')));
same(403, $s, 'forget needs the right signature');

// ============================================================================================== pipe

$token = str_repeat('ab', 32);
$r->now += 5;
list($s, $o) = $r->call('GET', "/v1/pipe/$token/0", array(), array('after' => 0));
same(200, $s, 'poll on an empty pipe');
same(array(), $o['chunks'], 'nothing yet');
same(false, $o['peer'], 'the other side has not come');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/1", array('seq' => 1, 'data' => base64_encode('hello')));
same(200, $s, 'side 1 writes');
same(false, $o['dup'], 'not a duplicate');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/1", array('seq' => 1, 'data' => base64_encode('hello')));
same(true, $o['dup'], 'the same seq again is a retry');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/1", array('seq' => 2, 'data' => base64_encode('world')));
list($s, $o) = $r->call('GET', "/v1/pipe/$token/0", array(), array('after' => 0));
same(2, count($o['chunks']), 'side 0 reads both chunks in order');
same(array(1, 2), array($o['chunks'][0]['seq'], $o['chunks'][1]['seq']), 'chunk order');
same('hello', base64_decode($o['chunks'][0]['data']), 'chunk content');
same(true, $o['peer'], 'side 1 is present');
list($s, $o) = $r->call('GET', "/v1/pipe/$token/0", array(), array('after' => 2));
same(array(), $o['chunks'], 'acknowledged chunks are not sent again');
same(0, (int) count($r->store->pipeChunks($token, 1, 0, 10)), 'acknowledged chunks are deleted');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/0", array('seq' => 1, 'data' => base64_encode('reply')));
list($s, $o) = $r->call('GET', "/v1/pipe/$token/1", array(), array('after' => 0));
same('reply', base64_decode($o['chunks'][0]['data']), 'the other direction');
// close
$r->call('POST', "/v1/pipe/$token/0", array('seq' => 2, 'data' => base64_encode('last')));
$r->call('POST', "/v1/pipe/$token/0/close");
list($s, $o) = $r->call('GET', "/v1/pipe/$token/1", array(), array('after' => 1));
same(false, $o['closed'], 'data is delivered before the close is reported');
list($s, $o) = $r->call('GET', "/v1/pipe/$token/1", array(), array('after' => 2));
same(true, $o['closed'], 'closed once drained');
// limits and validation
list($s, $o) = $r->call('GET', '/v1/pipe/zz/0');
same(404, $s, 'a token must be 64 hex digits');
list($s, $o) = $r->call('GET', "/v1/pipe/$token/2");
same(404, $s, 'sides are 0 and 1');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/0", array('seq' => 0, 'data' => 'QQ=='));
same('bad_seq', $o['error'], 'seq from 1');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/0", array('seq' => 5, 'data' => 'not base64!'));
same('bad_data', $o['error'], 'data must be base64');
list($s, $o) = $r->call('POST', "/v1/pipe/$token/0", array('seq' => 5, 'data' => str_repeat('A', 30000)));
same(413, $s, 'chunk too large');
// long poll: nothing arrives, the server waits, the fake clock moves
$token2 = str_repeat('cd', 32);
$r->sleeps = 0;
list($s, $o) = $r->call('GET', "/v1/pipe/$token2/0", array(), array('after' => 0, 'wait' => 3));
same(array(), $o['chunks'], 'long poll ends empty');
check($r->sleeps >= 1, 'long poll waited');
check($r->sleeps <= 4, 'long poll does not wait past its time');
// pipe quota
$small = new Rig(array('pipe_chunks_max' => 2));
$small->call('POST', "/v1/pipe/$token/0", array('seq' => 1, 'data' => 'QQ=='));
$small->call('POST', "/v1/pipe/$token/0", array('seq' => 2, 'data' => 'QQ=='));
list($s, $o) = $small->call('POST', "/v1/pipe/$token/0", array('seq' => 3, 'data' => 'QQ=='));
same(429, $s, 'a pipe has a chunk quota');

// ========================================================================================== mailbox

$box = bin2hex(random_bytes(32));
$drop = hash('sha256', hex2bin($box));
list($s, $o) = $r->call('POST', "/v1/mailbox/put/$drop", array('blob' => base64_encode('sealed one'), 'ttl_days' => 3));
same(201, $s, 'mailbox put');
$first = $o['id'];
list($s, $o) = $r->call('POST', "/v1/mailbox/put/$drop", array('blob' => base64_encode('sealed two')));
list($s, $o) = $r->call('GET', "/v1/mailbox/get/$box");
same(2, count($o['items']), 'mailbox get with the box id');
same('sealed one', base64_decode($o['items'][0]['blob']), 'mailbox order');
list($s, $o) = $r->call('GET', "/v1/mailbox/get/$drop");
same(0, count($o['items']), 'the drop id cannot read what it deposited');
list($s, $o) = $r->call('GET', "/v1/mailbox/get/$box", array(), array('after' => $first));
same(1, count($o['items']), 'after skips what was seen');
list($s, $o) = $r->call('POST', "/v1/mailbox/ack/$box", array('upto' => $first));
same(1, $o['removed'], 'ack removes up to the id');
list($s, $o) = $r->call('GET', "/v1/mailbox/get/$box");
same(1, count($o['items']), 'one message left');
$r->now += 40 * 86400;
list($s, $o) = $r->call('GET', "/v1/mailbox/get/$box");
same(0, count($o['items']), 'expired messages are not served');
list($s, $o) = $r->call('POST', "/v1/mailbox/put/$drop", array('blob' => str_repeat('A', 60000)));
same(413, $s, 'message too large');
$tiny = new Rig(array('mailbox_per_box_max' => 1));
$tiny->call('POST', "/v1/mailbox/put/$drop", array('blob' => 'QQ=='));
list($s, $o) = $tiny->call('POST', "/v1/mailbox/put/$drop", array('blob' => 'QQ=='));
same('box_full', $o['error'], 'a box has a message quota');
list($s, $o) = $r->call('POST', "/v1/mailbox/put/$drop", array('blob' => 'QQ==', 'ttl_days' => 0));
same(400, $s, 'ttl_days from 1');

// ===================================================================================== access, rate

$locked = new Rig(array('access_code' => 'sesame'));
list($s, $o) = $locked->call('GET', '/v1/info');
same(true, $o['code_required'], 'info announces the access code');
list($s, $o) = $locked->call('GET', "/v1/pipe/$token/0");
same(401, $s, 'no code, no access');
list($s, $o) = $locked->call('GET', "/v1/pipe/$token/0", array(), array(), array('x-scpt-code' => 'wrong'));
same(401, $s, 'wrong code');
list($s, $o) = $locked->call('GET', "/v1/pipe/$token/0", array(), array(), array('x-scpt-code' => 'sesame'));
same(200, $s, 'right code');

$busy = new Rig(array('rate_ip' => 3));
for ($i = 0; $i < 3; $i++) {
	$busy->call('GET', "/v1/pipe/$token/0");
}
list($s, $o) = $busy->call('GET', "/v1/pipe/$token/0");
same(429, $s, 'per-address limit');
list($s, $o) = $busy->call('GET', "/v1/pipe/$token/0", array(), array(), array(), '198.51.100.9');
same(200, $s, 'another address is not limited');

$pr = new Rig(array('rate_presence' => 2));
$p = new Person();
$p->presence($pr, array('ts' => $pr->now * 1000));
$p->presence($pr, array('ts' => $pr->now * 1000 + 1));
list($s, $o) = $p->presence($pr, array('ts' => $pr->now * 1000 + 2));
same(429, $s, 'presence updates are limited per user');

// ============================================================================== cleanup and stats

$c = new Rig();
$u = new Person();
$u->presence($c);
$other = new Person();
$u->presence($c, array('allow' => $other->handle, 'sealed' => $other->handle . ':' . base64_encode(str_repeat('y', 40)), 'ts' => $c->now * 1000 + 5));
check($c->store->sealedFor($u->handle, $other->handle, $c->now) !== null, 'sealed address stored');
check(!array_key_exists('ip', $c->store->user($u->handle)), 'no plain address column');
$c->now += 700;
$c->api->maintenance();
same(null, $c->store->sealedFor($u->handle, $other->handle, $c->now), 'the sealed address is forgotten after ip_ttl');
check($c->store->user($u->handle) !== null, 'the user (name, key) is kept');
$c->now += 91 * 86400;
$c->api->maintenance();
same(null, $c->store->user($u->handle), 'inactive users are deleted');

$st = new Rig();
$a = new Person();
$a->presence($st);
$st->call('POST', "/v1/pipe/$token/0", array('seq' => 1, 'data' => base64_encode('12345678')));
$hour = intdiv($st->now, 3600) * 3600;
$stats = array();
foreach ($st->store->statsSince($hour) as $row) {
	$stats[$row['metric']] = (int) $row['val'];
}
same(1, $stats['presence'], 'stat presence');
same(1, $stats['new_users'], 'stat new users');
same(1, $stats['pipe_new'], 'stat pipes');
same(8, $stats['pipe_bytes'], 'stat pipe bytes');
same(1, $stats['online_max'], 'stat online peak');
check(!isset($stats['denied']), 'no denial yet');

// the answers never carry anything but what the protocol defines
list($s, $o) = $st->call('GET', '/v1/info');
check(!isset($o['users']) && !isset($o['ip']), 'info leaks nothing');

// ================================================================================================ dashboard

$d = new Rig();
$evil = new Person();
$evil->presence($d, array('username' => 'mallory', 'name' => '<script>alert(1)</script>', 'app' => 'ScreepT 0.9.120'));
for ($i = 0; $i < 30; $i++) {
	$d->now += 3600 * 3;
	$q = new Person();
	$q->presence($d, array('username' => 'user' . $i, 'ts' => $d->now * 1000));
	$d->call('POST', "/v1/pipe/$token/0", array('seq' => $i + 1, 'data' => base64_encode(str_repeat('x', 500 * ($i + 1)))));
}
$cfgD = new Config();
foreach (array(1, 7, 30, 99) as $days) {
	$html = \ScptLink\Dashboard::render($d->store, $cfgD, $d->now, $days, '/admin?page=x', true);
	check(strpos($html, 'People online') !== false && strpos($html, '<svg') !== false, "dashboard renders for $days days");
	check(strpos($html, '<script>alert') === false, 'dashboard escapes names');
	check(strpos($html, '203.0.113.7') === false && strpos($html, '203.0.') === false, 'dashboard shows no address at all');
}
$empty = new Rig();
check(strpos(\ScptLink\Dashboard::render($empty->store, $cfgD, $empty->now, 7, '/x'), 'No data in this period') !== false, 'dashboard with no data');
same('1.2 KB', \ScptLink\Dashboard::bytes(1234), 'bytes format');
same('2001:db8::*', \ScptLink\Dashboard::maskIp('2001:db8:1:2::5'), 'ipv6 mask');

echo "\n{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit($GLOBALS['failed'] === 0 ? 0 : 1);
