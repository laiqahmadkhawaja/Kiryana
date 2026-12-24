<?php
// returns.php - Sales Returns & Exchanges Processing
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg = '';
$err = '';
$search_invoice = trim($_GET['invoice_no'] ?? '');
$sale = null;
$sale_items = [];
$matching_sales = [];

if (!empty($search_invoice)) {
    $inv_esc = db_escape($search_invoice);
    $sale = db_fetch_one("SELECT s.*, c.name AS cust_name FROM sales s LEFT JOIN customers c ON s.customer_id = c.id WHERE s.invoice_no = '$inv_esc'");

    if (!$sale) {
        $conds = ["s.invoice_no LIKE '%$inv_esc'", "s.invoice_no LIKE '%$inv_esc%'"];
        if (ctype_digit($search_invoice) && strlen($search_invoice) < 4) {
            $padded = db_escape(str_pad($search_invoice, 4, '0', STR_PAD_LEFT));
            $conds[] = "s.invoice_no LIKE '%-$padded'";
        }
        $where_match = implode(' OR ', $conds);
        $matching_sales = db_fetch_all("SELECT s.*, c.name AS cust_name FROM sales s LEFT JOIN customers c ON s.customer_id = c.id WHERE ($where_match) ORDER BY (s.invoice_no LIKE '%$inv_esc') DESC, s.id DESC LIMIT 10");
        if (!empty($matching_sales)) {
            $sale = $matching_sales[0];
        }
    }

    if ($sale) {
        $sale_items = db_fetch_all("SELECT * FROM sale_items WHERE sale_id = " . $sale['id']);
    } else {
        $err = "Invoice #$search_invoice not found! انوائس نمبر نہیں ملا۔";
    }
}

