<?php
// accounts.php - Dynamic Financial Accounts & Internal Fund Transfers
if (!defined('APP_INIT')) define('APP_INIT', true);
require_once __DIR__ . '/config/app.php';
require_login();

$msg = '';
$err = '';

// Handle Add / Edit Account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_account') {
    verify_csrf();

    $acc_id = (int)($_POST['account_id'] ?? 0);
    $account_name = trim($_POST['account_name'] ?? '');
    $account_type = $_POST['account_type'] ?? 'bank';
    $account_number = trim($_POST['account_number'] ?? '');
    $bank_name = trim($_POST['bank_name'] ?? '');
    $initial_balance = (float)($_POST['initial_balance'] ?? 0);

    if (empty($account_name)) {
        $err = "Account name is required! اکاؤنٹ کا نام لازمی ہے۔";
    } else {
        $n_esc = db_escape($account_name);
        $num_esc = db_escape($account_number);
        $b_esc = db_escape($bank_name);

        if ($acc_id > 0) {
            $sql = "UPDATE accounts SET account_name = '$n_esc', account_type = '$account_type', 
                    account_number = '$num_esc', bank_name = '$b_esc' WHERE id = $acc_id";
            db_query($sql);
            $msg = "Account details updated! اکاؤنٹ کی معلومات تبدیل ہو گئیں۔";
        } else {
            $sql = "INSERT INTO accounts (account_name, account_type, account_number, bank_name, current_balance, status) 
                    VALUES ('$n_esc', '$account_type', '$num_esc', '$b_esc', $initial_balance, 'active')";
            db_query($sql);
            $msg = "New account added! نیا اکاؤنٹ کامیابی سے شامل ہو گیا۔";
        }
    }
}

// Handle Fund Transfer between accounts
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'transfer_funds') {
    verify_csrf();

    $from_acc_id = (int)$_POST['from_account_id'];
    $to_acc_id = (int)$_POST['to_account_id'];
    $amount = (float)$_POST['amount'];
    $transfer_date = $_POST['transfer_date'] ?? date('Y-m-d');
    $note = trim($_POST['note'] ?? '');

    if ($from_acc_id === $to_acc_id) {
        $err = "Source and Destination accounts cannot be the same! دونوں اکاؤنٹس ایک جیسے نہیں ہو سکتے۔";
    } elseif ($amount <= 0) {
        $err = "Please enter a valid transfer amount!";
    } else {
        $from_acc = db_fetch_one("SELECT * FROM accounts WHERE id = $from_acc_id");
        if (!$from_acc || (float)$from_acc['current_balance'] < $amount) {
            $err = "Insufficient balance in source account! منتخب اکاؤنٹ میں ناکافی رقم ہے۔";
        } else {
            $conn->begin_transaction();
            try {
                $user_id = (int)$_SESSION['user_id'];
                $ref = 'TRF-' . date('Ymd-His');
                $note_esc = db_escape($note);

                // Deduct from sender
                $conn->query("UPDATE accounts SET current_balance = current_balance - $amount WHERE id = $from_acc_id");

                // Add to receiver
                $conn->query("UPDATE accounts SET current_balance = current_balance + $amount WHERE id = $to_acc_id");

                // Log transfer
                $conn->query("INSERT INTO account_transfers (from_account_id, to_account_id, amount, transfer_date, reference, note, created_by) 
                              VALUES ($from_acc_id, $to_acc_id, $amount, '$transfer_date', '$ref', '$note_esc', $user_id)");

                log_audit("Account Transfer", "account_transfers", $conn->insert_id, "From: $from_acc_id to $to_acc_id, Amount: $amount");

                $conn->commit();
                $msg = "Funds transferred successfully! رقم کامیابی سے منتقل کر دی گئی۔";
            } catch (Exception $e) {
                $conn->rollback();
                $err = $e->getMessage();
            }
        }
    }
}

// Handle Edit Fund Transfer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_transfer') {
    verify_csrf();
    $transfer_id = (int)($_POST['transfer_id'] ?? 0);
    $from_acc_id = (int)($_POST['from_account_id'] ?? 0);
    $to_acc_id = (int)($_POST['to_account_id'] ?? 0);
    $new_amount = round((float)($_POST['amount'] ?? 0), 2);
    $transfer_date = $_POST['transfer_date'] ?? date('Y-m-d');
    $note = trim($_POST['note'] ?? '');

    if ($transfer_id <= 0 || $from_acc_id === $to_acc_id || $new_amount <= 0) {
        $err = "Invalid transfer details! درست اکاؤنٹس اور رقم درج کریں۔";
    } else {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM account_transfers WHERE id = $transfer_id FOR UPDATE");
            if (!$old) {
                throw new Exception("Transfer record not found!");
            }
            $old_from = (int)$old['from_account_id'];
            $old_to = (int)$old['to_account_id'];
            $old_amt = (float)$old['amount'];

            // Reverse old transfer
            $conn->query("UPDATE accounts SET current_balance = current_balance + $old_amt WHERE id = $old_from");
            $conn->query("UPDATE accounts SET current_balance = current_balance - $old_amt WHERE id = $old_to");

            // Validate source balance after reversal
            $from_acc = db_fetch_one("SELECT current_balance FROM accounts WHERE id = $from_acc_id FOR UPDATE");
            if (!$from_acc || (float)$from_acc['current_balance'] < $new_amount) {
                throw new Exception("Insufficient balance in source account! منتخب اکاؤنٹ میں ناکافی رقم ہے۔");
            }

            // Apply new transfer
            $conn->query("UPDATE accounts SET current_balance = current_balance - $new_amount WHERE id = $from_acc_id");
            $conn->query("UPDATE accounts SET current_balance = current_balance + $new_amount WHERE id = $to_acc_id");

            $note_esc = db_escape($note);
            $date_esc = db_escape($transfer_date);
            $conn->query("UPDATE account_transfers SET from_account_id = $from_acc_id, to_account_id = $to_acc_id, amount = $new_amount, transfer_date = '$date_esc', note = '$note_esc' WHERE id = $transfer_id");

            log_audit("Edit Transfer", "account_transfers", $transfer_id, "Old: $old_amt -> New: $new_amount");
            $conn->commit();
            $msg = "Transfer updated safely! ٹرانسفر اپ ڈیٹ ہو گیا۔";
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
        }
    }
}

