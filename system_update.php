<?php
// system_update.php - Desktop System Updater (Update via ZIP file or Local Folder)
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();
require_role(['admin']);

$app_root = realpath(__DIR__);
$is_sqlite = ($conn instanceof SqliteMysqliConn);
$msg = '';
$err = '';
$summary = null;

/**
 * Check if a relative path should never be overwritten by an update.
 */
function is_protected_update_path($rel_path, $preserve_db_config = true) {
    $norm = str_replace('\\', '/', ltrim($rel_path, '/\\'));
    if ($norm === '' || strpos($norm, '..') !== false) {
        return true;
    }

    $protected_prefixes = [
        '.git/',
        '.github/',
        'android/',
        'backups/',
        'uploads/',
    ];
    foreach ($protected_prefixes as $prefix) {
        if (strpos($norm, $prefix) === 0 || rtrim($prefix, '/') === $norm) {
            return true;
        }
    }

    $protected_exact = [
        '.env',
        '.env.local',
        '.gitignore',
        'error_log',
    ];
    if ($preserve_db_config) {
        $protected_exact[] = 'config/db.php';
    }
    if (in_array($norm, $protected_exact, true)) {
        return true;
    }

    // Protect local SQLite database files and logs
    if (preg_match('#^database/.*\.db(-wal|-shm)?$#i', $norm)) {
        return true;
    }
    if (preg_match('#\.log$#i', $norm)) {
        return true;
    }

    return false;
}

/**
 * Ensure directory exists.
 */
function ensure_dir($dir) {
    if (!is_dir($dir)) {
        return @mkdir($dir, 0775, true);
    }
    return true;
}

/**
 * Recursively delete a temporary directory.
 */
