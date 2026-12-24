<?php
// config/sqlite_mysqli.php - Lightweight mysqli-compatible wrapper over PDO SQLite
// Allows the Kiryana PHP/MySQL app to run completely offline inside an Android APK.

if (!defined('MYSQLI_ASSOC')) define('MYSQLI_ASSOC', 1);
if (!defined('MYSQLI_NUM')) define('MYSQLI_NUM', 2);
if (!defined('MYSQLI_BOTH')) define('MYSQLI_BOTH', 3);

class SqliteMysqliResult {
    private $rows = [];
    private $pos = 0;
    public $num_rows = 0;

    public function __construct(array $rows) {
        $this->rows = $rows;
        $this->num_rows = count($rows);
    }

    public function fetch_assoc() {
        if ($this->pos >= $this->num_rows) return null;
        return $this->rows[$this->pos++];
    }

    public function fetch_row() {
        $row = $this->fetch_assoc();
        return $row ? array_values($row) : null;
    }

    public function fetch_all($mode = MYSQLI_ASSOC) {
        if ($mode === MYSQLI_NUM) {
            return array_map('array_values', $this->rows);
        }
        return $this->rows;
    }

    public function free() {
        $this->rows = [];
        $this->num_rows = 0;
    }
}

class SqliteMysqliConn {
    /** @var PDO */
    private $pdo;
    public $connect_error = null;
    public $connect_errno = 0;
    public $error = '';
    public $errno = 0;
    public $insert_id = 0;
    public $affected_rows = 0;

