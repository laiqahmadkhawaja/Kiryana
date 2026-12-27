<?php
// config/migrate.php - Idempotent Database Migration Runner (MySQL & SQLite compatible)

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

        // 2. Define ordered idempotent migrations (safe to re-check on both MySQL & SQLite)
        $migrations = [
            '2026_12_27_001_ensure_core_columns' => function () {
                kiryana_add_column('products', 'min_sale_price', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00', 'REAL NOT NULL DEFAULT 0.00');
                kiryana_add_column('sales', 'shift_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
                kiryana_add_column('expenses', 'shift_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
                kiryana_add_column('expenses', 'reference_no', "VARCHAR(50) DEFAULT ''", "TEXT DEFAULT ''");
                kiryana_add_column('purchases', 'payment_account_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
                kiryana_add_column('sale_items', 'returned_qty', 'DECIMAL(12,3) DEFAULT 0.000', 'REAL DEFAULT 0.000');
            },
            '2026_12_27_002_ensure_default_account_setting' => function () {
                $cur = get_setting('default_payment_account_id', '');
                if ($cur === '') {
                    $cash = db_fetch_one("SELECT id FROM accounts WHERE account_type = 'cash' AND status = 'active' ORDER BY id ASC LIMIT 1");
                    if ($cash) {
                        set_setting('default_payment_account_id', (string)$cash['id']);
                    }
                }
            },
        ];

        $ran = [];
        $errors = [];

        foreach ($migrations as $name => $fn) {
            if (isset($applied[$name])) {
                continue;
            }
            try {
                $fn();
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
