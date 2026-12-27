<?php
// sale_edit.php - Safe Sale Invoice Editor
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$sale_id = (int)($_GET['id'] ?? $_POST['sale_id'] ?? 0);
$sale = db_fetch_one("SELECT * FROM sales WHERE id = $sale_id");
if (!$sale) {
    die("Sale invoice not found! سیل بل نہیں ملا۔");
}

$existing_return = db_fetch_one("SELECT id, return_no FROM sales_returns WHERE sale_id = $sale_id LIMIT 1");
$msg_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if ($existing_return) {
        $msg_error = "ترمیم ممکن نہیں: اس بل پر سیلز واپسی (#" . htmlspecialchars($existing_return['return_no']) . ") درج ہے۔";
    } else {
        $customer_id = (int)($_POST['customer_id'] ?? 0);
        $customer_type = $_POST['customer_type'] ?? $sale['customer_type'];
        $discount_amount = max(0, round((float)($_POST['discount_amount'] ?? 0), 2));
        $paid_input = max(0, round((float)($_POST['paid_amount'] ?? 0), 2));
        $payment_account_id = (int)($_POST['payment_account_id'] ?? 1);
        $payment_method = trim($_POST['payment_method'] ?? 'Cash');
        $notes = trim($_POST['notes'] ?? '');
        $items = $_POST['items'] ?? [];

        // Recompute subtotal from items
        $subtotal = 0.00;
        $clean_items = [];
        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            $price = (float)($it['unit_price'] ?? 0);
            $item_disc = max(0, (float)($it['discount'] ?? 0));
            if ($pid > 0 && $qty > 0) {
                $row_sub = max(0, round(($qty * $price) - $item_disc, 2));
                $subtotal += $row_sub;
                $clean_items[] = [
                    'product_id' => $pid,
                    'qty' => $qty,
                    'unit_price' => $price,
                    'discount' => $item_disc,
                    'subtotal' => $row_sub
                ];
            }
        }

        $subtotal = round($subtotal, 2);
        $grand_total = max(0, round($subtotal - $discount_amount, 2));

        if (empty($clean_items)) {
            $msg_error = "Please keep at least one item in the sale! کم از کم ایک پراڈکٹ شامل کریں۔";
        } else {
            $change_amount = 0.00;
            $paid_amount = $paid_input;
            $balance_amount = 0.00;
            $sale_type = 'cash';

            if ($paid_input >= $grand_total) {
                $change_amount = round($paid_input - $grand_total, 2);
                $paid_amount = $grand_total;
                $sale_type = 'cash';
            } elseif ($paid_input > 0 && $paid_input < $grand_total) {
                $sale_type = 'split';
                $balance_amount = round($grand_total - $paid_input, 2);
            } else {
                $sale_type = 'credit';
                $balance_amount = $grand_total;
            }

            if ($customer_id <= 0 && ($balance_amount > 0 || $payment_method === 'Customer Credit' || $paid_amount < $grand_total || $sale_type !== 'cash')) {
                $msg_error = "عام خریدار (Walk-in) کو ادھار پر بل جاری نہیں کیا جا سکتا! کھاتہ سے گاہک منتخب کریں یا پوری رقم وصول کریں۔";
            } else {
                $conn->begin_transaction();
                try {
                    $old_sale = db_fetch_one("SELECT * FROM sales WHERE id = $sale_id FOR UPDATE");
                    if (!$old_sale) {
                        throw new Exception("Sale invoice not found!");
                    }
                    $invoice_no = $old_sale['invoice_no'];
                    $inv_esc = db_escape($invoice_no);
                    $old_cust_id = (int)$old_sale['customer_id'];
                    $old_shift_id = (int)$old_sale['shift_id'];
                    $old_paid = (float)$old_sale['paid_amount'];
                    $old_change = (float)$old_sale['change_amount'];
                    $old_acc_id = (int)$old_sale['payment_account_id'];
                    $old_method = $old_sale['payment_method'];
                    $user_id = (int)$_SESSION['user_id'];

                    // 1. Reverse old stock items
                    $old_items = db_fetch_all("SELECT * FROM sale_items WHERE sale_id = $sale_id");
                    foreach ($old_items as $oi) {
                        $pid = (int)$oi['product_id'];
                        $stk_row = db_fetch_one("SELECT qty_out FROM stock_ledger WHERE reference_id = $sale_id AND transaction_type = 'sale' AND product_id = $pid ORDER BY id DESC LIMIT 1");
                        $restore_qty = $stk_row ? (float)$stk_row['qty_out'] : (float)$oi['quantity'];
                        if ($restore_qty > 0) {
                            $conn->query("UPDATE products SET current_stock = current_stock + $restore_qty WHERE id = $pid");
                        }
                    }

                    // 2. Reverse old account balances (split or single)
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
                    } elseif ($old_paid > 0 && $old_acc_id > 0) {
                        $old_net_received = max(0, $old_paid - $old_change);
                        if ($old_net_received > 0) {
                            $conn->query("UPDATE accounts SET current_balance = current_balance - $old_net_received WHERE id = $old_acc_id");
                        }
                    }

                    // 3. Reverse old open shift cash_sales
                    if ($old_shift_id > 0 && $old_paid > 0 && ($old_method === 'Cash' || $old_acc_id === 1)) {
                        $old_cash_added = max(0, $old_paid - $old_change);
                        if ($old_cash_added > 0) {
                            $conn->query("UPDATE shifts SET cash_sales = GREATEST(0, cash_sales - $old_cash_added) WHERE id = $old_shift_id AND status = 'open'");
                        }
                    }

                    // 4. Remove old customer ledger entry for this sale
                    if ($old_cust_id > 0) {
                        $conn->query("DELETE FROM customer_ledger WHERE customer_id = $old_cust_id AND transaction_type = 'sale' AND reference_id = $sale_id");
                        if ($old_cust_id !== $customer_id) {
                            recalculate_customer_ledger($old_cust_id);
                        }
                    }

                    // Determine customer name
                    $customer_name = 'Walk-in Customer';
                    if ($customer_id > 0) {
                        $c_row = db_fetch_one("SELECT name, customer_type FROM customers WHERE id = $customer_id");
                        if ($c_row) {
                            $customer_name = $c_row['name'];
                            $customer_type = $c_row['customer_type'];
                        }
                    }

                    $c_name_esc = db_escape($customer_name);
                    $c_type_esc = db_escape($customer_type);
                    $pm_esc = db_escape($payment_method);
                    $notes_esc = db_escape($notes);

                    // 5. Update sales header & replace sale_items
                    $conn->query("UPDATE sales SET customer_id = $customer_id, customer_name = '$c_name_esc', customer_type = '$c_type_esc',
                                  sale_type = '$sale_type', subtotal = $subtotal, discount_amount = $discount_amount, grand_total = $grand_total,
                                  paid_amount = $paid_amount, balance_amount = $balance_amount, change_amount = $change_amount,
                                  payment_account_id = $payment_account_id, payment_method = '$pm_esc', notes = '$notes_esc'
                                  WHERE id = $sale_id");
                    $conn->query("DELETE FROM sale_items WHERE sale_id = $sale_id");

                    // 6. Insert new items & deduct stock
                    foreach ($clean_items as $ci) {
                        $pid = $ci['product_id'];
                        $p_info = db_fetch_one("SELECT p.name_ur, p.name_en, p.purchase_price, u.symbol AS unit_symbol
                                                FROM products p LEFT JOIN units u ON p.unit_id = u.id WHERE p.id = $pid");
                        if (!$p_info) continue;

                        $pname = db_escape($p_info['name_ur'] ?: $p_info['name_en']);
                        $uname = db_escape($p_info['unit_symbol'] ?? '');
                        $cost = (float)$p_info['purchase_price'];
                        $deduct_qty = $ci['qty'];

                        if (!$conn->query("INSERT INTO sale_items (sale_id, product_id, product_name, unit_name, quantity, unit_price, cost_price, discount, subtotal) 
                                           VALUES ($sale_id, $pid, '$pname', '$uname', {$ci['qty']}, {$ci['unit_price']}, $cost, {$ci['discount']}, {$ci['subtotal']})")) {
                            throw new Exception("Error saving sale item: " . $conn->error);
                        }
                        if (!$conn->query("UPDATE products SET current_stock = current_stock - $deduct_qty WHERE id = $pid")) {
                            throw new Exception("Error updating stock: " . $conn->error);
                        }

                        $stk_after_row = db_fetch_one("SELECT current_stock FROM products WHERE id = $pid");
                        $new_stock = $stk_after_row ? (float)$stk_after_row['current_stock'] : 0;
                        $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_out, balance_after, cost_price, sale_price, notes, created_by) 
                                      VALUES ($pid, 'sale', $sale_id, '$inv_esc', $deduct_qty, $new_stock, $cost, {$ci['unit_price']}, 'Sale Edited #$inv_esc', $user_id)");
                    }

                    // 7. Apply new account balance & open shift
                    if ($paid_amount > 0 && $payment_account_id > 0) {
                        $conn->query("UPDATE accounts SET current_balance = current_balance + $paid_amount WHERE id = $payment_account_id");
                        if ($old_shift_id > 0 && ($payment_method === 'Cash' || $payment_account_id === 1)) {
                            $conn->query("UPDATE shifts SET cash_sales = cash_sales + $paid_amount WHERE id = $old_shift_id AND status = 'open'");
                        }
                    }

                    // 8. Apply new customer ledger entry if balance > 0 & recalculate
                    if ($customer_id > 0) {
                        if ($balance_amount > 0) {
                            $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_id, reference_no, debit, credit, balance_after, account_id, notes, created_by) 
                                          VALUES ($customer_id, 'sale', $sale_id, '$inv_esc', $balance_amount, 0.00, 0.00, $payment_account_id, 'Sale Edited - Inv #$inv_esc', $user_id)");
                        }
                        recalculate_customer_ledger($customer_id);
                    }

                    log_audit("Edit Sale", "sales", $sale_id, "Invoice: $invoice_no, Old Total: {$old_sale['grand_total']} -> New Total: $grand_total");
                    $conn->commit();
                    header("Location: sales.php?msg=updated");
                    exit;
                } catch (Exception $e) {
                    $conn->rollback();
                    $msg_error = $e->getMessage();
                }
            }
        }
    }
}

