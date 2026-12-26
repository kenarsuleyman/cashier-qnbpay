<?php

namespace CashierQnbpay\Tests;

use CashierCore\CashierServiceProvider;
use CashierCore\Gateway\Data\CardData;
use CashierQnbpay\Api\HashKey;
use CashierQnbpay\QnbpayServiceProvider;
use CashierQnbpay\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected const MERCHANT_KEY = '$2y$10$test.merchant.key';

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class, QnbpayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');
        $app['config']->set('cashier.gateway', 'qnbpay');
        $app['config']->set('cashier-qnbpay.sandbox', true);
        $app['config']->set('cashier-qnbpay.app_id', 'test-app-id');
        $app['config']->set('cashier-qnbpay.app_secret', 'test-app-secret');
        $app['config']->set('cashier-qnbpay.merchant_key', self::MERCHANT_KEY);
        $app['config']->set('cashier-qnbpay.base_url', 'https://test.qnbpay.com.tr/ccpayment');
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10050, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/kenarsuleyman/cashier-core/database/migrations');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function createCustomer(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.com',
            'phone' => '+905350000000',
            'identity_number' => '74300864791',
            'address' => 'Altunizade Mah. No: 3',
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'zip_code' => '34742',
        ], $attributes));
    }

    protected function card(string $number = '4508034508034509'): CardData
    {
        return new CardData($number, 'Ahmet Yilmaz', '12', (string) (now()->year + 3), '000');
    }

    protected function hash(): HashKey
    {
        return new HashKey('test-app-secret');
    }

    /**
     * The token endpoint, faked for every test.
     */
    protected function fakeQnbpay(array $routes): void
    {
        Http::fake(array_merge([
            '*/api/token' => Http::response(['status_code' => 100, 'status_description' => 'Successfully Generated token', 'data' => ['token' => 'jwt-token', 'is_3d' => 1, 'expires_at' => '2030-01-01 00:00:00']]),
        ], $routes));
    }

    /**
     * A successful payment response, as recorded on the test host. Its hash_key only echoes
     * the request fields.
     */
    protected function paidResponse(string $invoiceId, string $total, string $orderId = '6393286028194989'): array
    {
        return [
            'data' => [
                'order_no' => $orderId, 'order_id' => $orderId, 'invoice_id' => $invoiceId, 'credit_card_no' => '40227805****9303',
                'transaction_type' => 'Auth', 'payment_status' => 1, 'payment_method' => 1, 'error_code' => 100, 'error' => 'Onaylandı',
                'auth_code' => 'S28418', 'hash_key' => $this->hash()->generate([$total, 1, 'TRY', self::MERCHANT_KEY, $invoiceId]),
                'original_bank_error_code' => '', 'original_bank_error_description' => '',
            ],
            'status_code' => 100,
            'status_description' => 'Payment process successful',
        ];
    }

    /**
     * checkstatus for a paid order, as recorded on the test host.
     */
    protected function completedStatus(string $invoiceId, float $amount, string $status = 'COMPLETED', float $refunded = 0, float $requested = 0): array
    {
        return [
            'transaction_status' => $status, 'order_id' => '6393286028194989', 'invoice_id' => $invoiceId,
            'message' => 'An order has been taken place for this invoice id: '.$invoiceId, 'reason' => '',
            'total_refunded_amount' => $refunded, 'total_refund_requested_amount' => $requested,
            'product_price' => (string) $amount, 'transaction_amount' => $amount, 'ref_number' => 'S28418',
            'transaction_type' => 'Auth', 'md_status' => -1, 'status_code' => 100, 'status_description' => 'Success',
        ];
    }

    /**
     * The bank's 3D form, as paySmart3D and PayByToken3D answer it.
     */
    protected function threeDsForm(): \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response('<html><form method="post" action="./Default.aspx" id="step1Form"></form><script>document.getElementById("step1Form").submit()</script></html>', 200, ['Content-Type' => 'text/html']);
    }

    /**
     * What paySmart3D makes the browser post when QNBpay refuses the request itself: no signature.
     */
    protected function refusal(string $invoiceId, string $code, string $reason): array
    {
        return [
            'auth_code' => '', 'card_id' => '', 'credit_card_no' => '', 'error' => $reason, 'error_code' => $code, 'hash_key' => '',
            'invoice_id' => $invoiceId, 'md_status' => '0', 'order_id' => '63933931455669266397976', 'order_no' => '63933931455669266397976',
            'payment_method' => '1', 'payment_status' => '0', 'status_code' => $code, 'status_description' => $reason, 'transaction_type' => 'Auth',
        ];
    }

    /**
     * checkstatus for an invoice id QNBpay never registered.
     */
    protected function unknownInvoice(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['transaction_status' => 'FAILED', 'order_id' => '', 'message' => 'Invalid invoice id',
            'reason' => 'No Request found for this invoice id', 'status_code' => 32, 'status_description' => 'Success']);
    }

    /**
     * What QNBpay posts to the return URL after 3D (response_method=POST), as recorded on the test host.
     */
    protected function postBack(string $invoiceId, string $total, bool $paid = true, string $cardId = ''): array
    {
        return [
            'auth_code' => $paid ? 'S65433' : '', 'card_id' => $paid ? $cardId : '', 'credit_card_no' => '',
            'error' => $paid ? 'Payment Successfully Completed' : '3D doğrulanamadı.', 'error_code' => $paid ? '100' : '41',
            'hash_key' => $this->hash()->generate([$paid ? '1' : '0', $total, $invoiceId, '63932867292904426796335', 'TRY']),
            'invoice_id' => $invoiceId, 'md_status' => $paid ? '1' : '0', 'order_id' => '63932867292904426796335', 'order_no' => '63932867292904426796335',
            'payment_method' => '1', 'payment_status' => $paid ? '1' : '0', 'status_code' => $paid ? '100' : '41',
            'status_description' => $paid ? 'Payment Successfully Completed' : '3D doğrulanamadı.', 'transaction_type' => 'Auth',
        ];
    }
}
