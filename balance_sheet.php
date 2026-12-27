<?php
// balance_sheet.php - Business Balance Sheet & Trial Position (Assets vs Liabilities)
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();
require_role(['admin', 'accountant', 'manager']);

// 1. Financial Accounts (Cash, Banks, Wallets)
$accounts = db_fetch_all("SELECT id, account_name, account_type, current_balance FROM accounts WHERE status = 'active' ORDER BY account_type ASC, id ASC");
$total_cash_banks = 0.0;
foreach ($accounts as $a) {
    $total_cash_banks += (float)$a['current_balance'];
}

// 2. Inventory / Stock Valuation (at purchase_price)
$stock_stat = db_fetch_one("SELECT COUNT(*) AS item_count,
    COALESCE(SUM(CASE WHEN current_stock > 0 THEN current_stock * purchase_price ELSE 0 END), 0) AS stock_value
    FROM products WHERE status = 'active'");
$stock_value = $stock_stat ? (float)$stock_stat['stock_value'] : 0.0;
$stock_items_count = $stock_stat ? (int)$stock_stat['item_count'] : 0;

// 3. Customer Receivables (Active non-dead customers) & Customer Advances
$has_is_dead = (bool)db_fetch_one("SHOW COLUMNS FROM customers LIKE 'is_dead'");
if (!$has_is_dead && ($conn instanceof SqliteMysqliConn)) {
    $cols = db_fetch_all('PRAGMA table_info("customers")');
    foreach ($cols as $c) {
        if (($c['name'] ?? '') === 'is_dead') { $has_is_dead = true; break; }
    }
}
$dead_cond_active = $has_is_dead ? "AND is_dead = 0" : "";
$dead_cond_only   = $has_is_dead ? "AND is_dead = 1" : "AND 1 = 0";

$cust_rec_row = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(current_balance), 0) AS total
    FROM customers WHERE status = 'active' $dead_cond_active AND current_balance > 0");
$active_receivables = $cust_rec_row ? (float)$cust_rec_row['total'] : 0.0;
$active_rec_count   = $cust_rec_row ? (int)$cust_rec_row['cnt'] : 0;

$cust_adv_row = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(ABS(current_balance)), 0) AS total
    FROM customers WHERE status = 'active' $dead_cond_active AND current_balance < 0");
$customer_advances = $cust_adv_row ? (float)$cust_adv_row['total'] : 0.0;

// Dead / Bad Debt Accounts (excluded from Active Assets)
$dead_row = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(current_balance), 0) AS total
    FROM customers WHERE status = 'active' $dead_cond_only");
$dead_total = $dead_row ? (float)$dead_row['total'] : 0.0;
$dead_count = $dead_row ? (int)$dead_row['cnt'] : 0;

// 4. Supplier Payables & Supplier Advances
$supp_pay_row = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(current_balance), 0) AS total
    FROM suppliers WHERE status = 'active' AND current_balance > 0");
$supplier_payables = $supp_pay_row ? (float)$supp_pay_row['total'] : 0.0;
$supplier_pay_count = $supp_pay_row ? (int)$supp_pay_row['cnt'] : 0;

