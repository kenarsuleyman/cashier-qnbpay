<?php

namespace CashierQnbpay;

use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Validated configuration of one QNBpay connection (config/cashier-qnbpay.php).
 */
final readonly class QnbpayConfig
{
    public const TEST_URL = 'https://test.qnbpay.com.tr/ccpayment';

    public const LIVE_URL = 'https://portal.qnbpay.com.tr/ccpayment';

    public function __construct(
        /** "qnbpay", or "qnbpay:connection". */
        public string $gateway,
        public bool $sandbox,
        public string $appId,
        #[\SensitiveParameter] public string $appSecret,
        #[\SensitiveParameter] public string $merchantKey,
        public string $baseUrl,
        /** Webhook key names from the QNBpay panel (Ayarlar > Entegrasyon & API), sent with each request. */
        public ?string $saleWebhookKey = null,
        public ?string $refundWebhookKey = null,
        public string $locale = 'tr',
        public int $timeout = 30,
        public int $connectTimeout = 10,
    ) {
    }

    /**
     * @param  array  $config  the "cashier-qnbpay" config array
     *
     * @throws GatewayMisconfigured
     */
    public static function fromConfig(array $config, ?string $connection = null): self
    {
        $gateway = 'qnbpay'.($connection !== null ? ":{$connection}" : '');

        if ($connection !== null) {
            $overrides = $config['connections'][$connection] ?? throw GatewayMisconfigured::unknownConnection('qnbpay', $connection);
            $config = array_replace_recursive($config, $overrides);
        }

        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOL);
        $baseUrl = rtrim((string) ($config['base_url'] ?? '') ?: ($sandbox ? self::TEST_URL : self::LIVE_URL), '/');

        foreach (['app_id' => 'QNBPAY_APP_ID', 'app_secret' => 'QNBPAY_APP_SECRET', 'merchant_key' => 'QNBPAY_MERCHANT_KEY'] as $key => $env) {
            if ((string) ($config[$key] ?? '') === '') {
                throw GatewayMisconfigured::invalid($gateway, "set {$env}.");
            }
        }

        if ($sandbox !== str_contains($baseUrl, 'test.qnbpay.com.tr')) {
            throw GatewayMisconfigured::invalid($gateway, $sandbox
                ? 'QNBPAY_SANDBOX is true, but the base URL is not the test host.'
                : 'the test host is configured while QNBPAY_SANDBOX is false.');
        }

        return new self(
            gateway: $gateway,
            sandbox: $sandbox,
            appId: (string) $config['app_id'],
            appSecret: (string) $config['app_secret'],
            merchantKey: (string) $config['merchant_key'],
            baseUrl: $baseUrl,
            saleWebhookKey: ($config['webhooks']['sale'] ?? '') ?: null,
            refundWebhookKey: ($config['webhooks']['refund'] ?? '') ?: null,
            locale: (string) ($config['locale'] ?? 'tr'),
            timeout: (int) ($config['http']['timeout'] ?? 30),
            connectTimeout: (int) ($config['http']['connect_timeout'] ?? 10),
        );
    }
}
