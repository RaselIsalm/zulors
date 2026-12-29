<?php

return [
    'mail_checkout' => env('BINANCE_MAIL_CHECKOUT',
        env('APP_ENV') === 'staging' && env('APP_URL') === 'https://testing.zulors.com'),
    'maildir' => env('BINANCE_MAILDIR', dirname(base_path(), 2).'/email/zulors.com/binance-deposits-testing/.maildir'),
    'support_whatsapp' => env('BINANCE_SUPPORT_WHATSAPP'),
];
