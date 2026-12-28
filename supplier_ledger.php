<?php
// supplier_ledger.php - Supplier Khata Ledger & Payment Processing
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$supplier_id = (int)($_GET['id'] ?? 0);
$supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");

if (!$supplier) {
    die("Supplier not found! سپلائر نہیں ملا۔");
}

$msg = '';
$err = '';

// Handle Payment to Supplier
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'supplier_payment') {
    verify_csrf();

    $amount = (float)($_POST['amount'] ?? 0);
    $account_id = (int)($_POST['account_id'] ?? get_default_account_id());
    $pay_date = $_POST['pay_date'] ?? date('Y-m-d');
    $notes = trim($_POST['notes'] ?? '');
    $ref_no = trim($_POST['ref_no'] ?? ('SPAY-' . date('Ymd-His')));

    if ($amount <= 0) {
        $err = "Please enter a valid amount! درست رقم درج کریں۔";
    } else {
        $conn->begin_transaction();
        try {
            $user_id = (int)$_SESSION['user_id'];
            $new_balance = (float)$supplier['current_balance'] - $amount;

            // 1. Update supplier balance
            $conn->query("UPDATE suppliers SET current_balance = $new_balance WHERE id = $supplier_id");

            // 2. Insert into supplier_ledger (Debit)
            $n_esc = db_escape($notes);
            $r_esc = db_escape($ref_no);
            $conn->query("INSERT INTO supplier_ledger (supplier_id, transaction_type, reference_no, debit, credit, balance_after, account_id, notes, created_by) 
                          VALUES ($supplier_id, 'payment', '$r_esc', $amount, 0.00, $new_balance, $account_id, '$n_esc', $user_id)");

            // 3. Deduct from payment account (Cash/Bank)
            $conn->query("UPDATE accounts SET current_balance = current_balance - $amount WHERE id = $account_id");

            // 4. If current shift is open and cash payment, update shift cash expenses/payments
            $shift = get_active_shift();
            if ($shift && $account_id == 1) { // 1 = Cash
                $conn->query("UPDATE shifts SET cash_supplier_payments = cash_supplier_payments + $amount WHERE id = " . $shift['id']);
            }

            log_audit("Supplier Payment", "suppliers", $supplier_id, "Paid: $amount, New Balance: $new_balance");

            $conn->commit();
            $msg = "Payment recorded successfully! سپلائر کو ادائیگی کامیابی سے درج ہو گئی۔";

            // Refresh supplier
            $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Edit Supplier Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_supplier_payment') {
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
            $old = db_fetch_one("SELECT * FROM supplier_ledger WHERE id = $ledger_id AND supplier_id = $supplier_id FOR UPDATE");
            if (!$old || $old['transaction_type'] !== 'payment') {
                throw new Exception("Only payment entries can be edited here! صرف ادائیگی کی انٹری میں ترمیم ممکن ہے۔");
            }
            $old_amount = (float)$old['debit'];
            $old_acc = (int)$old['account_id'];
            $ref_id = (int)$old['reference_id'];

            // Reverse old account & open shift cash supplier payments
            if ($old_acc > 0 && $old_amount > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance + $old_amount WHERE id = $old_acc");
                if ($old_acc === 1) {
                    $conn->query("UPDATE shifts SET cash_supplier_payments = GREATEST(0, cash_supplier_payments - $old_amount) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old['created_at']) . "')");
                }
            }

            // Apply new account & open shift cash supplier payments
            if ($new_account_id > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance - $new_amount WHERE id = $new_account_id");
                if ($new_account_id === 1) {
                    $conn->query("UPDATE shifts SET cash_supplier_payments = cash_supplier_payments + $new_amount WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old['created_at']) . "')");
                }
            }

            $n_esc = db_escape($new_notes);
            $r_esc = db_escape($new_ref);
            $conn->query("UPDATE supplier_ledger SET debit = $new_amount, account_id = $new_account_id, reference_no = '$r_esc', notes = '$n_esc' WHERE id = $ledger_id");

            // Sync linked purchase invoice if this payment was recorded with a purchase
            if ($ref_id > 0) {
                $pur = db_fetch_one("SELECT grand_total, paid_amount FROM purchases WHERE id = $ref_id FOR UPDATE");
                if ($pur) {
                    $new_pur_paid = max(0, (float)$pur['paid_amount'] - $old_amount + $new_amount);
                    $new_pur_bal = max(0, (float)$pur['grand_total'] - $new_pur_paid);
                    $new_ptype = $new_pur_paid >= (float)$pur['grand_total'] ? 'cash' : ($new_pur_paid > 0 ? 'partial' : 'credit');
                    $conn->query("UPDATE purchases SET paid_amount = $new_pur_paid, balance_amount = $new_pur_bal, payment_account_id = $new_account_id, payment_type = '$new_ptype' WHERE id = $ref_id");
                }
            }

            $final_bal = recalculate_supplier_ledger($supplier_id);
            log_audit("Edit Supplier Payment", "supplier_ledger", $ledger_id, "Supplier: $supplier_id, Old: $old_amount -> New: $new_amount, Bal: $final_bal");

            $conn->commit();
            $msg = "Payment updated and supplier balance recalculated! ادائیگی اپ ڈیٹ ہو گئی۔";
            $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Delete Supplier Payment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_supplier_payment') {
    verify_csrf();
    $ledger_id = (int)($_POST['ledger_id'] ?? 0);

    if ($ledger_id > 0) {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM supplier_ledger WHERE id = $ledger_id AND supplier_id = $supplier_id FOR UPDATE");
            if (!$old || $old['transaction_type'] !== 'payment') {
                throw new Exception("Only payment entries can be deleted here! صرف ادائیگی کی انٹری حذف کی جا سکتی ہے۔");
            }
            $old_amount = (float)$old['debit'];
            $old_acc = (int)$old['account_id'];
            $ref_id = (int)$old['reference_id'];

            if ($old_acc > 0 && $old_amount > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance + $old_amount WHERE id = $old_acc");
                if ($old_acc === 1) {
                    $conn->query("UPDATE shifts SET cash_supplier_payments = GREATEST(0, cash_supplier_payments - $old_amount) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old['created_at']) . "')");
                }
            }

            if ($ref_id > 0) {
                $pur = db_fetch_one("SELECT grand_total, paid_amount FROM purchases WHERE id = $ref_id FOR UPDATE");
                if ($pur) {
                    $new_pur_paid = max(0, (float)$pur['paid_amount'] - $old_amount);
                    $new_pur_bal = max(0, (float)$pur['grand_total'] - $new_pur_paid);
                    $new_ptype = $new_pur_paid >= (float)$pur['grand_total'] ? 'cash' : ($new_pur_paid > 0 ? 'partial' : 'credit');
                    $conn->query("UPDATE purchases SET paid_amount = $new_pur_paid, balance_amount = $new_pur_bal, payment_type = '$new_ptype' WHERE id = $ref_id");
                }
            }

            $conn->query("DELETE FROM supplier_ledger WHERE id = $ledger_id");
            $final_bal = recalculate_supplier_ledger($supplier_id);

            log_audit("Delete Supplier Payment", "supplier_ledger", $ledger_id, "Supplier: $supplier_id, Reversed: $old_amount, New Bal: $final_bal");
            $conn->commit();
            $msg = "Payment deleted and supplier balance restored! ادائیگی حذف ہو گئی اور کھاتہ اپ ڈیٹ کر دیا گیا۔";
            $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Supplier Advance / Scheme Bonus Profit (Settles supplier balance without paying cash; adds direct profit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'supplier_bonus_profit') {
    verify_csrf();
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $bonus_date = $_POST['bonus_date'] ?? date('Y-m-d');
    $notes = trim($_POST['notes'] ?? 'ایڈوانس / اسکیم منافع (Advance Settlement Bonus)');
    $ref_no = trim($_POST['ref_no'] ?? ('BON-' . date('Ymd-His')));

    if ($amount <= 0) {
        $err = "برائے مہربانی درست منافع کی رقم درج کریں!";
    } else {
        $conn->begin_transaction();
        try {
            $user_id = (int)($_SESSION['user_id'] ?? 0);
            $n_esc = db_escape($notes);
            $r_esc = db_escape($ref_no);
            $d_esc = db_escape($bonus_date);

            $conn->query("INSERT INTO supplier_ledger (supplier_id, transaction_type, reference_no, debit, credit, balance_after, account_id, notes, created_by)
                          VALUES ($supplier_id, 'adjustment', '$r_esc', $amount, 0.00, 0.00, 0, '$n_esc', $user_id)");
            $ledger_id = (int)$conn->insert_id;

            $conn->query("INSERT INTO supplier_bonus_profits (supplier_id, ledger_id, amount, bonus_date, reference_no, notes, created_by)
                          VALUES ($supplier_id, $ledger_id, $amount, '$d_esc', '$r_esc', '$n_esc', $user_id)");

            $final_bal = recalculate_supplier_ledger($supplier_id);
            log_audit("Supplier Bonus Profit", "supplier_bonus_profits", $conn->insert_id, "Supplier: $supplier_id, Bonus Profit: $amount, New Bal: $final_bal");

            $conn->commit();
            $msg = "سپلائر ایڈوانس / اسکیم منافع (" . format_currency($amount) . ") کامیابی سے درج ہو گیا اور کھاتہ بیلنس اپ ڈیٹ کر دیا گیا!";
            $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle Delete Supplier Bonus Profit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_supplier_bonus') {
    verify_csrf();
    $ledger_id = (int)($_POST['ledger_id'] ?? 0);
    if ($ledger_id > 0) {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM supplier_ledger WHERE id = $ledger_id AND supplier_id = $supplier_id AND transaction_type = 'adjustment' FOR UPDATE");
            if (!$old) {
                throw new Exception("Adjustment entry not found!");
            }
            $conn->query("DELETE FROM supplier_bonus_profits WHERE ledger_id = $ledger_id AND supplier_id = $supplier_id");
            $conn->query("DELETE FROM supplier_ledger WHERE id = $ledger_id");
            $final_bal = recalculate_supplier_ledger($supplier_id);

            log_audit("Delete Supplier Bonus Profit", "supplier_ledger", $ledger_id, "Supplier: $supplier_id, New Bal: $final_bal");
            $conn->commit();
            $msg = "منافع ایڈجسٹمنٹ حذف کر کے سپلائر کھاتہ بحال کر دیا گیا!";
            $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");
        } catch (Exception $e) {
            $conn->rollback();
            $err = "Error: " . $e->getMessage();
        }
    }
}

// Handle General Supplier Balance Adjustment (+ Credit / - Debit without touching Cash/Bank)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'supplier_adjustment') {
    verify_csrf();
    $adj_dir = ($_POST['adjust_dir'] ?? 'debit') === 'credit' ? 'credit' : 'debit';
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $notes = trim($_POST['notes'] ?? 'Manual supplier balance adjustment');
    $ref_no = trim($_POST['ref_no'] ?? ('SADJ-' . date('Ymd-His')));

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

            $conn->query("INSERT INTO supplier_ledger (supplier_id, transaction_type, reference_no, debit, credit, balance_after, account_id, notes, created_by)
                          VALUES ($supplier_id, 'adjustment', '$r_esc', $debit, $credit, 0.00, 0, '$n_esc', $user_id)");
            $final_bal = recalculate_supplier_ledger($supplier_id);
            log_audit("Supplier Balance Adjustment", "supplier_ledger", $conn->insert_id, "Supplier: $supplier_id, Type: $adj_dir, Amount: $amount, New Bal: $final_bal");

            $conn->commit();
            $msg = "سپلائر کھاتہ ایڈجسٹمنٹ (" . ($adj_dir === 'credit' ? '+' : '-') . format_currency($amount) . ") محفوظ ہو گئی!";
            $supplier = db_fetch_one("SELECT * FROM suppliers WHERE id = $supplier_id");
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

$ledger_where = "WHERE sl.supplier_id = $supplier_id";
if ($q_search !== '') {
    $q_esc = db_escape($q_search);
    $ledger_where .= " AND (sl.reference_no LIKE '%$q_esc%' OR sl.notes LIKE '%$q_esc%' OR a.account_name LIKE '%$q_esc%')";
}
if ($from_date !== '') {
    $f_esc = db_escape($from_date);
    $ledger_where .= " AND DATE(sl.created_at) >= '$f_esc'";
}
if ($to_date !== '') {
    $t_esc = db_escape($to_date);
    $ledger_where .= " AND DATE(sl.created_at) <= '$t_esc'";
}
if ($tx_type !== '') {
    $ty_esc = db_escape($tx_type);
    $ledger_where .= " AND sl.transaction_type = '$ty_esc'";
}

// Fetch ledger entries
$ledger = db_fetch_all("SELECT sl.*, a.account_name, u.full_name AS user_name 
                        FROM supplier_ledger sl 
                        LEFT JOIN accounts a ON sl.account_id = a.id 
                        LEFT JOIN users u ON sl.created_by = u.id 
                        $ledger_where 
                        ORDER BY sl.id ASC");

$all_suppliers = db_fetch_all("SELECT id, name, company_name, phone, current_balance FROM suppliers WHERE status = 'active' ORDER BY name ASC");
$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="report-print-area">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-journal-text text-success me-2"></i> 
            سپلائر کھاتہ لیجر (Supplier Ledger): <?php echo htmlspecialchars($supplier['name']); ?>
        </h4>
        <div class="text-muted small">
            کمپنی: <strong><?php echo htmlspecialchars($supplier['company_name'] ?: 'عام'); ?></strong> | 
            فون: <?php echo htmlspecialchars($supplier['phone'] ?: '-'); ?> | 
            پتہ: <?php echo htmlspecialchars($supplier['address'] ?: '-'); ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <button class="btn btn-success fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#paymentModal">
            <i class="bi bi-cash-stack me-1"></i> سپلائر کو ادائیگی کریں (Make Payment)
        </button>
        <button class="btn btn-primary fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#bonusProfitModal">
            <i class="bi bi-graph-up-arrow me-1"></i> اسکیم / ایڈوانس منافع (Bonus Profit)
        </button>
        <button class="btn btn-warning fw-bold text-dark shadow-sm" data-bs-toggle="modal" data-bs-target="#suppAdjustModal">
            <i class="bi bi-plus-slash-minus me-1"></i> بیلنس ایڈجسٹمنٹ (Adjustment)
        </button>
        <button onclick="printSection('report-print-area','سپلائر کھاتہ اسٹیٹمنٹ')" class="btn btn-outline-secondary">
            <i class="bi bi-printer me-1"></i> اسٹیٹمنٹ پرنٹ
        </button>
        <a href="suppliers.php" class="btn btn-outline-secondary">واپس</a>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Current Balance Card -->
<div class="card border-0 shadow-sm rounded-3 mb-3 bg-light">
    <div class="card-body p-3 d-flex justify-content-between align-items-center">
        <div>
            <div class="small text-muted">موجودہ واجب الادا رقم (Current Payable Balance):</div>
            <h2 class="fw-bold text-danger mb-0"><?php echo format_currency($supplier['current_balance']); ?></h2>
        </div>
        <div class="text-end">
            <span class="badge bg-secondary p-2">ابتدائی بیلنس: <?php echo format_currency($supplier['opening_balance']); ?></span>
        </div>
    </div>
</div>

<!-- Search & Supplier Switcher Bar -->
<div class="card border-0 shadow-sm rounded-3 mb-3 d-print-none">
    <div class="card-body p-2 p-md-3">
        <form method="GET" action="supplier_ledger.php" class="row g-2 align-items-end">
            <div class="col-12 col-md-3">
                <label class="form-label small fw-bold mb-1">سپلائر تبدیل کریں (Switch Supplier)</label>
                <select name="id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($all_suppliers as $s_opt): ?>
                        <option value="<?php echo $s_opt['id']; ?>" <?php echo $s_opt['id'] == $supplier_id ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($s_opt['name']); ?> <?php echo $s_opt['company_name'] ? '(' . htmlspecialchars($s_opt['company_name']) . ')' : ''; ?>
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
                    <option value="purchase" <?php echo $tx_type === 'purchase' ? 'selected' : ''; ?>>خریداری</option>
                    <option value="payment" <?php echo $tx_type === 'payment' ? 'selected' : ''; ?>>ادائیگی کیش</option>
                    <option value="purchase_return" <?php echo $tx_type === 'purchase_return' ? 'selected' : ''; ?>>مال واپسی</option>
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
                    <a href="supplier_ledger.php?id=<?php echo $supplier_id; ?>" class="btn btn-sm btn-outline-secondary" title="ری سیٹ"><i class="bi bi-x-lg"></i></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- Ledger Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-list-columns-reverse me-2"></i> مکمل لین دین کی تفصیل (Transaction History)</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 130px;">تاریخ</th>
                        <th>تفصیل / حوالہ نمبر</th>
                        <th>اکاؤنٹ / ذریعہ</th>
                        <th class="text-end text-success fw-bold">ادا شدہ (Debit)</th>
                        <th class="text-end text-danger fw-bold">خریداری بل (Credit)</th>
                        <th class="text-end fw-bold">بقایا رقم (Balance)</th>
                        <th>صارف</th>
                        <th class="text-center" style="width: 100px;">کارروائی</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($ledger)): ?>
                        <tr><td colspan="8" class="text-center py-5 text-muted">ابھی تک کوئی لین دین درج نہیں ہے</td></tr>
                    <?php else: ?>
                        <?php foreach ($ledger as $l): ?>
                            <tr>
                                <td class="small text-muted"><?php echo format_date($l['created_at']); ?></td>
                                <td>
                                    <div class="fw-bold">
                                        <?php 
                                            if ($l['transaction_type'] === 'purchase') echo '<span class="badge bg-primary-subtle text-primary me-1">خریداری</span>';
                                            elseif ($l['transaction_type'] === 'payment') echo '<span class="badge bg-success-subtle text-success me-1">ادائیگی کیش</span>';
                                            elseif ($l['transaction_type'] === 'purchase_return') echo '<span class="badge bg-warning-subtle text-warning-emphasis me-1">مال واپسی</span>';
                                            elseif ($l['transaction_type'] === 'adjustment') echo '<span class="badge bg-info text-dark me-1">اسکیم / ایڈوانس منافع</span>';
                                            else echo '<span class="badge bg-secondary-subtle text-secondary me-1">ابتدائی</span>';
                                        ?>
                                        <code><?php echo htmlspecialchars($l['reference_no']); ?></code>
                                    </div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($l['notes'] ?: '-'); ?></div>
                                </td>
                                <td class="small"><?php echo htmlspecialchars($l['account_name'] ?: '-'); ?></td>
                                <td class="text-end fw-bold text-success">
                                    <?php echo $l['debit'] > 0 ? format_currency($l['debit']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold text-danger">
                                    <?php echo $l['credit'] > 0 ? format_currency($l['credit']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold fs-6">
                                    <?php echo format_currency($l['balance_after']); ?>
                                </td>
                                <td class="small text-muted"><?php echo htmlspecialchars($l['user_name'] ?? 'Admin'); ?></td>
                                <td class="text-center">
                                    <?php if ($l['transaction_type'] === 'payment'): ?>
                                        <div class="btn-group btn-group-sm">
                                            <button type="button" class="btn btn-outline-primary" title="ترمیم (Edit)" onclick='openEditSuppPayment(<?php echo json_encode($l, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                                <i class="bi bi-pencil-square"></i>
                                            </button>
                                            <form method="POST" action="supplier_ledger.php?id=<?php echo $supplier_id; ?>" class="d-inline" onsubmit="return confirm('کیا آپ واقعی یہ ادائیگی حذف کرنا چاہتے ہیں؟ سپلائر کا کھاتہ اور اکاؤنٹ بیلنس اپ ڈیٹ ہو جائے گا۔');">
                                                <?php echo csrf_field(); ?>
                                                <input type="hidden" name="action" value="delete_supplier_payment">
                                                <input type="hidden" name="ledger_id" value="<?php echo $l['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger" title="حذف کریں (Delete)">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    <?php elseif ($l['transaction_type'] === 'adjustment'): ?>
                                        <form method="POST" action="supplier_ledger.php?id=<?php echo $supplier_id; ?>" class="d-inline" onsubmit="return confirm('کیا آپ واقعی یہ اسکیم منافع انٹری حذف کرنا چاہتے ہیں؟');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_supplier_bonus">
                                            <input type="hidden" name="ledger_id" value="<?php echo $l['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف کریں (Delete)">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    <?php elseif ($l['transaction_type'] === 'purchase' && $l['reference_id'] > 0): ?>
                                        <a href="purchase_create.php?edit_id=<?php echo (int)$l['reference_id']; ?>" class="btn btn-sm btn-outline-secondary" title="خریداری بل میں ترمیم کریں">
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

<!-- Supplier Balance Adjustment Modal -->
<div class="modal fade" id="suppAdjustModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-warning text-dark py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-plus-slash-minus me-2"></i> سپلائر کھاتہ بیلنس ایڈجسٹمنٹ</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="supplier_ledger.php?id=<?php echo $supplier_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="supplier_adjustment">
                <div class="modal-body p-4">
                    <div class="alert alert-light border small py-2 mb-3">
                        سپلائر: <strong><?php echo htmlspecialchars($supplier['name']); ?></strong><br>
                        موجودہ واجب الادا بقایا: <strong class="text-danger"><?php echo format_currency($supplier['current_balance']); ?></strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">ایڈجسٹمنٹ کی قسم (Type) *</label>
                        <select name="adjust_dir" class="form-select" required>
                            <option value="debit">(-) واجب الادا رقم میں کمی (Decrease Payable)</option>
                            <option value="credit">(+) واجب الادا رقم میں اضافہ (Increase Payable)</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small">رقم (Amount) *</label>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control fw-bold" placeholder="0.00" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">حوالہ #</label>
                            <input type="text" name="ref_no" class="form-control" value="SADJ-<?php echo date('Ymd-His'); ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">وجہ / تفصیل *</label>
                        <input type="text" name="notes" class="form-control" placeholder="مثلاً: ریٹ فرق، پرانا حساب درستگی..." required>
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

<!-- Bonus Profit / Advance Settlement Modal -->
<div class="modal fade" id="bonusProfitModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-graph-up-arrow me-2"></i> اسکیم / ایڈوانس منافع درج کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="supplier_ledger.php?id=<?php echo $supplier_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="supplier_bonus_profit">
                <div class="modal-body p-4">
                    <div class="alert alert-info small py-2 mb-3">
                        <i class="bi bi-info-circle me-1"></i>
                        اگر ایڈوانس ادائیگی (مثلاً 29 لاکھ) پر اضافی مال (مثلاً 30 لاکھ) آیا ہو، تو فرق (<strong>1 لاکھ</strong>) یہاں درج کریں۔ اس سے کیش/بینک اکاؤنٹ متاثر ہوئے بغیر سپلائر کا کھاتہ برابر ہو جائے گا اور یہ رقم براہِ راست آپ کے <strong>منافع (Profit)</strong> میں شامل ہو جائے گی۔
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">اضافی منافع کی رقم (Bonus Profit Amount) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control fw-bold text-primary" value="<?php echo $supplier['current_balance'] > 0 ? htmlspecialchars($supplier['current_balance']) : ''; ?>" placeholder="0.00" required>
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small">تاریخ</label>
                            <input type="date" name="bonus_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">حوالہ #</label>
                            <input type="text" name="ref_no" class="form-control" value="BON-<?php echo date('Ymd-His'); ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">تفصیل / نوٹ</label>
                        <input type="text" name="notes" class="form-control" placeholder="مثلاً: ایڈوانس ادائیگی پر اضافی مال کا منافع...">
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4">منافع محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Make Payment Modal -->
<div class="modal fade" id="paymentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-success text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-cash-stack me-2"></i> سپلائر کو ادائیگی درج کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="supplier_ledger.php?id=<?php echo $supplier_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="supplier_payment">
                <div class="modal-body p-4">
                    <div class="alert alert-light border small py-2 mb-3">
                        سپلائر: <strong><?php echo htmlspecialchars($supplier['name']); ?></strong><br>
                        کل واجب الادا: <span class="fw-bold text-danger"><?php echo format_currency($supplier['current_balance']); ?></span>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">ادا کردہ رقم (Amount Paid) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" name="amount" class="form-control fw-bold text-success" placeholder="0.00" required autofocus>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ سے ادائیگی کی گئی؟ *</label>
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
                            <label class="form-label fw-bold small">تاریخ ادائیگی</label>
                            <input type="date" name="pay_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">چیک / رسید نمبر (Ref #)</label>
                            <input type="text" name="ref_no" class="form-control" placeholder="Check/Receipt #">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">تفصیل / ریمارکس</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="مثلاً: کیش ادائیگی بذریعہ ڈرائیور..."></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-success fw-bold px-4">محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

</div><!-- #report-print-area -->

<!-- Modal Edit Supplier Payment -->
<div class="modal fade" id="editSuppPaymentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2"></i> سپلائر ادائیگی میں ترمیم کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="supplier_ledger.php?id=<?php echo $supplier_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="edit_supplier_payment">
                <input type="hidden" name="ledger_id" id="editSuppPayId">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">ادا کردہ رقم (Amount Paid) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" min="0.01" name="amount" id="editSuppPayAmt" class="form-control fw-bold text-success" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ سے ادائیگی کی گئی؟ *</label>
                        <select name="account_id" id="editSuppPayAcc" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>">
                                    <?php echo htmlspecialchars($acc['account_name']); ?> (موجودہ: <?php echo format_currency($acc['current_balance']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">چیک / رسید نمبر (Ref #)</label>
                        <input type="text" name="ref_no" id="editSuppPayRef" class="form-control">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">تفصیل / ریمارکس</label>
                        <textarea name="notes" id="editSuppPayNotes" class="form-control" rows="2"></textarea>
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
function openEditSuppPayment(l) {
    document.getElementById('editSuppPayId').value = l.id;
    document.getElementById('editSuppPayAmt').value = l.debit;
    const accEl = document.getElementById('editSuppPayAcc');
    if (typeof syncSearchableSelect === 'function') syncSearchableSelect(accEl, l.account_id || 1);
    else accEl.value = l.account_id || 1;
    document.getElementById('editSuppPayRef').value = l.reference_no || '';
    document.getElementById('editSuppPayNotes').value = l.notes || '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editSuppPaymentModal')).show();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

