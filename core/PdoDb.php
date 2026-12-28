<?php
/*
 * SCPT Link Server - PDO adapter (SQLite or MySQL/MariaDB).
 */

namespace ScptLink;

final class PdoDb implements Db {

	/** @var \PDO */
	private $pdo;
	private $driver;

	public function __construct(\PDO $pdo) {
		$this->pdo = $pdo;
		$this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		$this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
		$this->driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'sqlite' : 'mysql';
		if ($this->driver === 'sqlite') {
			$this->pdo->exec('PRAGMA busy_timeout = 5000');
		}
	}

	public static function sqlite($file) {
		$pdo = new \PDO('sqlite:' . $file);
		$db = new self($pdo);
		if ($file !== ':memory:') {
			$pdo->exec('PRAGMA journal_mode = WAL');
		}
		return $db;
	}

	public function exec($sql, array $params = array()) {
		$statement = $this->pdo->prepare($sql);
		$statement->execute(array_values($params));
		return $statement->rowCount();
	}

	public function all($sql, array $params = array()) {
		$statement = $this->pdo->prepare($sql);
		$statement->execute(array_values($params));
		return $statement->fetchAll();
	}

	public function insertIgnore($table, array $row) {
		$columns = implode(', ', array_keys($row));
		$marks = implode(', ', array_fill(0, count($row), '?'));
		$verb = $this->driver === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
		return $this->exec("$verb INTO $table ($columns) VALUES ($marks)", array_values($row)) > 0;
	}

	public function atomic($fn) {
		for ($again = 1; ; $again--) {
			$this->pdo->beginTransaction();
			try {
				$result = $fn();
				$this->pdo->commit();
				return $result;
			} catch (\Throwable $e) {
				$this->pdo->rollBack();
				if ($again === 0) {
					throw $e;
				}
			}
		}
	}

	public function lastInsertId() {
		return (int) $this->pdo->lastInsertId();
	}

	public function driver() {
		return $this->driver;
	}
}
