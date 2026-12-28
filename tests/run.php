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
	public $db;
	public $prefix;

	public function __construct(array $config = array()) {
		static $counter = 0;
		$counter++;
		$mysql = getenv('SCPT_TEST_MYSQL'); // host:port:user:password:database  (the database is created and emptied)
		if ($mysql) { // with SCPT_TEST_WPDB too: through the WordPress adapter (FakeWpdb stands in for $wpdb)
			list($host, $port, $user, $pass, $dbname) = explode(':', $mysql);
			if ($counter === 1) {
				$admin = new PDO("mysql:host=$host;port=$port", $user, $pass);
				$admin->exec("DROP DATABASE IF EXISTS `$dbname`");
				$admin->exec("CREATE DATABASE `$dbname` CHARACTER SET utf8mb4");
			}
			$pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $user, $pass);
			$db = new PdoDb($pdo);
			if (getenv('SCPT_TEST_WPDB')) {
				require_once __DIR__ . '/FakeWpdb.php';
				$db = new \ScptLink\WpdbDb(new FakeWpdb($pdo));
			}
		} else {
			$db = PdoDb::sqlite(':memory:');
		}
		$this->db = $db;
		$this->prefix = 't' . $counter . '_';
		$cfg = new Config($config);
		$this->store = new Store($db, 't' . $counter . '_', $cfg);
		$this->store->install();
		$self = $this;
		$this->api = new Api($this->store, $cfg, function () use ($self) {
			return $self->now;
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
same(true, in_array('letters', $o['features'], true), 'info features');
same(1800000000, $o['time'], 'info time');
list($s, $o) = $r->call('GET', '/v1/nothing');
same(404, $s, 'unknown route');

// ======================================================================================== presence

$alice = new Person();
$bob = new Person();
$carolHandle = str_repeat('c', 32);
$caps = new Rig();
list($s, $o) = $alice->presence($caps, array('username' => 'Alice'));
same(200, $s, 'capital letters are allowed in a user name');
same('Alice', $caps->store->user($alice->handle)['username'], 'and kept as written');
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
list($s, $o) = $bob->presence($r, array('username' => 'ALICE'));
same('username_taken', isset($o['error']) ? $o['error'] : '', 'a name that differs only by its capital letters is the same name');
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
// apps before 0.1.4 ask to wait: nobody waits, a request that does holds a PHP process of the site
$token2 = str_repeat('cd', 32);
list($s, $o) = $r->call('GET', "/v1/pipe/$token2/0", array(), array('after' => 0, 'wait' => 3));
same(array(array(), 500), array($o['chunks'], $o['next']), 'an empty answer at once, and when to come back');
// a failed attempt does not spoil the next one with the same token
$token3 = str_repeat('c', 64);
$r->call('POST', "/v1/pipe/$token3/0", array('seq' => 1, 'data' => base64_encode('old')));
$r->call('POST', "/v1/pipe/$token3/0/close");
list($s, $o) = $r->call('GET', "/v1/pipe/$token3/1", array(), array('after' => 0));
same(array(false, false, 0), array($o['closed'], $o['peer'], count($o['chunks'])), 'who left before we came is not there');
$r->call('POST', "/v1/pipe/$token3/0", array('seq' => 1, 'data' => base64_encode('new')));
list($s, $o) = $r->call('GET', "/v1/pipe/$token3/1", array(), array('after' => 0));
same(array(false, true, base64_encode('new')), array($o['closed'], $o['peer'], $o['chunks'][0]['data']), 'coming back opens the pipe again');
$r->call('POST', "/v1/pipe/$token3/0", array('seq' => 2, 'data' => base64_encode('new 2')));
$r->call('POST', "/v1/pipe/$token3/0", array('seq' => 1, 'data' => base64_encode('newer')));
list($s, $o) = $r->call('GET', "/v1/pipe/$token3/1", array(), array('after' => 0));
same(array(1, base64_encode('newer')), array(count($o['chunks']), $o['chunks'][0]['data']), 'a new beginning without a close replaces the old chunks');
list($s, $o) = $r->call('POST', "/v1/pipe/$token3/0", array('seq' => 1, 'data' => base64_encode('newer')));
same(true, $o['dup'], 'the same first chunk is only a retry');

// pipe quota
$small = new Rig(array('pipe_chunks_max' => 2));
$small->call('POST', "/v1/pipe/$token/0", array('seq' => 1, 'data' => 'QQ=='));
$small->call('POST', "/v1/pipe/$token/0", array('seq' => 2, 'data' => 'QQ=='));
list($s, $o) = $small->call('POST', "/v1/pipe/$token/0", array('seq' => 3, 'data' => 'QQ=='));
same(429, $s, 'a pipe has a chunk quota');

// ========================================================================================== letters

$l = new Rig(array('mailbox_per_box_max' => 3, 'mailbox_per_user_max' => 4));
$sue = new Person();
$tom = new Person();
$box = bin2hex(random_bytes(32));
$drop = hash('sha256', hex2bin($box));
$letter = function ($who, $drop, $text, array $o = array()) use ($l) {
	$blob = base64_encode($text);
	$ts = isset($o['ts']) ? $o['ts'] : $l->now * 1000;
	$sig = $who->sign(implode("\n", array('SCPT-LINK-MAIL-1', $who->handle, $ts, $drop, hash('sha256', isset($o['signed']) ? $o['signed'] : $blob))));
	return $l->call('POST', '/v1/mail/put', array('req' => $who->handle, 'drop' => $drop, 'ts' => $ts, 'blob' => $blob, 'sig' => $sig));
};
$take = function ($boxes) use ($l) {
	return $l->call('POST', '/v1/mail', array('boxes' => $boxes));
};
same(403, $letter($sue, $drop, 'one')[0], 'who is not registered leaves nothing');
$sue->presence($l);
$tom->presence($l);
same(201, $letter($sue, $drop, 'one')[0], 'a letter is left');
same(201, $letter($sue, $drop, 'one')[0], 'the same one again is fine');
same(403, $letter($sue, $drop, 'two', array('signed' => 'other'))[0], 'a letter changed on the way is refused');
same(400, $letter($sue, $drop, 'two', array('ts' => ($l->now - 900) * 1000))[0], 'an old request is refused');
$letter($sue, $drop, 'two');
$other = bin2hex(random_bytes(32));
$letter($tom, hash('sha256', hex2bin($other)), 'three');
list($s, $o) = $take("$box:0,$other:0");
same(array('one', 'two', 'three'), array_map(function ($i) { return base64_decode($i['blob']); }, $o['items']), 'all the boxes in one call, in order');
same(array(0, 0, 1, false), array($o['items'][0]['box'], $o['items'][1]['box'], $o['items'][2]['box'], $o['more']), 'each with its box');
same(0, count($take("$drop:0")[1]['items']), 'who can leave cannot read');
same(3, count($take("$box:0,$other:0")[1]['items']), 'they stay until they are said to be read');
same(array('two', 'three'), array_map(function ($i) { return base64_decode($i['blob']); }, $take("$box:{$o['items'][0]['id']},$other:0")[1]['items']), 'what was read goes away');
$letter($sue, $drop, 'three');
$letter($sue, $drop, 'four');
same('box_full', $letter($sue, $drop, 'five')[1]['error'], 'a box has a quota');
$letter($sue, hash('sha256', 'x'), 'one more');
same('sender_full', $letter($sue, hash('sha256', 'y'), 'too many')[1]['error'], 'a sender has a quota');
same(400, $take('nonsense')[0], 'boxes are checked');
same(200, $take('')[0], 'no box, nothing');
$l->now += 40 * 86400;
same(0, count($take("$box:0")[1]['items']), 'old letters are not given');
$many = new Rig(array('mailbox_total_max' => 10));
$sue->presence($many);
$ts = $many->now * 1000;
$sig = $sue->sign(implode("\n", array('SCPT-LINK-MAIL-1', $sue->handle, $ts, $drop, hash('sha256', 'QUJDREVGR0hJSktM'))));
same('server_full', $many->call('POST', '/v1/mail/put', array('req' => $sue->handle, 'drop' => $drop, 'ts' => $ts, 'blob' => 'QUJDREVGR0hJSktM', 'sig' => $sig))[1]['error'], 'the server has a quota');
same(array(), $l->call('GET', "/v1/mailbox/get/$box")[1]['items'], 'Android 0.6.1 can still check its code');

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

// ============================================================================================== diary
$tok = str_repeat('d', 64);
$off = new Rig();
$off->call('GET', "/v1/pipe/$tok/0", array(), array('after' => 0));
$off->call('GET', '/v1/nothing');
same(0, count($off->store->diary()->meetings($off->now)) + count($off->store->diary()->lines($off->now)), 'the diary is off by default');

$g = new Rig(array('diary_until' => 1800000000 + 86400, 'access_code' => 'sesame'));
$h1 = array('x-scpt-code' => 'sesame');
$g->call('GET', "/v1/pipe/$tok/0");
$g->call('GET', "/v1/pipe/$tok/0", array(), array(), array('x-scpt-code' => 'wrong-secret'));
$g->call('GET', "/v1/pipe/$tok/0", array(), array(), array('x-scpt-code' => 'wrong-secret'));
$g->call('GET', '/v1/nothing', array(), array(), $h1);
$g->call('POST', '/v1/lookup', array('req' => str_repeat('a', 32), 'who' => 'somebody', 'ts' => ($g->now - 3600) * 1000, 'sig' => 'x'), array(), $h1);
$diary = $g->store->diary();
$found = array();
foreach ($diary->lines($g->now) as $l) {
	$found[$l['result']] = $l;
}
same(array(1, 2), array((int) $found['code_missing']['n'], (int) $found['code_wrong']['n']), 'a missing and a wrong code are told apart and counted');
check(isset($found['not_found']), 'unknown calls are written');
same('off by about 60 minutes', $found['clock']['detail'], 'a wrong clock says by how much');
same(0, count($diary->meetings($g->now)), 'refused calls are not meetings');

$verdict = function () use ($g, $diary) {
	$all = $diary->meetings($g->now);
	return \ScptLink\Diary::verdict($all[0], $g->now);
};
$g->call('GET', "/v1/pipe/$tok/0", array(), array('after' => 0), $h1);
same('Waiting: only the calling side is here', $verdict(), 'one side waits');
$g->call('POST', "/v1/pipe/$tok/0/close", array(), array(), $h1);
same('Only the calling side came: the other one never arrived', $verdict(), 'nobody else came');
$g->now += 30;
$g->call('GET', "/v1/pipe/$tok/1", array(), array('after' => 0), $h1);
$g->call('POST', "/v1/pipe/$tok/0", array('seq' => 1, 'data' => 'QUJD'), array(), $h1);
same('Both here, checking the keys', $verdict(), 'both came');
$g->call('POST', "/v1/pipe/$tok/1/close", array(), array(), $h1);
$g->call('POST', "/v1/pipe/$tok/0/close", array(), array(), $h1);
same('The answering side did not recognise the caller, or stopped', $verdict(), 'not recognised');
same(2, count($diary->meetings($g->now)), 'one line for each meeting');
for ($i = 1; $i <= 3; $i++) {
	$g->call('POST', "/v1/pipe/$tok/0", array('seq' => $i, 'data' => 'QUJD'), array(), $h1);
	$g->call('POST', "/v1/pipe/$tok/1", array('seq' => $i, 'data' => 'QUJD'), array(), $h1);
}
same('Connected', $verdict(), 'connected');
$p1 = new Person();
$p1->presence($g, array('username' => 'marameo', 'name' => 'Secret Name', 'headers' => $h1));
$dump = json_encode(array($diary->lines($g->now), $diary->meetings($g->now)));
foreach (array('marameo', 'Secret Name', $tok, '203.0.113', 'wrong-secret', 'somebody', str_repeat('a', 32)) as $private) {
	check(strpos($dump, $private) === false, 'the diary does not hold ' . substr($private, 0, 12));
}
$page = \ScptLink\Dashboard::render($g->store, new Config(array('diary_until' => $g->now + 9)), $g->now, 7, '/x');
check(strpos($page, 'The access code in the app is not one of this server') !== false && strpos($page, '<textarea') !== false, 'the dashboard shows the diary');
$before = $diary->code('thing', $g->now);
same($before, $diary->code('thing', $g->now), 'the code is the same within a day');
check($before !== $diary->code('thing', $g->now + 86400), 'and another one the day after');
$with = function (array $c) use ($g) {
	return new \ScptLink\Diary($g->db, \ScptLink\Schema::names($g->prefix), new Config($c + array('diary_until' => 4000000000)));
};
$count = function () use ($g) {
	return count($g->store->diary()->meetings($g->now)) + count($g->store->diary()->lines($g->now));
};
$all = $count();
same(false, $with(array('diary_keep' => 0))->isOn($g->now), 'kept never = not written');
$with(array('diary_keep' => -1))->cleanup($g->now + 86400 * 4000);
same($all, $count(), 'kept always = never deleted by age');
$many = $with(array());
for ($i = 0; $i < 60; $i++) {
	$many->line('', 'pipe', 'e' . $i, '', $g->now + $i + 1);
}
$many->trimTo(20, 1);
$left = $many->lines($g->now + 100);
check(count($left) > 0 && count($left) <= 20 && $left[0]['result'] === 'e59', 'above the size limit the oldest lines go and the newest stay');
$many->line('', 'pipe', 'after', '', $g->now + 90);
same('after', $many->lines($g->now + 100)[0]['result'], 'and new ones are still written');
same(array('1 hour', '24 hours', '2 days', 'fino a cancellazione manuale'), array(\ScptLink\Diary::keepText(3600), \ScptLink\Diary::keepText(86400),
	\ScptLink\Diary::keepText(172800), \ScptLink\Diary::keepText(-1, true)), 'the time in words');
$g->store->cleanup($g->now + 172900 + 100);
same(0, $count(), 'the diary is deleted after two days');
$live = \ScptLink\Dashboard::live('<i>x</i>', '/a?b=1&c=</script>', 2, 'n1');
check(strpos($live, 'every=2') !== false && strpos($live, 'nonce="n1"') !== false && substr_count($live, '</script>') === 1, 'the live dashboard has its script');
same('<i>x</i>', \ScptLink\Dashboard::live('<i>x</i>', '/a', 0), 'and none when it is off');

// ================================================================================================ invites by user name

$n = new Rig();
$ann = new Person();
$ben = new Person();
$send = function ($from, $to, $blob, array $o = array()) use ($n) {
	$ts = $n->now * 1000;
	$ttl = isset($o['ttl']) ? $o['ttl'] : 3600;
	$body = array('req' => $from->handle, 'who' => $to->handle, 'ttl' => $ttl, 'blob' => $blob, 'ts' => $ts,
		'sig' => (isset($o['signer']) ? $o['signer'] : $from)->sign(implode("\n", array('SCPT-LINK-INVITE-1', $from->handle, $ts, $to->handle, $ttl, hash('sha256', $blob)))));
	return $n->call('POST', '/v1/invite', $body);
};
$blob1 = base64_encode(str_repeat('a', 200));
$blob2 = base64_encode(str_repeat('b', 200));
$ann->presence($n);
$ben->presence($n, array('username' => 'Ben'));
same('no_name', $send($ann, $ben, $blob1)[1]['error'], 'who invites needs a name');
$n->now++;
$ann->presence($n, array('username' => 'Ann', 'name' => 'Ann A.'));
same(403, $send($ann, $ben, $blob1, array('signer' => $ben))[0], 'nobody invites in the name of another');
same(400, $send($ann, $ben, $blob1, array('ttl' => 86401))[0], 'a day at most');
same(404, $send($ann, new Person(), $blob1)[0], 'unknown receiver');
same(201, $send($ann, $ben, $blob1)[0], 'invite left');
same(201, $send($ann, $ben, $blob2)[0], 'another one');
same($ben->handle, $ann->lookup($n, 'bEN')[1]['handle'], 'found without minding the capital letters');
$n->now++;
list($s, $o) = $ben->presence($n, array('username' => 'Ben'));
same(array(array('from' => $ann->handle, 'username' => 'Ann', 'name' => 'Ann A.', 'blob' => $blob2)), $o['invites'], 'the receiver gets the last one');
$n->now++;
same(false, isset($ann->presence($n, array('username' => 'Ann'))[1]['invites']), 'and nobody else does');
$ts = $n->now * 1000;
$done = array('req' => $ben->handle, 'who' => $ann->handle, 'ts' => $ts, 'sig' => $ann->sign(implode("\n", array('SCPT-LINK-INVITE-DONE-1', $ben->handle, $ts, $ann->handle))));
same(403, $n->call('POST', '/v1/invite/done', $done)[0], 'only the receiver removes it');
$done['sig'] = $ben->sign(implode("\n", array('SCPT-LINK-INVITE-DONE-1', $ben->handle, $ts, $ann->handle)));
same(200, $n->call('POST', '/v1/invite/done', $done)[0], 'removed');
$n->now++;
same(false, isset($ben->presence($n, array('username' => 'Ben'))[1]['invites']), 'it does not come again');
$n->now += 120;
for ($i = 0; $i < 5; $i++) {
	$send($ann, $ben, $blob1);
}
same(429, $send($ann, $ben, $blob1)[0], 'invites are limited');
$n->now += 3601;
$n->store->cleanup($n->now);
$rows = $n->db->all('SELECT COUNT(*) AS c FROM ' . $n->prefix . 'invites');
same(0, (int) $rows[0]['c'], 'expired invites are deleted');

// ================================================================================================ contacts in one answer, calls

$c = new Rig();
$ann = new Person();
$ben = new Person();
$eve = new Person();
$tell = function (Person $who, array $allow, array $calling = array(), $sealed = '') use ($c) {
	$c->now++;
	$ts = $c->now * 1000;
	$list = implode(',', array_map(function ($p) { return $p->handle; }, $allow));
	$msg = implode("\n", array('SCPT-LINK-PRESENCE-2', $who->handle, $ts, '', '', 'x', hash('sha256', $list), hash('sha256', $sealed)));
	return $c->call('POST', '/v1/presence', array('key' => $who->b64, 'handle' => $who->handle, 'app' => 'x', 'allow' => $list, 'sealed' => $sealed, 'ts' => $ts,
		'sig' => $who->sign($msg), 'contacts' => true, 'calling' => implode(',', array_map(function ($p) { return $p->handle; }, $calling))));
};
same(array(), $tell($ann, array($ben))[1]['contacts'], 'who is not there is not told');
$box = base64_encode(str_repeat('s', 40));
$tell($ben, array($ann), array($ann), $ann->handle . ':' . $box);
$c->now += 5;
list($s, $o) = $tell($ann, array($ben, $eve));
same(array(array('handle' => $ben->handle, 'online' => true, 'last_seen' => $c->now - 6, 'sealed' => $box, 'called' => 6)), $o['contacts'], 'online, address and call in one answer');
same(30, $o['every'], 'how often to come back');
$tell($eve, array($ann, $ben));
same(1, count($tell($ann, array($ben))[1]['contacts']), 'only who is asked for');
same(array(), $tell($eve, array($ben))[1]['contacts'], 'who does not list me tells me nothing');
same(400, $tell($ann, array($ben), array($eve))[0], 'only listed contacts can be called');
$tell($ben, array($ann));
same(false, isset($tell($ann, array($ben))[1]['contacts'][0]['called']), 'a call ends when it is not repeated');
same(false, isset($ann->presence($c, array('ts' => ($c->now + 1) * 1000))[1]['contacts']), 'older apps get the old answer');
$c->now += 200;
same(false, $tell($ann, array($ben))[1]['contacts'][0]['online'], 'offline after a while');

// ================================================================================================ the door: before WordPress and the database

final class NoDb implements \ScptLink\Db {
	public function driver() { throw new Exception('database used'); }
	public function exec($sql, array $args = array()) { throw new Exception('database used'); }
	public function all($sql, array $args = array()) { throw new Exception('database used'); }
	public function insertIgnore($table, array $row) { throw new Exception('database used'); }
	public function lastInsertId() { throw new Exception('database used'); }
	public function atomic($fn) { throw new Exception('database used'); }
}
use ScptLink\Front;
$dir = sys_get_temp_dir() . '/scpt-front-' . getmypid();
same($dir, Front::prepare($dir), 'the folder is made');
$f = new Rig(array('access_code' => 'secret', 'requests_max' => 2, 'pipes_max' => 2));
$cfg = new Config(array('access_code' => 'secret', 'requests_max' => 2, 'pipes_max' => 2));
$f->api->setBell(new \ScptLink\Bell($dir));
$ok = array('x-scpt-code' => 'secret');
/** Like the entry points: the door first (its place is given back at the end), then the Api; says who answered */
$ask = function ($method, $route, array $body = array(), array $query = array(), array $headers = null) use ($f, $cfg, $dir, $ok) {
	$headers = $headers === null ? $ok : $headers;
	$front = new Front($cfg, $dir);
	$answer = $front->answer($method, $route, $query, $headers, $f->now, '', function () use ($body) { return $body; });
	return $answer === null ? array_merge($f->call($method, $route, $body, $query, $headers), array('api')) : array_merge($answer, array('door'));
};
$pipe = '/v1/pipe/' . str_repeat('5a', 32);
same(array(200, true, 'door'), array($ask('GET', '/v1/info', array(), array(), array())[0], $ask('GET', '/v1/info')[1]['code_required'], $ask('GET', '/v1/info')[2]), 'info needs no database');
same('api', $ask('GET', "$pipe/0", array(), array('after' => '0'), array())[2], 'a refused call now and then goes to the statistics');
same(array(401, 'access_code', 'door'), array_values(array_replace($x = $ask('GET', "$pipe/0", array(), array('after' => '0'), array('x-scpt-code' => 'no')), array(1 => $x[1]['error']))), 'the others end at the door');
same(null, $f->store->pipeState(str_repeat('5a', 32)), 'and do nothing');
same('api', $ask('GET', "$pipe/0", array(), array('after' => '0'))[2], 'the first poll enters');
$o = $ask('GET', "$pipe/0", array(), array('after' => '0'));
same(array('door', array(), false), array($o[2], $o[1]['chunks'], $o[1]['peer']), 'the next ones need no database');
$ask('GET', "$pipe/1", array(), array('after' => '0'));
same(true, $ask('GET', "$pipe/0", array(), array('after' => '0'))[1]['peer'], 'the other side is seen from the door too');
$ask('POST', "$pipe/1", array('seq' => 1, 'data' => 'QUJD'));
$o = $ask('GET', "$pipe/0", array(), array('after' => '0'));
same(array('api', 'QUJD'), array($o[2], $o[1]['chunks'][0]['data']), 'news goes through at once');
same('door', $ask('GET', "$pipe/0", array(), array('after' => '1'))[2], 'read: quiet again');
$f->now += 13;
same('api', $ask('GET', "$pipe/0", array(), array('after' => '1'))[2], 'now and then the database is told that the pipe lives');
$f->now += 45;
$ask('GET', "$pipe/0", array(), array('after' => '1'));
same(false, $ask('GET', "$pipe/0", array(), array('after' => '1'))[1]['peer'], 'who stops asking is gone');
$ask('POST', "$pipe/1/close");
same(true, $ask('GET', "$pipe/0", array(), array('after' => '1'))[1]['closed'], 'a close is seen');
$o = $ask('GET', "$pipe/0", array(), array('after' => '0'));
same(array(false, false), array($o[1]['closed'], $o[1]['peer']), 'who begins again waits for the next attempt');
$ask('GET', "$pipe/1", array(), array('after' => '0'));
$ask('POST', "$pipe/1", array('seq' => 1, 'data' => 'REVG'));
same('REVG', $ask('GET', "$pipe/0", array(), array('after' => '0'))[1]['chunks'][0]['data'], 'and gets it');
// one question for all the chats
$news = function ($pipes, $mail) use ($ask) {
	$o = $ask('POST', '/v1/news', array('pipes' => $pipes, 'mail' => $mail));
	return array($o[2], $o[0] === 200 ? $o[1]['pipes'] : $o[0], $o[0] === 200 ? $o[1]['mail'] : null);
};
$t = str_repeat('5a', 32);
same(array('door', array(0), array()), $news("$t/0/0,$t/0/1", ''), 'which pipes have something, without the database');
$f->api->setBell($bell = new \ScptLink\Bell($dir));
$bell->mailLeft(str_repeat('ab', 32));
same(array('door', array(), array(1)), $news('', str_repeat('cd', 32) . ',' . str_repeat('ab', 32)), 'which drops have letters');
$abBox = str_repeat('12', 32);
$bell->mailLeft(hash('sha256', hex2bin($abBox)));
$ask('POST', '/v1/mail', array('boxes' => "$abBox:0"));
same(array('door', array(), array()), $news('', hash('sha256', hex2bin($abBox))), 'an empty box is quiet');
// a full box asked together with invented ones: these must not become files
$fullBox = str_repeat('34', 32);
$fullDrop = hash('sha256', hex2bin($fullBox));
for ($i = 0; $i < 201; $i++) {
	$f->db->insertIgnore($f->prefix . 'letters', array('drop_id' => $fullDrop, 'tag' => "t$i", 'owner' => 'o', 'data' => 'QQ==', 'size' => 4, 'expires' => $f->now + 9000));
}
$bell->mailLeft($fullDrop);
$files = count(glob($dir . '/mail/*'));
$o = $ask('POST', '/v1/mail', array('boxes' => implode(',', array_map(function ($n) { return hash('sha256', "none$n") . ':0'; }, range(1, 199))) . ",$fullBox:0"));
same(array(200, true, $files), array($o[0], $o[1]['more'], count(glob($dir . '/mail/*'))), 'invented boxes leave no files');
same(array('door', array(), array(0)), $news('', $fullDrop), 'and the full one still rings');
same(array('door', 400, null), $news('x', ''), 'a wrong question');
same(401, $ask('POST', '/v1/news', array(), array(), array('x-scpt-code' => 'no'))[0], 'not without the code');
$read = 0;
(new Front($cfg, $dir))->answer('POST', '/v1/mail', array(), array('x-scpt-code' => 'no'), $f->now, '', function () use (&$read) { $read++; return array(); });
same(0, $read, 'what a stranger sends is not even read');
// places
$places = array(new Front($cfg, $dir), new Front($cfg, $dir));
same(array(null, null), array($places[0]->answer('POST', '/v1/presence', array(), $ok, $f->now), $places[1]->answer('POST', '/v1/presence', array(), $ok, $f->now)), 'two may enter');
same(array(503, 'busy'), array($ask('POST', '/v1/presence')[0], $ask('POST', '/v1/presence')[1]['error']), 'the third is told busy');
same(200, $ask('GET', "$pipe/0", array(), array('after' => '1'))[0], 'quiet polls need no place');
same($dir, Front::prepare($dir), 'a place that is taken is not a folder that does not work');
unset($places[0]);
same('api', $ask('POST', '/v1/presence')[2], 'a place is given back at the end');
$places = array();
same(200, $ask('GET', '/v1/pipe/' . str_repeat('5b', 32) . '/0', array(), array('after' => '0'))[0], 'second chat');
same(200, $ask('GET', '/v1/pipe/' . str_repeat('5d', 32) . '/0', array(), array('after' => '0'))[0], 'who waits alone takes no room');
same(200, $ask('GET', '/v1/pipe/' . str_repeat('5b', 32) . '/1', array(), array('after' => '0'))[0], 'the second chat is complete');
$ask('GET', "$pipe/1", array(), array('after' => '0'));
$f->now += 13;
$ask('GET', "$pipe/0", array(), array('after' => '1'));
$o = $ask('GET', '/v1/pipe/' . str_repeat('5c', 32) . '/0', array(), array('after' => '0'));
same(array(503, 'busy'), array($o[0], $o[1]['error']), 'no room for a third chat');
$f->now += 13;
same(200, $ask('GET', "$pipe/0", array(), array('after' => '1'))[0], 'who is in goes on');
$ask('POST', "$pipe/0/close");
same(200, $ask('GET', '/v1/pipe/' . str_repeat('5c', 32) . '/0', array(), array('after' => '0'))[0], 'a chat that ends leaves its room at once');
$bell = new \ScptLink\Bell($dir);
$bell->crowd(40);
same(960, $bell->pace(), 'slower with a crowd');
$f->now += 2000;
$f->api->maintenance();
same(array(), glob($dir . '/pipes/*'), 'old files are deleted');
same('198.51.100.7', \ScptLink\Http::clientIp(array('REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7'), 'X-Forwarded-For'), 'the address the proxy saw, not the one the caller wrote');
$nowhere = new Front($cfg, '');
same(array(null, 'busy'), array($nowhere->answer('POST', '/v1/presence', array(), $ok, $f->now), Front::busy()[1]['error']), 'without a folder it still works');
foreach (array_merge(glob($dir . '/slots/*'), glob($dir . '/mail/*'), array_filter(glob($dir . '/{,.}*', GLOB_BRACE), 'is_file')) as $x) {
	unlink($x);
}
rmdir($dir . '/slots');
rmdir($dir . '/mail');
rmdir($dir . '/pipes');
rmdir($dir);

// ---------------------------------------------------------------------------------------------- personal codes
use ScptLink\Access;
$people = array();
$anna = Access::add($people, 'Anna', 1800000000);
$bob = Access::add($people, 'Bob', 1800000000, 30);
same(array(32, false, 2), array(strlen($anna), $anna === $bob, count($people)), 'each person has another code');
check(strpos(json_encode($people), $anna) === false, 'the code itself is not kept');
$try = function ($mode, $code, $shared = 'common', $at = 1800000000, $list = null) use (&$people) {
	$conf = array('access_mode' => $mode, 'access_code' => $shared, 'access_people' => $list === null ? $people : $list);
	$rig = new Rig($conf);
	$rig->now = $at;
	$sent = $code === null ? array() : array('x-scpt-code' => $code);
	$api = $rig->call('GET', '/v1/pipe/' . str_repeat('7c', 32) . '/0', array(), array(), $sent)[0];
	$door = (new Front(new Config($conf), ''))->answer('GET', '/v1/info', array(), $sent, $at);
	$why = Access::check(new Config($conf), $sent, $at);
	return array($api, $why, $door[1]['code_required']);
};
same(array(200, 'ok', false), $try(Access::SHARED, null, ''), 'no code set: open, as before');
same(array(401, 'code_wrong', true), $try(Access::SHARED, $anna), 'personal codes do nothing until they are turned on');
same(array(200, 'ok', true), $try(Access::BOTH, 'common'), 'moving over: the common code still works');
same(array(200, 'ok', true), $try(Access::BOTH, $anna), 'moving over: a personal one too');
same(array(401, 'code_missing', true), $try(Access::BOTH, null, ''), 'moving over without a common code: not open');
same(array(401, 'code_missing', true), $try(Access::BOTH, '', ''), 'an empty code is no code');
same(array(401, 'code_wrong', true), $try(Access::PEOPLE, 'common'), 'only people: the common code is refused');
same(array(200, 'ok', true), $try(Access::PEOPLE, $anna), 'only people: a personal one is good');
same(array(401, 'code_wrong', true), $try(Access::PEOPLE, Access::hash($anna)), 'the kept hash is not a code');
same(array(401, 'code_missing', true), $try(Access::PEOPLE, null, '', 1800000000, array()), 'an empty list lets nobody in');
same(array(200, 'ok', true), $try(Access::PEOPLE, $bob, '', 1800000000 + 30 * 86400 - 1), 'good until the last second');
same(array(401, 'code_expired', true), $try(Access::PEOPLE, $bob, '', 1800000000 + 30 * 86400), 'then it has expired');
$people[Access::hash($bob)]['off'] = 1;
same(array(401, 'code_off', true), $try(Access::PEOPLE, $bob), 'turned off');
same(array(200, 1), array($try(Access::PEOPLE, $anna)[0], Access::active($people, 1800000000)), 'the others go on');
$anna2 = Access::renew($people, Access::hash($anna));
same(array(401, 200, 2), array($try(Access::PEOPLE, $anna)[0], $try(Access::PEOPLE, $anna2)[0], count($people)), 'a new code replaces the old one');
same('Anna', $people[Access::hash($anna2)]['name'], 'of the same person');
same('', Access::renew($people, 'nobody'), 'nobody to renew');

echo "\n{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit($GLOBALS['failed'] === 0 ? 0 : 1);
