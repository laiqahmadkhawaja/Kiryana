<?php
// customer_ledger.php - Customer Khata Statement & Recovery
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$customer_id = (int)($_GET['id'] ?? 0);
$customer = db_fetch_one("SELECT * FROM customers WHERE id = $customer_id");

if (!$customer) {
    die("Customer not found! گاہک نہیں ملا۔");
}

$msg = '';
$err = '';

// Handle Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'customer_payment') {
    verify_csrf();

    $amount = (float)($_POST['amount'] ?? 0);
    $account_id = (int)($_POST['account_id'] ?? get_default_account_id());
    $pay_date = $_POST['pay_date'] ?? date('Y-m-d');
    $notes = trim($_POST['notes'] ?? '');
    $ref_no = trim($_POST['ref_no'] ?? ('RCV-' . date('Ymd-His')));

    if ($amount <= 0) {
        $err = "Please enter a valid amount! درست رقم درج کریں۔";
    } else {
        $conn->begin_transaction();
        try {
            $user_id = (int)$_SESSION['user_id'];
            $new_balance = (float)$customer['current_balance'] - $amount;

            // 1. Update customer balance
            $conn->query("UPDATE customers SET current_balance = $new_balance WHERE id = $customer_id");

            // 2. Add customer ledger entry (Credit)
            $n_esc = db_escape($notes);
            $r_esc = db_escape($ref_no);
            $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_no, debit, credit, balance_after, account_id, notes, created_by) 
                          VALUES ($customer_id, 'payment', '$r_esc', 0.00, $amount, $new_balance, $account_id, '$n_esc', $user_id)");

            // 3. Deposit to financial account (Cash/Bank/Wallet)
            $conn->query("UPDATE accounts SET current_balance = current_balance + $amount WHERE id = $account_id");

            // 4. Shift cash tracking
            $shift = get_active_shift();
            if ($shift && $account_id == 1) {
                $conn->query("UPDATE shifts SET cash_recoveries = cash_recoveries + $amount WHERE id = " . $shift['id']);
            }

            log_audit("Customer Recovery", "customers", $customer_id, "Received: $amount, New Balance: $new_balance");

            $conn->commit();
            $msg = "Payment recorded successfully! وصولی کامیابی سے درج ہو گئی۔";

            // Refresh customer
            $customer = db_fetch_one("SELECT * FROM customers WHERE id = $customer_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Edit Customer Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_customer_payment') {
    verify_csrf();
    $ledger_id = (int)($_POST['ledger_id'] ?? 0);
    $new_amount = round((float)($_POST['amount'] ?? 0), 2);
    $new_account_id = (int)($_POST['account_id'] ?? 1);
    $new_notes = trim($_POST['notes'] ?? '');
    $new_ref = trim($_POST['ref_no'] ?? '');

    if ($ledger_id <= 0 || $new_amount <= 0) {
        $err = "Please enter a valid payment amount! درست رقم درج کریں۔";
    } else {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM customer_ledger WHERE id = $ledger_id AND customer_id = $customer_id FOR UPDATE");
            if (!$old || $old['transaction_type'] !== 'payment') {
                throw new Exception("Only standalone payment entries can be edited here! صرف وصولی کی انٹری میں ترمیم ممکن ہے۔");
            }
            $old_amount = (float)$old['credit'];
            $old_acc = (int)$old['account_id'];

            // Reverse old account & open shift cash recovery
            if ($old_acc > 0 && $old_amount > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance - $old_amount WHERE id = $old_acc");
                if ($old_acc === 1) {
                    $conn->query("UPDATE shifts SET cash_recoveries = GREATEST(0, cash_recoveries - $old_amount) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old['created_at']) . "')");
                }
            }

            // Apply new account & open shift cash recovery
            if ($new_account_id > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance + $new_amount WHERE id = $new_account_id");
                if ($new_account_id === 1) {
                    $conn->query("UPDATE shifts SET cash_recoveries = cash_recoveries + $new_amount WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old['created_at']) . "')");
                }
            }

            $n_esc = db_escape($new_notes);
            $r_esc = db_escape($new_ref);
            $conn->query("UPDATE customer_ledger SET credit = $new_amount, account_id = $new_account_id, reference_no = '$r_esc', notes = '$n_esc' WHERE id = $ledger_id");

            $final_bal = recalculate_customer_ledger($customer_id);
            log_audit("Edit Customer Payment", "customer_ledger", $ledger_id, "Customer: $customer_id, Old: $old_amount -> New: $new_amount, Bal: $final_bal");

            $conn->commit();
            $msg = "Payment updated and khata balance recalculated! وصولی اپ ڈیٹ ہو گئی۔";
            $customer = db_fetch_one("SELECT * FROM customers WHERE id = $customer_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Delete Customer Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_customer_payment') {
    verify_csrf();
    $ledger_id = (int)($_POST['ledger_id'] ?? 0);

    if ($ledger_id > 0) {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM customer_ledger WHERE id = $ledger_id AND customer_id = $customer_id FOR UPDATE");
            if (!$old || $old['transaction_type'] !== 'payment') {
                throw new Exception("Only payment entries can be deleted here! صرف وصولی کی انٹری حذف کی جا سکتی ہے۔");
            }
            $old_amount = (float)$old['credit'];
            $old_acc = (int)$old['account_id'];

            if ($old_acc > 0 && $old_amount > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance - $old_amount WHERE id = $old_acc");
                if ($old_acc === 1) {
                    $conn->query("UPDATE shifts SET cash_recoveries = GREATEST(0, cash_recoveries - $old_amount) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old['created_at']) . "')");
                }
            }

            $conn->query("DELETE FROM customer_ledger WHERE id = $ledger_id");
            $final_bal = recalculate_customer_ledger($customer_id);

            log_audit("Delete Customer Payment", "customer_ledger", $ledger_id, "Customer: $customer_id, Reversed: $old_amount, New Bal: $final_bal");
            $conn->commit();
            $msg = "Payment deleted and customer khata restored! وصولی حذف ہو گئی اور کھاتہ اپ ڈیٹ کر دیا گیا۔";
            $customer = db_fetch_one("SELECT * FROM customers WHERE id = $customer_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Customer Balance Adjustment (+ Debit / - Credit without touching Cash/Bank)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'customer_adjustment') {
    verify_csrf();
    $adj_dir = ($_POST['adjust_dir'] ?? 'debit') === 'credit' ? 'credit' : 'debit';
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $notes = trim($_POST['notes'] ?? 'Manual khata balance adjustment');
    $ref_no = trim($_POST['ref_no'] ?? ('CADJ-' . date('Ymd-His')));

    if ($amount <= 0) {
        $err = "برائے مہربانی درست رقم درج کریں!";
    } else {
        $conn->begin_transaction();
        try {
            $user_id = (int)($_SESSION['user_id'] ?? 0);
            $debit = $adj_dir === 'debit' ? $amount : 0.00;
            $credit = $adj_dir === 'credit' ? $amount : 0.00;
            $n_esc = db_escape($notes);
            $r_esc = db_escape($ref_no);

            $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_no, debit, credit, balance_after, account_id, notes, created_by)
                          VALUES ($customer_id, 'adjustment', '$r_esc', $debit, $credit, 0.00, 0, '$n_esc', $user_id)");
            $final_bal = recalculate_customer_ledger($customer_id);
            log_audit("Customer Balance Adjustment", "customer_ledger", $conn->insert_id, "Customer: $customer_id, Type: $adj_dir, Amount: $amount, New Bal: $final_bal");

            $conn->commit();
            $msg = "گاہک کھاتہ ایڈجسٹمنٹ (" . ($adj_dir === 'debit' ? '+' : '-') . format_currency($amount) . ") محفوظ ہو گئی!";
            $customer = db_fetch_one("SELECT * FROM customers WHERE id = $customer_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Delete Customer Adjustment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_customer_adjustment') {
    verify_csrf();
    $ledger_id = (int)($_POST['ledger_id'] ?? 0);
    if ($ledger_id > 0) {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM customer_ledger WHERE id = $ledger_id AND customer_id = $customer_id AND transaction_type = 'adjustment' FOR UPDATE");
            if (!$old) {
                throw new Exception("Adjustment entry not found!");
            }
            $conn->query("DELETE FROM customer_ledger WHERE id = $ledger_id");
            $final_bal = recalculate_customer_ledger($customer_id);
            log_audit("Delete Customer Adjustment", "customer_ledger", $ledger_id, "Customer: $customer_id, New Bal: $final_bal");
            $conn->commit();
            $msg = "ایڈجسٹمنٹ انٹری حذف کر کے گاہک کا کھاتہ بحال کر دیا گیا!";
            $customer = db_fetch_one("SELECT * FROM customers WHERE id = $customer_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Search & Filter for ledger
$q_search = trim($_GET['q'] ?? '');
$from_date = trim($_GET['from_date'] ?? '');
$to_date = trim($_GET['to_date'] ?? '');
$tx_type = trim($_GET['type'] ?? '');

$ledger_where = "WHERE cl.customer_id = $customer_id";
if ($q_search !== '') {
    $q_esc = db_escape($q_search);
    $ledger_where .= " AND (cl.reference_no LIKE '%$q_esc%' OR cl.notes LIKE '%$q_esc%' OR a.account_name LIKE '%$q_esc%')";
}
if ($from_date !== '') {
    $f_esc = db_escape($from_date);
    $ledger_where .= " AND DATE(cl.created_at) >= '$f_esc'";
}
if ($to_date !== '') {
    $t_esc = db_escape($to_date);
    $ledger_where .= " AND DATE(cl.created_at) <= '$t_esc'";
}
if ($tx_type !== '') {
    $ty_esc = db_escape($tx_type);
    $ledger_where .= " AND cl.transaction_type = '$ty_esc'";
}

// Fetch ledger
$ledger = db_fetch_all("SELECT cl.*, a.account_name, u.full_name AS user_name 
                        FROM customer_ledger cl 
                        LEFT JOIN accounts a ON cl.account_id = a.id 
                        LEFT JOIN users u ON cl.created_by = u.id 
                        $ledger_where 
                        ORDER BY cl.id ASC");

$all_customers = db_fetch_all("SELECT id, name, phone, current_balance FROM customers WHERE status = 'active' ORDER BY name ASC");
$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="report-print-area">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-journal-check text-success me-2"></i> 
            گاہک کھاتہ لیجر (Customer Ledger): <?php echo htmlspecialchars($customer['name']); ?>
            <?php if (!empty($customer['is_dead'])): ?>
                <span class="badge bg-dark ms-1">مردہ کھاتہ (Dead)</span>
            <?php endif; ?>
        </h4>
        <div class="text-muted small">
            فون: <strong><?php echo htmlspecialchars($customer['phone'] ?: '-'); ?></strong> | 
            پتہ: <?php echo htmlspecialchars($customer['address'] ?: '-'); ?> | 
            قسم: <?php echo $customer['customer_type'] == 'wholesale' ? 'تھوک' : 'پرچون'; ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-success fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#custPaymentModal">
            <i class="bi bi-cash me-1"></i> ادائیگی وصول کریں (Receive Payment)
        </button>
        <button class="btn btn-warning fw-bold text-dark shadow-sm" data-bs-toggle="modal" data-bs-target="#custAdjustModal">
            <i class="bi bi-plus-slash-minus me-1"></i> بیلنس ایڈجسٹمنٹ (Adjustment)
        </button>
        <button onclick="printSection('report-print-area','گاہک کھاتہ اسٹیٹمنٹ')" class="btn btn-outline-secondary">
            <i class="bi bi-printer me-1"></i> اسٹیٹمنٹ پرنٹ
        </button>
        <a href="customers.php" class="btn btn-outline-secondary">واپس</a>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Current Khata Balance Card -->
<div class="card border-0 shadow-sm rounded-3 mb-3 bg-light">
    <div class="card-body p-3 d-flex justify-content-between align-items-center">
        <div>
            <div class="small text-muted">موجودہ واجب الادا ادھار (Current Khata Balance):</div>
            <h2 class="fw-bold text-danger mb-0"><?php echo format_currency($customer['current_balance']); ?></h2>
        </div>
        <div class="text-end">
            <span class="badge bg-secondary p-2 mb-1 d-block">ادھار کی حد: <?php echo (float)$customer['credit_limit'] <= 0 ? 'لامحدود (Unlimited)' : format_currency($customer['credit_limit']); ?></span>
            <span class="small text-muted">ابتدائی بیلنس: <?php echo format_currency($customer['opening_balance']); ?></span>
        </div>
    </div>
</div>

<!-- Search & Customer Switcher Bar -->
<div class="card border-0 shadow-sm rounded-3 mb-3 d-print-none">
    <div class="card-body p-2 p-md-3">
        <form method="GET" action="customer_ledger.php" class="row g-2 align-items-end">
            <div class="col-12 col-md-3">
                <label class="form-label small fw-bold mb-1">گاہک تبدیل کریں (Switch Customer)</label>
                <select name="id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($all_customers as $c_opt): ?>
                        <option value="<?php echo $c_opt['id']; ?>" <?php echo $c_opt['id'] == $customer_id ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($c_opt['name']); ?> <?php echo $c_opt['phone'] ? '(' . htmlspecialchars($c_opt['phone']) . ')' : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label small fw-bold mb-1">تلاش (حوالہ / تفصیل / اکاؤنٹ)</label>
                <input type="text" name="q" class="form-control form-control-sm" placeholder="بل #، نوٹ یا اکاؤنٹ..." value="<?php echo htmlspecialchars($q_search); ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold mb-1">قسم</label>
                <select name="type" class="form-select form-select-sm">
                    <option value="">تمام (All)</option>
                    <option value="sale" <?php echo $tx_type === 'sale' ? 'selected' : ''; ?>>سیل بل</option>
                    <option value="payment" <?php echo $tx_type === 'payment' ? 'selected' : ''; ?>>وصولی کیش</option>
                    <option value="sale_return" <?php echo $tx_type === 'sale_return' ? 'selected' : ''; ?>>واپسی کریڈٹ</option>
                    <option value="opening" <?php echo $tx_type === 'opening' ? 'selected' : ''; ?>>ابتدائی</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold mb-1">از تاریخ</label>
                <input type="date" name="from_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($from_date); ?>">
            </div>
            <div class="col-6 col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-primary fw-bold w-100">تلاش</button>
                <?php if ($q_search !== '' || $from_date !== '' || $to_date !== '' || $tx_type !== ''): ?>
                    <a href="customer_ledger.php?id=<?php echo $customer_id; ?>" class="btn btn-sm btn-outline-secondary" title="ری سیٹ"><i class="bi bi-x-lg"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- Khata Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 130px;">تاریخ</th>
                        <th>تفصیل / حوالہ نمبر</th>
                        <th>اکاؤنٹ / ذریعہ</th>
                        <th class="text-end text-danger fw-bold">ادھار خریداری (Debit)</th>
                        <th class="text-end text-success fw-bold">وصول شدہ رقم (Credit)</th>
                        <th class="text-end fw-bold">بقایا رقم (Balance)</th>
                        <th>صارف</th>
                        <th class="text-center" style="width: 100px;">کارروائی</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($ledger)): ?>
                        <tr><td colspan="8" class="text-center py-5 text-muted">کوئی لین دین درج نہیں ہے</td></tr>
                    <?php else: ?>
                        <?php foreach ($ledger as $l): ?>
                            <tr>
                                <td class="small text-muted"><?php echo format_date($l['created_at']); ?></td>
                                <td>
                                    <div class="fw-bold">
                                        <?php 
                                            if ($l['transaction_type'] === 'sale') echo '<span class="badge bg-danger-subtle text-danger me-1">سیل بل</span>';
                                            elseif ($l['transaction_type'] === 'payment') echo '<span class="badge bg-success-subtle text-success me-1">وصولی کیش</span>';
                                            elseif ($l['transaction_type'] === 'sale_return') echo '<span class="badge bg-info-subtle text-info me-1">واپسی کریڈٹ</span>';
                                            elseif ($l['transaction_type'] === 'adjustment') echo '<span class="badge bg-warning text-dark me-1">ایڈجسٹمنٹ</span>';
                                            else echo '<span class="badge bg-secondary-subtle text-secondary me-1">ابتدائی</span>';
                                        ?>
                                        <code><?php echo htmlspecialchars($l['reference_no']); ?></code>
                                    </div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($l['notes'] ?: '-'); ?></div>
                                </td>
                                <td class="small"><?php echo htmlspecialchars($l['account_name'] ?: '-'); ?></td>
                                <td class="text-end fw-bold text-danger">
                                    <?php echo $l['debit'] > 0 ? format_currency($l['debit']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold text-success">
                                    <?php echo $l['credit'] > 0 ? format_currency($l['credit']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold fs-6">
                                    <?php echo format_currency($l['balance_after']); ?>
                                </td>
                                <td class="small text-muted"><?php echo htmlspecialchars($l['user_name'] ?? 'Admin'); ?></td>
                                <td class="text-center">
                                    <?php if ($l['transaction_type'] === 'payment'): ?>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-outline-primary" title="ترمیم (Edit)" onclick='openEditCustPayment(<?php echo json_encode($l, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                <i class="bi bi-pencil-square"></i>
                                            </button>
                                            <form method="POST" action="customer_ledger.php?id=<?php echo $customer_id; ?>" class="d-inline" onsubmit="return confirm('کیا آپ واقعی یہ وصولی حذف کرنا چاہتے ہیں؟ گاہک کا کھاتہ اور اکاؤنٹ بیلنس اپ ڈیٹ ہو جائے گا۔');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_customer_payment">
                                                <input type="hidden" name="ledger_id" value="<?php echo $l['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger" title="حذف کریں (Delete)">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    <?php elseif ($l['transaction_type'] === 'adjustment'): ?>
                                        <form method="POST" action="customer_ledger.php?id=<?php echo $customer_id; ?>" class="d-inline" onsubmit="return confirm('کیا آپ واقعی یہ ایڈجسٹمنٹ حذف کرنا چاہتے ہیں؟');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_customer_adjustment">
                                            <input type="hidden" name="ledger_id" value="<?php echo $l['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف کریں (Delete)">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    <?php elseif ($l['transaction_type'] === 'sale' && $l['reference_id'] > 0): ?>
                                        <a href="sale_edit.php?id=<?php echo (int)$l['reference_id']; ?>" class="btn btn-sm btn-outline-secondary" title="بل دیکھیں / ترمیم کریں">
                                            <i class="bi bi-receipt"></i>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Customer Balance Adjustment -->
<div class="modal fade" id="custAdjustModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-warning text-dark py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-plus-slash-minus me-2"></i> گاہک کھاتہ بیلنس ایڈجسٹمنٹ</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="customer_ledger.php?id=<?php echo $customer_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="customer_adjustment">
                <div class="modal-body p-4">
                    <div class="alert alert-light border small py-2 mb-3">
                        گاہک: <strong><?php echo htmlspecialchars($customer['name']); ?></strong><br>
                        موجودہ بقایا: <strong class="text-danger"><?php echo format_currency($customer['current_balance']); ?></strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">ایڈجسٹمنٹ کی قسم (Type) *</label>
                        <select name="adjust_dir" class="form-select" required>
                            <option value="debit">(+) ادھار / بقایا میں اضافہ (Increase Receivable)</option>
                            <option value="credit">(-) ادھار / بقایا میں کمی / رعایت (Decrease Receivable)</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small">رقم (Amount) *</label>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control fw-bold" placeholder="0.00" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">حوالہ #</label>
                            <input type="text" name="ref_no" class="form-control" value="CADJ-<?php echo date('Ymd-His'); ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">وجہ / تفصیل *</label>
                        <input type="text" name="notes" class="form-control" placeholder="مثلاً: پرانے حساب کی درستگی، رعایت..." required>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-warning fw-bold px-4">محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Customer Payment -->
<div class="modal fade" id="custPaymentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-success text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-cash-coin me-2"></i> گاہک سے وصولی درج کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="customer_ledger.php?id=<?php echo $customer_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="customer_payment">
                <div class="modal-body p-4">
                    <div class="alert alert-light border small py-2 mb-3">
                        گاہک: <strong><?php echo htmlspecialchars($customer['name']); ?></strong><br>
                        کل واجب الادا: <span class="fw-bold text-danger"><?php echo format_currency($customer['current_balance']); ?></span>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">وصول کردہ رقم (Amount Received) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" name="amount" class="form-control fw-bold text-success" placeholder="0.00" required autofocus>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ میں جمع کیا گیا؟ *</label>
                        <?php $default_acc_id = get_default_account_id($accounts); ?>
                        <select name="account_id" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>" <?php echo (int)$acc['id'] === $default_acc_id ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($acc['account_name']); ?> (موجودہ: <?php echo format_currency($acc['current_balance']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small">تاریخ وصولی</label>
                            <input type="date" name="pay_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">رسید نمبر (Ref #)</label>
                            <input type="text" name="ref_no" class="form-control" placeholder="RCV-...">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">تفصیل / ریمارکس</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="ادائیگی کی تفصیل..."></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-success fw-bold px-4">وصولی محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

</div><!-- #report-print-area -->

<!-- Modal Edit Customer Payment -->
<div class="modal fade" id="editCustPaymentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2"></i> وصولی میں ترمیم کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="customer_ledger.php?id=<?php echo $customer_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="edit_customer_payment">
                <input type="hidden" name="ledger_id" id="editCustPayId">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">وصول کردہ رقم (Amount Received) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" min="0.01" name="amount" id="editCustPayAmt" class="form-control fw-bold text-success" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ میں جمع کیا گیا؟ *</label>
                        <select name="account_id" id="editCustPayAcc" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>">
                                    <?php echo htmlspecialchars($acc['account_name']); ?> (موجودہ: <?php echo format_currency($acc['current_balance']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">رسید نمبر (Ref #)</label>
                        <input type="text" name="ref_no" id="editCustPayRef" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">تفصیل / ریمارکس</label>
                        <textarea name="notes" id="editCustPayNotes" class="form-control" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4">اپ ڈیٹ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openEditCustPayment(l) {
    document.getElementById('editCustPayId').value = l.id;
    document.getElementById('editCustPayAmt').value = l.credit;
    const accEl = document.getElementById('editCustPayAcc');
    if (typeof syncSearchableSelect === 'function') syncSearchableSelect(accEl, l.account_id || 1);
    else accEl.value = l.account_id || 1;
    document.getElementById('editCustPayRef').value = l.reference_no || '';
    document.getElementById('editCustPayNotes').value = l.notes || '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editCustPaymentModal')).show();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

