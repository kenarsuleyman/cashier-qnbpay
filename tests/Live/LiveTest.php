<?php

namespace CashierQnbpay\Tests\Live;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\RefundLookup;
use CashierQnbpay\QnbpayGateway;
use CashierQnbpay\Tests\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

/**
 * The QNBpay driver against the test environment (test.qnbpay.com.tr), through the cashier-core engine.
 *
 *   QNBPAY_SANDBOX_APP_ID=... QNBPAY_SANDBOX_APP_SECRET=... QNBPAY_SANDBOX_MERCHANT_KEY=... vendor/bin/phpunit --group live
 *
 * The public test merchant from apidocs.qnbpay.com.tr ("Test Üye İşyeri Bilgileri") works.
 * 3D Secure runs through QNB's ACS simulator, which shows the code to enter; completeThreeDs()
 * walks it and hands the final post-back to our callback route.
 */
#[Group('live')]
class LiveTest extends TestCase
{
    /** A test card from apidocs.qnbpay.com.tr ("Test Kredi Kartı Bilgileri"). */
    protected const CARD = '4022780520669303';

    protected function setUp(): void
    {
        foreach (['QNBPAY_SANDBOX_APP_ID', 'QNBPAY_SANDBOX_APP_SECRET', 'QNBPAY_SANDBOX_MERCHANT_KEY'] as $key) {
            if (! static::env($key)) {
                $this->markTestSkipped("Set {$key} to run the live QNBpay tests.");
            }
        }

        parent::setUp();

        $this->assertStringStartsWith('https://test.qnbpay.com.tr/', config('cashier-qnbpay.base_url'), 'The live suite only runs against the QNBpay test environment.');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://cashier-qnbpay.test');
        $app['config']->set('cashier-qnbpay.sandbox', true);
        $app['config']->set('cashier-qnbpay.app_id', static::env('QNBPAY_SANDBOX_APP_ID'));
        $app['config']->set('cashier-qnbpay.app_secret', static::env('QNBPAY_SANDBOX_APP_SECRET'));
        $app['config']->set('cashier-qnbpay.merchant_key', static::env('QNBPAY_SANDBOX_MERCHANT_KEY'));
        $app['config']->set('cashier-qnbpay.base_url', 'https://test.qnbpay.com.tr/ccpayment');
    }

