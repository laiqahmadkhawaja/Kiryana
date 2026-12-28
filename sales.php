<?php
// sales.php - Sales Invoices History & Reprint
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg = '';
$err = '';
if (isset($_GET['msg']) && $_GET['msg'] === 'updated') {
    $msg = "Sale invoice updated safely! بل کامیابی سے اپ ڈیٹ ہو گیا۔";
}

// Handle Safe Delete Sale
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_sale') {
    verify_csrf();
    $sale_id = (int)($_POST['sale_id'] ?? 0);

    if ($sale_id > 0) {
        $conn->begin_transaction();
        try {
            $sale = db_fetch_one("SELECT * FROM sales WHERE id = $sale_id FOR UPDATE");
            if (!$sale) {
                throw new Exception("Sale invoice not found! بل نہیں ملا۔");
            }

            // Safety check: block if any sales return exists for this sale
            $ret_chk = db_fetch_one("SELECT id, return_no FROM sales_returns WHERE sale_id = $sale_id LIMIT 1");
            if ($ret_chk) {
                throw new Exception("حذف ممکن نہیں: اس بل پر سیلز واپسی (#" . htmlspecialchars($ret_chk['return_no']) . ") درج ہے۔");
            }

            $invoice_no = $sale['invoice_no'];
            $inv_esc = db_escape($invoice_no);
            $customer_id = (int)$sale['customer_id'];
            $shift_id = (int)$sale['shift_id'];
            $paid_amount = (float)$sale['paid_amount'];
            $change_amount = (float)$sale['change_amount'];
            $pay_acc_id = (int)$sale['payment_account_id'];
            $pay_method = $sale['payment_method'];
            $user_id = (int)$_SESSION['user_id'];

            // 1. Restore stock for each sale item
            $items = db_fetch_all("SELECT * FROM sale_items WHERE sale_id = $sale_id");
            foreach ($items as $it) {
                $pid = (int)$it['product_id'];
                $stk_row = db_fetch_one("SELECT qty_out FROM stock_ledger WHERE reference_id = $sale_id AND transaction_type = 'sale' AND product_id = $pid ORDER BY id DESC LIMIT 1");
                $restore_qty = $stk_row ? (float)$stk_row['qty_out'] : (float)$it['quantity'];
                $cost_price = (float)$it['cost_price'];
                $unit_price = (float)$it['unit_price'];

                if ($restore_qty > 0) {
                    $conn->query("UPDATE products SET current_stock = current_stock + $restore_qty WHERE id = $pid");
                    $p_row = db_fetch_one("SELECT current_stock FROM products WHERE id = $pid");
                    $new_stock = $p_row ? (float)$p_row['current_stock'] : $restore_qty;
                    $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_in, balance_after, cost_price, sale_price, notes, created_by) 
                                  VALUES ($pid, 'sale_return', $sale_id, '$inv_esc', $restore_qty, $new_stock, $cost_price, $unit_price, 'Sale Deleted #$inv_esc', $user_id)");
                }
            }

            // 2. Reverse account balances (split payments or single payment)
            $split_rows = db_fetch_all("SELECT * FROM sale_payments WHERE sale_id = $sale_id");
            if (!empty($split_rows)) {
                foreach ($split_rows as $sp) {
                    $sp_acc = (int)$sp['account_id'];
                    $sp_amt = (float)$sp['amount'];
                    if ($sp_acc > 0 && $sp_amt > 0) {
                        $conn->query("UPDATE accounts SET current_balance = current_balance - $sp_amt WHERE id = $sp_acc");
                    }
                }
                $conn->query("DELETE FROM sale_payments WHERE sale_id = $sale_id");
            } elseif ($paid_amount > 0 && $pay_acc_id > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance - $paid_amount WHERE id = $pay_acc_id");
            }

            // 3. Reverse open shift cash_sales
            if ($shift_id > 0 && $paid_amount > 0 && ($pay_method === 'Cash' || $pay_acc_id === 1)) {
                $conn->query("UPDATE shifts SET cash_sales = GREATEST(0, cash_sales - $paid_amount) WHERE id = $shift_id AND status = 'open'");
            }

            // 4. Reverse customer khata & recalculate balance
            if ($customer_id > 0) {
                $conn->query("DELETE FROM customer_ledger WHERE customer_id = $customer_id AND transaction_type = 'sale' AND reference_id = $sale_id");
                recalculate_customer_ledger($customer_id);
            }

            // 5. Delete sale_items & sales
            $conn->query("DELETE FROM sale_items WHERE sale_id = $sale_id");
            $conn->query("DELETE FROM sales WHERE id = $sale_id");

            log_audit("Delete Sale", "sales", $sale_id, "Invoice: $invoice_no, Total: {$sale['grand_total']}, Customer: $customer_id");
            $conn->commit();
            $msg = "Sale invoice #$invoice_no deleted and stock/accounts/khata restored! بل حذف ہو گیا۔";
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
        }
    }
}

