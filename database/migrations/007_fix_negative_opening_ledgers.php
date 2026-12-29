<?php
// Migration: Fix negative opening balances recorded in the wrong ledger column (credit vs debit)
return function () {
    global $conn;

    // 1. Fix Suppliers with negative opening_balance (advance paid to supplier -> must be debit, not credit)
    $supps = db_fetch_all("SELECT id, opening_balance FROM suppliers WHERE opening_balance < 0");
    foreach ($supps as $s) {
        $sid = (int)$s['id'];
        $op = (float)$s['opening_balance'];
        $abs_op = abs($op);
        $changed = false;

        $open_row = db_fetch_one("SELECT id, debit, credit FROM supplier_ledger WHERE supplier_id = $sid AND transaction_type = 'opening' ORDER BY id ASC LIMIT 1");
        if ($open_row) {
            if ((float)$open_row['credit'] > 0 && (float)$open_row['debit'] == 0) {
                $rid = (int)$open_row['id'];
                $conn->query("UPDATE supplier_ledger SET debit = $abs_op, credit = 0.00, notes = 'ابتدائی ایڈوانس کھاتہ' WHERE id = $rid");
                $changed = true;
            }
        } else {
            $cnt_row = db_fetch_one("SELECT COUNT(*) AS cnt FROM supplier_ledger WHERE supplier_id = $sid");
            if ($cnt_row && (int)$cnt_row['cnt'] === 0) {
                $conn->query("INSERT INTO supplier_ledger (supplier_id, transaction_type, reference_no, debit, credit, balance_after, notes)
                              VALUES ($sid, 'opening', 'OPENING-BAL', $abs_op, 0.00, $op, 'ابتدائی ایڈوانس کھاتہ')");
                $changed = true;
            }
        }

        if ($changed) {
            $rows = db_fetch_all("SELECT id, debit, credit FROM supplier_ledger WHERE supplier_id = $sid ORDER BY id ASC");
            $running = 0.00;
            foreach ($rows as $r) {
                $running += (float)$r['credit'] - (float)$r['debit'];
                $bal = round($running, 2);
                $rid = (int)$r['id'];
                $conn->query("UPDATE supplier_ledger SET balance_after = $bal WHERE id = $rid");
            }
            $final_bal = round($running, 2);
            $conn->query("UPDATE suppliers SET current_balance = $final_bal WHERE id = $sid");
        }
    }

    // 2. Fix Customers with negative opening_balance (advance from customer -> must be credit, not debit)
    $custs = db_fetch_all("SELECT id, opening_balance FROM customers WHERE opening_balance < 0");
    foreach ($custs as $c) {
        $cid = (int)$c['id'];
        $op = (float)$c['opening_balance'];
        $abs_op = abs($op);
        $changed = false;

        $open_row = db_fetch_one("SELECT id, debit, credit FROM customer_ledger WHERE customer_id = $cid AND transaction_type = 'opening' ORDER BY id ASC LIMIT 1");
        if ($open_row) {
            if ((float)$open_row['debit'] > 0 && (float)$open_row['credit'] == 0) {
                $rid = (int)$open_row['id'];
                $conn->query("UPDATE customer_ledger SET debit = 0.00, credit = $abs_op, notes = 'ابتدائی ایڈوانس کھاتہ' WHERE id = $rid");
                $changed = true;
            }
        } else {
            $cnt_row = db_fetch_one("SELECT COUNT(*) AS cnt FROM customer_ledger WHERE customer_id = $cid");
            if ($cnt_row && (int)$cnt_row['cnt'] === 0) {
                $conn->query("INSERT INTO customer_ledger (customer_id, transaction_type, reference_no, debit, credit, balance_after, notes)
                              VALUES ($cid, 'opening', 'OPENING-BAL', 0.00, $abs_op, $op, 'ابتدائی ایڈوانس کھاتہ')");
                $changed = true;
            }
        }

        if ($changed) {
            $rows = db_fetch_all("SELECT id, debit, credit FROM customer_ledger WHERE customer_id = $cid ORDER BY id ASC");
            $running = 0.00;
            foreach ($rows as $r) {
                $running += (float)$r['debit'] - (float)$r['credit'];
                $bal = round($running, 2);
                $rid = (int)$r['id'];
                $conn->query("UPDATE customer_ledger SET balance_after = $bal WHERE id = $rid");
            }
            $final_bal = round($running, 2);
            $conn->query("UPDATE customers SET current_balance = $final_bal WHERE id = $cid");
        }
    }
};