$sale_items = db_fetch_all("SELECT * FROM sale_items WHERE sale_id = $sale_id ORDER BY id ASC");
$customers = db_fetch_all("SELECT id, name, phone, customer_type, current_balance FROM customers WHERE status = 'active' ORDER BY name ASC");
$products = db_fetch_all("SELECT p.id, p.name_ur, p.name_en, p.retail_price, p.wholesale_price, p.current_stock, u.symbol AS unit_symbol 
                          FROM products p LEFT JOIN units u ON p.unit_id = u.id WHERE p.status = 'active' ORDER BY p.name_en ASC");
$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-pencil-square text-primary me-2"></i>
            سیل بل میں ترمیم کریں (Edit Sale #<?php echo htmlspecialchars($sale['invoice_no']); ?>)
        </h4>
        <div class="text-muted small">اشیاء، مقدار، قیمت، گاہک یا ادائیگی محفوظ طریقے سے اپ ڈیٹ کریں</div>
    </div>
    <a href="sales.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> سیلز لسٹ پر واپس جائیں
    </a>
</div>

<?php if ($existing_return): ?>
    <div class="alert alert-warning">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        اس بل پر سیلز واپسی (<code>#<?php echo htmlspecialchars($existing_return['return_no']); ?></code>) درج ہے، اس لیے اس بل میں ترمیم یا حذف ممکن نہیں ہے۔
    </div>
<?php endif; ?>

<?php if ($msg_error): ?>
    <div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $msg_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<form method="POST" action="sale_edit.php?id=<?php echo $sale_id; ?>" id="saleEditForm">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="sale_id" value="<?php echo $sale_id; ?>">

    <div class="card border-0 shadow-sm rounded-3 mb-3">
        <div class="card-body p-3">
            <div class="row g-3">
                <div class="col-12 col-md-4">
                    <label class="form-label fw-bold small">گاہک (Customer)</label>
                    <select name="customer_id" id="editSaleCust" class="form-select" data-searchable="true">
                        <option value="0" <?php echo (int)$sale['customer_id'] === 0 ? 'selected' : ''; ?>>عام خریدار (Walk-in Cash Customer)</option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?php echo $c['id']; ?>" <?php echo (int)$sale['customer_id'] === (int)$c['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name']); ?> (<?php echo htmlspecialchars($c['phone'] ?: 'No Phone'); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label fw-bold small">طریقہ ادائیگی (Payment Method)</label>
                    <select name="payment_method" id="editSaleMethod" class="form-select">
                        <?php
                        $methods = ['Cash' => 'کیش (Cash)', 'JazzCash' => 'جاز کیش (JazzCash)', 'Easypaisa' => 'ایزی پیسہ (Easypaisa)', 'Bank Transfer' => 'بینک ٹرانسفر (Bank Transfer)', 'Debit Card' => 'کارڈ (Card)', 'Customer Credit' => 'ادھار کھاتہ (Customer Credit)'];
                        foreach ($methods as $val => $label):
                        ?>
                            <option value="<?php echo $val; ?>" <?php echo $sale['payment_method'] === $val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label fw-bold small">جمع کا اکاؤنٹ (Account)</label>
                    <select name="payment_account_id" class="form-select">
                        <?php foreach ($accounts as $acc): ?>
                            <option value="<?php echo $acc['id']; ?>" <?php echo (int)$sale['payment_account_id'] === (int)$acc['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($acc['account_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Items Table -->
    <div class="card border-0 shadow-sm rounded-3 mb-3">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-cart-check me-2"></i> بل کی اشیاء (Sale Items)</h6>
            <button type="button" class="btn btn-sm btn-success fw-bold" onclick="addSaleRow()" <?php echo $existing_return ? 'disabled' : ''; ?>>
                <i class="bi bi-plus-lg"></i> پراڈکٹ شامل کریں
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" id="saleEditTable">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 38%;">پراڈکٹ</th>
                            <th style="width: 14%;">مقدار (Qty)</th>
                            <th style="width: 16%;">قیمت فی اکائی (Rate)</th>
                            <th style="width: 14%;">رعایت (Disc)</th>
                            <th style="width: 15%;" class="text-end">میزان (Total)</th>
                            <th style="width: 35px;"></th>
                        </tr>
                    </thead>
                    <tbody id="saleItemsBody"></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Summary -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-body p-4">
            <div class="row g-4 align-items-center">
                <div class="col-12 col-md-6">
                    <label class="form-label fw-bold small">ریمارکس / نوٹ</label>
                    <textarea name="notes" class="form-control" rows="3"><?php echo htmlspecialchars($sale['notes'] ?? ''); ?></textarea>
                </div>
                <div class="col-12 col-md-6">
                    <div class="p-3 bg-light rounded-3 border">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">میزان (Subtotal):</span>
                            <span class="fw-bold" id="sSubtotal">Rs. 0.00</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-muted">بل رعایت (Discount):</span>
                            <input type="number" step="0.01" min="0" name="discount_amount" id="sDiscount" class="form-control form-control-sm text-end" style="width: 120px;" value="<?php echo htmlspecialchars($sale['discount_amount']); ?>" oninput="calcSaleTotals()">
                        </div>
                        <div class="d-flex justify-content-between border-top pt-2 mb-2">
                            <span class="fw-bold fs-5">کل بل (Grand Total):</span>
                            <span class="fw-bold fs-5 text-primary" id="sGrandTotal">Rs. 0.00</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold text-success">وصول شدہ رقم (Paid):</span>
                            <input type="number" step="0.01" min="0" name="paid_amount" id="sPaidAmount" class="form-control form-control-sm text-end fw-bold text-success fs-6" style="width: 130px;" value="<?php echo htmlspecialchars((float)$sale['paid_amount'] + (float)$sale['change_amount']); ?>" oninput="calcSaleTotals()">
                        </div>
                        <div class="d-flex justify-content-between border-top pt-2">
                            <span class="fw-bold text-danger">ادھار بقایا (Due):</span>
                            <span class="fw-bold text-danger" id="sBalance">Rs. 0.00</span>
                        </div>
                    </div>
                    <div class="mt-3 text-end">
                        <button type="submit" class="btn btn-primary btn-lg fw-bold px-5 shadow-sm" <?php echo $existing_return ? 'disabled' : ''; ?>>
                            <i class="bi bi-check-circle-fill me-1"></i> بل اپ ڈیٹ کریں (Save Changes)
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
const productsList = <?php echo json_encode($products); ?>;
const existingItems = <?php echo json_encode($sale_items); ?>;
let sRowCount = 0;

function addSaleRow(preset = null) {
    sRowCount++;
    const idx = sRowCount;
    const tbody = document.getElementById('saleItemsBody');
    const tr = document.createElement('tr');
    tr.id = `srow_${idx}`;

    let options = '<option value="">پراڈکٹ منتخب کریں...</option>';
    productsList.forEach(p => {
        const sel = preset && Number(preset.product_id) === Number(p.id) ? 'selected' : '';
        options += `<option value="${p.id}" data-price="${p.retail_price}" data-unit="${p.unit_symbol || ''}" ${sel}>${p.name_ur || p.name_en} (${p.unit_symbol || ''})</option>`;
    });

    const qty = preset ? parseFloat(preset.quantity) : 1;
    const rate = preset ? parseFloat(preset.unit_price).toFixed(2) : '0.00';
    const disc = preset ? parseFloat(preset.discount || 0).toFixed(2) : '0.00';

    tr.innerHTML = `
        <td>
            <select name="items[${idx}][product_id]" class="form-select form-select-sm" data-searchable="true" required onchange="onSaleProdChange(${idx}, this)">
                ${options}
            </select>
        </td>
        <td>
            <input type="number" step="0.001" min="0.001" name="items[${idx}][qty]" id="sqty_${idx}" class="form-control form-control-sm fw-bold" value="${qty}" required oninput="calcSaleRow(${idx})">
        </td>
        <td>
            <input type="number" step="0.01" min="0" name="items[${idx}][unit_price]" id="srate_${idx}" class="form-control form-control-sm" value="${rate}" required oninput="calcSaleRow(${idx})">
        </td>
        <td>
            <input type="number" step="0.01" min="0" name="items[${idx}][discount]" id="sdisc_${idx}" class="form-control form-control-sm" value="${disc}" oninput="calcSaleRow(${idx})">
        </td>
        <td class="text-end fw-bold">
            <span id="ssub_${idx}">Rs. 0.00</span>
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-sm text-danger p-0 border-0" onclick="removeSaleRow(${idx})">
                <i class="bi bi-trash-fill"></i>
            </button>
        </td>
    `;
    tbody.appendChild(tr);
    calcSaleRow(idx);
}

function removeSaleRow(idx) {
    const el = document.getElementById(`srow_${idx}`);
    if (el) el.remove();
    calcSaleTotals();
}

function onSaleProdChange(idx, sel) {
    const opt = sel.options[sel.selectedIndex];
    if (opt && opt.value) {
        document.getElementById(`srate_${idx}`).value = parseFloat(opt.dataset.price || 0).toFixed(2);
        calcSaleRow(idx);
    }
}

function calcSaleRow(idx) {
    const qty = parseFloat(document.getElementById(`sqty_${idx}`)?.value) || 0;
    const rate = parseFloat(document.getElementById(`srate_${idx}`)?.value) || 0;
    const disc = parseFloat(document.getElementById(`sdisc_${idx}`)?.value) || 0;
    const sub = Math.max(0, (qty * rate) - disc);
    const subEl = document.getElementById(`ssub_${idx}`);
    if (subEl) subEl.innerText = 'Rs. ' + sub.toFixed(2);
    calcSaleTotals();
}

function calcSaleTotals() {
    let subtotal = 0;
    for (let i = 1; i <= sRowCount; i++) {
        const q = document.getElementById(`sqty_${i}`);
        const r = document.getElementById(`srate_${i}`);
        const d = document.getElementById(`sdisc_${i}`);
        if (q && r) {
            subtotal += Math.max(0, ((parseFloat(q.value) || 0) * (parseFloat(r.value) || 0)) - (parseFloat(d?.value) || 0));
        }
    }
    const disc = parseFloat(document.getElementById('sDiscount').value) || 0;
    const grand = Math.max(0, subtotal - disc);
    const paid = parseFloat(document.getElementById('sPaidAmount').value) || 0;
    const due = Math.max(0, grand - paid);

    document.getElementById('sSubtotal').innerText = 'Rs. ' + subtotal.toFixed(2);
    document.getElementById('sGrandTotal').innerText = 'Rs. ' + grand.toFixed(2);
    document.getElementById('sBalance').innerText = 'Rs. ' + due.toFixed(2);
}

document.addEventListener('DOMContentLoaded', function() {
    if (Array.isArray(existingItems) && existingItems.length > 0) {
        existingItems.forEach(it => addSaleRow(it));
    } else {
        addSaleRow();
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
