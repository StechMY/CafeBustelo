<?php

return [
    'auto_approve_bank_accounts' => env('BANK_ACCOUNT_AUTO_APPROVE', true),
    'fee_percent' => env('WITHDRAW_FEE_PERCENT', 7),
    'processing_time' => env('WITHDRAW_PROCESSING_TIME', '24-72 hours'),
];