$supp_adv_row = db_fetch_one("SELECT COUNT(*) AS cnt, COALESCE(SUM(ABS(current_balance)), 0) AS total
    FROM suppliers WHERE status = 'active' AND current_balance < 0");
$supplier_advances = $supp_adv_row ? (float)$supp_adv_row['total'] : 0.0;
$supplier_adv_count = $supp_adv_row ? (int)$supp_adv_row['cnt'] : 0;

// 5. Totals
$total_assets = $total_cash_banks + $stock_value + $active_receivables + $supplier_advances;
$total_liabilities = $supplier_payables + $customer_advances;
$net_equity = $total_assets - $total_liabilities;

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="report-print-area">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-scale text-success me-2"></i>
            بیلنس شیٹ و کاروباری توازن (Balance Sheet)
        </h4>
        <div class="text-muted small">
            کاروبار کے کل اثاثے (کیش، بینک، اسٹاک، وصولیاں) بمقابلہ واجبات (سپلائرز ادائیگیاں) اور خالص مالیت
        </div>
    </div>
    <div class="d-flex gap-2 d-print-none">
        <button onclick="printSection('report-print-area','بیلنس شیٹ')" class="btn btn-outline-secondary fw-semibold">
            <i class="bi bi-printer me-1"></i> بیلنس شیٹ پرنٹ
        </button>
    </div>
</div>

<!-- Top KPI Cards -->
<div class="row g-3 mb-4">
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100 bg-primary-subtle text-primary-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">کل اثاثے (Total Assets)</div>
                <h4 class="fw-bold mb-0 mt-1"><?php echo format_currency($total_assets); ?></h4>
                <div class="small text-muted mt-1">کیش/بینک + اسٹاک + وصولیاں</div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100 bg-danger-subtle text-danger-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">کل واجبات (Total Liabilities)</div>
                <h4 class="fw-bold mb-0 mt-1"><?php echo format_currency($total_liabilities); ?></h4>
                <div class="small text-muted mt-1">سپلائرز بقایا: <?php echo $supplier_pay_count; ?></div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100 <?php echo $net_equity >= 0 ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis'; ?>">
            <div class="card-body p-3">
                <div class="small fw-bold">خالص کاروباری مالیت (Net Equity)</div>
                <h4 class="fw-bold mb-0 mt-1"><?php echo format_currency($net_equity); ?></h4>
                <div class="small text-muted mt-1">Assets - Liabilities</div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100 bg-light border">
            <div class="card-body p-3">
                <div class="small fw-bold text-muted">مردہ کھاتہ (Dead Accounts)</div>
                <h4 class="fw-bold mb-0 mt-1 text-dark"><?php echo format_currency($dead_total); ?></h4>
                <div class="small text-muted mt-1"><?php echo $dead_count; ?> کھاتے (ٹرائل بیلنس سے الگ)</div>
            </div>
        </div>
    </div>
</div>

<!-- Detailed Balance Sheet Side by Side -->
<div class="row g-4 mb-4">
    <!-- Left / Right: Assets -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-primary text-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0"><i class="bi bi-plus-circle me-2"></i> اثاثے (Assets — موجودہ مال و وصولیاں)</h6>
                <span class="fw-bold"><?php echo format_currency($total_assets); ?></span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>تفصیل (Asset Account)</th>
                                <th class="text-end">رقم (Amount)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($accounts as $acc): ?>
                                <tr>
                                    <td>
                                        <a href="account_ledger.php?id=<?php echo $acc['id']; ?>" class="text-decoration-none fw-semibold text-dark">
                                            <?php echo htmlspecialchars($acc['account_name']); ?>
                                        </a>
                                        <span class="badge bg-light text-muted border ms-1"><?php echo str_replace('wallet_', '', $acc['account_type']); ?></span>
                                    </td>
                                    <td class="text-end fw-bold <?php echo $acc['current_balance'] < 0 ? 'text-danger' : 'text-success'; ?>">
                                        <?php echo format_currency($acc['current_balance']); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="table-light">
                                <td>
                                    <a href="inventory.php" class="text-decoration-none fw-bold text-dark">
                                        <i class="bi bi-boxes text-primary me-1"></i> موجودہ اسٹاک کی کل مالیت (Stock Valuation)
                                    </a>
                                    <div class="small text-muted"><?php echo $stock_items_count; ?> مصنوعات (قیمتِ خرید کے مطابق)</div>
                                </td>
                                <td class="text-end fw-bold text-primary"><?php echo format_currency($stock_value); ?></td>
                            </tr>
                            <tr>
                                <td>
                                    <a href="customers.php?filter_balance=due" class="text-decoration-none fw-bold text-dark">
                                        <i class="bi bi-people text-success me-1"></i> گاہکوں سے قابلِ وصول ادھار (Active Receivables)
                                    </a>
                                    <div class="small text-muted"><?php echo $active_rec_count; ?> فعال گاہک (مردہ کھاتہ شامل نہیں)</div>
                                </td>
                                <td class="text-end fw-bold text-success"><?php echo format_currency($active_receivables); ?></td>
                            </tr>
                            <?php if ($supplier_advances > 0): ?>
                            <tr>
                                <td>
                                    <a href="suppliers.php" class="text-decoration-none fw-bold text-dark">
                                        <i class="bi bi-truck text-info me-1"></i> سپلائرز کے پاس ایڈوانس رقم (Supplier Advances)
                                    </a>
                                    <div class="small text-muted"><?php echo $supplier_adv_count; ?> سپلائرز</div>
                                </td>
                                <td class="text-end fw-bold text-info"><?php echo format_currency($supplier_advances); ?></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                        <tfoot class="table-primary fw-bold">
                            <tr>
                                <td>کل اثاثے (Total Assets)</td>
                                <td class="text-end fs-5"><?php echo format_currency($total_assets); ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Liabilities & Net Equity -->
    <div class="col-12 col-lg-6">
        <div class="card border-0 shadow-sm rounded-3 h-100">
            <div class="card-header bg-danger text-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0"><i class="bi bi-dash-circle me-2"></i> واجبات و خالص مالیت (Liabilities & Equity)</h6>
                <span class="fw-bold"><?php echo format_currency($total_assets); ?></span>
            </div>
            <div class="card-body p-0 d-flex flex-column justify-content-between">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>تفصیل (Liability / Equity)</th>
                                <th class="text-end">رقم (Amount)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td>
                                    <a href="suppliers.php" class="text-decoration-none fw-bold text-dark">
                                        <i class="bi bi-truck text-danger me-1"></i> سپلائرز کو واجب الادا بقایا (Supplier Payables)
                                    </a>
                                    <div class="small text-muted"><?php echo $supplier_pay_count; ?> سپلائرز</div>
                                </td>
                                <td class="text-end fw-bold text-danger"><?php echo format_currency($supplier_payables); ?></td>
                            </tr>
                            <?php if ($customer_advances > 0): ?>
                            <tr>
                                <td>
                                    <a href="customers.php" class="text-decoration-none fw-bold text-dark">
                                        <i class="bi bi-person-check text-warning me-1"></i> گاہکوں کی ایڈوانس جمع رقم (Customer Advances)
                                    </a>
                                </td>
                                <td class="text-end fw-bold text-danger"><?php echo format_currency($customer_advances); ?></td>
                            </tr>
                            <?php endif; ?>
                            <tr class="table-light fw-bold">
                                <td>کل واجبات (Total Liabilities)</td>
                                <td class="text-end text-danger"><?php echo format_currency($total_liabilities); ?></td>
                            </tr>
                            <tr class="table-success fw-bold">
                                <td class="text-success">
                                    خالص کاروباری مالیت / سرمایہ (Net Business Equity)
                                    <div class="small fw-normal text-muted">Total Assets - Total Liabilities</div>
                                </td>
                                <td class="text-end fs-5 text-success"><?php echo format_currency($net_equity); ?></td>
                            </tr>
                        </tbody>
                        <tfoot class="table-secondary fw-bold">
                            <tr>
                                <td>کل میزان (Liabilities + Equity)</td>
                                <td class="text-end fs-5"><?php echo format_currency($total_liabilities + $net_equity); ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <?php if ($dead_count > 0): ?>
                <div class="p-3 border-top bg-light d-flex justify-content-between align-items-center">
                    <div class="small">
                        <strong><i class="bi bi-archive me-1"></i> مردہ کھاتہ (Dead / Bad Debts):</strong>
                        <?php echo $dead_count; ?> گاہک (<?php echo format_currency($dead_total); ?>) — فعال اثاثوں میں شامل نہیں۔
                    </div>
                    <a href="customers.php?filter_balance=dead" class="btn btn-sm btn-outline-dark d-print-none">دیکھیں</a>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
