<?php
/*
 * A stand-in for WordPress' $wpdb on top of PDO/SQLite: the same prepare() rules (%s quoted, %d integer), query(),
 * get_results(), insert_id, last_error, suppress_errors(). It lets the tests run the core through WpdbDb without WordPress.
 */

if (!defined('ARRAY_A')) {
	define('ARRAY_A', 'ARRAY_A');
}

final class FakeWpdb {
	public $insert_id = 0;
	public $last_error = '';
	private $pdo;

	public function __construct(PDO $pdo) {
		$this->pdo = $pdo;
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	}

	public function suppress_errors($on = true) {
		return false;
	}

	public function prepare($query, $args) {
		$args = is_array($args) ? $args : array_slice(func_get_args(), 1);
		$i = 0;
		$pdo = $this->pdo;
		return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args, $pdo) {
			$v = $args[$i++];
			return $m[0] === '%d' ? (string) (int) $v : $pdo->quote((string) $v);
		}, $query);
	}

	public function query($sql) {
		$this->last_error = '';
		try {
			$sql = preg_replace('/^INSERT IGNORE/', 'INSERT OR IGNORE', $sql);
			$n = $this->pdo->exec($sql);
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return $n;
		} catch (PDOException $e) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}

	public function get_results($sql, $mode = null) {
		$this->last_error = '';
		try {
			return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			$this->last_error = $e->getMessage();
			return null;
		}
	}
}
