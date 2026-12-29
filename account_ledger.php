<?php
// account_ledger.php - Detailed Account In/Out Ledger & Balance Reconciliation
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg = '';
$err = '';

$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC, id ASC");
$account_id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($accounts[0]['id']) ? (int)$accounts[0]['id'] : 0);

// Handle Payment / Balance Adjustment Entry (Cash In + / Cash Out -)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_adjustment') {
    verify_csrf();
    $adj_acc_id = (int)($_POST['account_id'] ?? 0);
    $adj_type = ($_POST['adjust_type'] ?? 'in') === 'out' ? 'out' : 'in';
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $adjust_date = $_POST['adjust_date'] ?? date('Y-m-d');
    $reason = trim($_POST['reason'] ?? 'Manual payment adjustment');

    $acc_row = db_fetch_one("SELECT * FROM accounts WHERE id = $adj_acc_id");
    if (!$acc_row) {
        $err = "Account not found! اکاؤنٹ موجود نہیں ہے۔";
    } elseif ($amount <= 0) {
        $err = "برائے مہربانی درست رقم درج کریں!";
    } else {
        $conn->begin_transaction();
        try {
            $user_id = (int)($_SESSION['user_id'] ?? 0);
            $ref_no = 'ADJ-' . date('Ymd-His');
            $r_esc = db_escape($reason);
            $d_esc = db_escape($adjust_date);

            $delta = $adj_type === 'in' ? $amount : -$amount;
            $conn->query("UPDATE accounts SET current_balance = current_balance + ($delta) WHERE id = $adj_acc_id");
            $conn->query("INSERT INTO account_adjustments (account_id, adjust_type, amount, reference_no, reason, adjust_date, created_by)
                          VALUES ($adj_acc_id, '$adj_type', $amount, '$ref_no', '$r_esc', '$d_esc', $user_id)");

            log_audit("Account Adjustment ($adj_type)", "account_adjustments", $conn->insert_id, "Account: {$acc_row['account_name']} | Type: $adj_type | Amount: $amount | Reason: $reason");
            $conn->commit();
            $msg = "پیمنٹ ایڈجسٹمنٹ انٹری (" . ($adj_type === 'in' ? '+' : '-') . format_currency($amount) . ") کامیابی سے محفوظ ہو گئی!";
            $account_id = $adj_acc_id;
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
        }
    }
}

// Handle Delete / Reverse Adjustment Entry
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_adjustment') {
    verify_csrf();
    $adj_id = (int)($_POST['adjustment_id'] ?? 0);
    if ($adj_id > 0) {
        $conn->begin_transaction();
        try {
            $adj = db_fetch_one("SELECT * FROM account_adjustments WHERE id = $adj_id FOR UPDATE");
            if (!$adj) {
                throw new Exception("Adjustment entry not found!");
            }
            $acc_id_rev = (int)$adj['account_id'];
            $amt_rev = (float)$adj['amount'];
            $rev_delta = $adj['adjust_type'] === 'in' ? -$amt_rev : $amt_rev;

            $conn->query("UPDATE accounts SET current_balance = current_balance + ($rev_delta) WHERE id = $acc_id_rev");
            $conn->query("DELETE FROM account_adjustments WHERE id = $adj_id");
            log_audit("Delete Account Adjustment", "account_adjustments", $adj_id, "Reversed: {$adj['adjust_type']} $amt_rev");
            $conn->commit();
            $msg = "ایڈجسٹمنٹ انٹری حذف کر کے اکاؤنٹ بیلنس بحال کر دیا گیا!";
            $account_id = $acc_id_rev;
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
        }
    }
}

