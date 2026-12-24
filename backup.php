<?php
// backup.php - Database Backup & Maintenance (Auto-detects MySQL .sql for Desktop & SQLite .db for Android)
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();
require_role(['admin']);

$is_sqlite = ($conn instanceof SqliteMysqliConn);

// Flush SQLite WAL before native Android backup
if ($is_sqlite && isset($_GET['prepare_sqlite'])) {
    $conn->query("PRAGMA wal_checkpoint(TRUNCATE)");
    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}

// Handle Backup Download (Auto-detect .db on Android/SQLite vs .sql on Desktop/MySQL)
if (isset($_GET['download'])) {
    if ($is_sqlite) {
        $db_file = getenv('KIRYANA_SQLITE_PATH') ?: (__DIR__ . '/database/kiryana.db');
        $tmp_backup = sys_get_temp_dir() . '/kiryana_bak_' . uniqid() . '.db';
        $source_to_send = $db_file;

        // Create a clean consistent snapshot (merges WAL journal)
        $escaped_tmp = str_replace("'", "''", $tmp_backup);
        if ($conn->query("VACUUM INTO '$escaped_tmp'") && file_exists($tmp_backup)) {
            $source_to_send = $tmp_backup;
        }

        if (!file_exists($source_to_send)) {
            die("Database file not found.");
        }

        $filename = "kiryana_db_backup_" . date('Ymd_His') . ".db";
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($source_to_send));
        readfile($source_to_send);

        if ($source_to_send === $tmp_backup && file_exists($tmp_backup)) {
            @unlink($tmp_backup);
        }
        exit;
    } else {
        $tables = [];
        $result = $conn->query("SHOW TABLES");
        while ($row = $result->fetch_row()) {
            $tables[] = $row[0];
        }

        $backup_sql = "-- Kiryana Store Management System SQL Backup\n";
        $backup_sql .= "-- Generated on: " . date('Y-m-d H:i:s') . "\n";
        $backup_sql .= "-- Host: localhost | Database: kiryana_db\n\n";
        $backup_sql .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

        foreach ($tables as $table) {
            $create_row = $conn->query("SHOW CREATE TABLE `$table`")->fetch_row();
            $backup_sql .= "DROP TABLE IF EXISTS `$table`;\n";
            $backup_sql .= $create_row[1] . ";\n\n";

            $rows = $conn->query("SELECT * FROM `$table`");
            while ($row = $rows->fetch_assoc()) {
                $cols = array_keys($row);
                $vals = array_map(function($v) use ($conn) {
                    if ($v === null) return "NULL";
                    return "'" . $conn->real_escape_string($v) . "'";
                }, array_values($row));

                $backup_sql .= "INSERT INTO `$table` (`" . implode("`, `", $cols) . "`) VALUES (" . implode(", ", $vals) . ");\n";
            }
            $backup_sql .= "\n";
        }

        $backup_sql .= "SET FOREIGN_KEY_CHECKS=1;\n";

        $filename = "kiryana_db_backup_" . date('Ymd_His') . ".sql";
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($backup_sql));
        echo $backup_sql;
        exit;
    }
}

