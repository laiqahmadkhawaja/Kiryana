<?php
// reports_khata.php - Customer Receivables & Khata Aging Report
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$filter_aging = $_GET['aging'] ?? 'all'; // all, 0_15, 16_30, 31_60, 60_plus
$q = trim($_GET['q'] ?? '');

$rows = db_fetch_all("SELECT c.*,
    (SELECT MAX(created_at) FROM customer_ledger cl WHERE cl.customer_id = c.id AND cl.transaction_type = 'sale') AS last_sale_at,
    (SELECT MAX(created_at) FROM customer_ledger cl WHERE cl.customer_id = c.id AND cl.transaction_type = 'payment') AS last_payment_at
    FROM customers c
    WHERE c.status = 'active' AND c.current_balance > 0
    ORDER BY c.current_balance DESC");

$today_ts = strtotime(date('Y-m-d'));
$buckets = ['0_15' => 0, '16_30' => 0, '31_60' => 0, '60_plus' => 0];
$total_receivable = 0.0;
$filtered = [];

foreach ($rows as $r) {
    $bal = (float)$r['current_balance'];
    $total_receivable += $bal;

    $ref_date = $r['last_payment_at'] ?: ($r['last_sale_at'] ?: $r['created_at']);
    $days = max(0, (int)floor(($today_ts - strtotime(date('Y-m-d', strtotime($ref_date)))) / 86400));
    $r['days_due'] = $days;
    $r['ref_date'] = $ref_date;

    if ($days <= 15) { $bkey = '0_15'; }
    elseif ($days <= 30) { $bkey = '16_30'; }
    elseif ($days <= 60) { $bkey = '31_60'; }
    else { $bkey = '60_plus'; }
    $buckets[$bkey] += $bal;
    $r['bucket'] = $bkey;

    if ($filter_aging !== 'all' && $filter_aging !== $bkey) continue;
    if (!empty($q) && stripos($r['name'] . ' ' . $r['phone'], $q) === false) continue;
    $filtered[] = $r;
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="report-print-area">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-people-fill text-danger me-2"></i> ادھار وصولی و ایجنگ رپورٹ (Khata Receivables & Aging)</h4>
        <div class="text-muted small">کس گاہک کے ذمہ کتنے پیسے ہیں اور آخری ادائیگی کو کتنے دن گزر چکے ہیں</div>
    </div>
    <button onclick="printSection('report-print-area','ادھار ایجنگ رپورٹ')" class="btn btn-outline-dark no-print">
        <i class="bi bi-printer me-1"></i> پرنٹ رپورٹ
    </button>
</div>

<!-- Aging Buckets -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-2">
        <a href="reports_khata.php" class="text-decoration-none">
            <div class="kpi-card h-100 <?php echo $filter_aging === 'all' ? 'border border-dark border-2' : ''; ?>">
                <div>
                    <div class="kpi-title">کل قابل وصول</div>
                    <div class="kpi-value text-dark fs-5"><?php echo format_currency($total_receivable); ?></div>
                    <small class="text-muted"><?php echo count($rows); ?> گاہک</small>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-xl-2">
        <a href="reports_khata.php?aging=0_15" class="text-decoration-none">
            <div class="kpi-card h-100 border-start border-success border-4 <?php echo $filter_aging === '0_15' ? 'bg-success-subtle' : ''; ?>">
                <div>
                    <div class="kpi-title">0 - 15 دن</div>
                    <div class="kpi-value text-success fs-5"><?php echo format_currency($buckets['0_15']); ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-xl-3">
        <a href="reports_khata.php?aging=16_30" class="text-decoration-none">
            <div class="kpi-card h-100 border-start border-info border-4 <?php echo $filter_aging === '16_30' ? 'bg-info-subtle' : ''; ?>">
                <div>
                    <div class="kpi-title">16 - 30 دن</div>
                    <div class="kpi-value text-info fs-5"><?php echo format_currency($buckets['16_30']); ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-xl-2">
        <a href="reports_khata.php?aging=31_60" class="text-decoration-none">
            <div class="kpi-card h-100 border-start border-warning border-4 <?php echo $filter_aging === '31_60' ? 'bg-warning-subtle' : ''; ?>">
                <div>
                    <div class="kpi-title">31 - 60 دن</div>
                    <div class="kpi-value text-warning-emphasis fs-5"><?php echo format_currency($buckets['31_60']); ?></div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-12 col-xl-3">
        <a href="reports_khata.php?aging=60_plus" class="text-decoration-none">
            <div class="kpi-card h-100 border-start border-danger border-4 <?php echo $filter_aging === '60_plus' ? 'bg-danger-subtle' : ''; ?>">
                <div>
                    <div class="kpi-title">60+ دن (پرانا ادھار)</div>
                    <div class="kpi-value text-danger fs-5"><?php echo format_currency($buckets['60_plus']); ?></div>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- Search -->
<div class="card border-0 shadow-sm mb-3 no-print">
    <div class="card-body p-3">
        <form method="GET" action="reports_khata.php" class="row g-2">
            <input type="hidden" name="aging" value="<?php echo htmlspecialchars($filter_aging); ?>">
            <div class="col-9 col-md-10">
                <input type="text" name="q" class="form-control" placeholder="گاہک کا نام یا فون تلاش کریں..." value="<?php echo htmlspecialchars($q); ?>">
            </div>
            <div class="col-3 col-md-2">
                <button type="submit" class="btn btn-primary w-100 fw-bold">تلاش</button>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-3">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>گاہک</th>
                        <th>فون</th>
                        <th class="text-center">آخری وصولی</th>
                        <th class="text-center">مدت (Days)</th>
                        <th class="text-end">ادھار کی حد</th>
                        <th class="text-end fw-bold text-danger">واجب الادا بقایا</th>
                        <th class="text-center no-print">کھاتہ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filtered)): ?>
                        <tr><td colspan="8" class="text-center py-5 text-muted">کوئی بقایا کھاتہ نہیں ملا</td></tr>
                    <?php else: ?>
                        <?php foreach ($filtered as $i => $c): ?>
                            <tr>
                                <td class="text-muted small"><?php echo $i + 1; ?></td>
                                <td class="fw-bold"><?php echo htmlspecialchars($c['name']); ?></td>
                                <td class="small"><?php echo htmlspecialchars($c['phone'] ?: '-'); ?></td>
                                <td class="text-center small text-muted"><?php echo $c['last_payment_at'] ? format_date($c['last_payment_at']) : 'کوئی وصولی نہیں'; ?></td>
                                <td class="text-center">
                                    <span class="badge <?php echo $c['days_due'] > 60 ? 'bg-danger' : ($c['days_due'] > 30 ? 'bg-warning text-dark' : ($c['days_due'] > 15 ? 'bg-info text-dark' : 'bg-success')); ?>">
                                        <?php echo $c['days_due']; ?> دن
                                    </span>
                                </td>
                                <td class="text-end small text-muted"><?php echo (float)$c['credit_limit'] > 0 ? format_currency($c['credit_limit']) : 'لامحدود'; ?></td>
                                <td class="text-end fw-bold text-danger fs-6"><?php echo format_currency($c['current_balance']); ?></td>
                                <td class="text-center no-print">
                                    <a href="customer_ledger.php?id=<?php echo $c['id']; ?>" class="btn btn-sm btn-outline-success fw-semibold">کھاتہ / وصولی</a>
                                </td>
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
