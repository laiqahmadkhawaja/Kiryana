<?php
// client_setup.php - One-Time New Client Setup (PIN Protected: 9989)
// Clears all demo/transactional data while preserving users, units, expense categories, and settings.
// Once executed, marks `client_setup_completed = 1` in `settings` and permanently locks/hides itself.

if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();
require_role(['admin']);

function is_client_setup_completed() {
    $row = db_fetch_one("SELECT setting_value FROM settings WHERE setting_key = 'client_setup_completed' LIMIT 1");
    return $row && $row['setting_value'] === '1';
}

$already_completed = is_client_setup_completed();
if ($already_completed) {
    unset($_SESSION['client_setup_unlocked']);
    header('Location: settings.php');
    exit;
}

$err = '';
$setup_just_finished = false;
$is_sqlite = ($conn instanceof SqliteMysqliConn);

// Handle PIN unlock
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlock') {
    verify_csrf();
    $pin = trim($_POST['setup_password'] ?? '');
    if ($pin === '9989') {
        $_SESSION['client_setup_unlocked'] = true;
        header('Location: client_setup.php');
        exit;
    } else {
        $err = "غلط پاسورڈ! برائے مہربانی درست پاسورڈ درج کریں۔ (Invalid Password)";
    }
}

// Handle One-Time Client Reset Execution
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_client_setup') {
    verify_csrf();
    if (empty($_SESSION['client_setup_unlocked'])) {
        $err = "پہلے پاسورڈ درج کر کے ان لاک کریں۔";
    } elseif (is_client_setup_completed()) {
        unset($_SESSION['client_setup_unlocked']);
        header('Location: settings.php');
        exit;
    } else {
        $tables_to_clear = [
            'sale_items',
            'sale_payments',
            'sales_return_items',
            'sales_returns',
            'sales',
            'purchase_items',
            'purchases',
            'stock_ledger',
            'product_batches',
            'products',
            'categories',
            'brands',
            'customer_ledger',
            'customers',
            'supplier_ledger',
            'suppliers',
            'shifts',
            'expenses',
            'account_transfers',
            'accounts',
            'audit_logs',
        ];

        $conn->begin_transaction();
        try {
            if ($is_sqlite) {
                $conn->query("PRAGMA foreign_keys = OFF");
            } else {
                $conn->query("SET FOREIGN_KEY_CHECKS = 0");
            }

            foreach ($tables_to_clear as $tbl) {
                if (!$conn->query("DELETE FROM `$tbl`")) {
                    throw new Exception("Failed clearing table $tbl: " . $conn->error);
                }
                if (!$is_sqlite) {
                    $conn->query("ALTER TABLE `$tbl` AUTO_INCREMENT = 1");
                }
            }

            if ($is_sqlite) {
                $quoted = implode(',', array_map(function ($t) {
                    return "'" . db_escape($t) . "'";
                }, $tables_to_clear));
                $conn->query("DELETE FROM sqlite_sequence WHERE name IN ($quoted)");
                $conn->query("PRAGMA foreign_keys = ON");
            } else {
                $conn->query("SET FOREIGN_KEY_CHECKS = 1");
            }

            if (!set_setting('client_setup_completed', '1')) {
                throw new Exception("Failed saving completion flag: " . $conn->error);
            }
            set_setting('client_setup_completed_at', date('Y-m-d H:i:s'));

            $conn->commit();
            unset($_SESSION['client_setup_unlocked']);
            $setup_just_finished = true;
        } catch (Throwable $e) {
            $conn->rollback();
            if ($is_sqlite) {
                $conn->query("PRAGMA foreign_keys = ON");
            } else {
                $conn->query("SET FOREIGN_KEY_CHECKS = 1");
            }
            $err = "سیٹ اپ کے دوران خرابی پیش آئی: " . htmlspecialchars($e->getMessage());
        }
    }
}

$is_unlocked = !empty($_SESSION['client_setup_unlocked']);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-stars text-danger me-2"></i> نیو کلائنٹ سیٹ اپ (One-Time Client Setup)</h4>
        <div class="text-muted small">نئے کلائنٹ کے لیے ڈیمو ڈیٹا صاف کر کے سسٹم کو زیرو سے شروع کریں</div>
    </div>
    <a href="settings.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> واپس سیٹنگز
    </a>
</div>

<?php if ($err): ?>
    <div class="alert alert-danger py-2"><?php echo $err; ?></div>
<?php endif; ?>

<?php if ($setup_just_finished): ?>
    <div class="card border-success shadow-sm rounded-3">
        <div class="card-body p-4 text-center">
            <div class="mb-3"><i class="bi bi-check-circle-fill text-success" style="font-size: 3rem;"></i></div>
            <h4 class="fw-bold text-success mb-2">سسٹم نئے کلائنٹ کے لیے کامیابی سے تیار ہو گیا ہے!</h4>
            <p class="text-muted mb-4">
                تمام ڈیمو پروڈکٹس، اکاؤنٹس، کسٹمرز، سپلائرز، سیلز اور پرانا ریکارڈ خالی کر دیا گیا ہے۔<br>
                یوزرز، یونٹس اور بنیادی ترتیبات محفوظ ہیں۔ اب یہ سیٹ اپ لنک ہمیشہ کے لیے بند کر دیا گیا ہے۔
            </p>
            <a href="settings.php" class="btn btn-success btn-lg fw-bold px-5">
                <i class="bi bi-sliders me-1"></i> سیٹنگز پر واپس جائیں (Back to Settings)
            </a>
        </div>
    </div>
