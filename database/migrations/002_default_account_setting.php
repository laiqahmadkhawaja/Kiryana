<?php
// Migration: Ensure default_payment_account_id setting is initialized
return function () {
    $cur = get_setting('default_payment_account_id', '');
    if ($cur === '') {
        $cash = db_fetch_one("SELECT id FROM accounts WHERE account_type = 'cash' AND status = 'active' ORDER BY id ASC LIMIT 1");
        if ($cash) {
            set_setting('default_payment_account_id', (string)$cash['id']);
        }
    }
};
