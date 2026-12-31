<?php
// config/app.php - Core application bootstrap & helpers

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/lang.php';

// Auto-run database migrations if migrations table is missing or OTA update changed ota_version.json
$ota_ver_file = __DIR__ . '/../ota_version.json';
$ota_commit = '';
if (file_exists($ota_ver_file)) {
    $ota_data = @json_decode(@file_get_contents($ota_ver_file), true);
    $ota_commit = $ota_data['commit'] ?? '';
}
$need_mig = false;
if ($ota_commit !== '' && get_setting('last_migrated_commit', '') !== $ota_commit) {
    $need_mig = true;
} elseif (get_setting('schema_mig_v10', '') !== '1') {
    $need_mig = true;
}
if ($need_mig) {
    require_once __DIR__ . '/migrate.php';
    $mig_res = run_system_migrations();
    if (file_exists(__DIR__ . '/../database/migrations/009_clean_duplicate_edit_stock_ledger.php') && empty($mig_res['errors'])) {
        set_setting('schema_mig_v10', '1');
    }
    if ($ota_commit !== '') {
        set_setting('last_migrated_commit', $ota_commit);
    }
}

// Check login status
function is_logged_in() {
    return !empty($_SESSION['user_id']);
}

// Require login
function require_login() {
    if (!is_logged_in()) {
        header("Location: login.php");
        exit;
    }
}

// User role check
function current_user_role() {
    return $_SESSION['user_role'] ?? 'cashier';
}

function has_role($roles = []) {
    if (empty($roles)) return true;
    if (is_string($roles)) $roles = [$roles];
    return in_array(current_user_role(), $roles);
}

function require_role($roles = []) {
    require_login();
    if (!has_role($roles)) {
        echo "<div style='font-family:sans-serif; text-align:center; padding:50px;'>
                <h2>Access Denied / غیر مجاز رسائی</h2>
                <p>You do not have permission to view this page.</p>
                <a href='index.php'>Go to Dashboard</a>
              </div>";
        exit;
    }
}

// Get active shift for current user or store
function get_active_shift($user_id = null) {
    if (!$user_id && isset($_SESSION['user_id'])) {
        $user_id = $_SESSION['user_id'];
    }
    $uid = (int)$user_id;
    return db_fetch_one("SELECT * FROM shifts WHERE user_id = $uid AND status = 'open' ORDER BY id DESC LIMIT 1");
}

// Generic document sequence number generator
function generate_doc_no($table, $prefix = 'DOC-', $column = 'invoice_no') {
    $today = date('Ymd');
    $last = db_fetch_one("SELECT `$column` FROM `$table` WHERE `$column` LIKE '$prefix$today%' ORDER BY id DESC LIMIT 1");
    $seq = 1;
    if ($last && !empty($last[$column])) {
        $parts = explode('-', $last[$column]);
        $seq = isset($parts[2]) ? (int)$parts[2] + 1 : 1;
    }
    return sprintf("%s%s-%04d", $prefix, $today, $seq);
}

function generate_invoice_no($prefix = 'INV-') {
    return generate_doc_no('sales', $prefix);
}

function generate_purchase_no($prefix = 'PO-') {
    return generate_doc_no('purchases', $prefix);
}

// CSRF token helpers
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

function verify_csrf() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        if (!$token || $token !== ($_SESSION['csrf_token'] ?? '')) {
            die("Security Error: Invalid CSRF Token.");
        }
    }
}

/**
 * Recalculate running balance_after for all rows of a customer's ledger
 * and sync customers.current_balance. Returns the final balance.
 */
function recalculate_customer_ledger($customer_id) {
    global $conn;
    $cid = (int)$customer_id;
    $rows = db_fetch_all("SELECT id, debit, credit FROM customer_ledger WHERE customer_id = $cid ORDER BY id ASC");
    $running = 0.00;
    foreach ($rows as $row) {
        $running += (float)$row['debit'] - (float)$row['credit'];
        $bal = round($running, 2);
        $rid = (int)$row['id'];
        $conn->query("UPDATE customer_ledger SET balance_after = $bal WHERE id = $rid");
    }
    $final_bal = round($running, 2);
    $conn->query("UPDATE customers SET current_balance = $final_bal WHERE id = $cid");
    return $final_bal;
}

/**
 * Recalculate running balance_after for all rows of a supplier's ledger
 * and sync suppliers.current_balance. Returns the final balance.
 */
function recalculate_supplier_ledger($supplier_id) {
    global $conn;
    $sid = (int)$supplier_id;
    $rows = db_fetch_all("SELECT id, debit, credit FROM supplier_ledger WHERE supplier_id = $sid ORDER BY id ASC");
    $running = 0.00;
    foreach ($rows as $row) {
        $running += (float)$row['credit'] - (float)$row['debit'];
        $bal = round($running, 2);
        $rid = (int)$row['id'];
        $conn->query("UPDATE supplier_ledger SET balance_after = $bal WHERE id = $rid");
    }
    $final_bal = round($running, 2);
    $conn->query("UPDATE suppliers SET current_balance = $final_bal WHERE id = $sid");
    return $final_bal;
}

/**
 * Return the active favourite/default payment account ID.
 */
function get_default_account_id($accounts = null) {
    $default_id = (int)get_setting('default_payment_account_id', 0);
    if ($accounts === null) {
        $accounts = db_fetch_all("SELECT id, account_type FROM accounts WHERE status = 'active' ORDER BY account_type ASC, id ASC");
    }
    foreach ($accounts as $acc) {
        if ((int)$acc['id'] === $default_id) {
            return $default_id;
        }
    }
    foreach ($accounts as $acc) {
        if (($acc['account_type'] ?? '') === 'cash') {
            return (int)$acc['id'];
        }
    }
    return !empty($accounts) ? (int)$accounts[0]['id'] : 1;
}
