<?php
// Migration: Create account_adjustments table for payment/balance adjustment entries
return function () {
    global $conn;
    $conn->query("CREATE TABLE IF NOT EXISTS account_adjustments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_id INT NOT NULL,
        adjust_type ENUM('in', 'out') NOT NULL DEFAULT 'in',
        amount DECIMAL(15,2) NOT NULL,
        reference_no VARCHAR(50) DEFAULT '',
        reason TEXT,
        adjust_date DATE NOT NULL,
        created_by INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (account_id),
        INDEX (adjust_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
};
