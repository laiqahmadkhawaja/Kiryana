<?php
// purchases.php - Purchase Invoices History
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg = '';
$err = '';
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'created') $msg = "Purchase invoice recorded successfully! خریداری بل محفوظ ہو گیا۔";
    elseif ($_GET['msg'] === 'updated') $msg = "Purchase invoice updated safely! خریداری بل اپ ڈیٹ ہو گیا۔";
}

// Handle Safe Delete Purchase
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_purchase') {
    verify_csrf();
    $purchase_id = (int)($_POST['purchase_id'] ?? 0);

    if ($purchase_id > 0) {
        $conn->begin_transaction();
        try {
            $pur = db_fetch_one("SELECT * FROM purchases WHERE id = $purchase_id FOR UPDATE");
            if (!$pur) {
                throw new Exception("Purchase invoice not found! خریداری بل نہیں ملا۔");
            }
            $invoice_no = $pur['invoice_no'];
            $supplier_id = (int)$pur['supplier_id'];
            $paid_amount = (float)$pur['paid_amount'];
            $pay_acc_id = (int)$pur['payment_account_id'];
            $user_id = (int)$_SESSION['user_id'];

            $items = db_fetch_all("SELECT pi.*, p.name_ur, p.name_en, p.current_stock FROM purchase_items pi JOIN products p ON pi.product_id = p.id WHERE pi.purchase_id = $purchase_id");

            // 1. Validate stock won't go negative
            foreach ($items as $it) {
                $pid = (int)$it['product_id'];
                $qty = (float)$it['quantity'];
                $cur_stk = (float)$it['current_stock'];
                if ($cur_stk + 0.0001 < $qty) {
                    $pname = $it['name_ur'] ?: $it['name_en'];
                    throw new Exception("حذف ممکن نہیں: '$pname' کا موجودہ اسٹاک ($cur_stk) خریدی گئی مقدار ($qty) سے کم ہے (کچھ مال فروخت ہو چکا ہے)۔");
                }
            }

            // 2. Reverse stock & log stock_ledger
            foreach ($items as $it) {
                $pid = (int)$it['product_id'];
                $qty = (float)$it['quantity'];
                $unit_price = (float)$it['unit_price'];
                $conn->query("UPDATE products SET current_stock = current_stock - $qty WHERE id = $pid");
                $p_row = db_fetch_one("SELECT current_stock FROM products WHERE id = $pid");
                $new_stock = $p_row ? (float)$p_row['current_stock'] : 0;
                $inv_esc = db_escape($invoice_no);
                $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_out, balance_after, cost_price, notes, created_by) 
                              VALUES ($pid, 'adjustment_physical', $purchase_id, '$inv_esc', $qty, $new_stock, $unit_price, 'Purchase Deleted #$inv_esc', $user_id)");
            }

            // 3. Reverse account & open shift cash supplier payment
            if ($paid_amount > 0 && $pay_acc_id > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance + $paid_amount WHERE id = $pay_acc_id");
                if ($pay_acc_id === 1) {
                    $conn->query("UPDATE shifts SET cash_supplier_payments = GREATEST(0, cash_supplier_payments - $paid_amount) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($pur['created_at']) . "')");
                }
            }

            // 3b. Reverse linked driver/bilty freight payment & expense
            $freight_paid = (float)($pur['freight_paid'] ?? 0);
            $freight_acc = (int)($pur['freight_account_id'] ?? 0);
            if ($freight_paid > 0 && $freight_acc > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance + $freight_paid WHERE id = $freight_acc");
                if ($freight_acc === 1) {
                    $conn->query("UPDATE shifts SET cash_expenses = GREATEST(0, cash_expenses - $freight_paid) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($pur['created_at']) . "')");
                }
            }
            $inv_esc = db_escape($invoice_no);
            $conn->query("DELETE FROM expenses WHERE reference_no = 'BILTY-$inv_esc'");

            // 4. Reverse supplier ledger & recalculate balance
            $conn->query("DELETE FROM supplier_ledger WHERE supplier_id = $supplier_id AND reference_id = $purchase_id AND transaction_type IN ('purchase', 'payment')");
            recalculate_supplier_ledger($supplier_id);

            // 5. Delete purchase items & purchase header
            $conn->query("DELETE FROM purchase_items WHERE purchase_id = $purchase_id");
            $conn->query("DELETE FROM purchases WHERE id = $purchase_id");

            log_audit("Delete Purchase", "purchases", $purchase_id, "Invoice: $invoice_no, Total: {$pur['grand_total']}, Supplier: $supplier_id");
            $conn->commit();
            $msg = "Purchase invoice #$invoice_no deleted and stock/accounts/khata restored! خریداری بل حذف ہو گیا۔";
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
        }
    }
}

