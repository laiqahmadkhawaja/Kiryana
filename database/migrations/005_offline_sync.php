<?php
// database/migrations/005_offline_sync.php - Offline Sync Queue & Idempotency Columns

return function () {
    global $conn;

    // 1. Offline sync queue table
    $conn->query("CREATE TABLE IF NOT EXISTS sync_queue (
        id INT AUTO_INCREMENT PRIMARY KEY,
        client_uuid VARCHAR(64) UNIQUE NOT NULL,
        entity_type VARCHAR(40) NOT NULL,
        payload_json LONGTEXT NOT NULL,
        status VARCHAR(20) DEFAULT 'pending',
        error_msg TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        synced_at TIMESTAMP NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    // 2. Idempotency UUID on sales so offline sales never duplicate on server
    kiryana_add_column('sales', 'client_uuid', 'VARCHAR(64) NULL', 'TEXT NULL');

    // 3. Ensure a persistent sync_api_token exists for mobile background sync
    $tok = get_setting('sync_api_token', '');
    if ($tok === '') {
        $tok = bin2hex(random_bytes(16));
        set_setting('sync_api_token', $tok);
    }
};