// Handle Delete Fund Transfer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_transfer') {
    verify_csrf();
    $transfer_id = (int)($_POST['transfer_id'] ?? 0);

    if ($transfer_id > 0) {
        $conn->begin_transaction();
        try {
            $old = db_fetch_one("SELECT * FROM account_transfers WHERE id = $transfer_id FOR UPDATE");
            if (!$old) {
                throw new Exception("Transfer record not found!");
            }
            $old_from = (int)$old['from_account_id'];
            $old_to = (int)$old['to_account_id'];
            $old_amt = (float)$old['amount'];

            // Reverse transfer balances
            $conn->query("UPDATE accounts SET current_balance = current_balance + $old_amt WHERE id = $old_from");
            $conn->query("UPDATE accounts SET current_balance = current_balance - $old_amt WHERE id = $old_to");

            $conn->query("DELETE FROM account_transfers WHERE id = $transfer_id");
            log_audit("Delete Transfer", "account_transfers", $transfer_id, "Reversed: $old_amt ($old_from -> $old_to)");

            $conn->commit();
            $msg = "Transfer deleted and account balances restored! ٹرانسفر حذف ہو گیا اور بیلنس بحال کر دیا گیا۔";
        } catch (Exception $e) {
            $conn->rollback();
            $err = $e->getMessage();
        }
    }
}

// Handle Set Default Account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'set_default_account') {
    verify_csrf();
    $def_id = (int)($_POST['account_id'] ?? 0);
    if ($def_id > 0) {
        set_setting('default_payment_account_id', (string)$def_id);
        $msg = "ڈیفالٹ اکاؤنٹ منتخب کر لیا گیا! اب بلنگ کے وقت یہی اکاؤنٹ پہلے سے منتخب ہوگا۔";
    }
}

$accounts = db_fetch_all("SELECT * FROM accounts WHERE status = 'active' ORDER BY account_type ASC, id ASC");
$default_acc_id = (int)get_setting('default_payment_account_id', 0);