function rrmdir($dir) {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if (!$items) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Detect if an extracted folder has a single wrapper directory (e.g. GitHub zip Kiryana-main/).
 */
function resolve_source_root($dir) {
    if (file_exists($dir . DIRECTORY_SEPARATOR . 'index.php') || is_dir($dir . DIRECTORY_SEPARATOR . 'config')) {
        return $dir;
    }
    $entries = array_values(array_filter(scandir($dir) ?: [], function ($e) {
        return $e !== '.' && $e !== '..';
    }));
    if (count($entries) === 1) {
        $sub = $dir . DIRECTORY_SEPARATOR . $entries[0];
        if (is_dir($sub) && (file_exists($sub . DIRECTORY_SEPARATOR . 'index.php') || is_dir($sub . DIRECTORY_SEPARATOR . 'config'))) {
            return $sub;
        }
    }
    return $dir;
}

/**
 * Apply files from $source_root into $app_root safely with pre-update backup.
 */
function apply_update_from_dir($source_root, $app_root, $preserve_db_config = true) {
    $source_root = rtrim(realpath($source_root), '/\\');
    $backup_dir = $app_root . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'pre_update_' . date('Ymd_His');
    ensure_dir($backup_dir);

    $updated = 0;
    $added = 0;
    $skipped = 0;
    $failed = 0;

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source_root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        $src_path = $item->getPathname();
        $rel_path = substr($src_path, strlen($source_root) + 1);
        $rel_norm = str_replace('\\', '/', $rel_path);

        if (is_protected_update_path($rel_norm, $preserve_db_config)) {
            $skipped++;
            continue;
        }

        $dest_path = $app_root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel_norm);

        if ($item->isDir()) {
            ensure_dir($dest_path);
            continue;
        }

        ensure_dir(dirname($dest_path));
        $existed = file_exists($dest_path);

        if ($existed) {
            $bak_path = $backup_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel_norm);
            ensure_dir(dirname($bak_path));
            @copy($dest_path, $bak_path);
        }

        if (@copy($src_path, $dest_path)) {
            if ($existed) $updated++;
            else $added++;
        } else {
            $failed++;
        }
    }

    return [
        'updated' => $updated,
        'added' => $added,
        'skipped' => $skipped,
        'failed' => $failed,
        'backup_dir' => $backup_dir,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $mode = $_POST['update_mode'] ?? '';
    $preserve_db = isset($_POST['preserve_db_config']);

    if ($mode === 'zip') {
        if (!class_exists('ZipArchive')) {
            $err = "PHP ZipArchive extension فعال نہیں ہے (php_zip enable کریں یا Folder mode استعمال کریں)۔";
        } elseif (empty($_FILES['update_zip']['tmp_name']) || $_FILES['update_zip']['error'] !== UPLOAD_ERR_OK) {
            $err = "برائے مہربانی درست .zip اپڈیٹ فائل منتخب کریں۔";
        } else {
            $orig_name = strtolower($_FILES['update_zip']['name'] ?? '');
            if (substr($orig_name, -4) !== '.zip') {
                $err = "صرف .zip فائل اپلوڈ کی جا سکتی ہے۔";
            } else {
                $tmp_extract = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kiryana_upd_' . uniqid();
                ensure_dir($tmp_extract);

                $zip = new ZipArchive();
                if ($zip->open($_FILES['update_zip']['tmp_name']) === true) {
                    $safe = true;
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $entry = $zip->getNameIndex($i);
                        if (strpos($entry, '..') !== false) {
                            $safe = false;
                            break;
                        }
                    }
                    if (!$safe) {
                        $zip->close();
                        rrmdir($tmp_extract);
                        $err = "غیر محفوظ ZIP فائل مسترد کر دی گئی (Unsafe path detected)۔";
                    } else {
                        $zip->extractTo($tmp_extract);
                        $zip->close();

                        $source_root = resolve_source_root($tmp_extract);
                        if (!file_exists($source_root . DIRECTORY_SEPARATOR . 'index.php') && !is_dir($source_root . DIRECTORY_SEPARATOR . 'config')) {
                            rrmdir($tmp_extract);
                            $err = "اس ZIP فائل میں Kiryana سسٹم کی فائلیں (index.php / config) نہیں ملیں۔";
                        } else {
                            $summary = apply_update_from_dir($source_root, $app_root, $preserve_db);
                            rrmdir($tmp_extract);
                            set_setting('last_system_update', date('Y-m-d H:i:s'));
                            log_audit("System Update (ZIP)", "system", 0, "Updated: {$summary['updated']}, Added: {$summary['added']}, Skipped: {$summary['skipped']}");
                            $msg = "سسٹم کامیابی سے اپڈیٹ ہو گیا ہے!";
                        }
                    }
                } else {
                    rrmdir($tmp_extract);
                    $err = "ZIP فائل کھولی نہیں جا سکی۔";
                }
            }
        }
    } elseif ($mode === 'folder') {
        $folder_input = trim($_POST['folder_path'] ?? '');
        $real_folder = $folder_input !== '' ? realpath($folder_input) : false;

        if (!$real_folder || !is_dir($real_folder)) {
            $err = "دیا گیا فولڈر موجود نہیں ہے: " . htmlspecialchars($folder_input);
        } elseif ($real_folder === $app_root) {
            $err = "سورس فولڈر اور موجودہ سسٹم فولڈر ایک ہی نہیں ہو سکتے۔";
        } else {
            $source_root = resolve_source_root($real_folder);
            if (!file_exists($source_root . DIRECTORY_SEPARATOR . 'index.php') && !is_dir($source_root . DIRECTORY_SEPARATOR . 'config')) {
                $err = "منتخب فولڈر میں Kiryana سسٹم کی فائلیں (index.php / config) نہیں ملیں۔";
            } else {
                $summary = apply_update_from_dir($source_root, $app_root, $preserve_db);
                set_setting('last_system_update', date('Y-m-d H:i:s'));
                log_audit("System Update (Folder)", "system", 0, "Source: $source_root | Updated: {$summary['updated']}, Added: {$summary['added']}");
                $msg = "سسٹم فولڈر سے کامیابی سے اپڈیٹ ہو گیا ہے!";
            }
        }
    }
}

$last_update = get_setting('last_system_update', 'کبھی نہیں (Never)');

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-arrow-repeat text-primary me-2"></i> ڈیسک ٹاپ سسٹم اپڈیٹ (System Update)</h4>
        <div class="text-muted small">ZIP فائل یا لوکل فولڈر کے ذریعے سسٹم کو محفوظ طریقے سے اپڈیٹ کریں (ڈیٹا بیس اور سیٹنگز محفوظ رہیں گی)</div>
    </div>
    <span class="badge bg-light text-dark border px-3 py-2">
        آخری اپڈیٹ: <?php echo htmlspecialchars($last_update); ?>
    </span>
</div>

<?php if ($msg): ?>
    <div class="alert alert-success py-2 alert-dismissible fade show">
        <i class="bi bi-check-circle-fill me-1"></i> <?php echo $msg; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if ($err): ?>
    <div class="alert alert-danger py-2 alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle-fill me-1"></i> <?php echo $err; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
<?php endif; ?>