// Table statistics (auto-detect SQLite vs MySQL)
$stats = [];
if ($is_sqlite) {
    $tbls = db_fetch_all("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name ASC");
    foreach ($tbls as $t) {
        $tname = $t['name'];
        $cnt = db_fetch_one("SELECT COUNT(*) AS cnt FROM \"$tname\"");
        $stats[] = [
            'Table' => $tname,
            'Rows' => $cnt ? (int)$cnt['cnt'] : 0,
            'Size_KB' => '-'
        ];
    }
} else {
    $stats = db_fetch_all("SELECT 
        table_name AS `Table`, 
        table_rows AS `Rows`, 
        ROUND((data_length + index_length) / 1024, 2) AS `Size_KB` 
        FROM information_schema.tables 
        WHERE table_schema = 'kiryana_db'");
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-cloud-arrow-down text-success me-2"></i> ڈیٹا بیک اپ (Database Backup)</h4>
        <div class="text-muted small">اپنے کریانہ اسٹور کا مکمل ڈیٹا محفوظ کریں تاکہ کسی بھی وقت بحال کیا جا سکے</div>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-12 col-lg-8 mx-auto">
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-success"><i class="bi bi-download me-2"></i> مکمل ڈیٹا بیس ڈاؤن لوڈ کریں</h6>
                <span class="badge <?php echo $is_sqlite ? 'bg-info text-dark' : 'bg-primary'; ?>">
                    <?php echo $is_sqlite ? 'Android Offline (.db)' : 'Desktop MySQL (.sql)'; ?>
                </span>
            </div>
            <div class="card-body p-4 text-center">
                <i class="bi bi-database-check fs-1 text-success d-block mb-3"></i>
                <h5 class="fw-bold">سیلز، کسٹمر کھاتہ، اسٹاک اور سیٹنگز کا بیک اپ</h5>
                <p class="text-muted small">
                    <?php if ($is_sqlite): ?>
                        ایک کلک سے پوری آف لائن ڈیٹابیس کی مکمل <code>.db</code> فائل اپنے موبائل کے <strong>Downloads</strong> فولڈر میں محفوظ کریں۔
                    <?php else: ?>
                        ایک کلک سے پوری ڈیٹابیس کی مکمل <code>.sql</code> فائل اپنے کمپیوٹر میں ڈاؤن لوڈ کریں تاکہ سسٹم خراب ہونے کی صورت میں بھی ریکارڈ محفوظ رہے۔
                    <?php endif; ?>
                </p>
                <button type="button" onclick="handleBackupDownload(event)" class="btn btn-success btn-lg fw-bold px-4 shadow-sm">
                    <i class="bi bi-cloud-download-fill me-1"></i>
                    <?php echo $is_sqlite ? 'بیک اپ (.db) ڈاؤن لوڈ کریں' : 'بیک اپ (.sql) ڈاؤن لوڈ کریں'; ?>
                </button>
                <div id="backupStatusBox" class="mt-3 d-none"></div>
                <script>
                window.onAndroidBackupResult = function(ok, msg) {
                    const box = document.getElementById('backupStatusBox');
                    if (!box) return;
                    box.className = 'mt-3 alert py-2 small ' + (ok ? 'alert-success' : 'alert-danger');
                    box.innerText = msg;
                };
                function handleBackupDownload(e) {
                    e.preventDefault();
                    const box = document.getElementById('backupStatusBox');
                    if (window.KiryanaAndroid && typeof window.KiryanaAndroid.exportSqliteBackup === 'function') {
                        if (box) {
                            box.className = 'mt-3 alert alert-info py-2 small';
                            box.innerText = 'بیک اپ محفوظ ہو رہا ہے...';
                        }
                        fetch('backup.php?prepare_sqlite=1')
                            .then(() => window.KiryanaAndroid.exportSqliteBackup())
                            .catch(() => window.KiryanaAndroid.exportSqliteBackup());
                    } else {
                        window.location.href = 'backup.php?download=auto';
                    }
                    return false;
                }
                </script>
            </div>
        </div>
    </div>
</div>

<!-- Database Tables Status -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-table me-2"></i> ڈیٹابیس ٹیبلز کا حجم و ریکارڈز کی تفصیل</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light small">
                    <tr>
                        <th>ٹیبل نام (Table Name)</th>
                        <th class="text-center">ریکارڈز کی تعداد (Rows)</th>
                        <th class="text-end">سائز (Size KB)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($stats as $st): ?>
                        <tr>
                            <td><code><?php echo htmlspecialchars($st['Table']); ?></code></td>
                            <td class="text-center fw-semibold"><?php echo number_format($st['Rows']); ?></td>
                            <td class="text-end text-muted small">
                                <?php echo $st['Size_KB'] === '-' ? 'SQLite' : ($st['Size_KB'] . ' KB'); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
