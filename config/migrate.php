<?php
// config/migrate.php - File-based Idempotent Database Migration Runner (MySQL & SQLite compatible)

if (!function_exists('kiryana_table_exists')) {
    function kiryana_table_exists($table) {
        global $conn;
        $t = db_escape($table);
        $res = $conn->query("SHOW TABLES LIKE '$t'");
        return $res && $res->num_rows > 0;
    }

    function kiryana_column_exists($table, $column) {
        global $conn;
        $is_sqlite = ($conn instanceof SqliteMysqliConn);
        if ($is_sqlite) {
            $rows = db_fetch_all("PRAGMA table_info(\"$table\")");
            foreach ($rows as $r) {
                if (strcasecmp($r['name'] ?? '', $column) === 0) return true;
            }
            return false;
        }
        $t = db_escape($table);
        $c = db_escape($column);
        $res = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
        return $res && $res->num_rows > 0;
    }

    function kiryana_add_column($table, $column, $mysql_def, $sqlite_def = null) {
        global $conn;
        if (!kiryana_table_exists($table) || kiryana_column_exists($table, $column)) {
            return false;
        }
        $is_sqlite = ($conn instanceof SqliteMysqliConn);
        $def = $is_sqlite ? ($sqlite_def ?: $mysql_def) : $mysql_def;
        return (bool)$conn->query("ALTER TABLE `$table` ADD COLUMN `$column` $def");
    }

    function run_system_migrations() {
        global $conn;

        // 1. Ensure migrations tracking table exists
        $conn->query("CREATE TABLE IF NOT EXISTS migrations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            migration_name VARCHAR(150) UNIQUE NOT NULL,
            applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        $applied_rows = db_fetch_all("SELECT migration_name FROM migrations");
        $applied = [];
        foreach ($applied_rows as $r) {
            $applied[$r['migration_name']] = true;
        }

        // 2. Load ordered migration files from database/migrations/*.php
        $mig_dir = __DIR__ . '/../database/migrations';
        $files = [];
        if (is_dir($mig_dir) && ($dh = @opendir($mig_dir))) {
            while (($entry = readdir($dh)) !== false) {
                if ($entry[0] === '.' || substr($entry, -4) !== '.php') {
                    continue;
                }
                $full = $mig_dir . '/' . $entry;
                if (is_file($full)) {
                    $files[] = $full;
                }
            }
            closedir($dh);
        }
        sort($files, SORT_STRING);

        $ran = [];
        $errors = [];

        foreach ($files as $file) {
            $name = basename($file, '.php');
            if (isset($applied[$name])) {
                continue;
            }
            try {
                $fn = require $file;
                if (is_callable($fn)) {
                    $fn();
                }
                $name_esc = db_escape($name);
                $conn->query("INSERT IGNORE INTO migrations (migration_name, applied_at) VALUES ('$name_esc', NOW())");
                $ran[] = $name;
            } catch (Throwable $e) {
                $errors[] = $name . ': ' . $e->getMessage();
            }
        }

        return [
            'ran' => $ran,
            'count' => count($ran),
            'errors' => $errors,
        ];
    }
}
