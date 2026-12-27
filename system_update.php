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
    $preserve_db = isset($_POST['preserve_db_config']) && $_POST['preserve_db_config'] !== '0';

    if ($mode === 'folder_batch') {
        header('Content-Type: application/json');
        $is_first = ($_POST['is_first'] ?? '0') === '1';
        $is_last  = ($_POST['is_last'] ?? '0') === '1';
        $backup_name = basename(trim($_POST['backup_name'] ?? ('pre_update_' . date('Ymd_His'))));
        if (!preg_match('/^pre_update_[0-9_]+$/', $backup_name)) {
            $backup_name = 'pre_update_' . date('Ymd_His');
        }
        $backup_dir = $app_root . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . $backup_name;
        if ($is_first) {
            ensure_dir($backup_dir);
        }

        $updated = 0;
        $added = 0;
        $skipped = 0;
        $failed = 0;

        $paths = $_POST['paths'] ?? [];
        $files = $_FILES['files'] ?? null;

        if ($files && is_array($files['tmp_name'])) {
            foreach ($files['tmp_name'] as $idx => $tmp_path) {
                $rel_norm = str_replace('\\', '/', ltrim((string)($paths[$idx] ?? ''), '/\\'));
                if ($rel_norm === '' || is_protected_update_path($rel_norm, $preserve_db)) {
                    $skipped++;
                    continue;
                }
                if (($files['error'][$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp_path)) {
                    $failed++;
                    continue;
                }
                $dest_path = $app_root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel_norm);
                ensure_dir(dirname($dest_path));
                $existed = file_exists($dest_path);
                if ($existed) {
                    $bak_path = $backup_dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel_norm);
                    ensure_dir(dirname($bak_path));
                    @copy($dest_path, $bak_path);
                }
                if (@copy($tmp_path, $dest_path)) {
                    if ($existed) $updated++;
                    else $added++;
                } else {
                    $failed++;
                }
            }
        }

        if ($is_last) {
            $tot_u = (int)($_POST['total_updated'] ?? 0) + $updated;
            $tot_a = (int)($_POST['total_added'] ?? 0) + $added;
            require_once __DIR__ . '/config/migrate.php';
            $mig_res = run_system_migrations();
            set_setting('last_system_update', date('Y-m-d H:i:s'));
            log_audit("System Update (Folder Picker)", "system", 0, "Updated: $tot_u, Added: $tot_a, Migrations: {$mig_res['count']}");
        }

        echo json_encode([
            'success' => true,
            'backup_name' => $backup_name,
            'backup_dir' => $backup_dir,
            'updated' => $updated,
            'added' => $added,
            'skipped' => $skipped,
            'failed' => $failed,
            'migrations_run' => isset($mig_res) ? $mig_res['count'] : 0
        ]);
        exit;
    }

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
                            require_once __DIR__ . '/config/migrate.php';
                            $mig_res = run_system_migrations();
                            $summary['migrations'] = $mig_res['count'];
                            set_setting('last_system_update', date('Y-m-d H:i:s'));
                            log_audit("System Update (ZIP)", "system", 0, "Updated: {$summary['updated']}, Added: {$summary['added']}, Skipped: {$summary['skipped']}, Migrations: {$mig_res['count']}");
                            $msg = "سسٹم کامیابی سے اپڈیٹ ہو گیا ہے! (Migrations: {$mig_res['count']})";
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
                require_once __DIR__ . '/config/migrate.php';
                $mig_res = run_system_migrations();
                $summary['migrations'] = $mig_res['count'];
                set_setting('last_system_update', date('Y-m-d H:i:s'));
                log_audit("System Update (Folder)", "system", 0, "Source: $source_root | Updated: {$summary['updated']}, Added: {$summary['added']}, Migrations: {$mig_res['count']}");
                $msg = "سسٹم فولڈر سے کامیابی سے اپڈیٹ ہو گیا ہے! (Migrations: {$mig_res['count']})";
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

    <!-- Option 2: Update via Local Folder Picker -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-body p-4">
                <h5 class="fw-bold text-success mb-2"><i class="bi bi-folder-check me-1"></i> طریقہ 2: لوکل فولڈر سے اپڈیٹ</h5>
                <p class="text-muted small mb-3">کمپیوٹر یا USB سے براہِ راست نیا Kiryana فولڈر منتخب کریں (Choose Folder)۔</p>

                <div class="mb-3">
                    <label class="form-label fw-bold small">فولڈر منتخب کریں (Select Folder) *</label>
                    <input type="file" id="folderPickerInput" webkitdirectory directory multiple class="form-control">
                    <div id="folderPickerInfo" class="form-text small text-muted mt-1"></div>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="preserveDbPicker" checked>
                    <label class="form-check-label small fw-semibold" for="preserveDbPicker">
                        موجودہ ڈیٹا بیس کنکشن محفوظ رکھیں (Preserve <code>config/db.php</code>)
                    </label>
                </div>

                <div id="folderProgressWrap" class="mb-3 d-none">
                    <div class="progress" style="height: 18px;">
                        <div id="folderProgressBar" class="progress-bar progress-bar-striped progress-bar-animated bg-success fw-bold" style="width: 0%;">0%</div>
                    </div>
                    <div id="folderProgressText" class="small text-muted mt-1">اپڈیٹ ہو رہا ہے...</div>
                </div>

                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <button type="button" id="btnStartFolderUpdate" onclick="startFolderPickerUpdate()" class="btn btn-success fw-bold px-4" disabled>
                        <i class="bi bi-folder-symlink me-1"></i> منتخب فولڈر سے اپڈیٹ کریں
                    </button>
                    <button type="button" class="btn btn-sm btn-link text-muted" data-bs-toggle="collapse" data-bs-target="#manualPathCollapse">
                        یا دستی پاتھ (Path) درج کریں
                    </button>
                </div>

                <div class="collapse mt-3 pt-3 border-top" id="manualPathCollapse">
                    <form method="POST" onsubmit="return confirm('کیا آپ واقعی اس فولڈر سے سسٹم اپڈیٹ کرنا چاہتے ہیں؟');">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="update_mode" value="folder">
                        <div class="mb-2">
                            <label class="form-label fw-bold small">فولڈر کا پورا پاتھ (Folder Path)</label>
                            <input type="text" name="folder_path" class="form-control form-control-sm ltr-input" placeholder="C:\Users\...\Downloads\Kiryana-new" required>
                        </div>
                        <input type="hidden" name="preserve_db_config" value="1">
                        <button type="submit" class="btn btn-sm btn-outline-success fw-bold">پاتھ سے اپڈیٹ کریں</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    const picker = document.getElementById('folderPickerInput');
    const info = document.getElementById('folderPickerInfo');
    const btn = document.getElementById('btnStartFolderUpdate');
    if (!picker) return;

    let selectedFiles = [];

    function normalizeRelPaths(fileList) {
        const raw = Array.from(fileList).map(f => ({
            file: f,
            rel: (f.webkitRelativePath || f.name).replace(/\\/g, '/')
        }));
        if (raw.length === 0) return [];
        // Strip top-level selected folder name (e.g. "Kiryana-main/index.php" -> "index.php")
        const firstSeg = raw[0].rel.split('/')[0];
        const allShareRoot = firstSeg && raw.every(item => item.rel.startsWith(firstSeg + '/'));
        let mapped = raw.map(item => ({
            file: item.file,
            rel: allShareRoot ? item.rel.slice(firstSeg.length + 1) : item.rel
        }));
        // Also handle GitHub-style single wrapper folder inside
        const hasRootIndex = mapped.some(x => x.rel === 'index.php' || x.rel.startsWith('config/'));
        if (!hasRootIndex && mapped.length > 0) {
            const subSeg = mapped[0].rel.split('/')[0];
            if (subSeg && mapped.every(x => x.rel.startsWith(subSeg + '/'))) {
                mapped = mapped.map(x => ({ file: x.file, rel: x.rel.slice(subSeg.length + 1) }));
            }
        }
        // Skip .git, .github, android, backups, database/*.db
        return mapped.filter(x => {
            if (!x.rel) return false;
            if (/^(\.git|\.github|android|backups|uploads)\//.test(x.rel)) return false;
            if (/^database\/.*\.db(-wal|-shm)?$/i.test(x.rel)) return false;
            if (/\.log$/i.test(x.rel)) return false;
            return true;
        });
    }

    picker.addEventListener('change', function() {
        selectedFiles = normalizeRelPaths(this.files);
        const valid = selectedFiles.some(x => x.rel === 'index.php' || x.rel.startsWith('config/'));
        if (selectedFiles.length === 0) {
            info.className = 'form-text small text-muted mt-1';
            info.innerText = '';
            btn.disabled = true;
        } else if (!valid) {
            info.className = 'form-text small text-danger mt-1';
            info.innerText = 'منتخب فولڈر میں Kiryana کی فائلیں (index.php / config) نہیں ملیں!';
            btn.disabled = true;
        } else {
            info.className = 'form-text small text-success fw-semibold mt-1';
            info.innerText = selectedFiles.length + ' فائلیں اپڈیٹ کے لیے تیار ہیں۔';
            btn.disabled = false;
        }
    });

    window.startFolderPickerUpdate = async function() {
        if (!selectedFiles.length) return;
        if (!confirm('کیا آپ واقعی منتخب فولڈر کی ' + selectedFiles.length + ' فائلوں سے سسٹم اپڈیٹ کرنا چاہتے ہیں؟')) return;

        btn.disabled = true;
        const wrap = document.getElementById('folderProgressWrap');
        const bar = document.getElementById('folderProgressBar');
        const txt = document.getElementById('folderProgressText');
        wrap.classList.remove('d-none');

        const csrfToken = <?php echo json_encode(csrf_token()); ?>;
        const preserveDb = document.getElementById('preserveDbPicker').checked ? '1' : '0';
        const batchSize = 15;
        let backupName = '';
        let totUpdated = 0, totAdded = 0, totSkipped = 0, totFailed = 0;

        try {
            for (let i = 0; i < selectedFiles.length; i += batchSize) {
                const chunk = selectedFiles.slice(i, i + batchSize);
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('update_mode', 'folder_batch');
                fd.append('preserve_db_config', preserveDb);
                fd.append('is_first', i === 0 ? '1' : '0');
                fd.append('is_last', (i + batchSize >= selectedFiles.length) ? '1' : '0');
                if (backupName) fd.append('backup_name', backupName);
                fd.append('total_updated', String(totUpdated));
                fd.append('total_added', String(totAdded));

                chunk.forEach(item => {
                    fd.append('paths[]', item.rel);
                    fd.append('files[]', item.file, item.file.name);
                });

                const res = await fetch('system_update.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.message || 'Update failed');

                backupName = data.backup_name || backupName;
                totUpdated += data.updated || 0;
                totAdded += data.added || 0;
                totSkipped += data.skipped || 0;
                totFailed += data.failed || 0;

                const pct = Math.min(100, Math.round(((i + chunk.length) / selectedFiles.length) * 100));
                bar.style.width = pct + '%';
                bar.innerText = pct + '%';
                txt.innerText = `اپلوڈ: ${Math.min(i + chunk.length, selectedFiles.length)} / ${selectedFiles.length}`;
            }

            txt.className = 'small text-success fw-bold mt-1';
            txt.innerText = `اپڈیٹ مکمل! اپڈیٹ شدہ: ${totUpdated} | نئی: ${totAdded} | محفوظ: ${totSkipped} | ناکام: ${totFailed}`;
            setTimeout(() => window.location.reload(), 1500);
        } catch (err) {
            txt.className = 'small text-danger fw-bold mt-1';
            txt.innerText = 'خرابی: ' + err.message;
            btn.disabled = false;
        }
    };
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