// Search & Filters (default to today's bills when no date filter or search query is given)
$q = trim($_GET['q'] ?? '');
$sale_type = $_GET['sale_type'] ?? '';
$from_date = isset($_GET['from_date']) ? $_GET['from_date'] : (!empty($q) ? '' : date('Y-m-d'));
$to_date = isset($_GET['to_date']) ? $_GET['to_date'] : (!empty($q) ? '' : date('Y-m-d'));

$where = "WHERE 1=1";
$order_by = "s.id DESC";
if (!empty($q)) {
    $q_esc = db_escape($q);
    $extra_pad = '';
    if (ctype_digit($q) && strlen($q) < 4) {
        $padded = db_escape(str_pad($q, 4, '0', STR_PAD_LEFT));
        $extra_pad = " OR s.invoice_no LIKE '%-$padded'";
        $order_by = "(s.invoice_no LIKE '%-$padded') DESC, s.id DESC";
    } else {
        $order_by = "(s.invoice_no LIKE '%$q_esc') DESC, s.id DESC";
    }
    $where .= " AND (s.invoice_no LIKE '%$q_esc%' OR s.customer_name LIKE '%$q_esc%'$extra_pad)";
}
if (!empty($sale_type)) {
    $st_esc = db_escape($sale_type);
    $where .= " AND s.sale_type = '$st_esc'";
}
if (!empty($from_date)) {
    $fd_esc = db_escape($from_date);
    $where .= " AND DATE(s.created_at) >= '$fd_esc'";
}
if (!empty($to_date)) {
    $td_esc = db_escape($to_date);
    $where .= " AND DATE(s.created_at) <= '$td_esc'";
}

$sales = db_fetch_all("SELECT s.*, u.full_name AS cashier_name, a.account_name 
                      FROM sales s 
                      LEFT JOIN users u ON s.created_by = u.id 
                      LEFT JOIN accounts a ON s.payment_account_id = a.id 
                      $where 
                      ORDER BY $order_by LIMIT 100");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-receipt-cutoff text-success me-2"></i> سیلز انوائسز اور بلز (Sales Invoices)</h4>
        <div class="text-muted small">تمام فروخت شدہ بلز، کیش، ادھار اور رسید ری پرنٹ</div>
    </div>
    <div class="d-flex gap-2">
        <a href="pos.php" class="btn btn-success fw-bold shadow-sm">
            <i class="bi bi-cart-plus me-1"></i> نیا بل بنائیں (POS)
        </a>
        <a href="returns.php" class="btn btn-outline-danger fw-semibold">
            <i class="bi bi-arrow-counterclockwise me-1"></i> سیلز واپسی (Returns)
        </a>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Filter Bar -->
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body p-3">
        <form method="GET" action="sales.php" class="row g-2 align-items-center">
            <div class="col-12 col-md-4">
                <input type="text" name="q" class="form-control" placeholder="بل نمبر یا گاہک کا نام تلاش کریں..." value="<?php echo htmlspecialchars($q); ?>">
            </div>
            <div class="col-6 col-md-2">
                <select name="sale_type" class="form-select">
                    <option value="">تمام بل اقسام</option>
                    <option value="cash" <?php echo $sale_type == 'cash' ? 'selected' : ''; ?>>صرف نقد (Cash)</option>
                    <option value="credit" <?php echo $sale_type == 'credit' ? 'selected' : ''; ?>>صرف ادھار (Credit)</option>
                    <option value="split" <?php echo $sale_type == 'split' ? 'selected' : ''; ?>>مخلوط (Split)</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from_date); ?>">
            </div>
            <div class="col-6 col-md-2">
                <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to_date); ?>">
            </div>
            <div class="col-6 col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-primary w-50 fw-semibold"><i class="bi bi-filter"></i> فلٹر</button>
                <a href="sales.php" class="btn btn-outline-secondary w-50">ری سیٹ</a>
            </div>
        </form>
    </div>
