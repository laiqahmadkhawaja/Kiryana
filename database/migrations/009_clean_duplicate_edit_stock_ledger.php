<?php
// Migration: Remove historical duplicate stock_ledger rows left by Sale/Purchase edits before fix 16d369d
return function () {
    global $conn;

    // For any (transaction_type, reference_id, product_id) that has an Edited row,
    // keep only the row(s) from the latest created_at (or highest id per edit) and remove older superseded rows.
    $dups = db_fetch_all("SELECT transaction_type, reference_id, product_id, MAX(id) AS keep_id, COUNT(*) AS cnt
                          FROM stock_ledger
                          WHERE reference_id > 0
                            AND transaction_type IN ('sale', 'purchase')
                            AND (notes LIKE 'Sale Edited%' OR notes LIKE 'Purchase Edited%' OR EXISTS (
                                SELECT 1 FROM stock_ledger s2
                                WHERE s2.transaction_type = stock_ledger.transaction_type
                                  AND s2.reference_id = stock_ledger.reference_id
                                  AND s2.product_id = stock_ledger.product_id
                                  AND (s2.notes LIKE 'Sale Edited%' OR s2.notes LIKE 'Purchase Edited%')
                            ))
                          GROUP BY transaction_type, reference_id, product_id
                          HAVING COUNT(*) > 1");

    foreach ($dups as $d) {
        $tt = db_escape($d['transaction_type']);
        $rid = (int)$d['reference_id'];
        $pid = (int)$d['product_id'];
        $keep_id = (int)$d['keep_id'];
        $conn->query("DELETE FROM stock_ledger WHERE transaction_type = '$tt' AND reference_id = $rid AND product_id = $pid AND id < $keep_id");
    }
};
