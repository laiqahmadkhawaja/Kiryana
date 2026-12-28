<?php
// reports_business.php - Purchases, Fast-Moving & Dead Stock Analysis
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$from_date = $_GET['from_date'] ?? date('Y-m-01');
$to_date = $_GET['to_date'] ?? date('Y-m-d');
$fd_esc = db_escape($from_date);
$td_esc = db_escape($to_date);

// 1. Purchase Totals for Period
$pur_stat = db_fetch_one("SELECT 
    COUNT(*) AS po_count,
    COALESCE(SUM(grand_total), 0) AS total_purchased,
    COALESCE(SUM(paid_amount), 0) AS total_paid,
    COALESCE(SUM(balance_amount), 0) AS total_credit
    FROM purchases WHERE purchase_date >= '$fd_esc' AND purchase_date <= '$td_esc'");

// 2. Supplier-wise Purchases & Current Payable
$supplier_summary = db_fetch_all("SELECT s.id, s.name, s.company_name, s.current_balance,
    COUNT(p.id) AS bills,
    COALESCE(SUM(p.grand_total), 0) AS period_total,
    COALESCE(SUM(p.paid_amount), 0) AS period_paid
    FROM suppliers s
    LEFT JOIN purchases p ON p.supplier_id = s.id AND p.purchase_date >= '$fd_esc' AND p.purchase_date <= '$td_esc'
    WHERE s.status = 'active'
    GROUP BY s.id, s.name, s.company_name, s.current_balance
    HAVING period_total > 0 OR s.current_balance > 0
    ORDER BY period_total DESC, s.current_balance DESC");

// 3. Fast-Moving Products (Top 15 by Sales Revenue)
$fast_movers = db_fetch_all("SELECT p.id, p.name_ur, p.name_en, p.current_stock, u.symbol AS unit_symbol,
    SUM(si.quantity) AS sold_qty, SUM(si.subtotal) AS sold_rev
    FROM sale_items si
    JOIN sales s ON si.sale_id = s.id
    JOIN products p ON si.product_id = p.id
    LEFT JOIN units u ON p.unit_id = u.id
    WHERE DATE(s.created_at) >= '$fd_esc' AND DATE(s.created_at) <= '$td_esc' AND s.status = 'completed'
    GROUP BY p.id, p.name_ur, p.name_en, p.current_stock, u.symbol
    ORDER BY sold_rev DESC LIMIT 15");

// 4. Dead / Slow-Moving Stock (Active products with stock > 0 and ZERO sales in period)
$dead_stock = db_fetch_all("SELECT p.id, p.name_ur, p.name_en, p.current_stock, p.purchase_price, u.symbol AS unit_symbol,
    (p.current_stock * p.purchase_price) AS tied_value
    FROM products p
    LEFT JOIN units u ON p.unit_id = u.id
    WHERE p.status = 'active' AND p.current_stock > 0
      AND p.id NOT IN (
          SELECT DISTINCT si.product_id FROM sale_items si
          JOIN sales s ON si.sale_id = s.id
          WHERE DATE(s.created_at) >= '$fd_esc' AND DATE(s.created_at) <= '$td_esc' AND s.status = 'completed'
      )
    ORDER BY tied_value DESC LIMIT 25");

$dead_value = array_sum(array_column($dead_stock, 'tied_value'));

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="report-print-area">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-pie-chart-fill text-primary me-2"></i> خریداری، سپلائرز اور اسٹاک تجزیہ (Purchases & Stock Analysis)</h4>
        <div class="text-muted small">سپلائر وائز خریداری، تیز فروخت ہونے والی اشیاء اور رکا ہوا (Dead) اسٹاک</div>
    </div>
    <button onclick="printSection('report-print-area','کاروباری تجزیہ رپورٹ')" class="btn btn-outline-dark no-print">
        <i class="bi bi-printer me-1"></i> پرنٹ رپورٹ
    </button>
</div>

<!-- Date Filter -->
<div class="card border-0 shadow-sm mb-4 no-print">
    <div class="card-body p-3">
        <form method="GET" action="reports_business.php" class="row g-2 align-items-end">
            <div class="col-5 col-md-4">
                <label class="form-label small fw-bold">تاریخ سے:</label>
                <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from_date); ?>">
            </div>
            <div class="col-5 col-md-4">
                <label class="form-label small fw-bold">تاریخ تک:</label>
                <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to_date); ?>">
            </div>
            <div class="col-2 col-md-4">
                <button type="submit" class="btn btn-primary fw-bold px-4">رپورٹ دیکھیں</button>
            </div>
        </form>
    </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-primary border-4">
            <div>
                <div class="kpi-title">کل خریداری (Purchases)</div>
                <div class="kpi-value text-primary"><?php echo format_currency($pur_stat['total_purchased']); ?></div>
                <small class="text-muted"><?php echo (int)$pur_stat['po_count']; ?> بلز</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-success border-4">
            <div>
                <div class="kpi-title">خریداری پر ادا شدہ</div>
                <div class="kpi-value text-success"><?php echo format_currency($pur_stat['total_paid']); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-danger border-4">
            <div>
                <div class="kpi-title">خریداری پر ادھار</div>
                <div class="kpi-value text-danger"><?php echo format_currency($pur_stat['total_credit']); ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="kpi-card h-100 border-start border-warning border-4">
            <div>
                <div class="kpi-title">رکا ہوا اسٹاک (Dead Stock)</div>
                <div class="kpi-value text-warning-emphasis"><?php echo format_currency($dead_value); ?></div>
                <small class="text-muted"><?php echo count($dead_stock); ?> اشیاء (0 فروخت)</small>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <!-- Supplier Summary -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white py-3 border-bottom">
                <h6 class="fw-bold mb-0"><i class="bi bi-truck me-1 text-primary"></i> سپلائر وائز خریداری و بقایا</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th>سپلائر</th>
                                <th class="text-center">بلز</th>
                                <th class="text-end">مدت خریداری</th>
                                <th class="text-end text-danger">کل واجب الادا</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($supplier_summary)): ?>
                                <tr><td colspan="4" class="text-center py-4 text-muted">کوئی ریکارڈ نہیں</td></tr>
                            <?php else: ?>
                                <?php foreach ($supplier_summary as $ss): ?>
                                    <tr>
                                        <td>
                                            <a href="supplier_ledger.php?id=<?php echo $ss['id']; ?>" class="fw-bold text-decoration-none">
                                                <?php echo htmlspecialchars($ss['name']); ?>
                                            </a>
                                        </td>
                                        <td class="text-center"><?php echo (int)$ss['bills']; ?></td>
                                        <td class="text-end fw-semibold"><?php echo format_currency($ss['period_total']); ?></td>
                                        <td class="text-end fw-bold text-danger"><?php echo format_currency($ss['current_balance']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Fast-Moving Products -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-white py-3 border-bottom">
                <h6 class="fw-bold mb-0"><i class="bi bi-lightning-charge-fill me-1 text-success"></i> سب سے زیادہ فروخت ہونے والی اشیاء (Fast-Moving)</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th>پراڈکٹ</th>
                                <th class="text-center">فروخت مقدار</th>
                                <th class="text-center">موجودہ اسٹاک</th>
                                <th class="text-end">کل فروخت</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($fast_movers)): ?>
                                <tr><td colspan="4" class="text-center py-4 text-muted">کوئی فروخت نہیں</td></tr>
                            <?php else: ?>
                                <?php foreach ($fast_movers as $fm): ?>
                                    <tr>
                                        <td class="fw-bold"><?php echo htmlspecialchars($fm['name_ur'] ?: $fm['name_en']); ?></td>
                                        <td class="text-center"><?php echo number_format($fm['sold_qty'], 2); ?></td>
                                        <td class="text-center small text-muted"><?php echo number_format($fm['current_stock'], 2) . ' ' . $fm['unit_symbol']; ?></td>
                                        <td class="text-end fw-bold text-success"><?php echo format_currency($fm['sold_rev']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Dead Stock Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold mb-0 text-danger"><i class="bi bi-hourglass-split me-1"></i> منتخب مدت میں بغیر فروخت اسٹاک (Dead / Slow-Moving Stock)</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light small">
                    <tr>
                        <th>پراڈکٹ</th>
                        <th class="text-center">موجودہ اسٹاک</th>
                        <th class="text-end">قیمت خرید</th>
                        <th class="text-end fw-bold text-danger">منجمد سرمایہ (Tied Capital)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dead_stock)): ?>
                        <tr><td colspan="4" class="text-center py-4 text-muted">اس مدت میں تمام اسٹاک اشیاء فروخت ہوئیں!</td></tr>
                    <?php else: ?>
                        <?php foreach ($dead_stock as $ds): ?>
                            <tr>
                                <td class="fw-bold"><?php echo htmlspecialchars($ds['name_ur'] ?: $ds['name_en']); ?></td>
                                <td class="text-center"><?php echo number_format($ds['current_stock'], 2) . ' ' . $ds['unit_symbol']; ?></td>
                                <td class="text-end text-muted"><?php echo format_currency($ds['purchase_price']); ?></td>
                                <td class="text-end fw-bold text-danger"><?php echo format_currency($ds['tied_value']); ?></td>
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
