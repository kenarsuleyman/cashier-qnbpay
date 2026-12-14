<?php

return [

    /*
    |--------------------------------------------------------------------------
    | QNBpay Credentials
    |--------------------------------------------------------------------------
    |
    | From the merchant panel: Ayarlar > Entegrasyon & API (APP KEY, APP SECRET,
    | Merchant KEY). Set CASHIER_GATEWAY=qnbpay to make QNBpay the default
    | cashier-core gateway.
    |
    | QNBPAY_SANDBOX=true uses the test environment (test.qnbpay.com.tr). Configuration
    | is validated when the gateway is first used; run "php artisan cashier:doctor"
    | to check it. Merchant keys contain "$": single-quote them in .env.
    |
    */

    'sandbox' => env('QNBPAY_SANDBOX', false),

    'app_id' => env('QNBPAY_APP_ID'),

    'app_secret' => env('QNBPAY_APP_SECRET'),

    'merchant_key' => env('QNBPAY_MERCHANT_KEY'),

    // Leave empty: the test or live host is picked from "sandbox".
    'base_url' => env('QNBPAY_BASE_URL'),

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | In the merchant panel (Ayarlar > Entegrasyon & API > Ekle), add a "Satış
    | Web Hook" and an "İade Web Hook" key, both pointing to
    | https://your-app.com/cashier/webhook/qnbpay, and put the key names here.
    | They are sent with every payment / refund so QNBpay knows which URL to
    | call. Recommended: refunds settle later and the refund webhook is the
    | fastest way to learn the outcome (the billing run also looks them up).
    |
    */

    'webhooks' => [
        'sale' => env('QNBPAY_SALE_WEBHOOK_KEY'),
        'refund' => env('QNBPAY_REFUND_WEBHOOK_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */

    'locale' => env('QNBPAY_LOCALE', 'tr'),

    'http' => [
        'timeout' => env('QNBPAY_HTTP_TIMEOUT', 30),
        'connect_timeout' => env('QNBPAY_HTTP_CONNECT_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections (several merchant accounts)
    |--------------------------------------------------------------------------
    |
    | Each connection overrides the settings above. Use it as "qnbpay:name":
    |
    |     $user->newSubscription('default', 'pro')->gateway('qnbpay:storeB')->create($method);
    |     Qnbpay::gateway('storeB')->installmentOptions(...);
    |
    | API calls are logged through cashier-core: set CASHIER_LOGGER to a log channel.
    |
    */

    'connections' => [
        // 'storeB' => [
        //     'app_id' => env('QNBPAY_STOREB_APP_ID'),
        //     'app_secret' => env('QNBPAY_STOREB_APP_SECRET'),
        //     'merchant_key' => env('QNBPAY_STOREB_MERCHANT_KEY'),
        // ],
    ],

];
