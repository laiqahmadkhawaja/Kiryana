<?php
// purchase_create.php - New Purchase Invoice Entry
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg_error = '';
$edit_id = (int)($_GET['edit_id'] ?? $_POST['edit_id'] ?? 0);
$edit_purchase = null;
$edit_items = [];

if ($edit_id > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $edit_purchase = db_fetch_one("SELECT * FROM purchases WHERE id = $edit_id");
    if (!$edit_purchase) {
        die("Purchase invoice not found! خریداری بل نہیں ملا۔");
    }
    $edit_items = db_fetch_all("SELECT * FROM purchase_items WHERE purchase_id = $edit_id ORDER BY id ASC");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (!function_exists('kiryana_column_exists')) {
        require_once __DIR__ . '/config/migrate.php';
    }
    if (!kiryana_column_exists('purchases', 'advance_tax')) {
        run_system_migrations();
    }

    $edit_id = (int)($_POST['edit_id'] ?? 0);
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $supplier_inv_no = trim($_POST['supplier_inv_no'] ?? '');
    $purchase_date = $_POST['purchase_date'] ?? date('Y-m-d');
    $subtotal = (float)($_POST['subtotal'] ?? 0);
    $advance_tax = max(0, round((float)($_POST['advance_tax'] ?? 0), 2));
    $discount = max(0, round((float)($_POST['discount'] ?? 0), 2));
    $freight_rebate = max(0, round((float)($_POST['freight_rebate'] ?? 0), 2));
    $grand_total = max(0, round($subtotal + $advance_tax - $discount - $freight_rebate, 2));
    $paid_amount = max(0, round((float)($_POST['paid_amount'] ?? 0), 2));
    $payment_account_id = (int)($_POST['payment_account_id'] ?? get_default_account_id());
    $bilty_no = trim($_POST['bilty_no'] ?? '');
    $freight_paid = max(0, round((float)($_POST['freight_paid'] ?? 0), 2));
    $freight_account_id = (int)($_POST['freight_account_id'] ?? get_default_account_id());
    $notes = trim($_POST['notes'] ?? '');
    $items = $_POST['items'] ?? [];

    if ($supplier_id <= 0) {
        $msg_error = "Please select a supplier! سپلائر منتخب کریں۔";
    } elseif (empty($items)) {
        $msg_error = "Please add at least one product to purchase! خریداری کے لیے اشیاء شامل کریں۔";
    } else {
        $balance_amount = max(0, $grand_total - $paid_amount);
        $payment_type = $paid_amount >= $grand_total ? 'cash' : ($paid_amount > 0 ? 'partial' : 'credit');
        $user_id = (int)$_SESSION['user_id'];

        $conn->begin_transaction();
        try {
            $s_inv_esc = db_escape($supplier_inv_no);
            $notes_esc = db_escape($notes);
            $date_esc = db_escape($purchase_date);

            if ($edit_id > 0) {
                $old_p = db_fetch_one("SELECT * FROM purchases WHERE id = $edit_id FOR UPDATE");
                if (!$old_p) {
                    throw new Exception("Purchase invoice not found! خریداری بل نہیں ملا۔");
                }
                $invoice_no = $old_p['invoice_no'];
                $inv_esc = db_escape($invoice_no);
                $old_supp_id = (int)$old_p['supplier_id'];
                $old_paid = (float)$old_p['paid_amount'];
                $old_acc_id = (int)$old_p['payment_account_id'];
                $old_items = db_fetch_all("SELECT * FROM purchase_items WHERE purchase_id = $edit_id");

                // Compute net stock delta per product so we prevent negative stock
                $stock_delta = [];
                foreach ($old_items as $oi) {
                    $pid = (int)$oi['product_id'];
                    $stock_delta[$pid] = ($stock_delta[$pid] ?? 0) - (float)$oi['quantity'];
                }
                foreach ($items as $ni) {
                    $pid = (int)$ni['product_id'];
                    $qty = (float)$ni['qty'];
                    if ($pid > 0 && $qty > 0) {
                        $stock_delta[$pid] = ($stock_delta[$pid] ?? 0) + $qty;
                    }
                }
                foreach ($stock_delta as $pid => $delta) {
                    if ($delta < 0) {
                        $p_chk = db_fetch_one("SELECT name_ur, name_en, current_stock FROM products WHERE id = $pid FOR UPDATE");
                        if ($p_chk && ((float)$p_chk['current_stock'] + $delta) < -0.0001) {
                            $pname = $p_chk['name_ur'] ?: $p_chk['name_en'];
                            throw new Exception("ترمیم ممکن نہیں: '$pname' کا اسٹاک منفی ہو جائے گا (کچھ مال فروخت ہو چکا ہے)۔");
                        }
                    }
                }

                // Reverse old stock
                foreach ($old_items as $oi) {
                    $pid = (int)$oi['product_id'];
                    $qty = (float)$oi['quantity'];
                    $conn->query("UPDATE products SET current_stock = current_stock - $qty WHERE id = $pid");
                }
                $conn->query("DELETE FROM stock_ledger WHERE reference_id = $edit_id AND transaction_type = 'purchase'");

                // Reverse old account & open shift
                if ($old_paid > 0 && $old_acc_id > 0) {
                    $conn->query("UPDATE accounts SET current_balance = current_balance + $old_paid WHERE id = $old_acc_id");
                    if ($old_acc_id === 1) {
                        $conn->query("UPDATE shifts SET cash_supplier_payments = GREATEST(0, cash_supplier_payments - $old_paid) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old_p['created_at']) . "')");
                    }
                }

                // Reverse old driver/bilty freight expense & account
                $old_freight_paid = (float)($old_p['freight_paid'] ?? 0);
                $old_freight_acc = (int)($old_p['freight_account_id'] ?? 0);
                if ($old_freight_paid > 0 && $old_freight_acc > 0) {
                    $conn->query("UPDATE accounts SET current_balance = current_balance + $old_freight_paid WHERE id = $old_freight_acc");
                    if ($old_freight_acc === 1) {
                        $conn->query("UPDATE shifts SET cash_expenses = GREATEST(0, cash_expenses - $old_freight_paid) WHERE status = 'open' AND DATE(start_time) = DATE('" . db_escape($old_p['created_at']) . "')");
                    }
                }
                $conn->query("DELETE FROM expenses WHERE reference_no = 'BILTY-$inv_esc'");

                // Remove old supplier ledger entries for this purchase
                $conn->query("DELETE FROM supplier_ledger WHERE supplier_id = $old_supp_id AND reference_id = $edit_id AND transaction_type IN ('purchase', 'payment')");
                if ($old_supp_id !== $supplier_id) {
                    recalculate_supplier_ledger($old_supp_id);
                }

                // Update purchase header & replace items
                $bilty_esc = db_escape($bilty_no);
                $conn->query("UPDATE purchases SET supplier_id = $supplier_id, supplier_invoice_no = '$s_inv_esc', purchase_date = '$date_esc',
                              subtotal = $subtotal, advance_tax = $advance_tax, discount = $discount, freight_rebate = $freight_rebate,
                              grand_total = $grand_total, paid_amount = $paid_amount, balance_amount = $balance_amount,
                              payment_account_id = $payment_account_id, payment_type = '$payment_type',
                              freight_paid = $freight_paid, freight_account_id = $freight_account_id, bilty_no = '$bilty_esc',
                              notes = '$notes_esc'
                              WHERE id = $edit_id");
                $conn->query("DELETE FROM purchase_items WHERE purchase_id = $edit_id");
                $purchase_id = $edit_id;
            } else {
                $invoice_no = generate_purchase_no();
                $inv_esc = db_escape($invoice_no);
                $bilty_esc = db_escape($bilty_no);

                // 1. Insert Purchase Record
                $sql_p = "INSERT INTO purchases (invoice_no, supplier_id, supplier_invoice_no, purchase_date, 
                          subtotal, advance_tax, discount, freight_rebate, grand_total, paid_amount, balance_amount,
                          payment_account_id, payment_type, freight_paid, freight_account_id, bilty_no, notes, created_by) 
                          VALUES ('$inv_esc', $supplier_id, '$s_inv_esc', '$date_esc', 
                          $subtotal, $advance_tax, $discount, $freight_rebate, $grand_total, $paid_amount, $balance_amount,
                          $payment_account_id, '$payment_type', $freight_paid, $freight_account_id, '$bilty_esc', '$notes_esc', $user_id)";
                if (!$conn->query($sql_p)) {
                    throw new Exception("Error creating purchase invoice: " . $conn->error);
                }
                $purchase_id = $conn->insert_id;
            }

            // 2. Process Items & Update Stock
            foreach ($items as $item) {
                $product_id = (int)$item['product_id'];
                $qty = (float)$item['qty'];
                $unit_price = (float)$item['unit_price'];
                $item_total = $qty * $unit_price;

                if ($product_id > 0 && $qty > 0) {
                    $conn->query("INSERT INTO purchase_items (purchase_id, product_id, quantity, unit_price, subtotal) 
                                  VALUES ($purchase_id, $product_id, $qty, $unit_price, $item_total)");

                    // Increase stock & update latest purchase price
                    $conn->query("UPDATE products SET current_stock = current_stock + $qty, purchase_price = $unit_price WHERE id = $product_id");

                    // Fetch new balance
                    $p_row = db_fetch_one("SELECT current_stock FROM products WHERE id = $product_id");
                    $new_stock = $p_row ? (float)$p_row['current_stock'] : $qty;

                    // Write to Stock Ledger
                    $stk_note = $edit_id > 0 ? "Purchase Edited #$inv_esc" : "Purchase Invoice #$inv_esc";
                    $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_in, balance_after, cost_price, notes, created_by) 
                                  VALUES ($product_id, 'purchase', $purchase_id, '$inv_esc', $qty, $new_stock, $unit_price, '$stk_note', $user_id)");
                }
            }

            // 3. Deduct paid amount from financial account (if paid)
            if ($paid_amount > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance - $paid_amount WHERE id = $payment_account_id");

                // Shift cash tracking
                $shift = get_active_shift();
                if ($shift && $payment_account_id == 1) {
                    $conn->query("UPDATE shifts SET cash_supplier_payments = cash_supplier_payments + $paid_amount WHERE id = " . $shift['id']);
                }
            }

            // 3b. Record Driver / Bilty Freight Paid (deduct from freight_account_id + log Expense)
            if ($freight_paid > 0 && $freight_account_id > 0) {
                $conn->query("UPDATE accounts SET current_balance = current_balance - $freight_paid WHERE id = $freight_account_id");
                $shift = get_active_shift();
                $shift_id = $shift ? (int)$shift['id'] : 0;
                if ($shift_id > 0 && $freight_account_id == 1) {
                    $conn->query("UPDATE shifts SET cash_expenses = cash_expenses + $freight_paid WHERE id = $shift_id");
                }

                $f_cat = db_fetch_one("SELECT id FROM expense_categories WHERE name_en LIKE '%Freight%' OR name_en LIKE '%Transport%' OR name_ur LIKE '%کرایہ%' ORDER BY id ASC LIMIT 1");
                if (!$f_cat) {
                    $conn->query("INSERT INTO expense_categories (name_en, name_ur, status) VALUES ('Transport / Freight', 'کرایہ / بلٹی', 'active')");
                    $f_cat_id = $conn->insert_id;
                } else {
                    $f_cat_id = (int)$f_cat['id'];
                }
                $f_desc = db_escape("خریداری بل #$inv_esc کرایہ / بلٹی" . ($bilty_no ? " (Bilty #$bilty_no)" : ""));
                $conn->query("INSERT INTO expenses (category_id, account_id, shift_id, amount, expense_date, description, reference_no, created_by) 
                              VALUES ($f_cat_id, $freight_account_id, $shift_id, $freight_paid, '$date_esc', '$f_desc', 'BILTY-$inv_esc', $user_id)");
            }

            // 4. Update Supplier Payable Balance & Ledger
            $supp = db_fetch_one("SELECT current_balance FROM suppliers WHERE id = $supplier_id");
            $prev_supp_balance = $supp ? (float)$supp['current_balance'] : 0.00;

            // Purchase bill adds to payable (Credit)
            $new_supp_balance = $prev_supp_balance + $grand_total;
            $conn->query("INSERT INTO supplier_ledger (supplier_id, transaction_type, reference_id, reference_no, debit, credit, balance_after, notes, created_by) 
                          VALUES ($supplier_id, 'purchase', $purchase_id, '$inv_esc', 0.00, $grand_total, $new_supp_balance, 'Purchase Bill #$inv_esc', $user_id)");

            // If paid anything now, record payment (Debit)
            if ($paid_amount > 0) {
                $new_supp_balance -= $paid_amount;
                $conn->query("INSERT INTO supplier_ledger (supplier_id, transaction_type, reference_id, reference_no, debit, credit, balance_after, account_id, notes, created_by) 
                              VALUES ($supplier_id, 'payment', $purchase_id, 'PAY-$inv_esc', $paid_amount, 0.00, $new_supp_balance, $payment_account_id, 'Payment for Purchase #$inv_esc', $user_id)");
            }

            // Recalculate running balances & sync supplier current_balance
            recalculate_supplier_ledger($supplier_id);

            log_audit($edit_id > 0 ? "Edit Purchase" : "Create Purchase", "purchases", $purchase_id, "Invoice: $invoice_no, Total: $grand_total, Supplier: $supplier_id");

            $conn->commit();
            header("Location: purchases.php?msg=" . ($edit_id > 0 ? 'updated' : 'created'));
            exit;

        } catch (Exception $e) {
            $conn->rollback();
            $msg_error = $e->getMessage();
            if ($edit_id > 0) {
                $edit_purchase = db_fetch_one("SELECT * FROM purchases WHERE id = $edit_id");
                $edit_items = db_fetch_all("SELECT * FROM purchase_items WHERE purchase_id = $edit_id ORDER BY id ASC");
            }
        }
    }
}

$suppliers = db_fetch_all("SELECT * FROM suppliers WHERE status = 'active' ORDER BY name ASC");
$products = db_fetch_all("SELECT p.*, u.symbol AS unit_symbol FROM products p LEFT JOIN units u ON p.unit_id = u.id WHERE p.status = 'active' ORDER BY p.name_en ASC");
$categories = db_fetch_all("SELECT id, name_en, name_ur FROM categories WHERE status = 'active' ORDER BY name_en ASC");
$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC");
$default_acc_id = (int)get_setting('default_payment_account_id', 0);
$has_default_acc = false;
foreach ($accounts as $a_chk) {
    if ((int)$a_chk['id'] === $default_acc_id) { $has_default_acc = true; break; }
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-1 text-dark">
            <i class="bi bi-bag-plus text-primary me-2"></i>
            <?php echo $edit_purchase ? 'خریداری بل میں ترمیم کریں (Edit Purchase #' . htmlspecialchars($edit_purchase['invoice_no']) . ')' : 'نئی خریداری درج کریں (New Purchase Entry)'; ?>
        </h4>
        <div class="text-muted small">ہول سیلر سے خریدا گیا مال اسٹاک میں شامل کریں اور کھاتہ اپ ڈیٹ کریں</div>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-warning fw-bold position-relative" onclick="openHeldPurchasesModal()">
            <i class="bi bi-pause-circle me-1"></i> ہولڈ بلز
            <span class="badge bg-danger ms-1" id="heldPurBadge" style="display:none;">0</span>
        </button>
        <a href="purchases.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> خریداری لسٹ پر جائیں
        </a>
    </div>
</div>

<?php if ($msg_error): ?>
    <div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $msg_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<form method="POST" action="purchase_create.php<?php echo $edit_purchase ? '?edit_id=' . $edit_purchase['id'] : ''; ?>" id="purchaseForm">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="edit_id" value="<?php echo $edit_purchase ? (int)$edit_purchase['id'] : 0; ?>">

    <!-- Header Details -->
    <div class="card border-0 shadow-sm rounded-3 mb-3">
        <div class="card-body p-3">
            <div class="row g-3">
                <div class="col-12 col-md-4">
                    <label class="form-label fw-bold small">سپلائر منتخب کریں *</label>
                    <select name="supplier_id" id="suppSelect" class="form-select form-select-lg" data-searchable="true" required onchange="showSupplierBalance()">
                        <option value="">منتخب کریں...</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?php echo $s['id']; ?>" data-balance="<?php echo $s['current_balance']; ?>" <?php echo ($edit_purchase && $edit_purchase['supplier_id'] == $s['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($s['name']); ?> (<?php echo htmlspecialchars($s['company_name'] ?: 'عام'); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="small mt-1" id="suppBalBadge"></div>
                </div>

                <div class="col-6 col-md-3">
                    <label class="form-label fw-bold small">سپلائر کا انوائس / بل نمبر</label>
                    <input type="text" name="supplier_inv_no" class="form-control" placeholder="Supplier Bill #" value="<?php echo htmlspecialchars($edit_purchase['supplier_invoice_no'] ?? ''); ?>">
                </div>

                <div class="col-6 col-md-2">
                    <label class="form-label fw-bold small">تاریخ خریداری</label>
                    <input type="date" name="purchase_date" class="form-control" value="<?php echo htmlspecialchars($edit_purchase['purchase_date'] ?? date('Y-m-d')); ?>" required>
                </div>

                <div class="col-12 col-md-3">
                    <label class="form-label fw-bold small">ادائیگی کا اکاؤنٹ (Account)</label>
                    <select name="payment_account_id" class="form-select">
                        <?php foreach ($accounts as $acc): ?>
                            <?php $acc_sel = $edit_purchase ? ($edit_purchase['payment_account_id'] == $acc['id']) : ($has_default_acc ? ((int)$acc['id'] === $default_acc_id) : ($acc['account_type'] == 'cash')); ?>
                            <option value="<?php echo $acc['id']; ?>" <?php echo $acc_sel ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($acc['account_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- POS-style Quick Product Search & Grid -->
    <div class="card border-0 shadow-sm rounded-3 mb-3">
        <div class="card-body p-3">
            <div class="row g-2 align-items-center mb-2">
                <div class="col-12 col-md-6">
                    <div class="input-group">
                        <span class="input-group-text bg-primary text-white border-primary"><i class="bi bi-upc-scan"></i></span>
                        <input type="text" id="purProductSearch" class="form-control border-primary" placeholder="بارکوڈ اسکین کریں یا پراڈکٹ نام / کوڈ تلاش کریں (F2)...">
                        <button type="button" class="btn btn-outline-secondary" onclick="clearPurSearch()" title="Clear"><i class="bi bi-x-lg"></i></button>
                    </div>
                </div>
                <div class="col-12 col-md-6">
                    <div class="d-flex gap-1 overflow-auto pb-1" id="purCatPills">
                        <button type="button" class="btn btn-sm btn-dark rounded-pill flex-shrink-0 pur-cat-btn active" onclick="filterPurCat(0, this)">تمام اشیاء</button>
                        <?php foreach ($categories as $cat): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill flex-shrink-0 pur-cat-btn" onclick="filterPurCat(<?php echo $cat['id']; ?>, this)">
                                <?php echo htmlspecialchars($cat['name_ur'] ?: $cat['name_en']); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div id="purProductGrid" class="d-flex gap-2 overflow-auto pb-2" style="scrollbar-width: thin;"></div>
        </div>
    </div>

    <!-- Items Table -->
    <div class="card border-0 shadow-sm rounded-3 mb-3">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-cart-plus me-2"></i> خریدی جانے والی اشیاء (Items)</h6>
            <button type="button" class="btn btn-sm btn-success fw-bold" onclick="addPurchaseRow()">
                <i class="bi bi-plus-lg"></i> مزید پراڈکٹ شامل کریں
            </button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" id="purchaseTable">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 40%;">پراڈکٹ منتخب کریں</th>
                            <th style="width: 15%;">موجودہ اسٹاک</th>
                            <th style="width: 15%;">خرید مقدار (Qty)</th>
                            <th style="width: 15%;">فی اکائی خرید ریٹ (Cost)</th>
                            <th style="width: 15%;" class="text-end">میزان (Total)</th>
                            <th style="width: 30px;"></th>
                        </tr>
                    </thead>
                    <tbody id="purchaseItemsBody">
                        <!-- Default 1 row -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Totals & Payment Summary -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-body p-4">
            <div class="row g-4 align-items-start">
                <div class="col-12 col-md-6">
                    <label class="form-label fw-bold small">ریمارکس / رسیپٹ نوٹ</label>
                    <textarea name="notes" class="form-control mb-3" rows="3" placeholder="بل کے بارے میں کوئی ضروری نوٹ..."><?php echo htmlspecialchars($edit_purchase['notes'] ?? ''); ?></textarea>

                    <!-- Driver / Bilty Freight Section -->
                    <div class="p-3 rounded-3 border bg-warning-subtle">
                        <div class="fw-bold small text-dark mb-2">
                            <i class="bi bi-truck me-1"></i> بلٹی / ڈرائیور کرایہ ادائیگی (Transport / Bilty Freight)
                        </div>
                        <div class="row g-2">
                            <div class="col-6 col-sm-4">
                                <label class="form-label small mb-1">بلٹی نمبر</label>
                                <input type="text" name="bilty_no" class="form-control form-control-sm" placeholder="Bilty #" value="<?php echo htmlspecialchars($edit_purchase['bilty_no'] ?? ''); ?>">
                            </div>
                            <div class="col-6 col-sm-4">
                                <label class="form-label small mb-1">ڈرائیور کو کرایہ (Rs.)</label>
                                <input type="number" step="0.01" min="0" name="freight_paid" class="form-control form-control-sm fw-bold text-danger" value="<?php echo htmlspecialchars($edit_purchase['freight_paid'] ?? '0.00'); ?>">
                            </div>
                            <div class="col-12 col-sm-4">
                                <label class="form-label small mb-1">کرایہ اکاؤنٹ</label>
                                <select name="freight_account_id" class="form-select form-select-sm">
                                    <?php foreach ($accounts as $acc): ?>
                                        <?php $f_sel = $edit_purchase && !empty($edit_purchase['freight_account_id']) ? ($edit_purchase['freight_account_id'] == $acc['id']) : ($has_default_acc ? ((int)$acc['id'] === $default_acc_id) : ($acc['account_type'] == 'cash')); ?>
                                        <option value="<?php echo $acc['id']; ?>" <?php echo $f_sel ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($acc['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-text small">ڈرائیور کو دیا گیا کرایہ منتخب اکاؤنٹ اور اخراجات (کرایہ / بلٹی) میں خودکار درج ہو جائے گا۔</div>
                    </div>
                </div>

                <div class="col-12 col-md-6">
                    <div class="p-3 bg-light rounded-3 border">
                        <div class="d-flex justify-content-between mb-2">
                            <span class="text-muted">کل مالیت (Subtotal):</span>
                            <span class="fw-bold" id="pSubtotal">Rs. 0.00</span>
                            <input type="hidden" name="subtotal" id="inputSubtotal" value="0">
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-muted">ایڈوانس ٹیکس (+ Adv. Tax):</span>
                            <input type="number" step="0.01" min="0" name="advance_tax" id="pAdvTax" class="form-control form-control-sm text-end text-primary fw-semibold" style="width: 120px;" value="<?php echo htmlspecialchars($edit_purchase['advance_tax'] ?? '0.00'); ?>" oninput="calcPurchaseTotals()">
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-muted">ڈسکاؤنٹ / رعایت (- Disc):</span>
                            <input type="number" step="0.01" min="0" name="discount" id="pDiscount" class="form-control form-control-sm text-end" style="width: 120px;" value="<?php echo htmlspecialchars($edit_purchase['discount'] ?? '0.00'); ?>" oninput="calcPurchaseTotals()">
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-muted">کمپنی کرایہ ریبیٹ (- Rebate):</span>
                            <input type="number" step="0.01" min="0" name="freight_rebate" id="pRebate" class="form-control form-control-sm text-end text-success fw-semibold" style="width: 120px;" value="<?php echo htmlspecialchars($edit_purchase['freight_rebate'] ?? '0.00'); ?>" oninput="calcPurchaseTotals()">
                        </div>

                        <div class="d-flex justify-content-between border-top pt-2 mb-3">
                            <span class="fw-bold fs-5 text-dark">کل بل (Grand Total):</span>
                            <span class="fw-bold fs-5 text-primary" id="pGrandTotal">Rs. 0.00</span>
                            <input type="hidden" name="grand_total" id="inputGrandTotal" value="0">
                        </div>

                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold text-success">نقد ادا کی گئی رقم (Paid Now):</span>
                            <input type="number" step="0.01" name="paid_amount" id="pPaidAmount" class="form-control form-control-sm text-end fw-bold text-success fs-6" style="width: 130px;" value="<?php echo htmlspecialchars($edit_purchase['paid_amount'] ?? '0.00'); ?>" oninput="calcPurchaseTotals()">
                        </div>

                        <div class="d-flex justify-content-between border-top pt-2">
                            <span class="fw-bold text-danger">سپلائر کھاتہ میں بقایا (Payable Due):</span>
                            <span class="fw-bold text-danger fs-6" id="pBalanceAmount">Rs. 0.00</span>
                        </div>
                    </div>

                    <div class="mt-3 d-flex justify-content-end gap-2 flex-wrap">
                        <?php if (!$edit_purchase): ?>
                        <button type="button" class="btn btn-outline-warning btn-lg fw-bold px-4" onclick="holdPurchaseBill()">
                            <i class="bi bi-pause-fill me-1"></i> ہولڈ کریں (F8)
                        </button>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-success btn-lg fw-bold px-5 shadow-sm">
                            <i class="bi bi-check-circle-fill me-1"></i> خریداری محفوظ کریں (Save / F4)
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<!-- Held Purchase Bills Modal -->
<div class="modal fade" id="heldPurchasesModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-warning text-dark py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-pause-circle me-2"></i> روکے گئے خریداری بلز (Held Purchase Bills)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light small">
                            <tr>
                                <th>وقت</th>
                                <th>سپلائر</th>
                                <th class="text-center">اشیاء</th>
                                <th class="text-end">کل بل</th>
                                <th class="text-center">کارروائی</th>
                            </tr>
                        </thead>
                        <tbody id="heldPurchasesBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const productsData = <?php echo json_encode($products); ?>;
const existingPurchaseItems = <?php echo json_encode($edit_items); ?>;
let rowCount = 0;

function addPurchaseRow(preset = null) {
    rowCount++;
    const currentRow = rowCount;
    const tbody = document.getElementById('purchaseItemsBody');
    const tr = document.createElement('tr');
    tr.id = `row_${currentRow}`;

    let options = '<option value="">پراڈکٹ منتخب کریں...</option>';
    productsData.forEach(p => {
        const sel = preset && Number(preset.product_id) === Number(p.id) ? 'selected' : '';
        options += `<option value="${p.id}" data-cost="${p.purchase_price}" data-unit="${p.unit_symbol}" data-stock="${p.current_stock}" ${sel}>${p.name_ur || p.name_en} (${p.unit_symbol})</option>`;
    });

    const presetQty = preset ? parseFloat(preset.quantity) : 1;
    const presetCost = preset ? parseFloat(preset.unit_price).toFixed(2) : '0.00';

    tr.innerHTML = `
        <td>
            <select name="items[${currentRow}][product_id]" id="prod_${currentRow}" class="form-select form-select-sm" data-searchable="true" required onchange="onProductSelect(${currentRow}, this)">
                ${options}
            </select>
        </td>
        <td>
            <span class="text-muted small" id="stock_${currentRow}">-</span>
        </td>
        <td>
            <div class="input-group input-group-sm">
                <input type="number" step="0.01" min="0.01" name="items[${currentRow}][qty]" id="qty_${currentRow}" class="form-control fw-bold" value="${presetQty}" required oninput="calcRow(${currentRow})" onkeydown="handlePurQtyKey(event, ${currentRow})">
                <span class="input-group-text small" id="unit_${currentRow}">-</span>
            </div>
        </td>
        <td>
            <input type="number" step="0.01" min="0" name="items[${currentRow}][unit_price]" id="cost_${currentRow}" class="form-control form-control-sm fw-semibold" value="${presetCost}" required oninput="calcRow(${currentRow})" onkeydown="handlePurCostKey(event, ${currentRow})">
        </td>
        <td class="text-end fw-bold">
            <span id="sub_${currentRow}">Rs. 0.00</span>
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-sm text-danger p-0 border-0" onclick="removePurchaseRow(${currentRow})">
                <i class="bi bi-trash-fill"></i>
            </button>
        </td>
    `;
    tbody.appendChild(tr);

    if (preset) {
        const selEl = document.getElementById(`prod_${currentRow}`);
        const opt = selEl.options[selEl.selectedIndex];
        if (opt && opt.value) {
            document.getElementById(`stock_${currentRow}`).innerText = `${opt.dataset.stock} ${opt.dataset.unit}`;
            document.getElementById(`unit_${currentRow}`).innerText = opt.dataset.unit;
        }
        calcRow(currentRow);
    }
}

function removePurchaseRow(id) {
    const row = document.getElementById(`row_${id}`);
    if (row) row.remove();
    calcPurchaseTotals();
}

function onProductSelect(id, selectEl) {
    const opt = selectEl.options[selectEl.selectedIndex];
    if (opt && opt.value) {
        document.getElementById(`cost_${id}`).value = parseFloat(opt.dataset.cost).toFixed(2);
        document.getElementById(`stock_${id}`).innerText = `${opt.dataset.stock} ${opt.dataset.unit}`;
        document.getElementById(`unit_${id}`).innerText = opt.dataset.unit;
        calcRow(id);
    }
}

function calcRow(id) {
    const qty = parseFloat(document.getElementById(`qty_${id}`).value) || 0;
    const cost = parseFloat(document.getElementById(`cost_${id}`).value) || 0;
    const total = qty * cost;
    document.getElementById(`sub_${id}`).innerText = 'Rs. ' + total.toFixed(2);
    calcPurchaseTotals();
}

function calcPurchaseTotals() {
    let subtotal = 0;
    for (let i = 1; i <= rowCount; i++) {
        const qtyEl = document.getElementById(`qty_${i}`);
        const costEl = document.getElementById(`cost_${i}`);
        if (qtyEl && costEl) {
            subtotal += (parseFloat(qtyEl.value) || 0) * (parseFloat(costEl.value) || 0);
        }
    }

    const advTax = parseFloat(document.getElementById('pAdvTax')?.value) || 0;
    const discount = parseFloat(document.getElementById('pDiscount').value) || 0;
    const rebate = parseFloat(document.getElementById('pRebate')?.value) || 0;
    const grandTotal = Math.max(0, subtotal + advTax - discount - rebate);
    const paid = parseFloat(document.getElementById('pPaidAmount').value) || 0;
    const balance = Math.max(0, grandTotal - paid);

    document.getElementById('pSubtotal').innerText = 'Rs. ' + subtotal.toFixed(2);
    document.getElementById('inputSubtotal').value = subtotal.toFixed(2);

    document.getElementById('pGrandTotal').innerText = 'Rs. ' + grandTotal.toFixed(2);
    document.getElementById('inputGrandTotal').value = grandTotal.toFixed(2);

    document.getElementById('pBalanceAmount').innerText = 'Rs. ' + balance.toFixed(2);
}

function showSupplierBalance() {
    const sel = document.getElementById('suppSelect');
    const opt = sel.options[sel.selectedIndex];
    const badge = document.getElementById('suppBalBadge');
    if (opt && opt.dataset.balance) {
        badge.innerHTML = `<span class="badge bg-danger-subtle text-danger">سابقہ واجب الادا: Rs. ${parseFloat(opt.dataset.balance).toFixed(2)}</span>`;
    } else {
        badge.innerHTML = '';
    }
}

// POS-style Quick Product Grid & Keyboard Flow
let purActiveCat = 0;
let purFilteredProducts = [];
let purGridIdx = -1;

function filterPurCat(catId, btnEl) {
    purActiveCat = catId;
    document.querySelectorAll('.pur-cat-btn').forEach(b => {
        b.classList.remove('btn-dark', 'active');
        b.classList.add('btn-outline-secondary');
    });
    if (btnEl) {
        btnEl.classList.remove('btn-outline-secondary');
        btnEl.classList.add('btn-dark', 'active');
    }
    renderPurGrid();
}

function clearPurSearch() {
    const s = document.getElementById('purProductSearch');
    if (s) { s.value = ''; s.focus(); }
    renderPurGrid();
}

function renderPurGrid() {
    const grid = document.getElementById('purProductGrid');
    const searchEl = document.getElementById('purProductSearch');
    if (!grid) return;
    const q = (searchEl ? searchEl.value.trim().toLowerCase() : '');

    purFilteredProducts = productsData.filter(p => {
        if (purActiveCat > 0 && Number(p.category_id) !== Number(purActiveCat)) return false;
        if (!q) return true;
        return (p.name_ur && p.name_ur.toLowerCase().includes(q)) ||
               (p.name_en && p.name_en.toLowerCase().includes(q)) ||
               (p.code && p.code.toLowerCase().includes(q)) ||
               (p.barcode && p.barcode.toLowerCase().includes(q));
    }).slice(0, 30);

    purGridIdx = purFilteredProducts.length > 0 ? 0 : -1;

    if (purFilteredProducts.length === 0) {
        grid.innerHTML = '<div class="text-muted small py-2 px-3">کوئی پراڈکٹ نہیں ملی</div>';
        return;
    }

    grid.innerHTML = purFilteredProducts.map((p, idx) => `
        <div class="product-pos-card shadow-sm flex-shrink-0 ${idx === purGridIdx ? 'pos-card-selected' : ''}"
             style="min-width: 155px; max-width: 175px; padding: 8px 10px;"
             data-pur-idx="${idx}" onclick="pickPurProduct(${idx})">
            <div class="fw-bold small text-truncate">${p.name_ur || p.name_en}</div>
            <div class="text-primary fw-bold small">خرید: Rs. ${parseFloat(p.purchase_price || 0).toFixed(2)}</div>
            <div class="text-muted" style="font-size: 0.72rem;">اسٹاک: ${p.current_stock} ${p.unit_symbol || ''}</div>
        </div>
    `).join('');
}

function updatePurGridHighlight() {
    const grid = document.getElementById('purProductGrid');
    if (!grid) return;
    grid.querySelectorAll('[data-pur-idx]').forEach((el, idx) => {
        if (idx === purGridIdx) {
            el.classList.add('pos-card-selected');
            el.scrollIntoView({ inline: 'nearest', block: 'nearest', behavior: 'smooth' });
        } else {
            el.classList.remove('pos-card-selected');
        }
    });
}

function pickPurProduct(idx) {
    const p = purFilteredProducts[idx];
    if (!p) return;

    // 1. Check if product already exists in purchase table
    for (let i = 1; i <= rowCount; i++) {
        const sel = document.getElementById(`prod_${i}`);
        if (sel && Number(sel.value) === Number(p.id)) {
            const qtyEl = document.getElementById(`qty_${i}`);
            if (qtyEl) {
                qtyEl.value = (parseFloat(qtyEl.value) || 0) + 1;
                calcRow(i);
                qtyEl.focus();
                try { qtyEl.select(); } catch (e) {}
            }
            return;
        }
    }

    // 2. Reuse an empty row if present, else add new row
    let targetRow = null;
    for (let i = 1; i <= rowCount; i++) {
        const sel = document.getElementById(`prod_${i}`);
        if (sel && !sel.value) {
            targetRow = i;
            break;
        }
    }
    if (!targetRow) {
        addPurchaseRow();
        targetRow = rowCount;
    }

    const selEl = document.getElementById(`prod_${targetRow}`);
    if (selEl) {
        if (typeof syncSearchableSelect === 'function') {
            syncSearchableSelect(selEl, String(p.id));
        } else {
            selEl.value = String(p.id);
        }
        onProductSelect(targetRow, selEl);
    }

    setTimeout(() => {
        const qtyEl = document.getElementById(`qty_${targetRow}`);
        if (qtyEl) {
            qtyEl.focus();
            try { qtyEl.select(); } catch (e) {}
        }
    }, 20);
}

function handlePurQtyKey(e, rowId) {
    if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
        e.preventDefault();
        calcRow(rowId);
        const costEl = document.getElementById(`cost_${rowId}`);
        if (costEl) {
            costEl.focus();
            try { costEl.select(); } catch (err) {}
        }
    }
}

function handlePurCostKey(e, rowId) {
    if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
        e.preventDefault();
        calcRow(rowId);
        const s = document.getElementById('purProductSearch');
        if (s) {
            s.value = '';
            renderPurGrid();
            s.focus();
        }
    }
}

// Add existing items in edit mode, or first empty row on load
document.addEventListener("DOMContentLoaded", function() {
    if (Array.isArray(existingPurchaseItems) && existingPurchaseItems.length > 0) {
        existingPurchaseItems.forEach(item => addPurchaseRow(item));
        showSupplierBalance();
        calcPurchaseTotals();
    } else {
        addPurchaseRow();
    }

    renderPurGrid();

    const pSearch = document.getElementById('purProductSearch');
    if (pSearch) {
        pSearch.addEventListener('input', renderPurGrid);
        pSearch.addEventListener('keydown', function(e) {
            const isRtl = document.body.getAttribute('dir') === 'rtl';
            if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') {
                if (purFilteredProducts.length > 0) {
                    e.preventDefault();
                    purGridIdx = isRtl && e.key === 'ArrowLeft'
                        ? Math.min(purFilteredProducts.length - 1, purGridIdx + 1)
                        : (!isRtl && e.key === 'ArrowLeft' ? Math.max(0, purGridIdx - 1) : Math.min(purFilteredProducts.length - 1, purGridIdx + 1));
                    updatePurGridHighlight();
                }
            } else if (e.key === 'ArrowRight' || e.key === 'ArrowUp') {
                if (purFilteredProducts.length > 0) {
                    e.preventDefault();
                    purGridIdx = isRtl && e.key === 'ArrowRight'
                        ? Math.max(0, purGridIdx - 1)
                        : (!isRtl && e.key === 'ArrowRight' ? Math.min(purFilteredProducts.length - 1, purGridIdx + 1) : Math.max(0, purGridIdx - 1));
                    updatePurGridHighlight();
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                const q = this.value.trim();
                const exactIdx = q ? purFilteredProducts.findIndex(p => p.barcode === q || p.code === q) : -1;
                const idx = exactIdx >= 0 ? exactIdx : purGridIdx;
                if (idx >= 0) {
                    pickPurProduct(idx);
                    this.value = '';
                    renderPurGrid();
                }
            }
        });
    }

    window.addEventListener('keydown', function(e) {
        if (e.key === 'F2') {
            e.preventDefault();
            if (pSearch) { pSearch.focus(); try { pSearch.select(); } catch (err) {} }
        } else if (e.key === 'F4') {
            e.preventDefault();
            const form = document.getElementById('purchaseForm');
            if (form) form.requestSubmit();
        } else if (e.key === 'F8') {
            e.preventDefault();
            holdPurchaseBill();
        }
    });

    updateHeldPurBadge();
});

const HELD_PUR_KEY = 'kiryana_held_purchases_v1';

function getHeldPurchases() {
    try {
        return JSON.parse(localStorage.getItem(HELD_PUR_KEY) || '[]');
    } catch (e) {
        return [];
    }
}

function saveHeldPurchases(list) {
    localStorage.setItem(HELD_PUR_KEY, JSON.stringify(list));
    updateHeldPurBadge();
}

function updateHeldPurBadge() {
    const list = getHeldPurchases();
    const badge = document.getElementById('heldPurBadge');
    if (badge) {
        badge.textContent = list.length;
        badge.style.display = list.length > 0 ? 'inline-block' : 'none';
    }
}

function holdPurchaseBill() {
    const items = [];
    for (let i = 1; i <= rowCount; i++) {
        const sel = document.getElementById(`prod_${i}`);
        const qtyEl = document.getElementById(`qty_${i}`);
        const costEl = document.getElementById(`cost_${i}`);
        if (sel && sel.value) {
            items.push({
                product_id: sel.value,
                quantity: parseFloat(qtyEl?.value) || 1,
                unit_price: parseFloat(costEl?.value) || 0
            });
        }
    }
    if (items.length === 0) {
        alert('ہولڈ کرنے کے لیے کم از کم ایک پراڈکٹ شامل کریں!');
        return;
    }

    const suppSel = document.getElementById('suppSelect');
    const suppName = suppSel && suppSel.selectedIndex > 0 ? suppSel.options[suppSel.selectedIndex].text.trim() : 'سپلائر منتخب نہیں';
    const form = document.getElementById('purchaseForm');

    const draft = {
        id: Date.now(),
        saved_at: new Date().toLocaleString(),
        supplier_id: suppSel ? suppSel.value : '',
        supplier_name: suppName,
        supplier_inv_no: form.querySelector('[name="supplier_inv_no"]')?.value || '',
        purchase_date: form.querySelector('[name="purchase_date"]')?.value || '',
        payment_account_id: form.querySelector('[name="payment_account_id"]')?.value || '',
        notes: form.querySelector('[name="notes"]')?.value || '',
        bilty_no: form.querySelector('[name="bilty_no"]')?.value || '',
        freight_paid: form.querySelector('[name="freight_paid"]')?.value || '0.00',
        freight_account_id: form.querySelector('[name="freight_account_id"]')?.value || '',
        advance_tax: document.getElementById('pAdvTax')?.value || '0.00',
        discount: document.getElementById('pDiscount')?.value || '0.00',
        freight_rebate: document.getElementById('pRebate')?.value || '0.00',
        paid_amount: document.getElementById('pPaidAmount')?.value || '0.00',
        grand_total: parseFloat(document.getElementById('inputGrandTotal')?.value) || 0,
        items: items
    };

    const list = getHeldPurchases();
    list.unshift(draft);
    saveHeldPurchases(list);
    resetPurchaseDraftForm();
}

function resetPurchaseDraftForm() {
    const form = document.getElementById('purchaseForm');
    const suppSel = document.getElementById('suppSelect');
    if (typeof syncSearchableSelect === 'function') syncSearchableSelect(suppSel, '');
    else if (suppSel) suppSel.value = '';
    showSupplierBalance();

    ['supplier_inv_no', 'notes', 'bilty_no'].forEach(n => {
        const el = form.querySelector(`[name="${n}"]`);
        if (el) el.value = '';
    });
    ['freight_paid', 'advance_tax', 'discount', 'freight_rebate', 'paid_amount'].forEach(n => {
        const el = form.querySelector(`[name="${n}"]`);
        if (el) el.value = '0.00';
    });

    document.getElementById('purchaseItemsBody').innerHTML = '';
    rowCount = 0;
    addPurchaseRow();
    calcPurchaseTotals();
}

function openHeldPurchasesModal() {
    const list = getHeldPurchases();
    const tbody = document.getElementById('heldPurchasesBody');
    if (list.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-muted">کوئی ہولڈ خریداری بل موجود نہیں ہے۔</td></tr>';
    } else {
        tbody.innerHTML = list.map((h, idx) => `
            <tr>
                <td class="small text-muted">${h.saved_at}</td>
                <td class="fw-bold">${h.supplier_name}</td>
                <td class="text-center"><span class="badge bg-secondary">${h.items.length}</span></td>
                <td class="text-end fw-bold text-primary">Rs. ${parseFloat(h.grand_total).toFixed(2)}</td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-success fw-bold me-1" onclick="restoreHeldPurchase(${idx})">بحال کریں</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteHeldPurchase(${idx})"><i class="bi bi-trash"></i></button>
                </td>
            </tr>
        `).join('');
    }
    new bootstrap.Modal(document.getElementById('heldPurchasesModal')).show();
}

function restoreHeldPurchase(idx) {
    const list = getHeldPurchases();
    const draft = list[idx];
    if (!draft) return;

    const form = document.getElementById('purchaseForm');
    const suppSel = document.getElementById('suppSelect');
    if (typeof syncSearchableSelect === 'function') syncSearchableSelect(suppSel, draft.supplier_id || '');
    else if (suppSel) suppSel.value = draft.supplier_id || '';
    showSupplierBalance();

    const setField = (name, val) => {
        const el = form.querySelector(`[name="${name}"]`);
        if (el) el.value = val ?? '';
    };
    setField('supplier_inv_no', draft.supplier_inv_no);
    setField('purchase_date', draft.purchase_date);
    setField('notes', draft.notes);
    setField('bilty_no', draft.bilty_no);
    setField('freight_paid', draft.freight_paid);
    setField('advance_tax', draft.advance_tax);
    setField('discount', draft.discount);
    setField('freight_rebate', draft.freight_rebate);
    setField('paid_amount', draft.paid_amount);

    const payAccEl = form.querySelector('[name="payment_account_id"]');
    if (payAccEl && draft.payment_account_id) {
        if (typeof syncSearchableSelect === 'function') syncSearchableSelect(payAccEl, draft.payment_account_id);
        else payAccEl.value = draft.payment_account_id;
    }
    const frAccEl = form.querySelector('[name="freight_account_id"]');
    if (frAccEl && draft.freight_account_id) {
        if (typeof syncSearchableSelect === 'function') syncSearchableSelect(frAccEl, draft.freight_account_id);
        else frAccEl.value = draft.freight_account_id;
    }

    document.getElementById('purchaseItemsBody').innerHTML = '';
    rowCount = 0;
    draft.items.forEach(it => addPurchaseRow(it));
    calcPurchaseTotals();

    list.splice(idx, 1);
    saveHeldPurchases(list);
    const modalEl = document.getElementById('heldPurchasesModal');
    const bsModal = bootstrap.Modal.getInstance(modalEl);
    if (bsModal) bsModal.hide();
}

function deleteHeldPurchase(idx) {
    const list = getHeldPurchases();
    list.splice(idx, 1);
    saveHeldPurchases(list);
    openHeldPurchasesModal();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

