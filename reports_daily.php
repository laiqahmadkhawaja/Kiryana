<?php
// reports_daily.php - Daily Cash Book / Roznamcha (Inflows, Outflows & Net Position)
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$report_date = $_GET['date'] ?? date('Y-m-d');
$date_esc = db_escape($report_date);

// 1. Sales Summary for the day
$sales_day = db_fetch_one("SELECT 
    COUNT(*) AS bill_count,
    COALESCE(SUM(grand_total), 0) AS total_billed,
    COALESCE(SUM(paid_amount), 0) AS cash_sales_in,
    COALESCE(SUM(balance_amount), 0) AS credit_sales
    FROM sales WHERE DATE(created_at) = '$date_esc' AND status = 'completed'");

// 2. Customer Recoveries (Khata Payments Received)
$cust_rec = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(credit), 0) AS total 
                          FROM customer_ledger 
                          WHERE transaction_type = 'payment' AND DATE(created_at) = '$date_esc'");

// 3. Purchases Paid Today (either purchase paid_amount or supplier payments)
$pur_day = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(grand_total), 0) AS total_pur, COALESCE(SUM(paid_amount), 0) AS paid_now 
                         FROM purchases WHERE purchase_date = '$date_esc'");

$supp_pay = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(debit), 0) AS total 
                          FROM supplier_ledger 
                          WHERE transaction_type = 'payment' AND reference_id = 0 AND DATE(created_at) = '$date_esc'");

// 4. Operating Expenses Today
$exp_day = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total 
                         FROM expenses WHERE expense_date = '$date_esc'");

// 5. Sales Returns Cash Refund Today
$ret_day = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_refund), 0) AS total 
                         FROM sales_returns WHERE refund_type = 'cash' AND DATE(created_at) = '$date_esc'");

$total_inflow = (float)$sales_day['cash_sales_in'] + (float)$cust_rec['total'];
$total_outflow = (float)$pur_day['paid_now'] + (float)$supp_pay['total'] + (float)$exp_day['total'] + (float)$ret_day['total'];
$net_cash_day = $total_inflow - $total_outflow;

// 6. Account-wise Current Balances
$accounts = db_fetch_all("SELECT id, account_name, account_type, current_balance FROM accounts WHERE status = 'active' ORDER BY account_type ASC, id ASC");

// 7. Detailed Chronological Day Activity
$entries = [];

