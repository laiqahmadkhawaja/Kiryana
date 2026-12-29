<?php
// Migration: Add Advance Tax, Freight Rebate, and Driver Bilty Freight columns to purchases
return function () {
    global $conn;
    kiryana_add_column('purchases', 'advance_tax', 'DECIMAL(15,2) NOT NULL DEFAULT 0.00', 'REAL NOT NULL DEFAULT 0.00');
    kiryana_add_column('purchases', 'freight_rebate', 'DECIMAL(15,2) NOT NULL DEFAULT 0.00', 'REAL NOT NULL DEFAULT 0.00');
    kiryana_add_column('purchases', 'freight_paid', 'DECIMAL(15,2) NOT NULL DEFAULT 0.00', 'REAL NOT NULL DEFAULT 0.00');
    kiryana_add_column('purchases', 'freight_account_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
    kiryana_add_column('purchases', 'bilty_no', "VARCHAR(50) DEFAULT ''", "TEXT DEFAULT ''");

    // Ensure a Transport / Freight expense category exists
    $chk = db_fetch_one("SELECT id FROM expense_categories WHERE name_en LIKE '%Freight%' OR name_en LIKE '%Transport%' OR name_ur LIKE '%کرایہ%' LIMIT 1");
    if (!$chk) {
        $conn->query("INSERT INTO expense_categories (name_en, name_ur, status) VALUES ('Transport / Freight', 'کرایہ / بلٹی', 'active')");
    }
};