// Search & Filters
$q = trim($_GET['q'] ?? '');
$supp_id = (int)($_GET['supplier_id'] ?? 0);
$from_date = $_GET['from_date'] ?? '';
$to_date = $_GET['to_date'] ?? '';

$where = "WHERE 1=1";
$order_by = "p.id DESC";
if (!empty($q)) {
    $q_esc = db_escape($q);
    $extra_pad = '';
    if (ctype_digit($q) && strlen($q) < 4) {
        $padded = db_escape(str_pad($q, 4, '0', STR_PAD_LEFT));
        $extra_pad = " OR p.invoice_no LIKE '%-$padded'";
        $order_by = "(p.invoice_no LIKE '%-$padded') DESC, p.id DESC";
    } else {
        $order_by = "(p.invoice_no LIKE '%$q_esc') DESC, p.id DESC";
    }
    $where .= " AND (p.invoice_no LIKE '%$q_esc%' OR p.supplier_invoice_no LIKE '%$q_esc%' OR s.name LIKE '%$q_esc%'$extra_pad)";
}
if ($supp_id > 0) $where .= " AND p.supplier_id = $supp_id";
if (!empty($from_date)) $where .= " AND p.purchase_date >= '$from_date'";
if (!empty($to_date)) $where .= " AND p.purchase_date <= '$to_date'";