    protected static function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return $value === false || $value === '' ? null : (string) $value;
    }

    protected function gateway(): QnbpayGateway
    {
        return app(QnbpayGateway::class);
    }

    /**
     * card_customer_id is scoped per merchant and the test merchant is shared: use a random customer id.
     */
    protected function liveCustomer()
    {
        $user = $this->createCustomer(['email' => 'cashier-qnbpay+'.Str::lower(Str::random(8)).'@example.com']);
        \DB::table('cashier_customers')->insert([
            'id' => random_int(100000, 9999999), 'billable_type' => $user->getMorphClass(), 'billable_id' => $user->id,
            'gateway' => 'qnbpay', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    protected function liveCard(): \CashierCore\Gateway\Data\CardData
    {
        return new \CashierCore\Gateway\Data\CardData(self::CARD, 'TEST CARD', '01', '2050', '988');
    }

    public function test_token_and_installments(): void
    {
        $this->assertContains($this->gateway()->client()->is3d(), [0, 1]);
        $this->assertNotEmpty($this->gateway()->installmentOptions(Money::of(10000, 'TRY'), '402278'));
    }

    public function test_3ds_checkout_stores_the_card_renews_without_the_customer_and_refunds_later(): void
    {
        $user = $this->liveCustomer();
        $checkout = $user->newSubscription('default', 'basic-monthly')->checkout(['card' => $this->liveCard(), 'success_url' => 'https://cashier-qnbpay.test/welcome']);
        $payment = $checkout->payment();

        $postBack = $this->completeThreeDs($checkout->toResponse(request())->getContent());
        $this->assertSame('1', $postBack['payment_status'] ?? null, json_encode($postBack));
        $this->assertNotSame('', $postBack['card_id']);

        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $postBack)->assertRedirect();

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame($postBack['card_id'], $subscription->paymentMethod->token);
        $this->assertSame('9303', $subscription->paymentMethod->last_four);

        // Renewal: PayByToken with the stored card, no customer, no CVV.
        Carbon::setTestNow($subscription->fresh()->current_period_end->copy()->addMinute());
        app(BillingRunner::class)->run();

        $renewal = $subscription->invoices()->latest('id')->first();
        $this->assertSame('subscription_cycle', $renewal->billing_reason);
        $this->assertTrue($renewal->isPaid());

        $renewalPayment = $renewal->payments()->latest()->first();
        $found = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($renewalPayment->idempotency_key, $renewalPayment->money()));
        $this->assertTrue($found->successful());
        $this->assertSame(10050, $found->charged->amount);
        $this->assertNull($this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_never_sent_'.uniqid())));

        // Refunds are accepted and settled later by QNBpay.
        $refund = $renewalPayment->refund(1000);
        $this->assertTrue($refund->isPending(), json_encode($refund->raw));

        $state = $this->gateway()->findRefund(new RefundLookup(
            (string) $renewalPayment->gateway_payment_id, $renewalPayment->idempotency_key, Money::of(1000, 'TRY'),
            $refund->idempotency_key, $refund->gateway_refund_id, Money::of(0, 'TRY'),
        ));
        $this->assertTrue($state->pending || $state->succeeded);
    }

    public function test_payment_link_start(): void
    {
        $link = $this->liveCustomer()->pay(5000, ['description' => 'Hosted page']);

        $this->assertStringStartsWith('https://test.qnbpay.com.tr/ccpayment/makepayment/', $link->url());
    }

    /**
     * Walk QNB's ACS simulator: post the bank form, enter the code it shows, then follow the
     * auto-submitting forms until one would post to our app. Returns that form's fields.
     *
     * @return array<string, string>
     */
    protected function completeThreeDs(string $html): array
    {
        $http = new Client(['cookies' => new CookieJar, 'timeout' => 60, 'headers' => ['User-Agent' => 'Mozilla/5.0']]);
        $url = 'https://test.qnbpay.com.tr/';

        for ($step = 0; $step < 12; $step++) {
            [$action, $fields] = $this->form($html, $url);

            if (str_contains($action, '/cashier/callback/qnbpay/')) {
                return $fields;
            }

            if (array_key_exists('txtPwd', $fields) && preg_match('/id="lblRandomNum"[^>]*>\s*(\d+)/', $html, $code)) {
                $fields = ['txtPwd' => $code[1], 'hdnIsSubmit' => 'true', 'hdnIsCancel' => 'false'] + $fields;
            }

            $response = $http->post($action, ['form_params' => $fields, 'allow_redirects' => ['track_redirects' => true]]);
            $redirects = $response->getHeader('X-Guzzle-Redirect-History');
            $url = end($redirects) ?: $action;
            $html = (string) $response->getBody();
        }

        $this->fail('The 3D simulator did not come back to the app.');
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    protected function form(string $html, string $base): array
    {
        preg_match_all('/\.action\s*=\s*[\'"]([^\'"]+)[\'"]/', $html, $js);
        preg_match('/<form[^>]*action="([^"]*)"/i', $html, $form);
        $action = html_entity_decode(end($js[1]) ?: ($form[1] ?? ''));

        if (! preg_match('#^https?://#', $action)) {
            $action = (string) \GuzzleHttp\Psr7\UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($base), new \GuzzleHttp\Psr7\Uri($action));
        }

        $fields = [];
        preg_match_all('/<input\b[^>]*>/i', $html, $inputs);

        foreach ($inputs[0] as $input) {
            if (stripos($input, 'type="submit"') === false && preg_match('/name="([^"]*)"/', $input, $name)) {
                preg_match('/value="([^"]*)"/s', $input, $value);
                $fields[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
        }

        return [$action, $fields];
    }
}