<?php elseif (!$is_unlocked): ?>
    <div class="card border-0 shadow-sm rounded-3 mx-auto" style="max-width: 460px;">
        <div class="card-body p-4">
            <div class="text-center mb-3">
                <i class="bi bi-shield-lock-fill text-warning" style="font-size: 2.5rem;"></i>
                <h5 class="fw-bold mt-2">پاسورڈ درج کریں</h5>
                <p class="text-muted small mb-0">یہ آپشن صرف ایک بار استعمال کے لیے ہے۔ جاری رکھنے کے لیے سیکیورٹی پاسورڈ درج کریں۔</p>
            </div>
            <form method="POST" action="client_setup.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="unlock">
                <div class="mb-3">
                    <label class="form-label fw-bold small">سیٹ اپ پاسورڈ (Setup Password)</label>
                    <input type="password" name="setup_password" inputmode="numeric" class="form-control form-control-lg text-center ltr-input" placeholder="••••" autofocus required>
                </div>
                <button type="submit" class="btn btn-primary w-100 btn-lg fw-bold">
                    <i class="bi bi-unlock-fill me-1"></i> ان لاک کریں (Unlock)
                </button>
            </form>
        </div>
    </div>
<?php else: ?>
    <div class="card border-danger shadow-sm rounded-3">
        <div class="card-body p-4">
            <div class="alert alert-warning mb-4">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <strong>انتباہ:</strong> یہ عمل صرف <strong>ایک بار</strong> چلے گا۔ مکمل ہونے کے بعد یہ صفحہ اور اس کا لنک سسٹم سے ہمیشہ کے لیے غائب ہو جائے گا تاکہ کوئی یوزر غلطی سے ڈیٹا ری سیٹ نہ کر سکے۔
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <div class="border rounded p-3 h-100 bg-light">
                        <h6 class="fw-bold text-danger mb-2"><i class="bi bi-trash3 me-1"></i> جو ڈیٹا خالی ہو جائے گا:</h6>
                        <ul class="small mb-0">
                            <li>تمام پروڈکٹس، بیچز، کیٹیگریز، برانڈز اور اسٹاک لیجر</li>
                            <li>تمام اکاؤنٹس (کیش، بینک، والٹس) اور ٹرانسفرز</li>
                            <li>تمام کسٹمرز، سپلائرز اور ان کے کھاتے (Ledgers)</li>
                            <li>تمام سیلز، ریٹرنز، پرچیزز، شفٹس، اخراجات اور آڈٹ لاگز</li>
                        </ul>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="border rounded p-3 h-100 bg-light">
                        <h6 class="fw-bold text-success mb-2"><i class="bi bi-shield-check me-1"></i> جو ڈیٹا محفوظ رہے گا:</h6>
                        <ul class="small mb-0">
                            <li>تمام یوزرز کے اکاؤنٹس اور لاگ ان پاسورڈز (Users)</li>
                            <li>پیمائش کے یونٹس اور کنورژنز (Units)</li>
                            <li>اخراجات کی کیٹیگریز (Expense Categories)</li>
                            <li>دکان کا نام اور سسٹم سیٹنگز (Store Settings)</li>
                        </ul>
                    </div>
                </div>
            </div>

            <div id="androidSetupModeCard" class="card border-primary bg-primary-subtle mb-4 d-none">
                <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h6 class="fw-bold text-primary mb-1"><i class="bi bi-hdd-network me-1"></i> موبائل ایپ موڈ و سرور سیٹنگز (Online / Offline Mode)</h6>
                        <div class="small text-muted">یہاں سے ایک بار طے کریں کہ ایپ آن لائن لائیو سرور پر چلے گی یا آف لائن لوکل ڈیٹا بیس پر۔</div>
                    </div>
                    <button type="button" onclick="if(window.KiryanaAndroid && window.KiryanaAndroid.openServerSettings){window.KiryanaAndroid.openServerSettings();}" class="btn btn-primary fw-bold">
                        <i class="bi bi-sliders me-1"></i> سرور / آف لائن موڈ سیٹ کریں
                    </button>
                </div>
            </div>
            <script>
            if (window.KiryanaAndroid && typeof window.KiryanaAndroid.openServerSettings === 'function') {
                document.getElementById('androidSetupModeCard').classList.remove('d-none');
            }
            </script>

            <form method="POST" action="client_setup.php" onsubmit="return confirm('کیا آپ واقعی تمام ڈیمو ڈیٹا صاف کر کے نئے کلائنٹ کے لیے سسٹم سیٹ اپ کرنا چاہتے ہیں؟ یہ عمل دوبارہ نہیں کھلے گا!');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="run_client_setup">
                <button type="submit" class="btn btn-danger btn-lg fw-bold px-5">
                    <i class="bi bi-check2-circle me-1"></i> نئے کلائنٹ کے لیے سیٹ اپ کریں (Reset &amp; Lock)
                </button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