$day_sales = db_fetch_all("SELECT invoice_no AS ref, customer_name AS party, grand_total, paid_amount, balance_amount, payment_method, created_at 
                           FROM sales WHERE DATE(created_at) = '$date_esc' AND status = 'completed' ORDER BY id DESC");
foreach ($day_sales as $r) {
    $entries[] = [
        'time' => $r['created_at'],
        'type' => 'سیل بل (Sale)',
        'badge' => 'bg-success-subtle text-success',
        'ref' => $r['ref'],
        'party' => $r['party'] ?: 'عام خریدار',
        'in' => (float)$r['paid_amount'],
        'out' => 0,
        'note' => $r['balance_amount'] > 0 ? ('ادھار: ' . format_currency($r['balance_amount'])) : $r['payment_method']
    ];
}

$day_rec = db_fetch_all("SELECT cl.reference_no, cl.credit, cl.notes, cl.created_at, c.name AS party, a.account_name 
                         FROM customer_ledger cl JOIN customers c ON cl.customer_id = c.id LEFT JOIN accounts a ON cl.account_id = a.id
                         WHERE cl.transaction_type = 'payment' AND DATE(cl.created_at) = '$date_esc'");
foreach ($day_rec as $r) {
    $entries[] = [
        'time' => $r['created_at'],
        'type' => 'گاہک وصولی (Recovery)',
        'badge' => 'bg-primary-subtle text-primary',
        'ref' => $r['reference_no'],
        'party' => $r['party'],
        'in' => (float)$r['credit'],
        'out' => 0,
        'note' => ($r['account_name'] ?: '') . ($r['notes'] ? ' - ' . $r['notes'] : '')
    ];
}

$day_exp = db_fetch_all("SELECT e.reference_no, e.amount, e.description, e.created_at, ec.name_ur, ec.name_en, a.account_name 
                         FROM expenses e JOIN expense_categories ec ON e.category_id = ec.id LEFT JOIN accounts a ON e.account_id = a.id
                         WHERE e.expense_date = '$date_esc'");
foreach ($day_exp as $r) {
    $entries[] = [
        'time' => $r['created_at'],
        'type' => 'خرچہ (Expense)',
        'badge' => 'bg-danger-subtle text-danger',
        'ref' => $r['reference_no'] ?: '-',
        'party' => $r['name_ur'] ?: $r['name_en'],
        'in' => 0,
        'out' => (float)$r['amount'],
        'note' => ($r['account_name'] ?: '') . ($r['description'] ? ' - ' . $r['description'] : '')
    ];
}

$day_pur = db_fetch_all("SELECT p.invoice_no, p.paid_amount, p.grand_total, p.created_at, s.name AS party 
                         FROM purchases p JOIN suppliers s ON p.supplier_id = s.id WHERE p.purchase_date = '$date_esc' AND p.paid_amount > 0");
foreach ($day_pur as $r) {
    $entries[] = [
        'time' => $r['created_at'],
        'type' => 'خریداری ادائیگی (Purchase)',
        'badge' => 'bg-warning-subtle text-warning-emphasis',
        'ref' => $r['invoice_no'],
        'party' => $r['party'],
        'in' => 0,
        'out' => (float)$r['paid_amount'],
        'note' => 'کل بل: ' . format_currency($r['grand_total'])
    ];
}

$day_spay = db_fetch_all("SELECT sl.reference_no, sl.debit, sl.notes, sl.created_at, s.name AS party, a.account_name 
                          FROM supplier_ledger sl JOIN suppliers s ON sl.supplier_id = s.id LEFT JOIN accounts a ON sl.account_id = a.id
                          WHERE sl.transaction_type = 'payment' AND sl.reference_id = 0 AND DATE(sl.created_at) = '$date_esc'");
foreach ($day_spay as $r) {
    $entries[] = [
        'time' => $r['created_at'],
        'type' => 'سپلائر ادائیگی (Supplier Pay)',
        'badge' => 'bg-secondary-subtle text-secondary',
        'ref' => $r['reference_no'],
        'party' => $r['party'],
        'in' => 0,
        'out' => (float)$r['debit'],
        'note' => ($r['account_name'] ?: '') . ($r['notes'] ? ' - ' . $r['notes'] : '')
    ];
}

usort($entries, fn($a, $b) => strcmp($b['time'], $a['time']));

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="report-print-area">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-journal-bookmark-fill text-success me-2"></i> روزنامچہ / یومیہ کیش بک (Daily Roznamcha)</h4>
        <div class="text-muted small">روزانہ کی آمدنی، وصولیاں، خریداریاں، اخراجات اور خالص کیش فلو</div>
    </div>
    <div class="d-flex gap-2 no-print">
        <form method="GET" action="reports_daily.php" class="d-flex gap-2">
            <input type="date" name="date" class="form-control" value="<?php echo htmlspecialchars($report_date); ?>" onchange="this.form.submit()">
            <a href="reports_daily.php" class="btn btn-outline-secondary">آج</a>
        </form>
        <button onclick="printSection('report-print-area','روزنامچہ - <?php echo htmlspecialchars($report_date); ?>')" class="btn btn-outline-dark">
            <i class="bi bi-printer me-1"></i> پرنٹ
        </button>
    </div>
</div>

<!-- KPI Summary -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-success border-4">
            <div>
                <div class="kpi-title">کل آمدن (Cash Inflow)</div>
                <div class="kpi-value text-success"><?php echo format_currency($total_inflow); ?></div>
                <small class="text-muted">سیل: <?php echo format_currency($sales_day['cash_sales_in']); ?> | وصولی: <?php echo format_currency($cust_rec['total']); ?></small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-danger border-4">
            <div>
                <div class="kpi-title">کل اخراجات و ادائیگیاں (Outflow)</div>
                <div class="kpi-value text-danger"><?php echo format_currency($total_outflow); ?></div>
                <small class="text-muted">خرچہ: <?php echo format_currency($exp_day['total']); ?> | سپلائر: <?php echo format_currency($pur_day['paid_now'] + $supp_pay['total']); ?></small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-primary border-4">
            <div>
                <div class="kpi-title">آج کا خالص کیش (Net Cash)</div>
                <div class="kpi-value <?php echo $net_cash_day >= 0 ? 'text-primary' : 'text-danger'; ?>"><?php echo format_currency($net_cash_day); ?></div>
                <small class="text-muted">بلز: <?php echo (int)$sales_day['bill_count']; ?> | ادھار سیل: <?php echo format_currency($sales_day['credit_sales']); ?></small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 bg-light">
            <div>
                <div class="kpi-title">موجودہ اکاؤنٹس بیلنس</div>
                <?php $tot_acc = array_sum(array_column($accounts, 'current_balance')); ?>
                <div class="kpi-value text-dark"><?php echo format_currency($tot_acc); ?></div>
                <small class="text-muted"><?php echo count($accounts); ?> فعال اکاؤنٹس</small>
            </div>
        </div>
    </div>
</div>

<!-- Accounts Snapshot -->
<div class="card border-0 shadow-sm rounded-3 mb-4">
    <div class="card-header bg-white py-2 border-bottom">
        <h6 class="fw-bold mb-0"><i class="bi bi-bank me-1 text-info"></i> تمام اکاؤنٹس کا موجودہ بیلنس</h6>
    </div>
    <div class="card-body py-2">
        <div class="row g-2">
            <?php foreach ($accounts as $acc): ?>
                <div class="col-6 col-md-3">
                    <div class="p-2 border rounded bg-light d-flex justify-content-between align-items-center">
                        <span class="small fw-semibold"><?php echo htmlspecialchars($acc['account_name']); ?></span>
                        <span class="fw-bold text-success"><?php echo format_currency($acc['current_balance']); ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Detailed Roznamcha Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0">تفصیلی روزنامچہ (<?php echo format_date($report_date); ?>)</h6>
        <span class="badge bg-secondary"><?php echo count($entries); ?> اندراجات</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>وقت</th>
                        <th>قسم</th>
                        <th>حوالہ #</th>
                        <th>پارٹی / تفصیل</th>
                        <th class="text-end text-success">آمد (Cash In)</th>
                        <th class="text-end text-danger">خرچ / ادائیگی (Out)</th>
                        <th>نوٹ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($entries)): ?>
                        <tr><td colspan="7" class="text-center py-5 text-muted">اس تاریخ کو کوئی لین دین درج نہیں ہوا</td></tr>
                    <?php else: ?>
                        <?php foreach ($entries as $en): ?>
                            <tr>
                                <td class="small text-muted"><?php echo date('h:i A', strtotime($en['time'])); ?></td>
                                <td><span class="badge <?php echo $en['badge']; ?>"><?php echo $en['type']; ?></span></td>
                                <td><code><?php echo htmlspecialchars($en['ref']); ?></code></td>
                                <td class="fw-semibold"><?php echo htmlspecialchars($en['party']); ?></td>
                                <td class="text-end fw-bold text-success"><?php echo $en['in'] > 0 ? format_currency($en['in']) : '-'; ?></td>
                                <td class="text-end fw-bold text-danger"><?php echo $en['out'] > 0 ? format_currency($en['out']) : '-'; ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars($en['note'] ?: '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
