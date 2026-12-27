<?php
// Migration: Ensure core incremental columns exist on MySQL & SQLite
return function () {
    kiryana_add_column('products', 'min_sale_price', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00', 'REAL NOT NULL DEFAULT 0.00');
    kiryana_add_column('sales', 'shift_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
    kiryana_add_column('expenses', 'shift_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
    kiryana_add_column('expenses', 'reference_no', "VARCHAR(50) DEFAULT ''", "TEXT DEFAULT ''");
    kiryana_add_column('purchases', 'payment_account_id', 'INT DEFAULT 0', 'INTEGER DEFAULT 0');
    kiryana_add_column('sale_items', 'returned_qty', 'DECIMAL(12,3) DEFAULT 0.000', 'REAL DEFAULT 0.000');
};
