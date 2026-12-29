<?php

return [
    'states' => [
        'awaiting_payment' => 'Awaiting payment', 'processing' => 'Processing',
        'needs_review' => 'Needs review', 'expired' => 'Expired', 'failed' => 'Failed',
        'cancelled' => 'Cancelled', 'completed' => 'Completed',
    ],
    'minimum' => 'Minimum Deposit (USD)',
    'minimum_help' => 'Applies to NOWPayments only. The selected coin and network may require more.',
    'reveal' => 'Show saved key',
    'hide' => 'Hide saved key',
    'password' => 'Confirm your admin password',
    'reveal_failed' => 'Could not show the key. Check your password or try again later.',
    'api_key' => 'API Key',
    'ipn_secret' => 'IPN Secret Key',
    'checkout_status' => 'Checkout status',
    'provider_payment_id' => 'Provider payment ID',
    'reconcile_error' => 'Status check error',
    'last_checked' => 'Last checked',
    'key_saved' => 'Saved. Leave blank to keep the current key. Use the eye to view it.',
    'sandbox_key' => 'Enter a key from your NOWPayments Sandbox account.',
    'usd_wallet_required' => 'NOWPayments requires a USD wallet.',
    'keys_required' => 'Enter both Sandbox keys before enabling NOWPayments.',
    'checkout_unavailable' => 'NOWPayments could not create a checkout. Check the amount or try again later.',
    'checkout_review' => 'This checkout is awaiting review. Check your wallet history before making another payment.',
];