// Transfers history
$transfers = db_fetch_all("SELECT t.*, fa.account_name AS from_name, ta.account_name AS to_name, u.full_name AS user_name 
                          FROM account_transfers t 
                          JOIN accounts fa ON t.from_account_id = fa.id 
                          JOIN accounts ta ON t.to_account_id = ta.id 
                          LEFT JOIN users u ON t.created_by = u.id 
                          ORDER BY t.id DESC LIMIT 15");

// Total balance
$tot_bal = db_fetch_one("SELECT COALESCE(SUM(current_balance), 0) AS total FROM accounts WHERE status = 'active'");

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h4 class="fw-bold mb-1 text-dark"><i class="bi bi-bank text-info me-2"></i> مالیاتی اکاؤنٹس و والٹس (Financial Accounts & Wallets)</h4>
        <div class="text-muted small">دکان کیش، بینک اکاؤنٹس، جاز کیش اور ایزی پیسہ بیلنس مینیج کریں</div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="account_ledger.php" class="btn btn-outline-primary fw-bold shadow-sm">
            <i class="bi bi-journal-text me-1"></i> اکاؤنٹ لیجر و ایڈجسٹمنٹ
        </a>
        <button class="btn btn-primary fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#transferModal">
            <i class="bi bi-arrow-left-right me-1"></i> رقم ٹرانسفر کریں (Transfer Funds)
        </button>
        <button class="btn btn-success fw-bold shadow-sm" onclick="openAddAccountModal()">
            <i class="bi bi-plus-circle me-1"></i> نیا اکاؤنٹ شامل کریں (Add Account)
        </button>
    </div>
</div>

<?php if ($msg): ?><div class="alert alert-success py-2 alert-dismissible fade show"><?php echo $msg; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-danger py-2 alert-dismissible fade show"><?php echo $err; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

<!-- Total Liquid Funds Banner -->
<div class="card border-0 bg-info-subtle text-info-emphasis shadow-sm mb-4">
    <div class="card-body p-3 d-flex justify-content-between align-items-center">
        <div>
            <span class="fw-semibold">تمام کیش و بینکس کا مجموعی بیلنس (Total Liquid Balance):</span>
            <h3 class="fw-bold mb-0 text-info"><?php echo format_currency($tot_bal['total']); ?></h3>
        </div>
        <i class="bi bi-wallet2 fs-1 text-info opacity-50"></i>
    </div>
</div>

<!-- Accounts Cards Grid -->
<div class="row g-3 mb-4">
    <?php foreach ($accounts as $acc): ?>
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 rounded-3">
                <div class="card-body p-3 d-flex flex-column justify-content-between">
                    <div>
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <div class="d-flex gap-1 align-items-center flex-wrap">
                                <span class="badge <?php 
                                    if ($acc['account_type'] == 'cash') echo 'bg-success';
                                    elseif ($acc['account_type'] == 'wallet_jazzcash') echo 'bg-danger';
                                    elseif ($acc['account_type'] == 'wallet_easypaisa') echo 'bg-success';
                                    else echo 'bg-primary';
                                ?> text-uppercase">
                                    <?php echo str_replace('wallet_', '', $acc['account_type']); ?>
                                </span>
                                <?php if ((int)$acc['id'] === $default_acc_id): ?>
                                    <span class="badge bg-warning text-dark"><i class="bi bi-star-fill me-1"></i>ڈیفالٹ</span>
                                <?php endif; ?>
                            </div>
                            <div class="d-flex gap-1">
                                <?php if ((int)$acc['id'] !== $default_acc_id): ?>
                                    <form method="POST" action="accounts.php" class="d-inline">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="set_default_account">
                                        <input type="hidden" name="account_id" value="<?php echo $acc['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning text-dark py-0 px-2" title="ڈیفالٹ اکاؤنٹ بنائیں">
                                            <i class="bi bi-star"></i> ڈیفالٹ
                                        </button>
                                    </form>
                                <?php endif; ?>
                                <button class="btn btn-sm btn-light p-1" onclick="openEditAccountModal(<?php echo htmlspecialchars(json_encode($acc)); ?>)">
                                    <i class="bi bi-pencil"></i>
                                </button>
                            </div>
                        </div>
                        <h6 class="fw-bold mb-1"><?php echo htmlspecialchars($acc['account_name']); ?></h6>
                        <div class="small text-muted mb-2">
                            <?php echo htmlspecialchars($acc['bank_name'] ?: 'Local Safe'); ?><br>
                            <code><?php echo htmlspecialchars($acc['account_number'] ?: '-'); ?></code>
                        </div>
                    </div>
                    <div class="pt-2 border-top d-flex justify-content-between align-items-end gap-2">
                        <div>
                            <span class="small text-muted d-block">موجودہ بیلنس:</span>
                            <h4 class="fw-bold text-success mb-0"><?php echo format_currency($acc['current_balance']); ?></h4>
                        </div>
                        <a href="account_ledger.php?id=<?php echo $acc['id']; ?>" class="btn btn-sm btn-outline-primary fw-bold">
                            <i class="bi bi-journal-text me-1"></i> لیجر
                        </a>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- Fund Transfers History -->
<div class="card border-0 shadow-sm rounded-3">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-clock-history me-2"></i> باہمی فنڈز منتقلی کی تاریخ (Internal Fund Transfers)</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>تاریخ</th>
                        <th>حوالہ #</th>
                        <th>کس اکاؤنٹ سے (From)</th>
                        <th>کس اکاؤنٹ میں (To)</th>
                        <th class="text-end fw-bold">رقم (Amount)</th>
                        <th>تفصیل / نوٹ</th>
                        <th>صارف</th>
                        <th class="text-center" style="width: 100px;">کارروائی</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($transfers)): ?>
                        <tr><td colspan="8" class="text-center py-4 text-muted">ابھی تک کوئی فنڈز ٹرانسفر نہیں ہوا</td></tr>
                    <?php else: ?>
                        <?php foreach ($transfers as $t): ?>
                            <tr>
                                <td class="small text-muted"><?php echo format_date($t['transfer_date']); ?></td>
                                <td><code><?php echo $t['reference']; ?></code></td>
                                <td class="fw-semibold text-danger"><?php echo htmlspecialchars($t['from_name']); ?></td>
                                <td class="fw-semibold text-success"><?php echo htmlspecialchars($t['to_name']); ?></td>
                                <td class="text-end fw-bold fs-6 text-primary"><?php echo format_currency($t['amount']); ?></td>
                                <td class="small"><?php echo htmlspecialchars($t['note'] ?: '-'); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars($t['user_name'] ?? 'Admin'); ?></td>
                                <td class="text-center">
                                    <div class="btn-group btn-group-sm">
                                        <button type="button" class="btn btn-outline-primary" title="ترمیم (Edit)" onclick='openEditTransferModal(<?php echo json_encode($t, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>
                                            <i class="bi bi-pencil-square"></i>
                                        </button>
                                        <form method="POST" action="accounts.php" class="d-inline" onsubmit="return confirm('کیا آپ واقعی یہ ٹرانسفر حذف کرنا چاہتے ہیں؟ دونوں اکاؤنٹس کا بیلنس واپس بحال ہو جائے گا۔');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_transfer">
                                            <input type="hidden" name="transfer_id" value="<?php echo $t['id']; ?>">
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

