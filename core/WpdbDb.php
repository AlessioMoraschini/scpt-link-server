<?php
/*
 * SCPT Link Server - WordPress adapter: runs the core's SQL through $wpdb (the site's own database connection and prefix).
 */

namespace ScptLink;

final class WpdbDb implements Db {

	private $wpdb;

	/** @param \wpdb $wpdb */
	public function __construct($wpdb) {
		$this->wpdb = $wpdb;
	}

	/** '?' -> %s / %d; NULL is written in the statement because wpdb::prepare cannot bind it */
	private function prepare($sql, array $params) {
		$params = array_values($params);
		if (!$params) {
			return $sql;
		}
		$i = 0;
		$bound = array();
		$sql = preg_replace_callback('/\?/', function () use (&$i, $params, &$bound) {
			$v = $params[$i++];
			if ($v === null) {
				return 'NULL';
			}
			$bound[] = $v;
			return is_int($v) || is_float($v) ? '%d' : '%s';
		}, $sql);
		return $bound ? $this->wpdb->prepare($sql, $bound) : $sql;
	}

	private function quiet($fn) {
		$old = $this->wpdb->suppress_errors(true);
		try {
			return $fn();
		} finally {
			$this->wpdb->suppress_errors($old);
		}
	}

	public function exec($sql, array $params = array()) {
		$prepared = $this->prepare($sql, $params);
		$result = $this->quiet(function () use ($prepared) {
			return $this->wpdb->query($prepared);
		});
		if ($result === false) {
			throw new \RuntimeException($this->wpdb->last_error);
		}
		return (int) $result;
	}

	public function all($sql, array $params = array()) {
		$prepared = $this->prepare($sql, $params);
		$rows = $this->quiet(function () use ($prepared) {
			return $this->wpdb->get_results($prepared, ARRAY_A);
		});
		if ($this->wpdb->last_error !== '') {
			throw new \RuntimeException($this->wpdb->last_error);
		}
		return $rows ? $rows : array();
	}

	public function insertIgnore($table, array $row) {
		$columns = implode(', ', array_keys($row));
		$marks = implode(', ', array_fill(0, count($row), '?'));
		return $this->exec("INSERT IGNORE INTO $table ($columns) VALUES ($marks)", array_values($row)) > 0;
	}

	public function atomic($fn) {
		for ($again = 1; ; $again--) {
			$this->exec('START TRANSACTION');
			try {
				$result = $fn();
				$this->exec('COMMIT');
				return $result;
			} catch (\Throwable $e) {
				$this->exec('ROLLBACK');
				if ($again === 0) {
					throw $e;
				}
			}
		}
	}

	public function lastInsertId() {
		return (int) $this->wpdb->insert_id;
	}

	public function driver() {
		return 'mysql';
	}
}