<?php if ($summary): ?>
    <div class="card border-success shadow-sm rounded-3 mb-4">
        <div class="card-body">
            <h6 class="fw-bold text-success mb-3"><i class="bi bi-clipboard-check me-1"></i> اپڈیٹ کی تفصیل (Update Summary)</h6>
            <div class="row g-2 text-center mb-3">
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 bg-light">
                        <div class="fs-4 fw-bold text-primary"><?php echo (int)$summary['updated']; ?></div>
                        <div class="small text-muted">اپڈیٹ شدہ فائلیں (Updated)</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 bg-light">
                        <div class="fs-4 fw-bold text-success"><?php echo (int)$summary['added']; ?></div>
                        <div class="small text-muted">نئی فائلیں (Added)</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 bg-light">
                        <div class="fs-4 fw-bold text-secondary"><?php echo (int)$summary['skipped']; ?></div>
                        <div class="small text-muted">محفوظ / اسکپ (Protected)</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="border rounded p-2 bg-light">
                        <div class="fs-4 fw-bold text-danger"><?php echo (int)$summary['failed']; ?></div>
                        <div class="small text-muted">ناکام (Failed)</div>
                    </div>
                </div>
            </div>
            <div class="small text-muted">
                <strong>پرانی فائلوں کا بیک اپ محفوظ کیا گیا:</strong>
                <code class="ltr-input"><?php echo htmlspecialchars($summary['backup_dir']); ?></code>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="alert alert-info small mb-4">
    <i class="bi bi-shield-check me-1"></i>
    <strong>تحفظ کی ضمانت:</strong> اپڈیٹ کے دوران آپ کا <strong>ڈیٹا بیس، بیک اپس، لاگز، Android/Git فولڈرز</strong> اور <code>config/db.php</code> محفوظ رہتے ہیں، اور پرانی فائلوں کا آٹومیٹک بیک اپ <code>backups/</code> میں بن جاتا ہے۔
</div>

<div class="row g-4">
    <!-- Option 1: Update via ZIP -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body p-4">
                <h5 class="fw-bold text-primary mb-2"><i class="bi bi-file-earmark-zip me-1"></i> طریقہ 1: ZIP فائل سے اپڈیٹ</h5>
                <p class="text-muted small mb-3">GitHub Release کی <code>www-update.zip</code>، GitHub Source ZIP، یا نئے کوڈ کی <code>.zip</code> فائل منتخب کریں۔</p>
                <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('کیا آپ واقعی اس ZIP فائل سے سسٹم اپڈیٹ کرنا چاہتے ہیں؟');">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="update_mode" value="zip">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">اپڈیٹ ZIP فائل منتخب کریں *</label>
                        <input type="file" name="update_zip" accept=".zip" class="form-control" required>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="preserve_db_config" id="preserveDbZip" checked>
                        <label class="form-check-label small fw-semibold" for="preserveDbZip">
                            موجودہ ڈیٹا بیس کنکشن محفوظ رکھیں (Preserve <code>config/db.php</code>)
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary fw-bold px-4">
                        <i class="bi bi-cloud-upload me-1"></i> ZIP سے اپڈیٹ کریں
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Option 2: Update via Local Folder Path -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body p-4">
                <h5 class="fw-bold text-success mb-2"><i class="bi bi-folder-check me-1"></i> طریقہ 2: لوکل فولڈر سے اپڈیٹ</h5>
                <p class="text-muted small mb-3">اگر نئے سافٹ ویئر کا فولڈر کمپیوٹر یا USB میں موجود ہے تو اس کا پورا پاتھ (Path) درج کریں۔</p>
                <form method="POST" onsubmit="return confirm('کیا آپ واقعی اس فولڈر سے سسٹم اپڈیٹ کرنا چاہتے ہیں؟');">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="update_mode" value="folder">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">فولڈر کا پورا پاتھ (Folder Path) *</label>
                        <input type="text" name="folder_path" class="form-control ltr-input" placeholder="C:\Users\...\Downloads\Kiryana-new" required>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="preserve_db_config" id="preserveDbFolder" checked>
                        <label class="form-check-label small fw-semibold" for="preserveDbFolder">
                            موجودہ ڈیٹا بیس کنکشن محفوظ رکھیں (Preserve <code>config/db.php</code>)
                        </label>
                    </div>
                    <button type="submit" class="btn btn-success fw-bold px-4">
                        <i class="bi bi-folder-symlink me-1"></i> فولڈر سے اپڈیٹ کریں
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
