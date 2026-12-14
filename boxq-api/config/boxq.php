<?php

return [
    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost:5173')),

    'registration' => [
        'allow_public' => filter_var(env('BOXQ_ALLOW_PUBLIC_REGISTRATION', false), FILTER_VALIDATE_BOOLEAN),
        'default_role' => 'employee',
    ],

    'currency' => [
        'allowed' => ['USD', 'IDR'],
        'base' => 'USD',
        'default_idr_rate' => (float) env('BOXQ_DEFAULT_IDR_RATE', 15500),
        'min_idr_rate' => (float) env('BOXQ_MIN_IDR_RATE', 1000),
        'max_idr_rate' => (float) env('BOXQ_MAX_IDR_RATE', 100000),
        'fx_url' => env('BOXQ_FX_URL', 'https://api.exchangerate-api.com/v4/latest/USD'),
        'fx_cache_seconds' => (int) env('BOXQ_FX_CACHE_SECONDS', 3600),
        'fx_timeout_seconds' => (int) env('BOXQ_FX_TIMEOUT_SECONDS', 5),
    ],

    'tax' => [
        'rate' => (float) env('BOXQ_TAX_RATE', 0.11),
    ],

    'approvals' => [
        'auto_approve_under_usd' => (float) env('BOXQ_AUTO_APPROVE_UNDER_USD', 500),
        'vp_above_usd' => (float) env('BOXQ_VP_ABOVE_USD', 5000),
        'token_ttl_hours' => (int) env('BOXQ_APPROVAL_TOKEN_TTL_HOURS', 168),
    ],

    'payments' => [
        'enabled' => filter_var(env('BOXQ_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'tolerance' => (float) env('BOXQ_PAYMENT_TOLERANCE', 1.0),
    ],

    'matching' => [
        'price_tolerance_pct' => (float) env('BOXQ_MATCH_PRICE_TOLERANCE_PCT', 2.0),
        'qty_tolerance_pct' => (float) env('BOXQ_MATCH_QTY_TOLERANCE_PCT', 0.0),
        'amount_tolerance_usd' => (float) env('BOXQ_MATCH_AMOUNT_TOLERANCE_USD', 5.0),
        'enforce_on_payment' => filter_var(env('BOXQ_ENFORCE_3WAY_MATCH', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'attachments' => [
        'disk' => env('BOXQ_ATTACHMENT_DISK', env('FILESYSTEM_DISK', 'local')),
        'max_kb' => (int) env('BOXQ_ATTACHMENT_MAX_KB', 5120),
    ],

    'notifications' => [
        'max_per_user' => (int) env('BOXQ_MAX_NOTIFICATIONS', 50),
        'fallback_approver' => env('BOXQ_FALLBACK_APPROVER_EMAIL'),
    ],

    'pagination' => [
        'per_page' => (int) env('BOXQ_PER_PAGE', 15),
        'max_per_page' => (int) env('BOXQ_MAX_PER_PAGE', 100),
    ],
];
