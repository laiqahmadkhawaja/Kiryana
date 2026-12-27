<?php
// Migration: Add is_dead column to customers for Dead / Bad Debt accounts
return function () {
    kiryana_add_column('customers', 'is_dead', 'TINYINT(1) NOT NULL DEFAULT 0', 'INTEGER NOT NULL DEFAULT 0');
};