<!-- Add / Edit Account Modal -->
<div class="modal fade" id="accountModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-success text-white py-3">
                <h5 class="modal-title fw-bold" id="accModalTitle">نیا اکاؤنٹ شامل کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="accounts.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="save_account">
                <input type="hidden" name="account_id" id="modalAccId" value="0">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">اکاؤنٹ کا نام *</label>
                        <input type="text" name="account_name" id="accName" class="form-control" placeholder="مثلاً: دکان دراز کیش، میزان بینک، جاز کیش" required>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small">اکاؤنٹ کی قسم</label>
                            <select name="account_type" id="accType" class="form-select">
                                <option value="cash">کیش (Cash in Hand)</option>
                                <option value="bank">بینک اکاؤنٹ (Bank)</option>
                                <option value="wallet_jazzcash">جاز کیش (JazzCash)</option>
                                <option value="wallet_easypaisa">ایزی پیسہ (Easypaisa)</option>
                                <option value="other">دیگر (Other)</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small">ابتدائی بیلنس (اگر نیا ہے)</label>
                            <input type="number" step="0.01" name="initial_balance" id="accInitial" class="form-control" value="0.00">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">بینک کا نام / برانچ</label>
                        <input type="text" name="bank_name" id="accBank" class="form-control" placeholder="Meezan, HBL, UBL, Alfalah...">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">اکاؤنٹ / IBAN نمبر یا موبائل نمبر</label>
                        <input type="text" name="account_number" id="accNum" class="form-control" placeholder="03001234567 or IBAN">
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-success fw-bold px-4">محفوظ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Fund Transfer Modal -->
<div class="modal fade" id="transferModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-arrow-left-right me-2"></i> باہمی فنڈز ٹرانسفر (Internal Transfer)</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="accounts.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="transfer_funds">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ سے رقم نکالنی ہے؟ (From) *</label>
                        <select name="from_account_id" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>" <?php echo (int)$acc['id'] === (int)$default_acc_id ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($acc['account_name']); ?> (موجودہ: <?php echo format_currency($acc['current_balance']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ میں جمع کرنی ہے؟ (To) *</label>
                        <select name="to_account_id" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>" <?php echo $acc['account_type'] == 'bank' ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($acc['account_name']); ?> (موجودہ: <?php echo format_currency($acc['current_balance']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">منتقل کی جانے والی رقم (Amount) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" name="amount" class="form-control fw-bold text-primary fs-4" placeholder="0.00" required autofocus>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">تاریخ منتقلی</label>
                        <input type="date" name="transfer_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small">وضاحت / ریمارکس</label>
                        <input type="text" name="note" class="form-control" placeholder="مثلاً: دکان کیش سے بینک میں ڈیپازٹ کروایا...">
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4">رقم منتقل کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Transfer Modal -->
<div class="modal fade" id="editTransferModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow border-0">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2"></i> فنڈز ٹرانسفر میں ترمیم کریں</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="accounts.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="edit_transfer">
                <input type="hidden" name="transfer_id" id="editTrfId">
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ سے (From) *</label>
                        <select name="from_account_id" id="editTrfFrom" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">کس اکاؤنٹ میں (To) *</label>
                        <select name="to_account_id" id="editTrfTo" class="form-select" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?php echo $acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">رقم (Amount) *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-light fw-bold">Rs.</span>
                            <input type="number" step="0.01" min="0.01" name="amount" id="editTrfAmt" class="form-control fw-bold text-primary fs-4" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">تاریخ منتقلی</label>
                        <input type="date" name="transfer_date" id="editTrfDate" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small">وضاحت / ریمارکس</label>
                        <input type="text" name="note" id="editTrfNote" class="form-control">
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">منسوخ</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4">اپ ڈیٹ کریں</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openEditTransferModal(t) {
    document.getElementById('editTrfId').value = t.id;
    const fromEl = document.getElementById('editTrfFrom');
    const toEl = document.getElementById('editTrfTo');
    if (typeof syncSearchableSelect === 'function') {
        syncSearchableSelect(fromEl, t.from_account_id);
        syncSearchableSelect(toEl, t.to_account_id);
    } else {
        fromEl.value = t.from_account_id;
        toEl.value = t.to_account_id;
    }
    document.getElementById('editTrfAmt').value = t.amount;
    document.getElementById('editTrfDate').value = t.transfer_date;
    document.getElementById('editTrfNote').value = t.note || '';
    new bootstrap.Modal(document.getElementById('editTransferModal')).show();
}