// Handle Direct Balance Adjustment / Reconciliation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'adjust_balance') {
    verify_csrf();
    $adj_acc_id = (int)($_POST['account_id'] ?? 0);
    $new_balance = round((float)($_POST['new_balance'] ?? 0), 2);
    $reason = trim($_POST['reason'] ?? 'Manual balance reconciliation');

    $acc_row = db_fetch_one("SELECT * FROM accounts WHERE id = $adj_acc_id");
    if (!$acc_row) {
        $err = "Account not found! اکاؤنٹ موجود نہیں ہے۔";
    } else {
        $old_balance = (float)$acc_row['current_balance'];
        $diff = round($new_balance - $old_balance, 2);
        $conn->query("UPDATE accounts SET current_balance = $new_balance WHERE id = $adj_acc_id");
        if (abs($diff) >= 0.01) {
            $user_id = (int)($_SESSION['user_id'] ?? 0);
            $adj_type = $diff > 0 ? 'in' : 'out';
            $abs_diff = abs($diff);
            $ref_no = 'REC-' . date('Ymd-His');
            $r_esc = db_escape($reason);
            $today_d = date('Y-m-d');
            $conn->query("INSERT INTO account_adjustments (account_id, adjust_type, amount, reference_no, reason, adjust_date, created_by)
                          VALUES ($adj_acc_id, '$adj_type', $abs_diff, '$ref_no', '$r_esc', '$today_d', $user_id)");
        }
        log_audit(
            "Adjust Account Balance",
            "accounts",
            $adj_acc_id,
            "Account: {$acc_row['account_name']} | Old: $old_balance -> New: $new_balance (Diff: $diff) | Reason: $reason"
        );
        $msg = "Account balance updated from " . format_currency($old_balance) . " to " . format_currency($new_balance) . "! اکاؤنٹ بیلنس اپ ڈیٹ ہو گیا۔";
        $account_id = $adj_acc_id;
    }
}

$account = $account_id > 0 ? db_fetch_one("SELECT * FROM accounts WHERE id = $account_id") : null;
if (!$account && !empty($accounts)) {
    $account = $accounts[0];
    $account_id = (int)$account['id'];
}

$from_date = trim($_GET['from_date'] ?? '');
$to_date   = trim($_GET['to_date'] ?? '');
$flow      = trim($_GET['flow'] ?? 'all'); // all, in, out

$entries = [];
$total_in = 0.0;
$total_out = 0.0;

