<?php
// stock_ledger.php - Item-wise & Global Stock Movement Ledger
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$product_id = (int)($_GET['product_id'] ?? 0);
$tx_type    = trim($_GET['type'] ?? 'all');
$from_date  = trim($_GET['from_date'] ?? '');
$to_date    = trim($_GET['to_date'] ?? '');
$q          = trim($_GET['q'] ?? '');

$products = db_fetch_all("SELECT p.id, p.name_ur, p.name_en, p.current_stock, p.purchase_price, u.symbol AS unit_symbol
                          FROM products p
                          LEFT JOIN units u ON p.unit_id = u.id
                          WHERE p.status = 'active'
                          ORDER BY p.name_ur ASC, p.name_en ASC");

$selected_product = null;
if ($product_id > 0) {
    $selected_product = db_fetch_one("SELECT p.*, u.symbol AS unit_symbol
                                      FROM products p
                                      LEFT JOIN units u ON p.unit_id = u.id
                                      WHERE p.id = $product_id");
}

$where = ["1=1"];
if ($product_id > 0) {
    $where[] = "sl.product_id = $product_id";
}
if ($tx_type !== '' && $tx_type !== 'all') {
    $t_esc = db_escape($tx_type);
    $where[] = "sl.transaction_type = '$t_esc'";
}
if ($from_date !== '') {
    $f_esc = db_escape($from_date);
    $where[] = "DATE(sl.created_at) >= '$f_esc'";
}
if ($to_date !== '') {
    $t_esc2 = db_escape($to_date);
    $where[] = "DATE(sl.created_at) <= '$t_esc2'";
}
if ($q !== '') {
    $q_esc = db_escape($q);
    $where[] = "(sl.reference_no LIKE '%$q_esc%' OR sl.notes LIKE '%$q_esc%' OR p.name_ur LIKE '%$q_esc%' OR p.name_en LIKE '%$q_esc%')";
}

$limit_sql = $product_id > 0 ? "" : "LIMIT 300";
$sql = "SELECT sl.*, p.name_ur, p.name_en, p.purchase_price AS cur_cost, u.symbol AS unit_symbol, us.full_name AS user_name
        FROM stock_ledger sl
        LEFT JOIN products p ON sl.product_id = p.id
        LEFT JOIN units u ON p.unit_id = u.id
        LEFT JOIN users us ON sl.created_by = us.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY sl.created_at DESC, sl.id DESC
        $limit_sql";

$rows = db_fetch_all($sql);

$total_in = 0.0;
$total_out = 0.0;
foreach ($rows as $r) {
    $total_in  += (float)$r['qty_in'];
    $total_out += (float)$r['qty_out'];
}

// Compute exact running stock balance backwards from current_stock when viewing a single product up to today
if ($selected_product && $tx_type === 'all' && $q === '' && $to_date === '') {
    $cursor_stk = (float)$selected_product['current_stock'];
    foreach ($rows as &$r) {
        $r['calc_balance'] = round($cursor_stk, 3);
        $cursor_stk -= ((float)$r['qty_in'] - (float)$r['qty_out']);
    }
    unset($r);
}

$type_labels = [
    'opening'             => ['ابتدائی اسٹاک (Opening)', 'bg-secondary'],
    'purchase'            => ['خریداری (Purchase)', 'bg-primary'],
    'purchase_return'     => ['خریداری واپسی / حذف', 'bg-warning text-dark'],
    'sale'                => ['فروخت (Sale)', 'bg-success'],
    'sale_return'         => ['سیل واپسی / حذف', 'bg-info text-dark'],
    'adjustment_physical' => ['اسٹاک ایڈجسٹمنٹ', 'bg-dark'],
    'adjustment'          => ['اسٹاک ایڈجسٹمنٹ', 'bg-dark'],
    'damage'              => ['نقصان / ٹوٹ پھوٹ', 'bg-danger'],
    'loss'                => ['خسارہ / کمی', 'bg-danger'],
];

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div id="stock-ledger-print">
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-journal-check text-success me-2"></i>
            اسٹاک لیجر (Stock Ledger)
        </h4>
        <div class="text-muted small">
            ہر خریداری، فروخت، واپسی اور ایڈجسٹمنٹ کے ساتھ اسٹاک کی آمد و رفت اور بقایا ریکارڈ
        </div>
    </div>
    <div class="d-flex gap-2 d-print-none">
        <a href="stock_adjust.php" class="btn btn-outline-primary fw-semibold">
            <i class="bi bi-arrow-left-right me-1"></i> اسٹاک ایڈجسٹمنٹ
        </a>
        <button onclick="printSection('stock-ledger-print','اسٹاک لیجر')" class="btn btn-outline-secondary fw-semibold">
            <i class="bi bi-printer me-1"></i> پرنٹ کریں
        </button>
    </div>
</div>

<!-- Filters -->
<div class="card border-0 shadow-sm rounded-3 mb-3 d-print-none">
    <div class="card-body p-3">
        <form method="GET" action="stock_ledger.php" class="row g-2 align-items-end">
            <div class="col-12 col-md-4">
                <label class="form-label small fw-bold mb-1">آئٹم منتخب کریں (Product)</label>
                <select name="product_id" class="form-select" data-searchable="true">
                    <option value="0">تمام آئٹمز (All Products - Recent 300)</option>
                    <?php foreach ($products as $p): ?>
                        <?php $pname = $p['name_ur'] ?: $p['name_en']; ?>
                        <option value="<?php echo (int)$p['id']; ?>" <?php echo $product_id === (int)$p['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($pname . ' (' . number_format((float)$p['current_stock'], 2) . ' ' . ($p['unit_symbol'] ?? '') . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold mb-1">قسم (Type)</label>
                <select name="type" class="form-select">
                    <option value="all" <?php echo $tx_type === 'all' ? 'selected' : ''; ?>>تمام (All)</option>
                    <option value="purchase" <?php echo $tx_type === 'purchase' ? 'selected' : ''; ?>>خریداری (Purchase)</option>
                    <option value="sale" <?php echo $tx_type === 'sale' ? 'selected' : ''; ?>>فروخت (Sale)</option>
                    <option value="sale_return" <?php echo $tx_type === 'sale_return' ? 'selected' : ''; ?>>سیل واپسی</option>
                    <option value="purchase_return" <?php echo $tx_type === 'purchase_return' ? 'selected' : ''; ?>>پرچیز واپسی</option>
                    <option value="adjustment_physical" <?php echo $tx_type === 'adjustment_physical' ? 'selected' : ''; ?>>ایڈجسٹمنٹ</option>
                    <option value="damage" <?php echo $tx_type === 'damage' ? 'selected' : ''; ?>>نقصان (Damage)</option>
                    <option value="opening" <?php echo $tx_type === 'opening' ? 'selected' : ''; ?>>ابتدائی (Opening)</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold mb-1">از تاریخ</label>
                <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from_date); ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-bold mb-1">تا تاریخ</label>
                <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to_date); ?>">
            </div>
            <div class="col-6 col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-primary fw-bold flex-fill">
                    <i class="bi bi-search"></i> تلاش
                </button>
                <a href="stock_ledger.php" class="btn btn-outline-secondary" title="ری سیٹ">
                    <i class="bi bi-arrow-clockwise"></i>
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Summary KPIs -->
<div class="row g-3 mb-3">
    <?php if ($selected_product): ?>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm h-100 bg-primary-subtle text-primary-emphasis">
                <div class="card-body p-3">
                    <div class="small fw-bold">موجودہ اسٹاک (Current Stock)</div>
                    <h4 class="fw-bold mb-0 mt-1">
                        <?php echo number_format((float)$selected_product['current_stock'], 2); ?>
                        <small class="fs-6"><?php echo htmlspecialchars($selected_product['unit_symbol'] ?? ''); ?></small>
                    </h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 shadow-sm h-100 bg-light border">
                <div class="card-body p-3">
                    <div class="small fw-bold text-muted">موجودہ مالیت (Stock Value)</div>
                    <h4 class="fw-bold mb-0 mt-1 text-dark">
                        <?php echo format_currency((float)$selected_product['current_stock'] * (float)$selected_product['purchase_price']); ?>
                    </h4>
                    <div class="small text-muted">ریٹ: <?php echo format_currency($selected_product['purchase_price']); ?></div>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100 bg-success-subtle text-success-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">(+) کل آمد (Total Qty In)</div>
                <h4 class="fw-bold mb-0 mt-1">+<?php echo number_format($total_in, 2); ?></h4>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100 bg-danger-subtle text-danger-emphasis">
            <div class="card-body p-3">
                <div class="small fw-bold">(-) کل اخراج (Total Qty Out)</div>
                <h4 class="fw-bold mb-0 mt-1">-<?php echo number_format($total_out, 2); ?></h4>
            </div>
        </div>
    </div>
</div>

<!-- Ledger Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0 text-dark">
            <i class="bi bi-list-ul me-2"></i>
            <?php if ($selected_product): ?>
                آئٹم لیجر: <?php echo htmlspecialchars($selected_product['name_ur'] ?: $selected_product['name_en']); ?>
            <?php else: ?>
                حالیہ اسٹاک ٹرانزیکشنز
            <?php endif; ?>
            (<?php echo count($rows); ?> اندراجات)
        </h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>تاریخ و وقت</th>
                        <?php if (!$selected_product): ?><th>آئٹم</th><?php endif; ?>
                        <th>قسم</th>
                        <th>حوالہ #</th>
                        <th class="text-end text-success">آمد (In +)</th>
                        <th class="text-end text-danger">اخراج (Out -)</th>
                        <th class="text-end">ریٹ (Cost)</th>
                        <th class="text-end text-primary">بعد ازاں اسٹاک</th>
                        <th>تفصیل</th>
                        <th>صارف</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="<?php echo $selected_product ? 9 : 10; ?>" class="text-center py-5 text-muted">
                                منتخب فلٹر کے مطابق کوئی اسٹاک ریکارڈ موجود نہیں ہے۔
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                            <?php
                            $tinfo = $type_labels[$r['transaction_type']] ?? [$r['transaction_type'], 'bg-secondary'];
                            $bal_disp = isset($r['calc_balance']) ? $r['calc_balance'] : (float)$r['balance_after'];
                            $pname = $r['name_ur'] ?: ($r['name_en'] ?: ('#' . $r['product_id']));
                            $ref_link = '';
                            if ($r['transaction_type'] === 'sale' && (int)$r['reference_id'] > 0) {
                                $ref_link = 'sale_edit.php?id=' . (int)$r['reference_id'];
                            } elseif ($r['transaction_type'] === 'purchase' && (int)$r['reference_id'] > 0) {
                                $ref_link = 'purchase_create.php?edit_id=' . (int)$r['reference_id'];
                            }
                            ?>
                            <tr>
                                <td class="small text-muted text-nowrap"><?php echo format_datetime($r['created_at']); ?></td>
                                <?php if (!$selected_product): ?>
                                    <td class="fw-semibold">
                                        <a href="stock_ledger.php?product_id=<?php echo (int)$r['product_id']; ?>" class="text-decoration-none">
                                            <?php echo htmlspecialchars($pname); ?>
                                        </a>
                                    </td>
                                <?php endif; ?>
                                <td><span class="badge <?php echo $tinfo[1]; ?>"><?php echo $tinfo[0]; ?></span></td>
                                <td class="small fw-semibold">
                                    <?php if ($ref_link): ?>
                                        <a href="<?php echo $ref_link; ?>" class="text-decoration-none"><code><?php echo htmlspecialchars($r['reference_no'] ?: '-'); ?></code></a>
                                    <?php else: ?>
                                        <code><?php echo htmlspecialchars($r['reference_no'] ?: '-'); ?></code>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-bold text-success">
                                    <?php echo (float)$r['qty_in'] > 0 ? '+' . number_format((float)$r['qty_in'], 2) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold text-danger">
                                    <?php echo (float)$r['qty_out'] > 0 ? '-' . number_format((float)$r['qty_out'], 2) : '-'; ?>
                                </td>
                                <td class="text-end small">
                                    <?php echo (float)$r['cost_price'] > 0 ? format_currency($r['cost_price']) : '-'; ?>
                                </td>
                                <td class="text-end fw-bold <?php echo $bal_disp >= 0 ? 'text-primary' : 'text-danger'; ?>">
                                    <?php echo number_format($bal_disp, 2); ?>
                                    <small class="text-muted fw-normal"><?php echo htmlspecialchars($r['unit_symbol'] ?? ''); ?></small>
                                </td>
                                <td class="small text-muted"><?php echo htmlspecialchars($r['notes'] ?? ''); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars($r['user_name'] ?? '-'); ?></td>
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
