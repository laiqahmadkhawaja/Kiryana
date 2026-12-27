<?php
// ajax/sync.php - Mobile Offline <-> Live Server Sync Endpoint
require_once __DIR__ . '/../config/app.php';

header('Content-Type: application/json; charset=utf-8');

$is_sqlite = ($conn instanceof SqliteMysqliConn);
$remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
$is_local_loopback = $is_sqlite && ($remote_addr === '127.0.0.1' || $remote_addr === '::1');
$header_token = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? ($_GET['sync_token'] ?? '');
$valid_token = get_setting('sync_api_token', '');

$authorized = is_logged_in()
    || $is_local_loopback
    || ($valid_token !== '' && hash_equals($valid_token, (string)$header_token));

if (!$authorized) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$action = $_REQUEST['action'] ?? '';
$master_tables = ['settings', 'users', 'units', 'categories', 'brands', 'accounts', 'products', 'customers', 'suppliers'];
$tx_tables = ['shifts', 'sales', 'sale_items', 'sale_payments', 'expenses', 'customer_ledger', 'supplier_ledger'];
$sync_tables = array_merge($master_tables, $tx_tables);

// 1. Export master/reference snapshot from Live Server (or current DB)
if ($action === 'export_snapshot') {
    $data = [];
    foreach ($sync_tables as $tbl) {
        $data[$tbl] = db_fetch_all("SELECT * FROM `$tbl`");
    }
    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'tables' => $data,
    ]);
    exit;
}

