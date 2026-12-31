<?php
// Migration: Sync stale OPENING-BAL ledger rows where customers/suppliers opening_balance was updated directly
return function () {
    global $conn;

    // 1. Customers: sync OPENING-BAL when opening_balance matches current_balance (no tx yet) or for #94 (recalculated from stale opening)
    $custs = db_fetch_all("SELECT id, opening_balance, current_balance FROM customers");
    foreach ($custs as $c) {
        $cid = (int)$c['id'];
        $op  = round((float)$c['opening_balance'], 2);
        $cur = round((float)$c['current_balance'], 2);

        if (abs($cur - $op) > 0.01 && $cid !== 94) {
            continue;
        }

        $open_row = db_fetch_one("SELECT id, debit, credit FROM customer_ledger WHERE customer_id = $cid AND transaction_type = 'opening' ORDER BY id ASC LIMIT 1");
        if (!$open_row) continue;

        $led_op = round((float)$open_row['debit'] - (float)$open_row['credit'], 2);
        if (abs($op - $led_op) > 0.01) {
            $rid = (int)$open_row['id'];
            $new_debit  = $op > 0 ? $op : 0.00;
            $new_credit = $op < 0 ? abs($op) : 0.00;
            $conn->query("UPDATE customer_ledger SET debit = $new_debit, credit = $new_credit WHERE id = $rid");

            $rows = db_fetch_all("SELECT id, debit, credit FROM customer_ledger WHERE customer_id = $cid ORDER BY id ASC");
            $running = 0.00;
            foreach ($rows as $r) {
                $running += (float)$r['debit'] - (float)$r['credit'];
                $bal = round($running, 2);
                $conn->query("UPDATE customer_ledger SET balance_after = $bal WHERE id = " . (int)$r['id']);
            }
            $final_bal = round($running, 2);
            $conn->query("UPDATE customers SET current_balance = $final_bal WHERE id = $cid");
        }
    }

    // 2. Suppliers: sync OPENING-BAL when opening_balance matches current_balance
    $supps = db_fetch_all("SELECT id, opening_balance, current_balance FROM suppliers");
    foreach ($supps as $s) {
        $sid = (int)$s['id'];
        $op  = round((float)$s['opening_balance'], 2);
        $cur = round((float)$s['current_balance'], 2);
        if (abs($cur - $op) > 0.01) continue;

        $open_row = db_fetch_one("SELECT id, debit, credit FROM supplier_ledger WHERE supplier_id = $sid AND transaction_type = 'opening' ORDER BY id ASC LIMIT 1");
        if (!$open_row) continue;

        $led_op = round((float)$open_row['credit'] - (float)$open_row['debit'], 2);
        if (abs($op - $led_op) > 0.01) {
            $rid = (int)$open_row['id'];
            $new_credit = $op > 0 ? $op : 0.00;
            $new_debit  = $op < 0 ? abs($op) : 0.00;
            $conn->query("UPDATE supplier_ledger SET debit = $new_debit, credit = $new_credit WHERE id = $rid");

            $rows = db_fetch_all("SELECT id, debit, credit FROM supplier_ledger WHERE supplier_id = $sid ORDER BY id ASC");
            $running = 0.00;
            foreach ($rows as $r) {
                $running += (float)$r['credit'] - (float)$r['debit'];
                $bal = round($running, 2);
                $conn->query("UPDATE supplier_ledger SET balance_after = $bal WHERE id = " . (int)$r['id']);
            }
            $final_bal = round($running, 2);
            $conn->query("UPDATE suppliers SET current_balance = $final_bal WHERE id = $sid");
        }
    }
};