if ($account_id > 0) {
    $date_cond = function ($col) use ($from_date, $to_date) {
        $parts = [];
        if ($from_date !== '') {
            $f = db_escape($from_date);
            $parts[] = "DATE($col) >= '$f'";
        }
        if ($to_date !== '') {
            $t = db_escape($to_date);
            $parts[] = "DATE($col) <= '$t'";
        }
        return empty($parts) ? '1=1' : implode(' AND ', $parts);
    };

    // 1. Direct Sales (single-payment sales without split rows)
    $sql_sales = "SELECT s.id AS ref_id, s.invoice_no AS ref_no, s.created_at AS tx_date,
                         GREATEST(0, s.paid_amount - s.change_amount) AS amount,
                         s.customer_name, s.payment_method, s.shift_id
                  FROM sales s
                  WHERE s.status NOT IN ('cancelled', 'held')
                    AND s.payment_account_id = $account_id
                    AND (s.paid_amount - s.change_amount) > 0
                    AND NOT EXISTS (SELECT 1 FROM sale_payments sp WHERE sp.sale_id = s.id)
                    AND " . $date_cond('s.created_at');
    foreach (db_fetch_all($sql_sales) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'in',
            'type'    => 'فروخت (Sale)',
            'badge'   => 'bg-success',
            'ref_no'  => $r['ref_no'],
            'details' => 'گاہک: ' . $r['customer_name'] . ' (' . $r['payment_method'] . ')' . ($r['shift_id'] > 0 ? ' — شفٹ #' . $r['shift_id'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'sale_edit.php?id=' . (int)$r['ref_id'],
            'edit_label' => 'بل دیکھیں / ایڈٹ'
        ];
    }

    // 2. Split Sale Payments
    $sql_sp = "SELECT sp.sale_id AS ref_id, s.invoice_no AS ref_no, sp.created_at AS tx_date,
                      sp.amount, s.customer_name, sp.payment_method, s.shift_id
               FROM sale_payments sp
               JOIN sales s ON sp.sale_id = s.id
               WHERE s.status NOT IN ('cancelled', 'held')
                 AND sp.account_id = $account_id
                 AND sp.amount > 0
                 AND " . $date_cond('sp.created_at');
    foreach (db_fetch_all($sql_sp) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'in',
            'type'    => 'فروخت (Split)',
            'badge'   => 'bg-success',
            'ref_no'  => $r['ref_no'],
            'details' => 'گاہک: ' . $r['customer_name'] . ' (' . $r['payment_method'] . ')' . ($r['shift_id'] > 0 ? ' — شفٹ #' . $r['shift_id'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'sale_edit.php?id=' . (int)$r['ref_id'],
            'edit_label' => 'بل دیکھیں / ایڈٹ'
        ];
    }

    // 3. Customer Khata Recoveries
    $sql_cl = "SELECT cl.id, cl.customer_id, cl.reference_no AS ref_no, cl.created_at AS tx_date,
                      cl.credit AS amount, cl.notes, c.name AS customer_name
               FROM customer_ledger cl
               LEFT JOIN customers c ON cl.customer_id = c.id
               WHERE cl.transaction_type = 'payment'
                 AND cl.account_id = $account_id
                 AND cl.credit > 0
                 AND " . $date_cond('cl.created_at');
    foreach (db_fetch_all($sql_cl) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'in',
            'type'    => 'کھاتہ وصولی (Recovery)',
            'badge'   => 'bg-info text-dark',
            'ref_no'  => $r['ref_no'] ?: ('RCV-' . $r['id']),
            'details' => 'گاہک: ' . ($r['customer_name'] ?: 'N/A') . ($r['notes'] ? ' — ' . $r['notes'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'customer_ledger.php?id=' . (int)$r['customer_id'],
            'edit_label' => 'کھاتہ دیکھیں / ایڈٹ'
        ];
    }

    // 4. Sales Returns / Refunds
    $sql_ret = "SELECT sr.id, sr.sale_id, sr.return_no AS ref_no, sr.created_at AS tx_date,
                       sr.total_refund AS amount, sr.invoice_no, sr.reason
                FROM sales_returns sr
                WHERE sr.refund_type = 'cash'
                  AND sr.account_id = $account_id
                  AND sr.total_refund > 0
                  AND " . $date_cond('sr.created_at');
    foreach (db_fetch_all($sql_ret) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'out',
            'type'    => 'سیل واپسی (Refund)',
            'badge'   => 'bg-warning text-dark',
            'ref_no'  => $r['ref_no'],
            'details' => 'بل #' . $r['invoice_no'] . ($r['reason'] ? ' — ' . $r['reason'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'returns.php',
            'edit_label' => 'واپسی ریکارڈ'
        ];
    }

    // 5. Purchases Paid
    $sql_pur = "SELECT p.id, p.invoice_no AS ref_no, p.created_at AS tx_date,
                       p.paid_amount AS amount, s.name AS supplier_name, p.notes
                FROM purchases p
                LEFT JOIN suppliers s ON p.supplier_id = s.id
                WHERE p.payment_account_id = $account_id
                  AND p.paid_amount > 0
                  AND " . $date_cond('p.created_at');
    foreach (db_fetch_all($sql_pur) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'out',
            'type'    => 'خریداری ادائیگی (Purchase)',
            'badge'   => 'bg-danger',
            'ref_no'  => $r['ref_no'],
            'details' => 'سپلائر: ' . ($r['supplier_name'] ?: 'N/A') . ($r['notes'] ? ' — ' . $r['notes'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'purchases.php',
            'edit_label' => 'خریداری بلز'
        ];
    }

    // 6. Supplier Ledger Payments
    $sql_sl = "SELECT sl.id, sl.supplier_id, sl.reference_no AS ref_no, sl.created_at AS tx_date,
                      sl.debit AS amount, sl.notes, s.name AS supplier_name
               FROM supplier_ledger sl
               LEFT JOIN suppliers s ON sl.supplier_id = s.id
               WHERE sl.transaction_type = 'payment'
                 AND sl.account_id = $account_id
                 AND sl.debit > 0
                 AND " . $date_cond('sl.created_at');
    foreach (db_fetch_all($sql_sl) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'out',
            'type'    => 'سپلائر ادائیگی (Payment)',
            'badge'   => 'bg-danger',
            'ref_no'  => $r['ref_no'] ?: ('PAY-' . $r['id']),
            'details' => 'سپلائر: ' . ($r['supplier_name'] ?: 'N/A') . ($r['notes'] ? ' — ' . $r['notes'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'supplier_ledger.php?id=' . (int)$r['supplier_id'],
            'edit_label' => 'سپلائر کھاتہ / ایڈٹ'
        ];
    }

    // 7. Expenses
    $sql_exp = "SELECT e.id, e.reference_no AS ref_no, e.created_at AS tx_date,
                       e.amount, e.description, ec.name_ur AS cat_ur, ec.name_en AS cat_en
                FROM expenses e
                LEFT JOIN expense_categories ec ON e.category_id = ec.id
                WHERE e.account_id = $account_id
                  AND e.amount > 0
                  AND " . $date_cond('e.created_at');
    foreach (db_fetch_all($sql_exp) as $r) {
        $cat = $r['cat_ur'] ?: ($r['cat_en'] ?: 'خرچہ');
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'out',
            'type'    => 'دکان خرچہ (Expense)',
            'badge'   => 'bg-dark',
            'ref_no'  => $r['ref_no'] ?: ('EXP-' . $r['id']),
            'details' => $cat . ($r['description'] ? ' — ' . $r['description'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'expenses.php',
            'edit_label' => 'اخراجات / ایڈٹ'
        ];
    }

    // 8. Internal Account Transfers (IN & OUT)
    $sql_tr_in = "SELECT t.id, t.reference AS ref_no, t.created_at AS tx_date,
                         t.amount, t.note, fa.account_name AS other_acc
                  FROM account_transfers t
                  LEFT JOIN accounts fa ON t.from_account_id = fa.id
                  WHERE t.to_account_id = $account_id
                    AND " . $date_cond('t.created_at');
    foreach (db_fetch_all($sql_tr_in) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'in',
            'type'    => 'ٹرانسفر موصول (Transfer In)',
            'badge'   => 'bg-primary',
            'ref_no'  => $r['ref_no'] ?: ('TRF-' . $r['id']),
            'details' => 'از اکاؤنٹ: ' . ($r['other_acc'] ?: 'N/A') . ($r['note'] ? ' — ' . $r['note'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'accounts.php#transfers',
            'edit_label' => 'ٹرانسفر / ایڈٹ'
        ];
    }

    $sql_tr_out = "SELECT t.id, t.reference AS ref_no, t.created_at AS tx_date,
                          t.amount, t.note, ta.account_name AS other_acc
                   FROM account_transfers t
                   LEFT JOIN accounts ta ON t.to_account_id = ta.id
                   WHERE t.from_account_id = $account_id
                     AND " . $date_cond('t.created_at');
    foreach (db_fetch_all($sql_tr_out) as $r) {
        $entries[] = [
            'tx_date' => $r['tx_date'],
            'flow'    => 'out',
            'type'    => 'ٹرانسفر ارسال (Transfer Out)',
            'badge'   => 'bg-secondary',
            'ref_no'  => $r['ref_no'] ?: ('TRF-' . $r['id']),
            'details' => 'بنام اکاؤنٹ: ' . ($r['other_acc'] ?: 'N/A') . ($r['note'] ? ' — ' . $r['note'] : ''),
            'amount'  => (float)$r['amount'],
            'edit_url' => 'accounts.php#transfers',
            'edit_label' => 'ٹرانسفر / ایڈٹ'
        ];
    }

    // 9. Payment / Balance Adjustments (IN & OUT)
    if (function_exists('kiryana_table_exists') ? kiryana_table_exists('account_adjustments') : true) {
        $sql_adj = "SELECT id, adjust_type, amount, reference_no, reason, created_at AS tx_date
                    FROM account_adjustments
                    WHERE account_id = $account_id
                      AND " . $date_cond('created_at');
        foreach (db_fetch_all($sql_adj) as $r) {
            $is_in = ($r['adjust_type'] === 'in');
            $entries[] = [
                'tx_date' => $r['tx_date'],
                'flow'    => $is_in ? 'in' : 'out',
                'type'    => $is_in ? 'بیلنس ایڈجسٹمنٹ (+)' : 'بیلنس ایڈجسٹمنٹ (-)',
                'badge'   => $is_in ? 'bg-success' : 'bg-warning text-dark',
                'ref_no'  => $r['reference_no'] ?: ('ADJ-' . $r['id']),
                'details' => $r['reason'] ?: 'Manual balance adjustment',
                'amount'  => (float)$r['amount'],
                'adj_id'  => (int)$r['id'],
                'edit_url' => '',
                'edit_label' => ''
            ];
        }
    }

    // Calculate raw totals before opening balance & flow filter
    $raw_in = 0.0;
    $raw_out = 0.0;
    foreach ($entries as $e) {
        if ($e['flow'] === 'in') $raw_in += $e['amount'];
        else $raw_out += $e['amount'];
    }

    // Include Opening / Initial Balance when viewing full unfiltered ledger
    $opening_bal = (float)($account['initial_balance'] ?? 0);
    if ($from_date === '' && $to_date === '') {
        if (abs($opening_bal) < 0.01) {
            $implied = round((float)$account['current_balance'] - ($raw_in - $raw_out), 2);
            if (abs($implied) >= 0.01) {
                $opening_bal = $implied;
            }
        }
        if (abs($opening_bal) >= 0.01) {
            $entries[] = [
                'tx_date' => $account['created_at'] ?: '1970-01-01 00:00:00',
                'flow'    => $opening_bal >= 0 ? 'in' : 'out',
                'type'    => 'ابتدائی بیلنس (Opening)',
                'badge'   => 'bg-secondary',
                'ref_no'  => 'OPENING',
                'details' => 'اکاؤنٹ کا ابتدائی / سابقہ بیلنس',
                'amount'  => abs($opening_bal),
                'is_opening' => true,
                'edit_url' => '',
                'edit_label' => ''
            ];
        }
    }

    // Calculate totals before flow filter
    foreach ($entries as $e) {
        if ($e['flow'] === 'in') $total_in += $e['amount'];
        else $total_out += $e['amount'];
    }

    // Sort newest first (before flow filter so running balance stays exact)
    usort($entries, function ($a, $b) {
        return strcmp($b['tx_date'], $a['tx_date']);
    });

    // Compute running balance after each transaction (when viewing up to today)
    if ($to_date === '') {
        $cursor_bal = (float)$account['current_balance'];
        foreach ($entries as &$e) {
            $e['running_balance'] = round($cursor_bal, 2);
            $cursor_bal += ($e['flow'] === 'in') ? -$e['amount'] : $e['amount'];
        }
        unset($e);
    }

    // Apply flow filter
    if ($flow === 'in' || $flow === 'out') {
        $entries = array_values(array_filter($entries, function ($e) use ($flow) {
            return $e['flow'] === $flow;
        }));
    }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-journal-text text-primary me-2"></i>
            اکاؤنٹ لیجر و لین دین کی تفصیل (Account Ledger)
        </h4>
        <div class="text-muted small">
            ہر اکاؤنٹ (کیش، میزان بینک، جاز کیش، ایزی پیسہ) کی مکمل آمد و رفت (In / Out) اور ریکارڈ
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($account): ?>
            <button class="btn btn-primary fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#addAdjustmentModal">
                <i class="bi bi-plus-slash-minus me-1"></i> پیمنٹ ایڈجسٹمنٹ انٹری (Adjustment)
            </button>
            <button class="btn btn-warning fw-bold text-dark shadow-sm" data-bs-toggle="modal" data-bs-target="#adjustBalanceModal">
                <i class="bi bi-sliders me-1"></i> نیا بیلنس سیٹ کریں (Reconcile)
            </button>
        <?php endif; ?>
        <a href="accounts.php" class="btn btn-outline-secondary fw-bold">
            <i class="bi bi-arrow-right me-1"></i> تمام اکاؤنٹس
        </a>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Filter & Account Switcher -->
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-body p-3">
        <form method="GET" action="account_ledger.php" class="row g-2 align-items-end">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-bold">اکاؤنٹ منتخب کریں (Account)</label>
                <select name="id" class="form-select" onchange="this.form.submit()">
                    <?php foreach ($accounts as $acc): ?>
                        <option value="<?php echo $acc['id']; ?>" <?php echo $acc['id'] == $account_id ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($acc['account_name']); ?> (<?php echo format_currency($acc['current_balance']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold">از تاریخ (From)</label>
                <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from_date); ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold">تا تاریخ (To)</label>
                <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to_date); ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold">قسم (Flow)</label>
                <select name="flow" class="form-select">
                    <option value="all" <?php echo $flow === 'all' ? 'selected' : ''; ?>>تمام (All)</option>
                    <option value="in" <?php echo $flow === 'in' ? 'selected' : ''; ?>>صرف آمد (In +)</option>
                    <option value="out" <?php echo $flow === 'out' ? 'selected' : ''; ?>>صرف خرچ (Out -)</option>
                </select>
            </div>
            <div class="col-6 col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-primary fw-bold w-100">فلٹر</button>
                <a href="account_ledger.php?id=<?php echo $account_id; ?>" class="btn btn-outline-secondary" title="ری سیٹ">
                    <i class="bi bi-arrow-clockwise"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Summary Cards -->
<?php if ($account): ?>
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100 bg-primary-subtle text-primary-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">موجودہ بیلنس (<?php echo htmlspecialchars($account['account_name']); ?>)</div>
                <h4 class="fw-bold mb-0 mt-1"><?php echo format_currency($account['current_balance']); ?></h4>
                <?php if (isset($opening_bal) && abs($opening_bal) >= 0.01): ?>
                    <div class="small mt-1 opacity-75">ابتدائی بیلنس: <?php echo format_currency($opening_bal); ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100 bg-success-subtle text-success-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">(+) کل آمدنی / جمع (Total In)</div>
                <h4 class="fw-bold mb-0 mt-1">+<?php echo format_currency($total_in); ?></h4>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100 bg-danger-subtle text-danger-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">(-) کل ادائیگیاں / خرچ (Total Out)</div>
                <h4 class="fw-bold mb-0 mt-1">-<?php echo format_currency($total_out); ?></h4>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100 bg-light border">
            <div class="card-body p-3">
                <div class="small fw-bold text-muted">خالص فرق (Net Flow)</div>
                <?php $net = $total_in - $total_out; ?>
                <h4 class="fw-bold mb-0 mt-1 <?php echo $net >= 0 ? 'text-success' : 'text-danger'; ?>">
                    <?php echo ($net >= 0 ? '+' : '') . format_currency($net); ?>
                </h4>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Transactions Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0 text-dark">
            <i class="bi bi-list-ul me-2"></i> لین دین کا ریکارڈ (<?php echo count($entries); ?> اندراجات)
        </h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>تاریخ و وقت</th>
                        <th>قسم</th>
                        <th>حوالہ #</th>
                        <th>تفصیل</th>
                        <th class="text-end text-success">آمد (In +)</th>
                        <th class="text-end text-danger">خرچ (Out -)</th>
                        <th class="text-end text-primary">بیلنس (Balance)</th>
                        <th class="text-center">ایکشن / ایڈٹ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($entries)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                اس اکاؤنٹ میں منتخب فلٹر کے مطابق کوئی لین دین موجود نہیں ہے۔
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($entries as $e): ?>
                            <tr>
                                <td class="small text-muted text-nowrap"><?php echo format_datetime($e['tx_date']); ?></td>
                                <td><span class="badge <?php echo $e['badge']; ?>"><?php echo $e['type']; ?></span></td>
                                <td class="fw-semibold small"><code><?php echo htmlspecialchars($e['ref_no']); ?></code></td>
                                <td class="small"><?php echo htmlspecialchars($e['details']); ?></td>
                                <td class="text-end fw-bold text-success">
                                    <?php echo $e['flow'] === 'in' ? '+' . format_currency($e['amount']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold text-danger">
                                    <?php echo $e['flow'] === 'out' ? '-' . format_currency($e['amount']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold <?php echo isset($e['running_balance']) ? ($e['running_balance'] >= 0 ? 'text-primary' : 'text-danger') : 'text-muted'; ?>">
                                    <?php echo isset($e['running_balance']) ? format_currency($e['running_balance']) : '-'; ?>
                                </td>
                                <td class="text-center">
                                    <?php if (!empty($e['is_opening'])): ?>
                                        <span class="text-muted small">ابتدائی بیلنس</span>
                                    <?php elseif (!empty($e['adj_id'])): ?>
                                        <form method="POST" action="account_ledger.php?id=<?php echo $account_id; ?>" class="d-inline" onsubmit="return confirm('کیا آپ واقعی یہ ایڈجسٹمنٹ انٹری حذف کر کے بیلنس بحال کرنا چاہتے ہیں؟');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_adjustment">
                                            <input type="hidden" name="adjustment_id" value="<?php echo (int)$e['adj_id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                <i class="bi bi-trash me-1"></i> حذف / ریورس
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <a href="<?php echo htmlspecialchars($e['edit_url']); ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="bi bi-pencil-square me-1"></i> <?php echo $e['edit_label']; ?>
                                        </a>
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

<!-- Add Payment / Balance Adjustment Entry Modal -->
<?php if ($account): ?>
<div class="modal fade" id="addAdjustmentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-plus-slash-minus me-2"></i> پیمنٹ / بیلنس ایڈجسٹمنٹ انٹری</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="account_ledger.php?id=<?php echo $account_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="add_adjustment">
                <input type="hidden" name="account_id" value="<?php echo $account_id; ?>">
                <div class="modal-body p-4">
                    <div class="alert alert-light border small mb-3">
                        اکاؤنٹ: <strong><?php echo htmlspecialchars($account['account_name']); ?></strong><br>
                        موجودہ بیلنس: <strong class="text-primary"><?php echo format_currency($account['current_balance']); ?></strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">ایڈجسٹمنٹ کی قسم (Type) *</label>
                        <select name="adjust_type" class="form-select" required>
                            <option value="in">(+) رقم جمع / اضافہ (Cash In / Add Balance)</option>
                            <option value="out">(-) رقم نکلوائی / کمی (Cash Out / Deduct Balance)</option>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small">رقم (Amount) *</label>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control fw-bold" placeholder="0.00" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">تاریخ (Date)</label>
                            <input type="date" name="adjust_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">وجہ / تفصیل (Reason) *</label>
                        <input type="text" name="reason" class="form-control" placeholder="مثلاً: مالک نے کیش شامل کیا، بینک چارجز، اوپننگ بیلنس..." required>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4">انٹری محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Adjust Balance Modal -->
<?php if ($account): ?>
<div class="modal fade" id="adjustBalanceModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-warning text-dark py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-sliders me-2"></i> اکاؤنٹ بیلنس ایڈجسٹ کریں</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="account_ledger.php?id=<?php echo $account_id; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="adjust_balance">
                <input type="hidden" name="account_id" value="<?php echo $account_id; ?>">
                <div class="modal-body p-4">
                    <div class="alert alert-light border small mb-3">
                        اکاؤنٹ: <strong><?php echo htmlspecialchars($account['account_name']); ?></strong><br>
                        موجودہ سسٹم بیلنس: <strong class="text-primary"><?php echo format_currency($account['current_balance']); ?></strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">نیا درست بیلنس درج کریں (Actual New Balance) *</label>
                        <input type="number" step="0.01" name="new_balance" class="form-control fw-bold fs-5" value="<?php echo $account['current_balance']; ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">وجہ / تفصیل (Reason) *</label>
                        <input type="text" name="reason" class="form-control" placeholder="مثلاً: کیش گنتی کی درستگی، اوپننگ بیلنس..." required>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-warning fw-bold px-4">بیلنس محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
