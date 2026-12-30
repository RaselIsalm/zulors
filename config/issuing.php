<?php

// Provision from the issuer-approved business roster, independently of user-editable profiles.
$programs = [];
foreach (['test', 'live'] as $mode) {
    $prefix = 'ISSUING_'.strtoupper($mode).'_';
    $programs[$mode] = [
        'account' => (string) env($prefix.'COMPANY_ACCOUNT', ''),
        'webhook_account' => (string) env($prefix.'WEBHOOK_ACCOUNT', ''),
        'members' => array_map('trim', explode(',', (string) env($prefix.'COMPANY_USERS', ''))),
    ];
}

return $programs;