// Process Return & Optional Exchange Submission (Invoice-based OR Loose/Direct)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['process_return', 'process_loose_return'])) {
    verify_csrf();

    $is_loose = ($_POST['action'] === 'process_loose_return');
    $sale_id = $is_loose ? 0 : (int)($_POST['sale_id'] ?? 0);
    $return_items = $_POST['return_items'] ?? [];
    $loose_returns = $_POST['loose_returns'] ?? [];
    $replace_items = $_POST['replace_items'] ?? [];
    $refund_type = $_POST['refund_type'] ?? 'cash'; // cash or credit_khata
    $account_id = (int)($_POST['account_id'] ?? 1);
    $reason = trim($_POST['reason'] ?? '');
    $loose_customer_id = (int)($_POST['customer_id'] ?? 0);

    $sale_record = null;
    if (!$is_loose) {
        $sale_record = db_fetch_one("SELECT * FROM sales WHERE id = $sale_id");
        if (!$sale_record) {
            $err = "Sale record missing! بل ریکارڈ نہیں ملا۔";
        }
    }

    if (empty($err)) {
        $total_refund = 0.00;
        $items_to_return = [];

        if ($is_loose) {
            foreach ($loose_returns as $lr) {
                $pid = (int)($lr['product_id'] ?? 0);
                $rqty = (float)($lr['qty'] ?? 0);
                $uprice = (float)($lr['price'] ?? 0);
                if ($pid > 0 && $rqty > 0) {
                    $p_info = db_fetch_one("SELECT purchase_price FROM products WHERE id = $pid");
                    $rcost = $p_info ? (float)$p_info['purchase_price'] : 0.00;
                    $line_sub = round($rqty * $uprice, 2);
                    $total_refund += $line_sub;
                    $items_to_return[] = [
                        'product_id' => $pid,
                        'qty' => $rqty,
                        'unit_price' => $uprice,
                        'cost_price' => $rcost,
                        'subtotal' => $line_sub
                    ];
                }
            }
        } else {
            foreach ($return_items as $product_id => $item_data) {
                $ret_qty = (float)($item_data['qty'] ?? 0);
                if ($ret_qty > 0) {
                    $unit_price = (float)$item_data['price'];
                    $cost_price = (float)$item_data['cost'];
                    $line_subtotal = round($ret_qty * $unit_price, 2);
                    $total_refund += $line_subtotal;

                    $items_to_return[] = [
                        'product_id' => (int)$product_id,
                        'qty' => $ret_qty,
                        'unit_price' => $unit_price,
                        'cost_price' => $cost_price,
                        'subtotal' => $line_subtotal
                    ];
                }
            }
        }

        // Collect optional replacement items
        $total_replace = 0.00;
        $items_to_replace = [];
        foreach ($replace_items as $ri) {
            $pid = (int)($ri['product_id'] ?? 0);
            $rqty = (float)($ri['qty'] ?? 0);
            $uprice = (float)($ri['price'] ?? 0);
            if ($pid > 0 && $rqty > 0) {
                $line_sub = round($rqty * $uprice, 2);
                $total_replace += $line_sub;
                $items_to_replace[] = [
                    'product_id' => $pid,
                    'qty' => $rqty,
                    'unit_price' => $uprice,
                    'subtotal' => $line_sub
                ];
            }
        }

        $total_refund = round($total_refund, 2);
        $total_replace = round($total_replace, 2);
        $cust_id = $is_loose ? $loose_customer_id : (int)$sale_record['customer_id'];

        if (empty($items_to_return)) {
            $err = "Please enter return quantity for at least one item! برائے مہربانی واپس کی جانے والی مقدار درج کریں۔";
        } elseif ($refund_type === 'credit_khata' && $cust_id <= 0) {
            $err = "Walk-in customers cannot use Khata Credit! عام خریدار کے لیے کھاتہ ایڈجسٹمنٹ ممکن نہیں، کیش منتخب کریں۔";
        } else {
            $conn->begin_transaction();
            try {
                $user_id = (int)$_SESSION['user_id'];
                $return_no = 'RET-' . date('Ymd-His');
                $inv_no = $is_loose ? 'LOOSE' : $sale_record['invoice_no'];
                $inv_esc = db_escape($inv_no);
                $reason_full = $reason;
                if (!empty($items_to_replace)) {
                    $reason_full = trim(($reason ? $reason . ' | ' : '') . "Exchange/Replace (New Items: Rs. " . number_format($total_replace, 2) . ")");
                }
                $reason_esc = db_escape($reason_full);

                // 1. Insert into sales_returns
                $sql_ret = "INSERT INTO sales_returns (return_no, sale_id, invoice_no, customer_id, refund_type, account_id, total_refund, reason, created_by) 
                            VALUES ('$return_no', $sale_id, '$inv_esc', $cust_id, '$refund_type', $account_id, $total_refund, '$reason_esc', $user_id)";
                if (!$conn->query($sql_ret)) {
                    throw new Exception("Error saving return: " . $conn->error);
                }
                $ret_id = $conn->insert_id;

                // 2. Process returned items, restock inventory, stock ledger
                foreach ($items_to_return as $it) {
                    $pid = $it['product_id'];
                    $rqty = $it['qty'];
                    $rprice = $it['unit_price'];
                    $rcost = $it['cost_price'];
                    $rsub = $it['subtotal'];

                    $conn->query("INSERT INTO sales_return_items (return_id, product_id, quantity, unit_price, cost_price, subtotal) 
                                  VALUES ($ret_id, $pid, $rqty, $rprice, $rcost, $rsub)");

                    $p_meta = db_fetch_one("SELECT conversion_factor FROM products WHERE id = $pid");
                    $conv = $p_meta ? (float)($p_meta['conversion_factor'] ?? 1) : 1;
                    if ($conv <= 0) $conv = 1;
                    $restock_qty = $rqty * $conv;

                    $conn->query("UPDATE products SET current_stock = current_stock + $restock_qty WHERE id = $pid");

                    $p_row = db_fetch_one("SELECT current_stock FROM products WHERE id = $pid");
                    $new_stock = $p_row ? (float)$p_row['current_stock'] : 0;

                    $stk_note = $is_loose ? "Loose Item Return #$return_no" : "Sale Return from Inv #$inv_esc";
                    $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_in, balance_after, cost_price, sale_price, notes, created_by) 
                                  VALUES ($pid, 'sale_return', $ret_id, '$return_no', $restock_qty, $new_stock, $rcost, $rprice, '$stk_note', $user_id)");

                    if (!$is_loose && $sale_id > 0) {
                        $conn->query("UPDATE sale_items SET returned_qty = returned_qty + $rqty WHERE sale_id = $sale_id AND product_id = $pid");
                    }
                }

                // 3. Process Replacement / Exchange Items (if any)
                $exc_invoice_no = '';
                if (!empty($items_to_replace)) {
                    $shift = get_active_shift();
                    $shift_id = $shift ? (int)$shift['id'] : 0;
                    $exc_invoice_no = generate_invoice_no('EXC-');
                    $cust_name = 'Walk-in Customer';
                    $cust_type = 'retail';
                    if ($cust_id > 0) {
                        $c_row = db_fetch_one("SELECT name, customer_type FROM customers WHERE id = $cust_id");
                        if ($c_row) {
                            $cust_name = $c_row['name'];
                            $cust_type = $c_row['customer_type'];
                        }
                    }
                    $c_name_esc = db_escape($cust_name);
                    $net_diff = round($total_replace - $total_refund, 2);
                    $exc_paid = ($net_diff > 0 && $refund_type === 'credit_khata') ? $total_refund : $total_replace;
                    $exc_bal = max(0, round($total_replace - $exc_paid, 2));
                    $exc_sale_type = $exc_bal > 0 ? 'split' : 'cash';

                    $conn->query("INSERT INTO sales (invoice_no, shift_id, customer_id, customer_name, customer_type, sale_type, subtotal, discount_amount, tax_amount, grand_total, paid_amount, balance_amount, change_amount, payment_account_id, payment_method, status, notes, created_by, created_at) 
                                  VALUES ('$exc_invoice_no', $shift_id, $cust_id, '$c_name_esc', '$cust_type', '$exc_sale_type', $total_replace, 0.00, 0.00, $total_replace, $exc_paid, $exc_bal, 0.00, $account_id, 'Exchange', 'completed', 'Exchange for Return #$return_no', $user_id, NOW())");
                    $exc_sale_id = $conn->insert_id;

                    foreach ($items_to_replace as $ri) {
                        $pid = $ri['product_id'];
                        $p_info = db_fetch_one("SELECT p.name_ur, p.name_en, p.purchase_price, p.conversion_factor, u.symbol AS unit_symbol
                                                FROM products p LEFT JOIN units u ON p.unit_id = u.id WHERE p.id = $pid");
                        if (!$p_info) continue;
                        $pname = db_escape($p_info['name_ur'] ?: $p_info['name_en']);
                        $uname = db_escape($p_info['unit_symbol'] ?? '');
                        $cost = (float)$p_info['purchase_price'];
                        $conv = (float)($p_info['conversion_factor'] ?? 1);
                        if ($conv <= 0) $conv = 1;
                        $deduct_qty = $ri['qty'] * $conv;

                        $conn->query("INSERT INTO sale_items (sale_id, product_id, product_name, unit_name, quantity, unit_price, cost_price, discount, subtotal) 
                                      VALUES ($exc_sale_id, $pid, '$pname', '$uname', {$ri['qty']}, {$ri['unit_price']}, $cost, 0.00, {$ri['subtotal']})");
                        $conn->query("UPDATE products SET current_stock = current_stock - $deduct_qty WHERE id = $pid");

                        $stk_after_row = db_fetch_one("SELECT current_stock FROM products WHERE id = $pid");
                        $new_stk = $stk_after_row ? (float)$stk_after_row['current_stock'] : 0;
                        $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_out, balance_after, cost_price, sale_price, notes, created_by) 
                                      VALUES ($pid, 'sale', $exc_sale_id, '$exc_invoice_no', $deduct_qty, $new_stk, $cost, {$ri['unit_price']}, 'Exchange Sale #$exc_invoice_no (Return #$return_no)', $user_id)");
                    }
                }

                // 4. Process Net Cash / Khata Settlement
                $net_cash_change = round($total_replace - $total_refund, 2); // +ve = customer pays shop, -ve = shop refunds customer
                if ($refund_type === 'cash') {
                    if ($net_cash_change != 0) {
                        $conn->query("UPDATE accounts SET current_balance = current_balance + ($net_cash_change) WHERE id = $account_id");
                        $shift = get_active_shift();
                        if ($shift && $account_id == 1) {
                            $conn->query("UPDATE shifts SET cash_sales = cash_sales + ($net_cash_change) WHERE id = " . $shift['id']);
                        }
                    }
                } elseif ($refund_type === 'credit_khata' && $cust_id > 0) {
                    if ($net_cash_change < 0) {
                        $credit_amt = abs($net_cash_change);
                        $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_id, reference_no, debit, credit, balance_after, account_id, notes, created_by) 
                                      VALUES ($cust_id, 'sale_return', $ret_id, '$return_no', 0.00, $credit_amt, 0.00, $account_id, 'Return Credit - $inv_esc', $user_id)");
                    } elseif ($net_cash_change > 0) {
                        $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_id, reference_no, debit, credit, balance_after, account_id, notes, created_by) 
                                      VALUES ($cust_id, 'sale', $ret_id, '$exc_invoice_no', $net_cash_change, 0.00, 0.00, $account_id, 'Exchange Difference - $exc_invoice_no', $user_id)");
                    }
                    recalculate_customer_ledger($cust_id);
                }

                log_audit(
                    !empty($items_to_replace) ? "Sale Return & Exchange" : ($is_loose ? "Loose Sale Return" : "Sale Return"),
                    "sales_returns",
                    $ret_id,
                    "Return #$return_no, Returned: $total_refund, Replaced: $total_replace, Net: $net_cash_change"
                );

                $conn->commit();
                if (!empty($items_to_replace)) {
                    if ($net_cash_change > 0) {
                        $msg = "تبدیلی مکمل ہو گئی! واپسی: " . format_currency($total_refund) . " | نئی اشیاء: " . format_currency($total_replace) . " | گاہک سے وصول: " . format_currency($net_cash_change);
                    } elseif ($net_cash_change < 0) {
                        $msg = "تبدیلی مکمل ہو گئی! واپسی: " . format_currency($total_refund) . " | نئی اشیاء: " . format_currency($total_replace) . " | گاہک کو واپسی: " . format_currency(abs($net_cash_change));
                    } else {
                        $msg = "برابر تبدیلی مکمل ہو گئی! (" . format_currency($total_refund) . ")";
                    }
                } else {
                    $msg = "Return processed successfully! کل واپسی رقم: " . format_currency($total_refund);
                }
                $sale = null;
                $search_invoice = '';
            } catch (Exception $e) {
                $conn->rollback();
                $err = $e->getMessage();
            }
        }
    }
}

