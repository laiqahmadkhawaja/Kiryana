<?php
// Migration: Create supplier_bonus_profits table for tracking advance-settlement / scheme bonus profits
return function () {
    global $conn;
    $conn->query("CREATE TABLE IF NOT EXISTS supplier_bonus_profits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        supplier_id INT NOT NULL,
        ledger_id INT DEFAULT 0,
        amount DECIMAL(15,2) NOT NULL,
        bonus_date DATE NOT NULL,
        reference_no VARCHAR(50) DEFAULT '',
        notes TEXT,
        created_by INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (supplier_id),
        INDEX (bonus_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
};
