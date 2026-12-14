<?php

namespace CashierQnbpay\Tests\Feature;

use CashierCore\Cashier;
use CashierCore\Events\GatewayCalled;
use CashierCore\Exceptions\GatewayMisconfigured;
use CashierCore\Models\Payment;
use CashierQnbpay\Qnbpay;
use CashierQnbpay\QnbpayConfig;
use CashierQnbpay\QnbpayGateway;
use CashierQnbpay\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class DeveloperExperienceTest extends TestCase
{
    protected const KEYS = ['app_id' => 'id', 'app_secret' => 'secret', 'merchant_key' => 'key'];

    public function test_sandbox_mode_picks_the_test_host(): void
    {
        $config = QnbpayConfig::fromConfig(['sandbox' => true] + self::KEYS);

        $this->assertSame(QnbpayConfig::TEST_URL, $config->baseUrl);
        $this->assertSame(QnbpayConfig::LIVE_URL, QnbpayConfig::fromConfig(['sandbox' => false] + self::KEYS)->baseUrl);
    }

    public function test_credentials_are_required(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('set QNBPAY_MERCHANT_KEY');

        QnbpayConfig::fromConfig(['sandbox' => true, 'app_id' => 'id', 'app_secret' => 'secret']);
    }

    public function test_the_test_host_is_refused_in_live_mode(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('while QNBPAY_SANDBOX is false');

        QnbpayConfig::fromConfig(['sandbox' => false, 'base_url' => QnbpayConfig::TEST_URL] + self::KEYS);
    }

    public function test_connections_override_the_defaults_and_name_the_gateway(): void
    {
        config(['cashier-qnbpay.connections.storeB' => ['app_id' => 'store-b', 'merchant_key' => 'key-b']]);

        $storeB = Qnbpay::gateway('storeB');

        $this->assertInstanceOf(QnbpayGateway::class, $storeB);
        $this->assertSame('qnbpay:storeB', $storeB->name());
        $this->assertSame('store-b', $storeB->config()->appId);
        $this->assertSame('test-app-secret', $storeB->config()->appSecret);
        $this->assertSame(Cashier::gateway('qnbpay:storeB'), $storeB);
    }

    public function test_api_calls_are_reported_with_secrets_and_card_data_masked(): void
    {
        Event::fake([GatewayCalled::class]);
        $this->fakeQnbpay(['*/api/paySmart3D' => $this->threeDsForm()]);

        $this->createCustomer()->pay(5000, ['card' => $this->card(), 'save_card' => true]);

        Event::assertDispatched(GatewayCalled::class, fn (GatewayCalled $event) => $event->endpoint === '/api/token'
            && $event->request['app_secret'] === '***' && $event->response['data']['token'] === '***');

        Event::assertDispatched(GatewayCalled::class, fn (GatewayCalled $event) => $event->endpoint === '/api/paySmart3D'
            && $event->gateway === 'qnbpay'
            && $event->request['cc_no'] === '***'
            && $event->request['cvv'] === '***'
            && $event->request['merchant_key'] === '***'
            && $event->request['cc_holder_name'] === 'Ahmet Yilmaz');
    }

    public function test_3ds_keeps_what_it_knows_of_the_new_card_in_the_payment_state(): void
    {
        $this->fakeQnbpay(['*/api/paySmart3D' => $this->threeDsForm()]);

        $user = $this->createCustomer();
        $payment = $user->pay(5000, ['card' => $this->card(), 'save_card' => true])->payment();
        $state = Payment::find($payment->id)->gateway_state;

        // The 3D answer brings the card_id but no masked number.
        $this->assertSame('3ds', $state['flow']);
        $this->assertSame('4509', $state['newCard']['lastFour']);
        $this->assertSame('VISA', $state['newCard']['brand']);
        $this->assertSame((string) $user->cashierCustomer()->id, $state['newCard']['customerReference']);
        $this->assertArrayNotHasKey('cvv', $state['newCard']);
        $this->assertSame($payment->idempotency_key, $payment->gateway_reference);
    }

    public function test_doctor_checks_credentials_and_allowed_flows(): void
    {
        $this->fakeQnbpay([]);

        $this->artisan('cashier:doctor', ['--gateway' => ['qnbpay']])
            ->expectsOutputToContain('API: token issued')
            ->expectsOutputToContain('payment flows: is_3d=1')
            ->assertSuccessful();
    }

    public function test_doctor_fails_for_3d_only_merchants(): void
    {
        Http::fake(['*/api/token' => Http::response(['status_code' => 100, 'data' => ['token' => 'jwt', 'is_3d' => 2]])]);

        $this->artisan('cashier:doctor', ['--gateway' => ['qnbpay']])
            ->expectsOutputToContain('is_3d=2: the merchant is 3D-only')
            ->assertFailed();
    }
}