$purchases = db_fetch_all("SELECT p.*, s.name AS supplier_name, s.company_name, u.full_name AS user_name, a.account_name 
                           FROM purchases p 
                           JOIN suppliers s ON p.supplier_id = s.id 
                           LEFT JOIN users u ON p.created_by = u.id 
                           LEFT JOIN accounts a ON p.payment_account_id = a.id 
                           $where 
                           ORDER BY $order_by");

$suppliers = db_fetch_all("SELECT * FROM suppliers WHERE status = 'active' ORDER BY name ASC");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-receipt text-primary me-2"></i> خریداری بلز و انوائسز (Purchase Invoices)</h4>
        <div class="text-muted small">تمام خریداریاں، ادائیگی اور سپلائرز کے بلز</div>
    </div>
    <div class="d-flex gap-2">
        <a href="purchase_create.php" class="btn btn-primary fw-bold shadow-sm">
            <i class="bi bi-plus-circle me-1"></i> نئی خریداری درج کریں (+ Purchase)
        </a>
        <a href="suppliers.php" class="btn btn-outline-secondary">
            <i class="bi bi-truck me-1"></i> سپلائرز کھاتہ
        </a>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Filter Bar -->
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body p-3">
        <form method="GET" action="purchases.php" class="row g-2 align-items-center">
            <div class="col-12 col-md-3">
                <input type="text" name="q" class="form-control" placeholder="بل نمبر (یا آخری نمبر) / سپلائر..." value="<?php echo htmlspecialchars($q); ?>">
            </div>
            <div class="col-12 col-md-3">
                <select name="supplier_id" class="form-select" data-searchable="true">
                    <option value="0">تمام سپلائرز (All Suppliers)</option>
                    <?php foreach ($suppliers as $s): ?>
                        <option value="<?php echo $s['id']; ?>" <?php echo $supp_id == $s['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($s['name']); ?> (<?php echo htmlspecialchars($s['company_name'] ?: 'عام'); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from_date); ?>" placeholder="From Date">
            </div>
            <div class="col-6 col-md-2">
                <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to_date); ?>" placeholder="To Date">
            </div>
            <div class="col-12 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-50 fw-semibold"><i class="bi bi-filter"></i> فلٹر</button>
                <a href="purchases.php" class="btn btn-outline-secondary w-50">ری سیٹ</a>
            </div>
        </form>
    </div>
</div>

<!-- Purchases Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>بل نمبر (Invoice #)</th>
                        <th>سپلائر کا بل #</th>
                        <th>سپلائر نام</th>
                        <th>تاریخ خریداری</th>
                        <th class="text-end">کل رقم (Total)</th>
                        <th class="text-end text-success">ادا شدہ (Paid)</th>
                        <th class="text-end text-danger">بقایا (Due)</th>
                        <th class="text-center">طریقہ</th>
                        <th>صارف</th>
                        <th class="text-center" style="width: 175px;">کارروائی</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($purchases)): ?>
                        <tr><td colspan="10" class="text-center py-5 text-muted">کوئی خریداری ریکارڈ نہیں ہے</td></tr>
                    <?php else: ?>
                        <?php foreach ($purchases as $p): ?>
                            <tr>
                                <td>
                                    <span class="fw-bold text-primary">#<?php echo $p['invoice_no']; ?></span>
                                </td>
                                <td><code><?php echo htmlspecialchars($p['supplier_invoice_no'] ?: '-'); ?></code></td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($p['supplier_name']); ?></div>
                                    <div class="small text-muted"><?php echo htmlspecialchars($p['company_name']); ?></div>
                                </td>
                                <td class="small"><?php echo format_date($p['purchase_date']); ?></td>
                                <td class="text-end fw-bold"><?php echo format_currency($p['grand_total']); ?></td>
                                <td class="text-end text-success fw-bold"><?php echo format_currency($p['paid_amount']); ?></td>
                                <td class="text-end text-danger fw-bold"><?php echo format_currency($p['balance_amount']); ?></td>
                                <td class="text-center">
                                    <span class="badge <?php echo $p['payment_type'] == 'cash' ? 'bg-success' : ($p['payment_type'] == 'credit' ? 'bg-danger' : 'bg-warning text-dark'); ?>">
                                        <?php echo strtoupper($p['payment_type']); ?>
                                    </span>
                                </td>
                                <td class="small text-muted"><?php echo htmlspecialchars($p['user_name'] ?? 'Admin'); ?></td>
                                <td class="text-center">
                                    <div class="btn-group btn-group-sm">
                                        <a href="supplier_ledger.php?id=<?php echo $p['supplier_id']; ?>" class="btn btn-outline-success" title="سپلائر کھاتہ">
                                            <i class="bi bi-journal-text"></i>
                                        </a>
                                        <a href="purchase_create.php?edit_id=<?php echo $p['id']; ?>" class="btn btn-outline-primary" title="ترمیم (Edit)">
                                            <i class="bi bi-pencil-square"></i>
                                        </a>
                                        <form method="POST" action="purchases.php" class="d-inline" onsubmit="return confirm('کیا آپ واقعی خریداری بل #<?php echo htmlspecialchars($p['invoice_no']); ?> حذف کرنا چاہتے ہیں؟ اسٹاک، اکاؤنٹ اور سپلائر کھاتہ واپس بحال ہو جائے گا۔');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_purchase">
                                            <input type="hidden" name="purchase_id" value="<?php echo $p['id']; ?>">
                                            <button type="submit" class="btn btn-outline-danger" title="حذف کریں (Delete)">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

