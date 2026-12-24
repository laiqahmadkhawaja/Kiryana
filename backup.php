<?php
// backup.php - Database Backup & Maintenance (Auto-detects MySQL .sql for Desktop & SQLite .db for Android)
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();
require_role(['admin']);

$is_sqlite = ($conn instanceof SqliteMysqliConn);
$msg = '';
$err = '';

// Flush SQLite WAL before native Android backup
if ($is_sqlite && isset($_GET['prepare_sqlite'])) {
    $conn->query("PRAGMA wal_checkpoint(TRUNCATE)");
    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}

// Handle Backup Restore (Auto-detect .db on SQLite vs .sql on MySQL)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'restore_backup') {
    verify_csrf();

    if (empty($_FILES['backup_file']['tmp_name']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
        $err = "برائے مہربانی درست بیک اپ فائل منتخب کریں۔ (Upload error: " . ($_FILES['backup_file']['error'] ?? 'none') . ")";
    } else {
        $tmp_path = $_FILES['backup_file']['tmp_name'];
        $orig_name = strtolower($_FILES['backup_file']['name'] ?? '');

        if ($is_sqlite) {
            $header = file_get_contents($tmp_path, false, null, 0, 16);
            if ($header !== "SQLite format 3\0") {
                $err = "غلط فائل! Android آف لائن موڈ میں صرف درست .db بیک اپ فائل بحال کی جا سکتی ہے۔";
            } else {
                $db_file = getenv('KIRYANA_SQLITE_PATH') ?: (__DIR__ . '/database/kiryana.db');
                $conn->close();
                @unlink($db_file . '-wal');
                @unlink($db_file . '-shm');
                if (file_exists($db_file)) {
                    @copy($db_file, $db_file . '.pre_restore.bak');
                }
                if (copy($tmp_path, $db_file)) {
                    $msg = "بیک اپ (.db) کامیابی سے بحال ہو گیا ہے! صفحہ دوبارہ لوڈ ہو رہا ہے۔";
                    // Reconnect for rendering rest of page
                    $conn = new SqliteMysqliConn($db_file);
                } else {
                    $err = "بیک اپ فائل محفوظ کرنے میں مسئلہ پیش آیا۔";
                    $conn = new SqliteMysqliConn($db_file);
                }
            }
        } else {
            if (substr($orig_name, -4) !== '.sql') {
                $err = "غلط فائل! Desktop MySQL موڈ میں صرف .sql بیک اپ فائل بحال کی جا سکتی ہے۔";
            } else {
                $sql_content = file_get_contents($tmp_path);
                if (!$sql_content) {
                    $err = "منتخب کردہ .sql فائل خالی ہے۔";
                } else {
                    $conn->query("SET FOREIGN_KEY_CHECKS=0");
                    if ($conn->multi_query($sql_content)) {
                        do {
                            if ($res = $conn->store_result()) {
                                $res->free();
                            }
                        } while ($conn->more_results() && $conn->next_result());
                        if ($conn->errno) {
                            $err = "SQL بحالی میں خرابی: " . $conn->error;
                        } else {
                            $msg = "بیک اپ (.sql) کامیابی سے بحال ہو گیا ہے!";
                        }
                    } else {
                        $err = "SQL بحالی میں خرابی: " . $conn->error;
                    }
                    $conn->query("SET FOREIGN_KEY_CHECKS=1");
                }
            }
        }
    }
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
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-cloud-arrow-down text-success me-2"></i> ڈیٹا بیک اپ و بحالی (Database Backup & Restore)</h4>
        <div class="text-muted small">اپنے کریانہ اسٹور کا مکمل ڈیٹا محفوظ کریں اور بوقتِ ضرورت دوبارہ بحال کریں</div>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<div class="row g-4 mb-4">
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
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

    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-warning-emphasis"><i class="bi bi-upload me-2"></i> بیک اپ بحال کریں (Restore Backup)</h6>
                <span class="badge bg-warning text-dark">
                    <?php echo $is_sqlite ? '.db فائل' : '.sql فائل'; ?>
                </span>
            </div>
            <div class="card-body p-4 text-center">
                <i class="bi bi-database-up fs-1 text-warning d-block mb-3"></i>
                <h5 class="fw-bold">محفوظ شدہ بیک اپ سے ڈیٹا بحال کریں</h5>
                <p class="text-muted small">
                    <?php if ($is_sqlite): ?>
                        پہلے سے ڈاؤن لوڈ کی گئی <code>.db</code> بیک اپ فائل منتخب کر کے تمام سیلز، کھاتہ اور اسٹاک بحال کریں۔
                    <?php else: ?>
                        پہلے سے ڈاؤن لوڈ کی گئی <code>.sql</code> بیک اپ فائل منتخب کر کے ڈیٹا بحال کریں۔
                    <?php endif; ?>
                </p>
                <form method="POST" action="backup.php" enctype="multipart/form-data" onsubmit="return confirm('خبردار! بیک اپ بحال کرنے سے موجودہ ڈیٹا تبدیل ہو جائے گا۔ کیا آپ واقعی جاری رکھنا چاہتے ہیں؟');">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="restore_backup">
                    <div class="mb-3 text-start">
                        <input type="file" name="backup_file" class="form-control" accept="<?php echo $is_sqlite ? '.db,application/octet-stream' : '.sql'; ?>" required>
                    </div>
                    <button type="submit" class="btn btn-warning fw-bold px-4 shadow-sm text-dark">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> بیک اپ بحال کریں (Restore)
                    </button>
                </form>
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