// 2. Import snapshot into local SQLite cache
if ($action === 'import_snapshot') {
    $input = json_decode(file_get_contents('php://input'), true);
    $tables = $input['tables'] ?? [];
    if (!is_array($tables) || empty($tables)) {
        echo json_encode(['success' => false, 'message' => 'Invalid snapshot payload']);
        exit;
    }

    $conn->begin_transaction();
    try {
        if ($is_sqlite) {
            $conn->query("PRAGMA foreign_keys = OFF");
        } else {
            $conn->query("SET FOREIGN_KEY_CHECKS = 0");
        }

        $pending_row = db_fetch_one("SELECT COUNT(*) AS cnt FROM sync_queue WHERE status = 'pending'");
        $has_pending = $pending_row && (int)$pending_row['cnt'] > 0;

        foreach ($sync_tables as $tbl) {
            if ($has_pending && in_array($tbl, $tx_tables, true)) {
                // Do not overwrite local transactional tables while offline items are still pending upload
                continue;
            }
            if (!isset($tables[$tbl]) || !is_array($tables[$tbl])) {
                continue;
            }
            $rows = $tables[$tbl];
            if ($tbl === 'settings') {
                // Upsert settings without wiping local migration flags
                foreach ($rows as $row) {
                    $k = $row['setting_key'] ?? '';
                    if ($k === '' || strpos($k, 'schema_mig_') === 0 || $k === 'last_migrated_commit') {
                        continue;
                    }
                    set_setting($k, $row['setting_value'] ?? '');
                }
                continue;
            }

            // Replace table rows with latest server snapshot
            $conn->query("DELETE FROM `$tbl`");
            foreach ($rows as $row) {
                if (!is_array($row) || empty($row)) continue;
                $cols = [];
                $vals = [];
                foreach ($row as $col => $val) {
                    $cols[] = "`" . db_escape($col) . "`";
                    if ($val === null) {
                        $vals[] = "NULL";
                    } else {
                        $vals[] = "'" . db_escape((string)$val) . "'";
                    }
                }
                $sql = "INSERT INTO `$tbl` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")";
                $conn->query($sql);
            }
        }

        set_setting('last_sync_at', date('Y-m-d H:i:s'));

        if ($is_sqlite) {
            $conn->query("PRAGMA foreign_keys = ON");
        } else {
            $conn->query("SET FOREIGN_KEY_CHECKS = 1");
        }
        $conn->commit();
        echo json_encode(['success' => true, 'synced_at' => date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// 3. Get pending offline queue items (called by Android on local SQLite)
if ($action === 'get_pending') {
    $rows = db_fetch_all("SELECT id, client_uuid, entity_type, payload_json, created_at FROM sync_queue WHERE status = 'pending' ORDER BY id ASC");
    echo json_encode(['success' => true, 'items' => $rows]);
    exit;
}

// 4. Mark queue items as synced/failed (called by Android on local SQLite)
if ($action === 'mark_synced') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $uuids = $input['synced_uuids'] ?? [];
    $failed = $input['failed'] ?? [];

    $now = db_escape(date('Y-m-d H:i:s'));
    foreach ($uuids as $u) {
        $u_esc = db_escape((string)$u);
        $conn->query("UPDATE sync_queue SET status = 'synced', synced_at = '$now', error_msg = NULL WHERE client_uuid = '$u_esc'");
    }
    foreach ($failed as $f) {
        $u_esc = db_escape((string)($f['client_uuid'] ?? ''));
        $err_esc = db_escape((string)($f['error'] ?? 'Unknown error'));
        if ($u_esc !== '') {
            $conn->query("UPDATE sync_queue SET status = 'failed', error_msg = '$err_esc' WHERE client_uuid = '$u_esc'");
        }
    }
    echo json_encode(['success' => true]);
    exit;
}

// 5. Push batch of offline transactions to Live Server (idempotent via client_uuid)
if ($action === 'push_batch') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $items = $input['items'] ?? [];
    $synced_uuids = [];
    $failed = [];

    foreach ($items as $item) {
        $uuid = trim((string)($item['client_uuid'] ?? ''));
        $entity = $item['entity_type'] ?? '';
        $payload = is_string($item['payload_json'] ?? null)
            ? json_decode($item['payload_json'], true)
            : ($item['payload'] ?? []);

        if ($uuid === '' || !is_array($payload)) {
            $failed[] = ['client_uuid' => $uuid, 'error' => 'Invalid item payload'];
            continue;
        }

        if ($entity === 'sale') {
            $uuid_esc = db_escape($uuid);
            $existing = db_fetch_one("SELECT id FROM sales WHERE client_uuid = '$uuid_esc' LIMIT 1");
            if ($existing) {
                $synced_uuids[] = $uuid;
                continue;
            }

            $conn->begin_transaction();
            try {
                $customer_id = (int)($payload['customer_id'] ?? 0);
                $customer_name = trim((string)($payload['customer_name'] ?? 'Walk-in Customer'));
                $customer_type = $payload['customer_type'] ?? 'retail';
                $sale_type = $payload['sale_type'] ?? 'cash';
                $subtotal = (float)($payload['subtotal'] ?? 0);
                $discount_amount = (float)($payload['discount_amount'] ?? 0);
                $tax_amount = (float)($payload['tax_amount'] ?? 0);
                $grand_total = (float)($payload['grand_total'] ?? 0);
                $paid_amount = (float)($payload['paid_amount'] ?? 0);
                $balance_amount = (float)($payload['balance_amount'] ?? 0);
                $change_amount = (float)($payload['change_amount'] ?? 0);
                $payment_account_id = (int)($payload['payment_account_id'] ?? 1);
                $payment_method = $payload['payment_method'] ?? 'Cash';
                $notes = trim((string)($payload['notes'] ?? ''));
                $sale_items = $payload['items'] ?? [];
                $split_payments = $payload['split_payments'] ?? [];
                $user_id = (int)($payload['user_id'] ?? ($_SESSION['user_id'] ?? 1));
                $created_at = $payload['created_at'] ?? date('Y-m-d H:i:s');

                if (empty($sale_items)) {
                    throw new Exception('Empty sale items');
                }

                $invoice_no = generate_doc_no('sales', 'INV-', 'invoice_no');
                $inv_esc = db_escape($invoice_no);
                $cust_name_esc = db_escape($customer_name);
                $cust_type_esc = db_escape($customer_type);
                $sale_type_esc = db_escape($sale_type);
                $pay_method_esc = db_escape($payment_method);
                $notes_esc = db_escape($notes . ($notes ? ' ' : '') . '[Offline Sync]');
                $created_at_esc = db_escape($created_at);

                $sql = "INSERT INTO sales (invoice_no, shift_id, customer_id, customer_name, customer_type, sale_type, subtotal, discount_amount, tax_amount, grand_total, paid_amount, balance_amount, change_amount, payment_account_id, payment_method, status, notes, created_by, created_at, client_uuid)
                        VALUES ('$inv_esc', 0, $customer_id, '$cust_name_esc', '$cust_type_esc', '$sale_type_esc', $subtotal, $discount_amount, $tax_amount, $grand_total, $paid_amount, $balance_amount, $change_amount, $payment_account_id, '$pay_method_esc', 'completed', '$notes_esc', $user_id, '$created_at_esc', '$uuid_esc')";
                if (!$conn->query($sql)) {
                    throw new Exception('Sale insert failed: ' . $conn->error);
                }
                $sale_id = $conn->insert_id;

                foreach ($sale_items as $it) {
                    $pid = (int)($it['product_id'] ?? 0);
                    $pname = db_escape((string)($it['name'] ?? ($it['product_name'] ?? '')));
                    $unit_name = db_escape((string)($it['unit_symbol'] ?? ($it['unit_name'] ?? '')));
                    $qty = (float)($it['qty'] ?? 0);
                    $unit_price = (float)($it['price'] ?? ($it['unit_price'] ?? 0));
                    $cost_price = (float)($it['cost_price'] ?? 0);
                    $item_disc = (float)($it['discount'] ?? 0);
                    $item_subtotal = (float)($it['subtotal'] ?? ($qty * $unit_price));

                    $p_row = db_fetch_one("SELECT current_stock, purchase_price FROM products WHERE id = $pid");
                    $prev_stock = $p_row ? (float)$p_row['current_stock'] : 0;
                    if ($cost_price <= 0 && $p_row) {
                        $cost_price = (float)$p_row['purchase_price'];
                    }
                    $new_stock = $prev_stock - $qty;

                    $conn->query("INSERT INTO sale_items (sale_id, product_id, product_name, unit_name, quantity, unit_price, cost_price, discount, subtotal)
                                  VALUES ($sale_id, $pid, '$pname', '$unit_name', $qty, $unit_price, $cost_price, $item_disc, $item_subtotal)");

                    $conn->query("UPDATE products SET current_stock = $new_stock WHERE id = $pid");
                    $conn->query("INSERT INTO stock_ledger (product_id, transaction_type, reference_id, reference_no, qty_out, balance_after, cost_price, sale_price, notes, created_by)
                                  VALUES ($pid, 'sale', $sale_id, '$inv_esc', $qty, $new_stock, $cost_price, $unit_price, 'Offline Sync Sale #$inv_esc', $user_id)");
                }

                if ($sale_type === 'split' && !empty($split_payments)) {
                    foreach ($split_payments as $sp) {
                        $sp_acc_id = (int)($sp['account_id'] ?? 1);
                        $sp_method = db_escape((string)($sp['method'] ?? 'Cash'));
                        $sp_amount = (float)($sp['amount'] ?? 0);
                        $sp_note = db_escape((string)($sp['note'] ?? ''));
                        if ($sp_amount > 0) {
                            $conn->query("INSERT INTO sale_payments (sale_id, account_id, payment_method, amount, note)
                                          VALUES ($sale_id, $sp_acc_id, '$sp_method', $sp_amount, '$sp_note')");
                            $conn->query("UPDATE accounts SET current_balance = current_balance + $sp_amount WHERE id = $sp_acc_id");
                        }
                    }
                } elseif ($paid_amount > 0 && $payment_account_id > 0) {
                    $net_cash = $paid_amount - $change_amount;
                    $conn->query("UPDATE accounts SET current_balance = current_balance + $net_cash WHERE id = $payment_account_id");
                }

                if ($customer_id > 0 && $balance_amount > 0) {
                    $cust = db_fetch_one("SELECT current_balance FROM customers WHERE id = $customer_id");
                    $prev_bal = $cust ? (float)$cust['current_balance'] : 0.00;
                    $new_bal = $prev_bal + $balance_amount;
                    $conn->query("UPDATE customers SET current_balance = $new_bal WHERE id = $customer_id");
                    $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_id, reference_no, debit, credit, balance_after, account_id, notes, created_by)
                                  VALUES ($customer_id, 'sale', $sale_id, '$inv_esc', $balance_amount, 0.00, $new_bal, $payment_account_id, 'Offline Sync Sale - Inv #$inv_esc', $user_id)");
                }

                log_audit("Offline Sale Synced", "sales", $sale_id, "UUID: $uuid, Invoice: $invoice_no, Total: $grand_total");
                $conn->commit();
                $synced_uuids[] = $uuid;
            } catch (Throwable $e) {
                $conn->rollback();
                $failed[] = ['client_uuid' => $uuid, 'error' => $e->getMessage()];
            }
        } else {
            $failed[] = ['client_uuid' => $uuid, 'error' => 'Unsupported entity_type: ' . $entity];
        }
    }

    echo json_encode([
        'success' => true,
        'synced_uuids' => $synced_uuids,
        'failed' => $failed,
    ]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid sync action']);
