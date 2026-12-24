<?php
// shifts.php - Cash Register & Shift Management
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg = '';
$err = '';
$user_id = (int)$_SESSION['user_id'];
$active_shift = get_active_shift($user_id);

// 1. Open New Shift
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'open_shift') {
    verify_csrf();

    if ($active_shift) {
        $err = "You already have an active shift open! آپ کی ایک شفٹ پہلے سے جاری ہے۔";
    } else {
        $opening_cash = (float)($_POST['opening_cash'] ?? 0);
        $notes = trim($_POST['notes'] ?? '');
        $notes_esc = db_escape($notes);

        $sql = "INSERT INTO shifts (user_id, start_time, opening_cash, expected_cash, status, notes) 
                VALUES ($user_id, NOW(), $opening_cash, $opening_cash, 'open', '$notes_esc')";
        if (db_query($sql)) {
            log_audit("Open Shift", "shifts", $conn->insert_id, "Opening Cash: $opening_cash");
            $msg = "Shift started successfully! شفٹ شروع ہو گئی۔";
            $active_shift = get_active_shift($user_id);
        } else {
            $err = "Database error: " . $conn->error;
        }
    }
}

// 2. Close Shift
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'close_shift') {
    verify_csrf();

    $shift_id = (int)($_POST['shift_id'] ?? 0);
    $counted_cash = (float)($_POST['counted_cash'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');

    $shift = db_fetch_one("SELECT * FROM shifts WHERE id = $shift_id AND status = 'open'");
    if (!$shift) {
        $err = "Shift not found or already closed!";
    } else {
        $expected = (float)$shift['opening_cash'] + (float)$shift['cash_sales'] + (float)$shift['cash_recoveries'] - (float)$shift['cash_expenses'] - (float)$shift['cash_supplier_payments'];
        $difference = $counted_cash - $expected;
        $notes_esc = db_escape($notes);

        $sql = "UPDATE shifts SET 
                end_time = NOW(),
                expected_cash = $expected,
                counted_cash = $counted_cash,
                difference = $difference,
                status = 'closed',
                notes = CONCAT(COALESCE(notes, ''), ' | Closing: ', '$notes_esc')
                WHERE id = $shift_id";

        if (db_query($sql)) {
            log_audit("Close Shift", "shifts", $shift_id, "Expected: $expected, Counted: $counted_cash, Diff: $difference");
            $msg = "Shift closed successfully! گنتی فرق: " . format_currency($difference);
            $active_shift = null;
        } else {
            $err = "Database error: " . $conn->error;
        }
    }
}

// Shifts history
$shifts = db_fetch_all("SELECT s.*, u.full_name AS cashier_name 
                        FROM shifts s 
                        JOIN users u ON s.user_id = u.id 
                        ORDER BY s.id DESC LIMIT 30");

// Fetch all active accounts & total liquid balance
$all_accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC, id ASC");
$cash_account = null;
$total_liquid_balance = 0.0;
foreach ($all_accounts as $acc) {
    $total_liquid_balance += (float)$acc['current_balance'];
    if ($acc['account_type'] === 'cash' && $cash_account === null) {
        $cash_account = $acc;
    }
}

/**
 * Compute per-account In/Out breakdown for a given shift.
 */
function get_shift_account_breakdown($shift, $accounts) {
    $sid = (int)$shift['id'];
    $start = db_escape($shift['start_time']);
    $end = db_escape($shift['end_time'] ?: date('Y-m-d H:i:s'));

    $map = [];
    foreach ($accounts as $acc) {
        $aid = (int)$acc['id'];
        $map[$aid] = [
            'account' => $acc,
            'in_sales' => 0.0,
            'in_recoveries' => 0.0,
            'in_transfers' => 0.0,
            'out_expenses' => 0.0,
            'out_suppliers' => 0.0,
            'out_purchases' => 0.0,
            'out_refunds' => 0.0,
            'out_transfers' => 0.0,
            'total_in' => 0.0,
            'total_out' => 0.0,
            'net' => 0.0
        ];
    }

    // 1. Direct Sales
    $rows = db_fetch_all("SELECT payment_account_id AS aid, COALESCE(SUM(GREATEST(0, paid_amount - change_amount)), 0) AS amt
                          FROM sales
                          WHERE status NOT IN ('cancelled', 'held')
                            AND (shift_id = $sid OR (shift_id = 0 AND created_at BETWEEN '$start' AND '$end'))
                            AND NOT EXISTS (SELECT 1 FROM sale_payments sp WHERE sp.sale_id = sales.id)
                          GROUP BY payment_account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['in_sales'] += (float)$r['amt'];
    }

    // 2. Split Sale Payments
    $rows = db_fetch_all("SELECT sp.account_id AS aid, COALESCE(SUM(sp.amount), 0) AS amt
                          FROM sale_payments sp
                          JOIN sales s ON sp.sale_id = s.id
                          WHERE s.status NOT IN ('cancelled', 'held')
                            AND (s.shift_id = $sid OR (s.shift_id = 0 AND s.created_at BETWEEN '$start' AND '$end'))
                          GROUP BY sp.account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['in_sales'] += (float)$r['amt'];
    }

    // 3. Customer Recoveries
    $rows = db_fetch_all("SELECT account_id AS aid, COALESCE(SUM(credit), 0) AS amt
                          FROM customer_ledger
                          WHERE transaction_type = 'payment' AND created_at BETWEEN '$start' AND '$end'
                          GROUP BY account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['in_recoveries'] += (float)$r['amt'];
    }

    // 4. Expenses
    $rows = db_fetch_all("SELECT account_id AS aid, COALESCE(SUM(amount), 0) AS amt
                          FROM expenses
                          WHERE (shift_id = $sid OR (shift_id = 0 AND created_at BETWEEN '$start' AND '$end'))
                          GROUP BY account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['out_expenses'] += (float)$r['amt'];
    }

    // 5. Supplier Payments
    $rows = db_fetch_all("SELECT account_id AS aid, COALESCE(SUM(debit), 0) AS amt
                          FROM supplier_ledger
                          WHERE transaction_type = 'payment' AND created_at BETWEEN '$start' AND '$end'
                          GROUP BY account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['out_suppliers'] += (float)$r['amt'];
    }

    // 6. Purchases Paid
    $rows = db_fetch_all("SELECT payment_account_id AS aid, COALESCE(SUM(paid_amount), 0) AS amt
                          FROM purchases
                          WHERE paid_amount > 0 AND created_at BETWEEN '$start' AND '$end'
                          GROUP BY payment_account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['out_purchases'] += (float)$r['amt'];
    }

    // 7. Sales Refunds
    $rows = db_fetch_all("SELECT account_id AS aid, COALESCE(SUM(total_refund), 0) AS amt
                          FROM sales_returns
                          WHERE refund_type = 'cash' AND created_at BETWEEN '$start' AND '$end'
                          GROUP BY account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['out_refunds'] += (float)$r['amt'];
    }

    // 8. Account Transfers
    $rows = db_fetch_all("SELECT to_account_id AS aid, COALESCE(SUM(amount), 0) AS amt
                          FROM account_transfers
                          WHERE created_at BETWEEN '$start' AND '$end'
                          GROUP BY to_account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['in_transfers'] += (float)$r['amt'];
    }

    $rows = db_fetch_all("SELECT from_account_id AS aid, COALESCE(SUM(amount), 0) AS amt
                          FROM account_transfers
                          WHERE created_at BETWEEN '$start' AND '$end'
                          GROUP BY from_account_id");
    foreach ($rows as $r) {
        $aid = (int)$r['aid'];
        if (isset($map[$aid])) $map[$aid]['out_transfers'] += (float)$r['amt'];
    }

    foreach ($map as $aid => &$item) {
        $item['total_in'] = $item['in_sales'] + $item['in_recoveries'] + $item['in_transfers'];
        $item['total_out'] = $item['out_expenses'] + $item['out_suppliers'] + $item['out_purchases'] + $item['out_refunds'] + $item['out_transfers'];
        $item['net'] = $item['total_in'] - $item['total_out'];
    }
    unset($item);

    return $map;
}

$active_breakdown = $active_shift ? get_shift_account_breakdown($active_shift, $all_accounts) : [];
$view_shift_id = isset($_GET['view_shift']) ? (int)$_GET['view_shift'] : 0;
$view_shift = $view_shift_id > 0 ? db_fetch_one("SELECT s.*, u.full_name AS cashier_name FROM shifts s JOIN users u ON s.user_id = u.id WHERE s.id = $view_shift_id") : null;
$view_breakdown = $view_shift ? get_shift_account_breakdown($view_shift, $all_accounts) : [];

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-cash-stack text-success me-2"></i> کیش رجسٹر و شفٹ مینجمنٹ (Cash Register & Shifts)</h4>
        <div class="text-muted small">کیش دراز کا حساب، اوپننگ کیش، سیلز کیش، اخراجات اور شفٹ کا کلوزنگ بیلنس</div>
    </div>
    <div>
        <?php if ($active_shift): ?>
            <button class="btn btn-danger fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#closeShiftModal">
                <i class="bi bi-lock-fill me-1"></i> شفٹ بند کریں (Close Shift)
            </button>
        <?php else: ?>
            <button class="btn btn-success fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#openShiftModal">
                <i class="bi bi-unlock-fill me-1"></i> نئی شفٹ شروع کریں (Open Shift)
            </button>
        <?php endif; ?>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Active Shift Live Card -->
<?php if ($active_shift): 
    $expected_live = (float)$active_shift['opening_cash'] + (float)$active_shift['cash_sales'] + (float)$active_shift['cash_recoveries'] - (float)$active_shift['cash_expenses'] - (float)$active_shift['cash_supplier_payments'];
?>
    <div class="card border-0 shadow-sm rounded-3 mb-4 border-top border-success border-4">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <div>
                <span class="badge bg-success me-2">شفٹ جاری ہے (Active)</span>
                <span class="fw-bold">شفٹ نمبر: #<?php echo $active_shift['id']; ?></span>
                <span class="text-muted small ms-2">آغاز: <?php echo format_datetime($active_shift['start_time']); ?></span>
            </div>
            <button class="btn btn-sm btn-outline-danger fw-bold" data-bs-toggle="modal" data-bs-target="#closeShiftModal">
                شفٹ کلوز کریں &rarr;
            </button>
        </div>
        <div class="card-body p-4">
            <div class="row g-3 text-center">
                <div class="col-6 col-md-2">
                    <div class="p-2 border rounded bg-light">
                        <div class="small text-muted">اوپننگ کیش</div>
                        <div class="fw-bold fs-6"><?php echo format_currency($active_shift['opening_cash']); ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <div class="p-2 border rounded bg-light">
                        <div class="small text-success">(+) سیلز کیش</div>
                        <div class="fw-bold fs-6 text-success">+<?php echo format_currency($active_shift['cash_sales']); ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <div class="p-2 border rounded bg-light">
                        <div class="small text-info">(+) کھاتہ وصولی</div>
                        <div class="fw-bold fs-6 text-info">+<?php echo format_currency($active_shift['cash_recoveries']); ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <div class="p-2 border rounded bg-light">
                        <div class="small text-danger">(-) دکان اخراجات</div>
                        <div class="fw-bold fs-6 text-danger">-<?php echo format_currency($active_shift['cash_expenses']); ?></div>
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <div class="p-2 border rounded bg-light">
                        <div class="small text-danger">(-) سپلائر ادائیگیاں</div>
                        <div class="fw-bold fs-6 text-danger">-<?php echo format_currency($active_shift['cash_supplier_payments']); ?></div>
                    </div>
                </div>
                <div class="col-12 col-md-2">
                    <div class="p-2 border rounded bg-success-subtle text-success">
                        <div class="small fw-bold text-success">متوقع دراز کیش</div>
                        <div class="fw-bold fs-5 text-success"><?php echo format_currency($expected_live); ?></div>
                    </div>
                </div>
            </div>

            <?php if ($cash_account): ?>
                <div class="alert alert-info py-2 px-3 mt-3 mb-0 small d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <i class="bi bi-info-circle-fill me-1"></i>
                        <strong>نوٹ (کیش ان ہینڈ vs شفٹ دراز):</strong>
                        شفٹ دراز کا متوقع کیش <strong><?php echo format_currency($expected_live); ?></strong> ہے (اوپننگ کیش <?php echo format_currency($active_shift['opening_cash']); ?> کی بنیاد پر)، جبکہ سسٹم اکاؤنٹ <strong><?php echo htmlspecialchars($cash_account['account_name']); ?></strong> کا کل بیلنس <strong><?php echo format_currency($cash_account['current_balance']); ?></strong> ہے۔
                    </div>
                    <a href="account_ledger.php?id=<?php echo $cash_account['id']; ?>" class="btn btn-sm btn-outline-primary fw-bold">
                        <i class="bi bi-journal-text me-1"></i> کیش ان ہینڈ لیجر / ایڈجسٹ
                    </a>
                </div>
            <?php endif; ?>

            <!-- All Accounts Breakdown for Active Shift -->
            <div class="mt-4">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-bank2 text-primary me-1"></i> تمام اکاؤنٹس (بینک، والٹس، کیش) کی شفٹ تفصیل و موجودہ بیلنس
                    </h6>
                    <a href="accounts.php" class="btn btn-sm btn-outline-secondary">اکاؤنٹس مینیج کریں</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>اکاؤنٹ کا نام</th>
                                <th class="text-end text-success">اس شفٹ میں آمد (In +)</th>
                                <th class="text-end text-danger">اس شفٹ میں خرچ/ادائیگی (Out -)</th>
                                <th class="text-end">شفٹ کا خالص فرق</th>
                                <th class="text-end fw-bold text-primary">موجودہ کل بیلنس (Balance)</th>
                                <th class="text-center">لیجر</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $sum_in = 0; $sum_out = 0; $sum_net = 0;
                            foreach ($active_breakdown as $aid => $b):
                                $sum_in += $b['total_in'];
                                $sum_out += $b['total_out'];
                                $sum_net += $b['net'];
                            ?>
                                <tr>
                                    <td class="fw-semibold">
                                        <?php echo htmlspecialchars($b['account']['account_name']); ?>
                                        <span class="badge bg-light text-dark border ms-1"><?php echo str_replace('wallet_', '', $b['account']['account_type']); ?></span>
                                    </td>
                                    <td class="text-end text-success fw-semibold">
                                        <?php echo $b['total_in'] > 0 ? '+' . format_currency($b['total_in']) : '-'; ?>
                                    </td>
                                    <td class="text-end text-danger fw-semibold">
                                        <?php echo $b['total_out'] > 0 ? '-' . format_currency($b['total_out']) : '-'; ?>
                                    </td>
                                    <td class="text-end fw-bold <?php echo $b['net'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                                        <?php echo ($b['net'] >= 0 ? '+' : '') . format_currency($b['net']); ?>
                                    </td>
                                    <td class="text-end fw-bold text-primary">
                                        <?php echo format_currency($b['account']['current_balance']); ?>
                                    </td>
                                    <td class="text-center">
                                        <a href="account_ledger.php?id=<?php echo $aid; ?>" class="btn btn-sm btn-outline-primary py-0 px-2">
                                            <i class="bi bi-journal-text"></i> تفصیل
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td>مجموعی ٹوٹل (All Accounts Total)</td>
                                <td class="text-end text-success">+<?php echo format_currency($sum_in); ?></td>
                                <td class="text-end text-danger">-<?php echo format_currency($sum_out); ?></td>
                                <td class="text-end <?php echo $sum_net >= 0 ? 'text-success' : 'text-danger'; ?>">
                                    <?php echo ($sum_net >= 0 ? '+' : '') . format_currency($sum_net); ?>
                                </td>
                                <td class="text-end text-primary fs-6"><?php echo format_currency($total_liquid_balance); ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="alert alert-warning py-3 rounded-3 shadow-sm d-flex justify-content-between align-items-center mb-4">
        <div>
            <i class="bi bi-exclamation-triangle-fill fs-5 me-2"></i>
            <strong>کوئی شفٹ ایکٹو نہیں ہے!</strong> کاؤنٹر شروع کرنے سے پہلے شفٹ اوپن کریں۔
        </div>
        <button class="btn btn-warning fw-bold text-dark" data-bs-toggle="modal" data-bs-target="#openShiftModal">
            ابھی شفٹ شروع کریں
        </button>
    </div>
<?php endif; ?>

<?php if ($view_shift && (!$active_shift || $view_shift['id'] != $active_shift['id'])): ?>
<div class="card border-0 shadow-sm rounded-3 mb-4 border-top border-primary border-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <div>
            <span class="badge bg-primary me-2">شفٹ تفصیل</span>
            <span class="fw-bold">شفٹ #<?php echo $view_shift['id']; ?> (<?php echo htmlspecialchars($view_shift['cashier_name']); ?>)</span>
            <span class="text-muted small ms-2"><?php echo format_datetime($view_shift['start_time']); ?> — <?php echo $view_shift['end_time'] ? format_datetime($view_shift['end_time']) : 'جاری'; ?></span>
        </div>
        <a href="shifts.php" class="btn btn-sm btn-outline-secondary">بند کریں</a>
    </div>
    <div class="card-body p-3">
        <div class="table-responsive">
            <table class="table table-sm table-bordered align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>اکاؤنٹ</th>
                        <th class="text-end text-success">آمد (In +)</th>
                        <th class="text-end text-danger">خرچ/ادائیگی (Out -)</th>
                        <th class="text-end">شفٹ کا خالص فرق</th>
                        <th class="text-center">لیجر</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($view_breakdown as $aid => $b): ?>
                        <tr>
                            <td class="fw-semibold"><?php echo htmlspecialchars($b['account']['account_name']); ?></td>
                            <td class="text-end text-success"><?php echo $b['total_in'] > 0 ? '+' . format_currency($b['total_in']) : '-'; ?></td>
                            <td class="text-end text-danger"><?php echo $b['total_out'] > 0 ? '-' . format_currency($b['total_out']) : '-'; ?></td>
                            <td class="text-end fw-bold <?php echo $b['net'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                                <?php echo ($b['net'] >= 0 ? '+' : '') . format_currency($b['net']); ?>
                            </td>
                            <td class="text-center">
                                <a href="account_ledger.php?id=<?php echo $aid; ?>" class="btn btn-sm btn-outline-primary py-0 px-2">لیجر</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Shifts History Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-clock-history me-2"></i> سابقہ شفٹس کی تاریخ (Shifts History)</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width: 60px;">#</th>
                        <th>کیشیئر</th>
                        <th>آغاز وقت</th>
                        <th>اختتام وقت</th>
                        <th class="text-end">اوپننگ کیش</th>
                        <th class="text-end text-success">سیلز کیش</th>
                        <th class="text-end text-info">وصولیاں</th>
                        <th class="text-end text-danger">اخراجات</th>
                        <th class="text-end fw-bold">متوقع کیش</th>
                        <th class="text-end fw-bold text-primary">گنتی کیش</th>
                        <th class="text-end fw-bold">کمی / بیشی</th>
                        <th class="text-center">حالت</th>
                        <th class="text-center">اکاؤنٹس</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($shifts)): ?>
                        <tr><td colspan="13" class="text-center py-5 text-muted">کوئی شفٹ ریکارڈ نہیں ملا</td></tr>
                    <?php else: ?>
                        <?php foreach ($shifts as $s): ?>
                            <tr>
                                <td class="fw-bold">#<?php echo $s['id']; ?></td>
                                <td class="fw-semibold"><?php echo htmlspecialchars($s['cashier_name']); ?></td>
                                <td class="small text-muted"><?php echo format_datetime($s['start_time']); ?></td>
                                <td class="small text-muted"><?php echo format_datetime($s['end_time']); ?></td>
                                <td class="text-end"><?php echo format_currency($s['opening_cash']); ?></td>
                                <td class="text-end text-success"><?php echo format_currency($s['cash_sales']); ?></td>
                                <td class="text-end text-info"><?php echo format_currency($s['cash_recoveries']); ?></td>
                                <td class="text-end text-danger"><?php echo format_currency($s['cash_expenses']); ?></td>
                                <td class="text-end fw-bold"><?php echo format_currency($s['expected_cash']); ?></td>
                                <td class="text-end fw-bold text-primary"><?php echo $s['status'] == 'closed' ? format_currency($s['counted_cash']) : '-'; ?></td>
                                <td class="text-end fw-bold">
                                    <?php if ($s['status'] == 'closed'): ?>
                                        <span class="<?php echo $s['difference'] < 0 ? 'text-danger' : ($s['difference'] > 0 ? 'text-success' : 'text-muted'); ?>">
                                            <?php echo ($s['difference'] > 0 ? '+' : '') . format_currency($s['difference']); ?>
                                        </span>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge <?php echo $s['status'] == 'open' ? 'bg-success' : 'bg-secondary'; ?>">
                                        <?php echo $s['status'] == 'open' ? 'جاری' : 'بند'; ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <a href="shifts.php?view_shift=<?php echo $s['id']; ?>" class="btn btn-sm btn-outline-primary py-0 px-2">
                                        <i class="bi bi-eye"></i> تفصیل
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Open Shift -->
<div class="modal fade" id="openShiftModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-success text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-unlock-fill me-2"></i> نئی شفٹ شروع کریں (Open Shift)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="shifts.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="open_shift">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">دراز میں موجود اوپننگ کیش (Opening Cash) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" name="opening_cash" id="openShiftCashInput" class="form-control fw-bold text-success fs-4" placeholder="0.00" value="<?php echo $cash_account ? htmlspecialchars($cash_account['current_balance']) : '0'; ?>" required autofocus>
                        </div>
                        <div class="form-text small">
                            وہ کیش رقم جو شفٹ شروع کرتے وقت دراز میں موجود ہے۔
                            <?php if ($cash_account): ?>
                                (موجودہ کیش ان ہینڈ اکاؤنٹ بیلنس: <strong><?php echo format_currency($cash_account['current_balance']); ?></strong>)
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">نوٹ / ریمارکس</label>
                        <input type="text" name="notes" class="form-control" placeholder="صبح کی شفٹ، ریزگاری وغیرہ...">
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-success fw-bold px-4">شفٹ اوپن کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Close Shift -->
<?php if ($active_shift): ?>
<div class="modal fade" id="closeShiftModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-danger text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-lock-fill me-2"></i> شفٹ بند کریں (Close Shift)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="shifts.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="close_shift">
                <input type="hidden" name="shift_id" value="<?php echo $active_shift['id']; ?>">
                <div class="modal-body p-4">
                    <div class="alert alert-light border p-3 mb-3">
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">متوقع کیش (Expected Cash):</span>
                            <span class="fw-bold fs-5 text-dark" id="closeExpectedCash">Rs. <?php echo number_format($expected_live, 2); ?></span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">گنتی کیا گیا اصل دراز کیش (Physical Counted Cash) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" name="counted_cash" id="countedCashInput" class="form-control fw-bold text-primary fs-4" placeholder="0.00" required autofocus oninput="calcShiftDiff(<?php echo $expected_live; ?>)">
                        </div>
                    </div>

                    <div class="p-3 border rounded bg-white mb-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="fw-bold">کیش میں فرق (Difference):</span>
                            <span class="fw-bold fs-5" id="diffDisplay">Rs. 0.00</span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">کلوزنگ نوٹ / وضاحت</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="اگر کوئی کمی یا بیشی ہے تو اس کی وجہ لکھیں..."></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-danger fw-bold px-4">شفٹ بند کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
function calcShiftDiff(expected) {
    const counted = parseFloat(document.getElementById('countedCashInput').value) || 0;
    const diff = counted - expected;
    const disp = document.getElementById('diffDisplay');
    if (diff < 0) {
        disp.className = 'fw-bold fs-5 text-danger';
        disp.innerText = 'کمی (Shortage): Rs. ' + Math.abs(diff).toFixed(2);
    } else if (diff > 0) {
        disp.className = 'fw-bold fs-5 text-success';
        disp.innerText = 'بیشی (Excess): +Rs. ' + diff.toFixed(2);
    } else {
        disp.className = 'fw-bold fs-5 text-success';
        disp.innerText = 'بالکل برابر (Balanced)';
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