// Past Returns List
$recent_returns = db_fetch_all("SELECT sr.*, c.name AS cust_name, u.full_name AS user_name 
                               FROM sales_returns sr 
                               LEFT JOIN customers c ON sr.customer_id = c.id 
                               LEFT JOIN users u ON sr.created_by = u.id 
                               ORDER BY sr.id DESC LIMIT 20");

$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC");
$all_products = db_fetch_all("SELECT p.id, p.name_ur, p.name_en, p.retail_price, p.current_stock, u.symbol AS unit_symbol 
                              FROM products p LEFT JOIN units u ON p.unit_id = u.id WHERE p.status = 'active' ORDER BY p.name_en ASC");
$all_customers = db_fetch_all("SELECT id, name, phone FROM customers WHERE status = 'active' ORDER BY name ASC");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-arrow-counterclockwise text-danger me-2"></i> سیلز واپسی اور تبدیلی (Sales Returns & Refunds)</h4>
        <div class="text-muted small">گاہک سے خریدا گیا مال واپس لیں، اسٹاک بحال کریں اور رقم واپس یا کھاتہ کریڈٹ کریں</div>
    </div>
    <a href="pos.php" class="btn btn-success fw-bold shadow-sm">
        <i class="bi bi-cart me-1"></i> پی او ایس بلنگ
    </a>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Mode Tabs: Invoice Return vs Loose/Direct Return & Exchange -->
<ul class="nav nav-pills mb-3 gap-2" id="returnModeTabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link <?php echo empty($_GET['loose']) ? 'active' : ''; ?> fw-bold" id="tab-invoice-btn" data-bs-toggle="pill" data-bs-target="#tab-invoice" type="button" role="tab">
            <i class="bi bi-receipt me-1"></i> بل کے ذریعے واپسی / تبدیلی (By Invoice #)
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?php echo !empty($_GET['loose']) ? 'active' : ''; ?> fw-bold" id="tab-loose-btn" data-bs-toggle="pill" data-bs-target="#tab-loose" type="button" role="tab">
            <i class="bi bi-box-seam me-1"></i> بغیر بل کھلا مال واپسی / تبدیلی (Loose Item Return & Exchange)
        </button>
    </li>
</ul>

<div class="tab-content">
<!-- TAB 1: Invoice-based Return & Exchange -->
<div class="tab-pane fade <?php echo empty($_GET['loose']) ? 'show active' : ''; ?>" id="tab-invoice" role="tabpanel">

<!-- Invoice Search Card -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body p-4">
        <form method="GET" action="returns.php" class="row g-2 align-items-center">
            <div class="col-12 col-md-8">
                <label class="form-label fw-bold small">اصل بل نمبر درج کریں (Search Invoice #):</label>
                <div class="input-group input-group-lg">
                    <span class="input-group-text bg-danger text-white"><i class="bi bi-search"></i></span>
                    <input type="text" name="invoice_no" class="form-control" placeholder="مثلاً: INV-20261224-0001 یا صرف آخری نمبر (0001 / 1)" value="<?php echo htmlspecialchars($search_invoice); ?>" required>
                </div>
            </div>
            <div class="col-12 col-md-4 mt-auto">
                <button type="submit" class="btn btn-danger btn-lg fw-bold w-100">
                    <i class="bi bi-arrow-right-circle me-1"></i> بل تلاش کریں (Find Bill)
                </button>
            </div>
        </form>
    </div>
</div>

<?php if (count($matching_sales) > 1): ?>
    <div class="alert alert-info py-2 mb-3">
        <div class="small fw-bold mb-1">ایک سے زیادہ ملتے جلتے بل ملے (دیگر بل منتخب کریں):</div>
        <div class="d-flex flex-wrap gap-1">
            <?php foreach ($matching_sales as $ms): ?>
                <a href="returns.php?invoice_no=<?php echo urlencode($ms['invoice_no']); ?>" class="btn btn-sm <?php echo ($ms['id'] == $sale['id']) ? 'btn-primary' : 'btn-outline-primary'; ?>">
                    #<?php echo htmlspecialchars($ms['invoice_no']); ?> (<?php echo format_date($ms['created_at']); ?> - <?php echo format_currency($ms['grand_total']); ?>)
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($sale): ?>
    <!-- Return Invoice Details & Item Selection -->
    <div class="card border-0 shadow-sm rounded-3 mb-4 border-top border-danger border-4">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <div>
                <h5 class="fw-bold mb-0 text-dark">بل نمبر: #<?php echo $sale['invoice_no']; ?></h5>
                <div class="small text-muted">
                    تاریخ: <?php echo format_datetime($sale['created_at']); ?> | 
                    گاہک: <strong><?php echo htmlspecialchars($sale['customer_name'] ?: 'عام خریدار'); ?></strong> | 
                    کل بل: <strong><?php echo format_currency($sale['grand_total']); ?></strong>
                </div>
            </div>
            <span class="badge bg-success-subtle text-success fs-6">سیل تصدیق شدہ</span>
        </div>
        <div class="card-body p-4">
            <form method="POST" action="returns.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="process_return">
                <input type="hidden" name="sale_id" value="<?php echo $sale['id']; ?>">

                <h6 class="fw-bold mb-3">واپس کی جانے والی اشیاء اور مقدار درج کریں:</h6>

                <div class="table-responsive mb-4">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>پراڈکٹ</th>
                                <th class="text-center">فروخت مقدار</th>
                                <th class="text-center">پہلے سے واپس</th>
                                <th class="text-end">فروخت ریٹ</th>
                                <th style="width: 160px;" class="text-center">واپسی مقدار (Return Qty)</th>
                                <th class="text-end fw-bold" style="width: 140px;">واپسی رقم</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sale_items as $it): 
                                $available_to_return = $it['quantity'] - $it['returned_qty'];
                            ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?php echo htmlspecialchars($it['product_name']); ?></div>
                                        <div class="small text-muted"><?php echo $it['unit_name']; ?></div>
                                    </td>
                                    <td class="text-center fw-bold"><?php echo number_format($it['quantity'], 3); ?></td>
                                    <td class="text-center text-muted"><?php echo number_format($it['returned_qty'], 3); ?></td>
                                    <td class="text-end fw-semibold">Rs. <?php echo number_format($it['unit_price'], 2); ?></td>
                                    <td>
                                        <input type="hidden" name="return_items[<?php echo $it['product_id']; ?>][price]" value="<?php echo $it['unit_price']; ?>">
                                        <input type="hidden" name="return_items[<?php echo $it['product_id']; ?>][cost]" value="<?php echo $it['cost_price']; ?>">
                                        <input type="number" step="0.001" min="0" max="<?php echo $available_to_return; ?>" 
                                               name="return_items[<?php echo $it['product_id']; ?>][qty]" 
                                               id="rqty_<?php echo $it['product_id']; ?>" 
                                               class="form-control form-control-sm text-center fw-bold" 
                                               value="0" oninput="calcReturnLine(<?php echo $it['product_id']; ?>, <?php echo $it['unit_price']; ?>)">
                                    </td>
                                    <td class="text-end fw-bold text-danger">
                                        <span id="rsub_<?php echo $it['product_id']; ?>">Rs. 0.00</span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Optional Replacement / Exchange Section (Invoice) -->
                <div class="card border bg-light mb-4">
                    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold text-primary"><i class="bi bi-arrow-left-right me-1"></i> تبدیلی کی اشیاء (Replace / Exchange with Another Item - Optional)</span>
                        <button type="button" class="btn btn-sm btn-outline-primary fw-bold" onclick="addReplaceRow('invReplaceBody', 'inv')">
                            <i class="bi bi-plus-lg"></i> تبدیلی آئٹم شامل کریں
                        </button>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 45%;">نئی پراڈکٹ (Replacement Item)</th>
                                        <th style="width: 18%;">مقدار (Qty)</th>
                                        <th style="width: 18%;">ریٹ (Rate)</th>
                                        <th style="width: 15%;" class="text-end">میزان</th>
                                        <th style="width: 35px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="invReplaceBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="row g-3 bg-light p-3 rounded-3 border mb-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label fw-bold small">رقم واپسی / ایڈجسٹمنٹ کا طریقہ *</label>
                        <select name="refund_type" class="form-select" id="refundTypeSelect">
                            <option value="cash">کیش واپسی / وصولی (Cash Settlement)</option>
                            <?php if ($sale['customer_id'] > 0): ?>
                                <option value="credit_khata">گاہک کے ادھار کھاتہ میں ایڈجسٹ کریں (Khata)</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="col-12 col-md-4">
                        <label class="form-label fw-bold small">اکاؤنٹ (Cash / Bank)</label>
                        <select name="account_id" class="form-select">
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12 col-md-4">
                        <label class="form-label fw-bold small">واپسی / تبدیلی کی وجہ (Reason)</label>
                        <input type="text" name="reason" class="form-control" placeholder="مثلاً: گاہک کو پسند نہیں آیا، تبدیل کروایا...">
                    </div>
                </div>

                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="text-muted small d-block">کل واپسی: <strong class="text-danger" id="totalRefundDisplay">Rs. 0.00</strong> | نئی اشیاء: <strong class="text-primary" id="invTotalReplaceDisplay">Rs. 0.00</strong></span>
                        <h4 class="fw-bold mb-0 text-danger" id="invNetDisplay">واپسی رقم: Rs. 0.00</h4>
                    </div>
                    <button type="submit" class="btn btn-danger btn-lg fw-bold px-5 shadow-sm" onclick="return confirm('Confirm Return / Exchange? کیا آپ واپسی یا تبدیلی محفوظ کرنا چاہتے ہیں؟');">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> محفوظ کریں (Complete)
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
</div><!-- #tab-invoice -->

<!-- TAB 2: Loose / Direct Item Return & Exchange (Without Invoice) -->
<div class="tab-pane fade <?php echo !empty($_GET['loose']) ? 'show active' : ''; ?>" id="tab-loose" role="tabpanel">
    <div class="card border-0 shadow-sm rounded-3 mb-4 border-top border-primary border-4">
        <div class="card-header bg-white py-3">
            <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-box-seam text-primary me-2"></i> بغیر بل کھلا مال واپسی و تبدیلی (Loose Return & Exchange)</h5>
            <div class="small text-muted">اگر گاہک کے پاس پرانا بل نمبر نہ ہو یا کھلی چیز واپس/تبدیل کروانی ہو تو یہاں درج کریں</div>
        </div>
        <div class="card-body p-4">
            <form method="POST" action="returns.php?loose=1">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="process_loose_return">

                <div class="row g-3 mb-4">
                    <div class="col-12 col-md-4">
                        <label class="form-label fw-bold small">گاہک (Customer)</label>
                        <select name="customer_id" id="looseCustSelect" class="form-select" data-searchable="true">
                            <option value="0">عام خریدار (Walk-in Customer)</option>
                            <?php foreach ($all_customers as $c): ?>
                                <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?> (<?php echo htmlspecialchars($c['phone'] ?: 'No Phone'); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label fw-bold small">ادائیگی / واپسی طریقہ</label>
                        <select name="refund_type" class="form-select">
                            <option value="cash">کیش واپسی / وصولی (Cash)</option>
                            <option value="credit_khata">کھاتہ میں ایڈجسٹ کریں (Khata)</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4">
                        <label class="form-label fw-bold small">اکاؤنٹ (Account)</label>
                        <select name="account_id" class="form-select">
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Returned Loose Items -->
                <div class="card border mb-4">
                    <div class="card-header bg-danger-subtle py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold text-danger"><i class="bi bi-arrow-return-left me-1"></i> واپس کی جانے والی اشیاء (Returned Items)</span>
                        <button type="button" class="btn btn-sm btn-danger fw-bold" onclick="addLooseReturnRow()">
                            <i class="bi bi-plus-lg"></i> آئٹم شامل کریں
                        </button>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 45%;">پراڈکٹ</th>
                                        <th style="width: 18%;">واپسی مقدار (Qty)</th>
                                        <th style="width: 18%;">ریٹ (Rate)</th>
                                        <th style="width: 15%;" class="text-end">میزان</th>
                                        <th style="width: 35px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="looseReturnBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Optional Replacement Items -->
                <div class="card border mb-4">
                    <div class="card-header bg-primary-subtle py-2 d-flex justify-content-between align-items-center">
                        <span class="fw-bold text-primary"><i class="bi bi-arrow-left-right me-1"></i> تبدیلی کی اشیاء (Replacement Items - Optional)</span>
                        <button type="button" class="btn btn-sm btn-primary fw-bold" onclick="addReplaceRow('looseReplaceBody', 'loose')">
                            <i class="bi bi-plus-lg"></i> تبدیلی آئٹم شامل کریں
                        </button>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 45%;">نئی پراڈکٹ (Replacement Item)</th>
                                        <th style="width: 18%;">مقدار (Qty)</th>
                                        <th style="width: 18%;">ریٹ (Rate)</th>
                                        <th style="width: 15%;" class="text-end">میزان</th>
                                        <th style="width: 35px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="looseReplaceBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label fw-bold small">وجہ / تفصیل (Reason / Note)</label>
                    <input type="text" name="reason" class="form-control" placeholder="مثلاً: کھلا آٹا/دال واپسی یا کسی دوسری چیز سے تبدیلی...">
                </div>

                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 bg-light p-3 rounded-3 border">
                    <div>
                        <span class="text-muted small d-block">کل واپسی: <strong class="text-danger" id="looseTotalReturn">Rs. 0.00</strong> | نئی اشیاء: <strong class="text-primary" id="looseTotalReplace">Rs. 0.00</strong></span>
                        <h4 class="fw-bold mb-0 text-danger" id="looseNetDisplay">واپسی رقم: Rs. 0.00</h4>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg fw-bold px-5 shadow-sm" onclick="return confirm('Confirm Loose Return / Exchange? کیا آپ محفوظ کرنا چاہتے ہیں؟');">
                        <i class="bi bi-check-circle-fill me-1"></i> محفوظ کریں (Complete)
                    </button>
                </div>
            </form>
        </div>
    </div>
</div><!-- #tab-loose -->
</div><!-- .tab-content -->

<!-- Recent Returns History Table -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-clock-history me-2"></i> حالیہ سیلز واپسی کی تاریخ (Past Returns)</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>واپسی نمبر (Return #)</th>
                        <th>اصل بل نمبر</th>
                        <th>تاریخ</th>
                        <th>گاہک</th>
                        <th>طریقہ</th>
                        <th class="text-end fw-bold">واپسی رقم</th>
                        <th>وجہ</th>
                        <th>صارف</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recent_returns)): ?>
                        <tr><td colspan="8" class="text-center py-4 text-muted">ابھی تک کوئی سیلز واپسی نہیں ہوئی</td></tr>
                    <?php else: ?>
                        <?php foreach ($recent_returns as $rr): ?>
                            <tr>
                                <td><code><?php echo $rr['return_no']; ?></code></td>
                                <td class="fw-bold text-primary">#<?php echo $rr['invoice_no']; ?></td>
                                <td class="small text-muted"><?php echo format_datetime($rr['created_at']); ?></td>
                                <td><?php echo htmlspecialchars($rr['cust_name'] ?: 'عام خریدار'); ?></td>
                                <td>
                                    <span class="badge <?php echo $rr['refund_type'] == 'cash' ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary'; ?>">
                                        <?php echo $rr['refund_type'] == 'cash' ? 'کیش واپسی' : 'کھاتہ کریڈٹ'; ?>
                                    </span>
                                </td>
                                <td class="text-end fw-bold text-danger fs-6"><?php echo format_currency($rr['total_refund']); ?></td>
                                <td class="small"><?php echo htmlspecialchars($rr['reason'] ?: '-'); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars($rr['user_name'] ?? 'Admin'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
const retProductsData = <?php echo json_encode($all_products); ?>;
let looseRetIdx = 0;
let replaceIdx = 0;

function buildProdOptions() {
    let html = '<option value="">پراڈکٹ منتخب کریں...</option>';
    retProductsData.forEach(p => {
        html += `<option value="${p.id}" data-price="${p.retail_price}">${p.name_ur || p.name_en} (${p.unit_symbol || ''}) - Rs. ${parseFloat(p.retail_price).toFixed(2)}</option>`;
    });
    return html;
}

function addLooseReturnRow() {
    looseRetIdx++;
    const i = looseRetIdx;
    const tbody = document.getElementById('looseReturnBody');
    const tr = document.createElement('tr');
    tr.id = `lr_row_${i}`;
    tr.innerHTML = `
        <td>
            <select name="loose_returns[${i}][product_id]" class="form-select form-select-sm" data-searchable="true" required onchange="onDynProdChange(this, 'lr_price_${i}', calcLooseTotals)">
                ${buildProdOptions()}
            </select>
        </td>
        <td><input type="number" step="0.001" min="0.001" name="loose_returns[${i}][qty]" id="lr_qty_${i}" class="form-control form-control-sm text-center fw-bold" value="1" required oninput="calcLooseTotals()"></td>
        <td><input type="number" step="0.01" min="0" name="loose_returns[${i}][price]" id="lr_price_${i}" class="form-control form-control-sm text-end" value="0.00" required oninput="calcLooseTotals()"></td>
        <td class="text-end fw-bold text-danger"><span id="lr_sub_${i}">Rs. 0.00</span></td>
        <td class="text-center"><button type="button" class="btn btn-sm text-danger p-0 border-0" onclick="document.getElementById('lr_row_${i}').remove(); calcLooseTotals();"><i class="bi bi-trash-fill"></i></button></td>
    `;
    tbody.appendChild(tr);
}

function addReplaceRow(tbodyId, mode) {
    replaceIdx++;
    const i = replaceIdx;
    const tbody = document.getElementById(tbodyId);
    const tr = document.createElement('tr');
    tr.id = `rep_row_${i}`;
    const cbName = mode === 'inv' ? 'calcInvTotals' : 'calcLooseTotals';
    tr.innerHTML = `
        <td>
            <select name="replace_items[${i}][product_id]" class="form-select form-select-sm" data-searchable="true" required onchange="onDynProdChange(this, 'rep_price_${i}', ${cbName})">
                ${buildProdOptions()}
            </select>
        </td>
        <td><input type="number" step="0.001" min="0.001" name="replace_items[${i}][qty]" id="rep_qty_${i}" data-mode="${mode}" class="form-control form-control-sm text-center fw-bold" value="1" required oninput="${cbName}()"></td>
        <td><input type="number" step="0.01" min="0" name="replace_items[${i}][price]" id="rep_price_${i}" class="form-control form-control-sm text-end" value="0.00" required oninput="${cbName}()"></td>
        <td class="text-end fw-bold text-primary"><span id="rep_sub_${i}">Rs. 0.00</span></td>
        <td class="text-center"><button type="button" class="btn btn-sm text-danger p-0 border-0" onclick="document.getElementById('rep_row_${i}').remove(); ${cbName}();"><i class="bi bi-trash-fill"></i></button></td>
    `;
    tbody.appendChild(tr);
}

function onDynProdChange(sel, priceInputId, recalcFn) {
    const opt = sel.options[sel.selectedIndex];
    if (opt && opt.dataset.price) {
        document.getElementById(priceInputId).value = parseFloat(opt.dataset.price).toFixed(2);
    }
    if (typeof recalcFn === 'function') recalcFn();
}

function calcReturnLine(pid, price) {
    const qty = parseFloat(document.getElementById(`rqty_${pid}`).value) || 0;
    const lineTotal = qty * price;
    document.getElementById(`rsub_${pid}`).innerText = 'Rs. ' + lineTotal.toFixed(2);
    calcInvTotals();
}

function calcInvTotals() {
    let totalRet = 0;
    document.querySelectorAll('input[id^="rqty_"]').forEach(inp => {
        const linePid = inp.id.replace('rqty_', '');
        const lineSubText = document.getElementById(`rsub_${linePid}`).innerText.replace('Rs. ', '');
        totalRet += parseFloat(lineSubText) || 0;
    });

    let totalRep = 0;
    document.querySelectorAll('input[id^="rep_qty_"][data-mode="inv"]').forEach(inp => {
        const idx = inp.id.replace('rep_qty_', '');
        const sub = (parseFloat(inp.value) || 0) * (parseFloat(document.getElementById(`rep_price_${idx}`).value) || 0);
        document.getElementById(`rep_sub_${idx}`).innerText = 'Rs. ' + sub.toFixed(2);
        totalRep += sub;
    });

    const retEl = document.getElementById('totalRefundDisplay');
    const repEl = document.getElementById('invTotalReplaceDisplay');
    const netEl = document.getElementById('invNetDisplay');
    if (retEl) retEl.innerText = 'Rs. ' + totalRet.toFixed(2);
    if (repEl) repEl.innerText = 'Rs. ' + totalRep.toFixed(2);
    if (netEl) updateNetLabel(netEl, totalRet, totalRep);
}

function calcLooseTotals() {
    let totalRet = 0;
    document.querySelectorAll('input[id^="lr_qty_"]').forEach(inp => {
        const idx = inp.id.replace('lr_qty_', '');
        const sub = (parseFloat(inp.value) || 0) * (parseFloat(document.getElementById(`lr_price_${idx}`).value) || 0);
        document.getElementById(`lr_sub_${idx}`).innerText = 'Rs. ' + sub.toFixed(2);
        totalRet += sub;
    });

    let totalRep = 0;
    document.querySelectorAll('input[id^="rep_qty_"][data-mode="loose"]').forEach(inp => {
        const idx = inp.id.replace('rep_qty_', '');
        const sub = (parseFloat(inp.value) || 0) * (parseFloat(document.getElementById(`rep_price_${idx}`).value) || 0);
        document.getElementById(`rep_sub_${idx}`).innerText = 'Rs. ' + sub.toFixed(2);
        totalRep += sub;
    });

    document.getElementById('looseTotalReturn').innerText = 'Rs. ' + totalRet.toFixed(2);
    document.getElementById('looseTotalReplace').innerText = 'Rs. ' + totalRep.toFixed(2);
    updateNetLabel(document.getElementById('looseNetDisplay'), totalRet, totalRep);
}

function updateNetLabel(el, totalRet, totalRep) {
    const diff = totalRep - totalRet;
    if (diff > 0.009) {
        el.className = 'fw-bold mb-0 text-success';
        el.innerText = 'گاہک سے مزید وصولی: Rs. ' + diff.toFixed(2);
    } else if (diff < -0.009) {
        el.className = 'fw-bold mb-0 text-danger';
        el.innerText = 'گاہک کو واپسی رقم: Rs. ' + Math.abs(diff).toFixed(2);
    } else {
        el.className = 'fw-bold mb-0 text-primary';
        el.innerText = 'برابر تبدیلی (Rs. 0.00)';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    if (document.getElementById('looseReturnBody')) {
        addLooseReturnRow();
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

