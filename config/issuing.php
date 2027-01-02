<?php

// Provision from the issuer-approved business roster, independently of user-editable profiles.
$programs = [];
foreach (['test', 'live'] as $mode) {
    $prefix = 'ISSUING_'.strtoupper($mode).'_';
    $programs[$mode] = [
        'monitor_balance' => (bool) env($prefix.'MONITOR_BALANCE', false),
        'balance_alert_cents' => (int) env($prefix.'BALANCE_ALERT_CENTS', 0),
        'account' => (string) env($prefix.'COMPANY_ACCOUNT', ''),
        'webhook_account' => (string) env($prefix.'WEBHOOK_ACCOUNT', ''),
        // Explicit compatibility switch for installations that still issue funded cards.
        'allow_reserved_orders' => (bool) env($prefix.'ALLOW_RESERVED_ORDERS', false),
        // Linked orders use issuer spending controls and post-confirmation settlement webhooks.
        'allow_legacy_linked_orders' => (bool) env($prefix.'ALLOW_LEGACY_LINKED_ORDERS', false),
        'members' => array_map('trim', explode(',', (string) env($prefix.'COMPANY_USERS', ''))),
    ];
}

return $programs;