</div>

<!-- Sales Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>بل نمبر (Invoice #)</th>
                        <th>تاریخ و وقت</th>
                        <th>گاہک کا نام</th>
                        <th>طریقہ بلنگ</th>
                        <th class="text-end">میزان (Subtotal)</th>
                        <th class="text-end">رعایت (Disc)</th>
                        <th class="text-end fw-bold">کل بل (Grand Total)</th>
                        <th class="text-end text-success fw-bold">وصول (Paid)</th>
                        <th class="text-end text-danger fw-bold">ادھار (Due)</th>
                        <th>کیشیئر</th>
                        <th class="text-center" style="width: 195px;">کارروائی / پرنٹ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($sales)): ?>
                        <tr><td colspan="11" class="text-center py-5 text-muted">کوئی سیلز بل نہیں ملا</td></tr>
                    <?php else: ?>
                        <?php foreach ($sales as $s): ?>
                            <tr>
                                <td>
                                    <span class="fw-bold text-success">#<?php echo $s['invoice_no']; ?></span>
                                </td>
                                <td class="small text-muted"><?php echo format_datetime($s['created_at']); ?></td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($s['customer_name'] ?: 'عام خریدار'); ?></div>
                                </td>
                                <td>
                                    <?php if ($s['sale_type'] == 'cash'): ?>
                                        <span class="badge bg-success-subtle text-success">نقد (Cash)</span>
                                    <?php elseif ($s['sale_type'] == 'credit'): ?>
                                        <span class="badge bg-danger-subtle text-danger">ادھار (Credit)</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis">مخلوط (Split)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-muted small"><?php echo format_currency($s['subtotal']); ?></td>
                                <td class="text-end text-muted small"><?php echo $s['discount_amount'] > 0 ? format_currency($s['discount_amount']) : '-'; ?></td>
                                <td class="text-end fw-bold"><?php echo format_currency($s['grand_total']); ?></td>
                                <td class="text-end text-success fw-bold"><?php echo format_currency($s['paid_amount']); ?></td>
                                <td class="text-end text-danger fw-bold"><?php echo $s['balance_amount'] > 0 ? format_currency($s['balance_amount']) : '-'; ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars($s['cashier_name'] ?? 'Admin'); ?></td>
                                <td class="text-center">
                                    <div class="btn-group btn-group-sm">
                                        <a href="print_invoice.php?id=<?php echo $s['id']; ?>&format=80mm" target="_blank" class="btn btn-outline-success" title="تھرمل رسید پرنٹ">
                                            <i class="bi bi-printer"></i>
                                        </a>
                                        <a href="print_invoice.php?id=<?php echo $s['id']; ?>&format=a4" target="_blank" class="btn btn-outline-primary" title="A4 انوائس">
                                            <i class="bi bi-file-earmark-text"></i>
                                        </a>
                                        <a href="sale_edit.php?id=<?php echo $s['id']; ?>" class="btn btn-outline-secondary" title="ترمیم (Edit)">
                                            <i class="bi bi-pencil-square"></i>
                                        </a>
                                        <a href="returns.php?invoice_no=<?php echo $s['invoice_no']; ?>" class="btn btn-outline-warning" title="واپسی کریں">
                                            <i class="bi bi-arrow-counterclockwise"></i>
                                        </a>
                                        <form method="POST" action="sales.php" class="d-inline" onsubmit="return confirm('کیا آپ واقعی بل #<?php echo htmlspecialchars($s['invoice_no']); ?> حذف کرنا چاہتے ہیں؟ اسٹاک، اکاؤنٹ بیلنس اور گاہک کھاتہ واپس بحال ہو جائے گا۔');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_sale">
                                            <input type="hidden" name="sale_id" value="<?php echo $s['id']; ?>">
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