    public function __construct($sqlite_path) {
        try {
            $dir = dirname($sqlite_path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $this->pdo = new PDO('sqlite:' . $sqlite_path);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->pdo->exec("PRAGMA journal_mode = WAL;");
            $this->pdo->exec("PRAGMA synchronous = NORMAL;");
            $this->pdo->exec("PRAGMA foreign_keys = OFF;");
        } catch (Throwable $e) {
            $this->connect_error = $e->getMessage();
            $this->connect_errno = 1;
        }
    }

    public function set_charset($charset) {
        return true;
    }

    public function real_escape_string($str) {
        $s = (string)$str;
        return str_replace("'", "''", $s);
    }

    public function begin_transaction() {
        try {
            if (!$this->pdo->inTransaction()) {
                return $this->pdo->beginTransaction();
            }
            return true;
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    public function commit() {
        try {
            if ($this->pdo->inTransaction()) {
                return $this->pdo->commit();
            }
            return true;
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    public function rollback() {
        try {
            if ($this->pdo->inTransaction()) {
                return $this->pdo->rollBack();
            }
            return true;
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    public function query($sql) {
        $this->error = '';
        $this->errno = 0;
        $translated = $this->translateSql($sql);

        try {
            $trimmed = ltrim($translated);
            $upper = strtoupper(substr($trimmed, 0, 12));

            if (strpos($upper, 'SELECT') === 0 || strpos($upper, 'PRAGMA') === 0 || strpos($upper, 'SHOW') === 0 || strpos($upper, 'WITH') === 0) {
                // Handle MySQL SHOW TABLES LIKE ...
                if (preg_match('/^SHOW\s+TABLES\s+LIKE\s+\'([^\']+)\'/i', $trimmed, $m)) {
                    $stmt = $this->pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ?");
                    $stmt->execute([$m[1]]);
                    return new SqliteMysqliResult($stmt->fetchAll());
                }
                if (preg_match('/^SHOW\s+TABLES/i', $trimmed)) {
                    $stmt = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'");
                    return new SqliteMysqliResult($stmt->fetchAll());
                }
                $stmt = $this->pdo->query($translated);
                $rows = $stmt ? $stmt->fetchAll() : [];
                return new SqliteMysqliResult($rows);
            }

            $affected = $this->pdo->exec($translated);
            $this->affected_rows = ($affected === false) ? 0 : (int)$affected;
            if (strpos($upper, 'INSERT') === 0) {
                $this->insert_id = (int)$this->pdo->lastInsertId();
            }
            return true;
        } catch (Throwable $e) {
            $this->error = $e->getMessage();
            $this->errno = (int)$e->getCode();
            return false;
        }
    }

    public function close() {
        $this->pdo = null;
        return true;
    }

    /**
     * Translate common MySQL syntax/functions into SQLite-compatible SQL.
     */
    private function translateSql($sql) {
        $trimmed = ltrim($sql);

        // Handle CREATE TABLE DDL
        if (stripos($trimmed, 'CREATE TABLE') === 0) {
            $s = $sql;
            $s = preg_replace('/\bINT\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $s);
            $s = preg_replace('/\bBIGINT\s+AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $s);
            $s = preg_replace('/\bTINYINT\(\d+\)/i', 'INTEGER', $s);
            $s = preg_replace('/\bINT\(\d+\)/i', 'INTEGER', $s);
            $s = preg_replace('/\bDECIMAL\(\d+,\s*\d+\)/i', 'REAL', $s);
            $s = preg_replace('/\bENUM\([^)]+\)/i', 'TEXT', $s);
            $s = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP/i', '', $s);
            $s = preg_replace('/\bCURRENT_TIMESTAMP\b/i', "(datetime('now', 'localtime'))", $s);
            // Remove MySQL inline INDEX(...) clauses before closing paren
            $s = preg_replace('/,\s*(?:KEY|INDEX)\s+(?:`?[a-zA-Z0-9_]+`?\s*)?\([^)]+\)/i', '', $s);
            // Remove ENGINE=... CHARSET=... COLLATE=...
            $s = preg_replace('/\)\s*ENGINE\s*=.*?;?\s*$/is', ');', $s);
            return $s;
        }

        $s = $sql;
        // Strip FOR UPDATE locking clause
        $s = preg_replace('/\s+FOR\s+UPDATE\b/i', '', $s);
        // INSERT IGNORE -> INSERT OR IGNORE
        $s = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $s);
        // NOW() -> datetime('now', 'localtime')
        $s = preg_replace('/\bNOW\(\s*\)/i', "datetime('now', 'localtime')", $s);
        // CURDATE() -> date('now', 'localtime')
        $s = preg_replace('/\bCURDATE\(\s*\)/i', "date('now', 'localtime')", $s);
        // GREATEST(a, b) -> MAX(a, b)
        $s = preg_replace('/\bGREATEST\s*\(/i', 'MAX(', $s);
        // LEAST(a, b) -> MIN(a, b)
        $s = preg_replace('/\bLEAST\s*\(/i', 'MIN(', $s);
        // DATE_SUB(NOW(), INTERVAL X DAY) -> datetime('now', 'localtime', '-X days')
        $s = preg_replace_callback(
            '/DATE_SUB\s*\(\s*(?:NOW\(\)|datetime\(\'now\',\s*\'localtime\'\))\s*,\s*INTERVAL\s+(\d+)\s+(DAY|MONTH|YEAR|HOUR)S?\s*\)/i',
            function ($m) {
                $unit = strtolower($m[2]) . 's';
                return "datetime('now', 'localtime', '-{$m[1]} $unit')";
            },
            $s
        );
        // CONCAT(a, b, ...) -> (a || b || ...)
        $s = preg_replace_callback('/\bCONCAT\s*\(([^()]+)\)/i', function ($m) {
            $parts = array_map('trim', explode(',', $m[1]));
            return '(' . implode(' || ', $parts) . ')';
        }, $s);
        // ON DUPLICATE KEY UPDATE setting_value = '...' -> ON CONFLICT(setting_key) DO UPDATE SET ...
        if (stripos($s, 'ON DUPLICATE KEY UPDATE') !== false && stripos($s, 'settings') !== false) {
            $s = preg_replace('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i', 'ON CONFLICT(setting_key) DO UPDATE SET', $s);
        }

        return $s;
    }
}