function openAddAccountModal() {
    document.getElementById('accModalTitle').innerText = 'نیا اکاؤنٹ شامل کریں';
    document.getElementById('modalAccId').value = '0';
    document.getElementById('accName').value = '';
    const accTypeEl = document.getElementById('accType');
    if (typeof syncSearchableSelect === 'function') syncSearchableSelect(accTypeEl, 'bank');
    else accTypeEl.value = 'bank';
    document.getElementById('accInitial').value = '0.00';
    document.getElementById('accInitial').disabled = false;
    document.getElementById('accBank').value = '';
    document.getElementById('accNum').value = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('accountModal')).show();
}

function openEditAccountModal(a) {
    document.getElementById('accModalTitle').innerText = 'اکاؤنٹ ترمیم کریں';
    document.getElementById('modalAccId').value = a.id;
    document.getElementById('accName').value = a.account_name;
    const accTypeEl = document.getElementById('accType');
    if (typeof syncSearchableSelect === 'function') syncSearchableSelect(accTypeEl, a.account_type || 'bank');
    else accTypeEl.value = a.account_type || 'bank';
    document.getElementById('accInitial').value = a.current_balance;
    document.getElementById('accInitial').disabled = true;
    document.getElementById('accBank').value = a.bank_name;
    document.getElementById('accNum').value = a.account_number;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('accountModal')).show();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

