<?php

namespace CashierQnbpay\Tests\Feature;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Models\Payment;
use CashierCore\Models\PaymentMethod;
use CashierQnbpay\Api\HashKey;
use CashierQnbpay\QnbpayGateway;
use CashierQnbpay\Tests\Fixtures\User;
use CashierQnbpay\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class QnbpayGatewayTest extends TestCase
{
    public function test_cards_cannot_be_saved_without_a_payment(): void
    {
        $this->fakeQnbpay([]);

        $this->expectException(InvalidGatewayRequest::class);
        $this->expectExceptionMessage('setupPaymentMethod');

        $this->createCustomer()->addPaymentMethod($this->card());
    }

    public function test_3ds_subscription_checkout_stores_the_card_and_renewals_charge_it_without_the_customer(): void
    {
        $this->fakeQnbpay([
            '*/api/paySmart3D' => $this->threeDsForm(),
            '*/api/checkstatus' => fn (Request $request) => Http::response($this->completedStatus($request['invoice_id'], 100.5)),
            '*/api/PayByToken' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
        ]);

        $user = $this->createCustomer();
        $checkout = $user->newSubscription('default', 'basic-monthly')->checkout(['card' => $this->card(), 'success_url' => 'https://shop.test/welcome']);
        $payment = $checkout->payment();
        $customerId = (string) $user->cashierCustomer()->id;

        $this->assertStringContainsString('step1Form', $checkout->toResponse(request())->getContent());

        Http::assertSent(function (Request $request) use ($payment, $customerId) {
            if (! str_ends_with($request->url(), '/api/paySmart3D')) {
                return false;
            }

            $this->assertSame('Bearer jwt-token', $request->header('Authorization')[0]);
            $this->assertSame('4508034508034509', $request['cc_no']);
            $this->assertSame(1, $request['is_stored_card']);
            $this->assertSame($customerId, $request['card_customer_id']);
            $this->assertSame('POST', $request['response_method']);
            $this->assertSame(route('cashier.callback', ['qnbpay', $payment->id]), $request['return_url']);
            $this->assertSame(route('cashier.callback', ['qnbpay', $payment->id]), $request['cancel_url']);
            $this->assertIsArray($request['items']);
            $this->assertSame('100.50', $request['items'][0]['price']);
            $this->assertSame('100.50|1|TRY|'.self::MERCHANT_KEY.'|'.$payment->idempotency_key, $this->hash()->decrypt($request['hash_key']));

            return true;
        });

        // QNBpay posts the bank's result, with the stored card's id, to the return URL.
        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $this->postBack($payment->idempotency_key, '100.50', cardId: 'c3c1cf22-0899'))
            ->assertRedirect('https://shop.test/welcome?payment='.$payment->id.'&success=1');

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $card = $subscription->paymentMethod;
        $this->assertSame('c3c1cf22-0899', $card->token);
        $this->assertSame('4509', $card->last_four);
        $this->assertSame('VISA', $card->brand);
        $this->assertSame($customerId, $user->cashierCustomer()->reference);

        // The renewal: PayByToken with only card_id + card_customer_id.
        Carbon::setTestNow(now()->addMonth()->addMinute());
        app(BillingRunner::class)->run();
        $this->assertTrue($subscription->invoices()->latest('id')->first()->isPaid());

        Http::assertSent(function (Request $request) use ($customerId) {
            if (! str_ends_with($request->url(), '/api/PayByToken')) {
                return false;
            }

            $this->assertSame('c3c1cf22-0899', $request['card_id']);
            $this->assertSame($customerId, $request['card_customer_id']);
            $this->assertArrayNotHasKey('cvv', $request->data());
            $this->assertArrayNotHasKey('cc_no', $request->data());
            $this->assertSame('Auth', $request['transaction_type']);

            return true;
        });
    }

    public function test_3ds_with_a_stored_card_uses_pay_by_token_3d(): void
    {
        $this->fakeQnbpay([
            '*/api/PayByToken3D' => $this->threeDsForm(),
            '*/api/checkstatus' => fn (Request $request) => Http::response($this->completedStatus($request['invoice_id'], 50)),
        ]);

        [$user, $card] = $this->customerWithStoredCard();
        $payment = $user->pay(5000, ['payment_method' => $card])->payment();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/PayByToken3D')
            && $request['card_id'] === 'card-1' && $request['card_customer_id'] === 'cust-1' && ! isset($request['cc_no']));

        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $this->postBack($payment->idempotency_key, '50.00'));

        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_a_failed_3ds_post_back_fails_the_payment_after_checkstatus(): void
    {
        $this->fakeQnbpay([
            '*/api/paySmart3D' => $this->threeDsForm(),
            '*/api/checkstatus' => fn (Request $request) => Http::response([
                'transaction_status' => 'FAILED', 'invoice_id' => $request['invoice_id'], 'order_id' => '6393', 'status_code' => 100,
                'reason' => '3D doğrulanamadı.', 'original_bank_error_code' => ' V034',
            ]),
        ]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()])->payment();
        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $this->postBack($payment->idempotency_key, '50.00', paid: false));

        $payment->refresh();
        $this->assertTrue($payment->isFailed());
        $this->assertSame('V034', $payment->failure_code);
    }

    /**
     * Recorded on the test host on 2026-12-16, when its bank answered every 3D payment with a system error.
     */
    public function test_a_failed_order_without_a_transaction_status_fails_the_payment(): void
    {
        $this->fakeQnbpay([
            '*/api/paySmart3D' => $this->threeDsForm(),
            '*/api/checkstatus' => fn (Request $request) => Http::response([
                'transaction_status' => null, 'order_id' => '', 'message' => 'Order Failed', 'reason' => '',
                'invoice_id' => $request['invoice_id'], 'original_bank_error_code' => '-1',
                'original_bank_error_description' => 'Sistemsel bir hata oluştu.', 'md_status' => 0,
                'status_code' => 41, 'status_description' => 'Success',
            ]),
        ]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card(), 'cancel_url' => 'https://app.test/cancel'])->payment();

        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $this->postBack($payment->idempotency_key, '50.00', paid: false))
            ->assertRedirect();

        $payment->refresh();
        $this->assertTrue($payment->isFailed());
        $this->assertSame('-1', $payment->failure_code);
        $this->assertSame('Sistemsel bir hata oluştu.', $payment->failure_message);
    }

    public function test_forged_post_backs_are_rejected(): void
    {
        $this->fakeQnbpay(['*/api/paySmart3D' => $this->threeDsForm()]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()])->payment();
        $forged = ['hash_key' => (new HashKey('wrong-secret'))->generate(['1', '50.00', $payment->idempotency_key, 'VP', 'TRY'])] + $this->postBack($payment->idempotency_key, '50.00');

        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $forged);

        $this->assertSame('invalid_signature', $payment->fresh()->failure_code);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'checkstatus'));
    }

    /**
     * Recorded on the test host on 2026-12-27.
     *
     * @return array<string, array{string, string, DeclineType}>
     */
    public static function refusals(): array
    {
        return [
            'an ipv6 address' => ['1', 'Invalid IP format.', DeclineType::Soft],
            'an unknown webhook key' => ['56', 'Invalid sale webhook key.', DeclineType::Soft],
            'a foreign card' => ['76', 'Bu Üye İşyeri için Yabancı Kartlara İzin Verilmemektedir.', DeclineType::Hard],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_request_qnbpay_refuses_keeps_its_reason(string $code, string $reason, DeclineType $type): void
    {
        $this->fakeQnbpay(['*/api/paySmart3D' => $this->threeDsForm(), '*/api/checkstatus' => $this->unknownInvoice()]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()])->payment();

        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $this->refusal($payment->idempotency_key, $code, $reason));

        $payment->refresh();
        $this->assertTrue($payment->isFailed());
        $this->assertSame($code, $payment->failure_code);
        $this->assertSame($reason, $payment->failure_message);
        $this->assertSame($type, $payment->decline_type);
        $this->assertTrue($payment->raw['refused_by_gateway']);
    }

    public function test_an_unsigned_post_back_cannot_claim_a_payment_or_name_another_one(): void
    {
        $this->fakeQnbpay(['*/api/paySmart3D' => $this->threeDsForm()]);

        $forgeries = [
            fn (string $invoiceId) => $this->refusal($invoiceId, '100', 'Payment Successfully Completed'),
            fn (string $invoiceId) => $this->refusal('ck_other', '1', 'Invalid IP format.'),
        ];

        foreach ($forgeries as $forgery) {
            $payment = $this->createCustomer(['email' => uniqid().'@example.com'])->pay(5000, ['card' => $this->card()])->payment();

            $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $forgery($payment->idempotency_key));

            $this->assertSame('invalid_signature', $payment->fresh()->failure_code);
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'checkstatus'));
    }

    public function test_an_unsigned_refusal_does_not_fail_a_payment_that_was_paid(): void
    {
        $this->fakeQnbpay([
            '*/api/paySmart3D' => $this->threeDsForm(),
            '*/api/checkstatus' => fn (Request $request) => Http::response($this->completedStatus($request['invoice_id'], 50)),
        ]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card()])->payment();

        $this->post(route('cashier.callback', ['qnbpay', $payment->id]), $this->refusal($payment->idempotency_key, '1', 'Invalid IP format.'));

        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    /**
     * QNBpay refuses an IPv6 address, which many phone networks give their customers.
     */
    #[DataProvider('addresses')]
    public function test_the_customers_address_is_sent_as_ipv4(string $address, string $sent): void
    {
        $this->fakeQnbpay(['*/api/paySmart3D' => $this->threeDsForm()]);
        request()->server->set('REMOTE_ADDR', $address);

        $this->createCustomer()->pay(5000, ['card' => $this->card()]);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/paySmart3D') && $request['ip'] === $sent);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function addresses(): array
    {
        return [
            'ipv4' => ['85.105.10.20', '85.105.10.20'],
            'ipv4 written as ipv6' => ['::ffff:85.105.10.20', '85.105.10.20'],
            'ipv6' => ['2001:db8::1', '127.0.0.1'],
        ];
    }

    public static function declines(): array
    {
        return [
            'insufficient funds (bank 51)' => [['status_code' => 41, 'status_description' => 'Ödeme başarısız', 'data' => ['payment_status' => 0, 'original_bank_error_code' => '51', 'original_bank_error_description' => 'Yetersiz bakiye']], DeclineType::Soft, '51'],
            'expired card (bank 54)' => [['status_code' => 41, 'status_description' => 'Ödeme başarısız', 'data' => ['payment_status' => 0, 'original_bank_error_code' => '54']], DeclineType::Hard, '54'],
            'blocked card' => [['status_code' => 44, 'status_description' => 'Bu kredi kartı bloke edilmiştir.'], DeclineType::Hard, '44'],
            'unknown card token (verified)' => [['status_code' => 1, 'status_description' => 'Card token cannot be solved'], DeclineType::Hard, 'card_token_invalid'],
        ];
    }

    #[DataProvider('declines')]
    public function test_declines(array $response, DeclineType $type, string $code): void
    {
        $this->fakeQnbpay(['*/api/PayByToken' => Http::response($response)]);
        [$user] = $this->customerWithStoredCard();

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame($type, $e->payment->decline_type);
            $this->assertSame($code, $e->payment->failure_code);
        }
    }

    public function test_token_payments_not_allowed_need_the_customer(): void
    {
        $this->fakeQnbpay(['*/api/PayByToken' => Http::response(['status_code' => 79, 'status_description' => 'Üye işyerinin kart tokenı ile ödeme yapmasına izin verilmez'])]);
        [$user] = $this->customerWithStoredCard();

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame(DeclineType::Authentication, $e->payment->decline_type);
            $this->assertSame('79', $e->payment->failure_code);
        }
    }

    public function test_a_reused_invoice_id_is_reconciled_through_checkstatus(): void
    {
        $this->fakeQnbpay([
            // Verified answer to a reused invoice_id.
            '*/api/PayByToken' => Http::response(['status_code' => 3, 'status_description' => 'The invoice ID already processed. Please try again.']),
            '*/api/checkstatus' => fn (Request $request) => Http::response($this->completedStatus($request['invoice_id'], 50)),
        ]);
        [$user] = $this->customerWithStoredCard();

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();

        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame('6393286028194989', $payment->fresh()->gateway_payment_id);
    }

    public function test_timeouts_are_unknown_and_unknown_invoices_are_not_found(): void
    {
        $this->fakeQnbpay([
            '*/api/PayByToken' => Http::response('<html>Gateway Timeout</html>', 504),
            // Verified answer for an unknown invoice id.
            '*/api/checkstatus' => Http::response(['transaction_status' => 'FAILED', 'order_id' => '', 'message' => 'Invalid invoice id',
                'reason' => 'No Request found for this invoice id', 'status_code' => 32, 'status_description' => 'Success']),
        ]);
        [$user] = $this->customerWithStoredCard();

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(16));
        app(BillingRunner::class)->run();

        $this->assertSame('no_record', $payment->fresh()->failure_code);
    }

    public function test_validation_errors_of_the_newer_endpoints_name_the_fields(): void
    {
        // Verified shape of a validation error.
        $this->fakeQnbpay(['*/api/PayByToken' => Http::response([
            'type' => 'https://tools.ietf.org/html/rfc9110#section-15.5.1', 'title' => 'One or more validation errors occurred.', 'status' => 400,
            'errors' => ['CardCustomerId' => ['The CardCustomerId field is required.']], 'traceId' => '00-e795',
        ], 400)]);
        [$user] = $this->customerWithStoredCard();

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $this->assertSame(DeclineType::Hard, $e->payment->decline_type);
            $this->assertStringContainsString('CardCustomerId: The CardCustomerId field is required.', $e->payment->failure_message);
        }
    }

    public function test_refunds_settle_later_through_the_refund_webhook(): void
    {
        $this->fakeQnbpay([
            '*/api/PayByToken' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
            // Verified answer to a refund request.
            '*/api/refund' => fn (Request $request) => Http::response(['order_no' => '6393286028194989', 'invoice_id' => $request['invoice_id'], 'ref_no' => '', 'ref_number' => '',
                'status_code' => 101, 'status_description' => 'Your refund request created successfully. Our team will complete the refund process.']),
        ]);
        [$user] = $this->customerWithStoredCard();
        $payment = $user->charge(10000);

        $refund = $payment->refund(2500);

        $this->assertTrue($refund->isPending());
        $this->assertSame(0, $payment->fresh()->refunded_amount);
        $this->assertSame(7500, $payment->fresh()->refundableAmount());

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/refund')
            && $request['invoice_id'] === $payment->idempotency_key
            && $request['amount'] === '25.00'
            && ! isset($request['app_secret'])
            && $this->hash()->decrypt($request['hash_key']) === '25.00|'.$payment->idempotency_key.'|'.self::MERCHANT_KEY);

        $webhook = ['invoice_id' => $payment->idempotency_key, 'order_id' => '6393286028194989', 'amount' => '25.00', 'status' => 'Completed'];

        $this->post(route('cashier.webhook', 'qnbpay'), $webhook + ['hash_key' => (new HashKey('wrong'))->generate(['Completed', '25.00', $payment->idempotency_key, '6393', 'TRY'])])
            ->assertForbidden();
        $this->post(route('cashier.webhook', 'qnbpay'), $webhook + ['hash_key' => $this->hash()->generate(['Completed', '25.00', $payment->idempotency_key, '6393286028194989', 'TRY'])])
            ->assertOk();

        $this->assertTrue($refund->fresh()->isSucceeded());
        $this->assertSame(2500, $payment->fresh()->refunded_amount);
    }

    public function test_the_billing_run_settles_refunds_from_the_refunded_totals(): void
    {
        $refunded = 0;
        $this->fakeQnbpay([
            '*/api/PayByToken' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
            '*/api/refund' => Http::response(['status_code' => 101, 'status_description' => 'Your refund request created successfully.', 'ref_no' => '']),
            '*/api/checkstatus' => function (Request $request) use (&$refunded) {
                return Http::response($this->completedStatus($request['invoice_id'], 100, 'AWAITINGREFUND', $refunded, 40));
            },
        ]);
        [$user] = $this->customerWithStoredCard();
        $payment = $user->charge(10000);

        $first = $payment->refund(1500);
        $second = $payment->fresh()->refund(2500);

        // Verified: while QNBpay's team works on it, only the requested total moves.
        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();
        $this->assertTrue($first->fresh()->isPending());

        // QNBpay refunded the first one.
        $refunded = 15;
        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();
        $this->assertTrue($first->fresh()->isSucceeded());
        $this->assertTrue($second->fresh()->isPending());
        $this->assertSame(1500, $payment->fresh()->refunded_amount);

        $refunded = 40;
        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();
        $this->assertTrue($second->fresh()->isSucceeded());
        $this->assertSame(4000, $payment->fresh()->refunded_amount);
    }

    public function test_a_refund_answered_100_is_refunded_and_a_rejected_one_failed(): void
    {
        $this->fakeQnbpay([
            '*/api/PayByToken' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
            '*/api/refund' => Http::sequence()
                ->push(['status_code' => 100, 'status_description' => 'Refund completed successfully', 'ref_no' => 'R1'])
                ->push(['status_code' => 49, 'status_description' => 'Refund failed', 'ref_no' => '']),
        ]);
        [$user] = $this->customerWithStoredCard();
        $payment = $user->charge(10000);

        $refund = $payment->refund(1000);
        $this->assertTrue($refund->isSucceeded());
        $this->assertSame('R1', $refund->gateway_refund_id);

        $rejected = $payment->fresh()->refund(1000);
        $this->assertTrue($rejected->isFailed());
        $this->assertSame(9000, $payment->fresh()->refundableAmount());
    }

    public function test_sale_webhooks_are_verified_with_hash_key(): void
    {
        $user = $this->createCustomer();
        $payment = Payment::create([
            'billable_type' => $user->getMorphClass(), 'billable_id' => $user->id, 'gateway' => 'qnbpay',
            'idempotency_key' => 'ck_webhook', 'amount' => 5000, 'currency' => 'TRY', 'status' => PaymentStatus::Processing,
        ]);

        $payload = ['invoice_id' => 'ck_webhook', 'order_no' => '6393', 'status_code' => 100, 'payment_status' => 1, 'transaction_type' => 'Auth', 'status' => 'Complete'];

        $this->post(route('cashier.webhook', 'qnbpay'), $payload + ['hash_key' => (new HashKey('wrong'))->generate(['1', '50.00', 'ck_webhook', '6393', 'TRY'])])
            ->assertForbidden();

        $this->post(route('cashier.webhook', 'qnbpay'), $payload + ['hash_key' => $this->hash()->generate(['1', '50.00', 'ck_webhook', '6393', 'TRY'])])
            ->assertOk();

        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_hosted_payment_link_sends_the_invoice_as_an_object(): void
    {
        $this->fakeQnbpay([
            // Verified answer.
            '*/purchase/link' => Http::response(['link' => 'https://test.qnbpay.com.tr/ccpayment/makepayment/6393', 'order_id' => '6393', 'status_code' => 100, 'status_description' => 'Success']),
            '*/api/checkstatus' => fn (Request $request) => Http::response($this->completedStatus($request['invoice_id'], 50)),
        ]);

        $checkout = $this->createCustomer()->pay(5000, ['description' => 'Report']);

        $this->assertSame('https://test.qnbpay.com.tr/ccpayment/makepayment/6393', $checkout->url());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchase/link')
            && is_array($request['invoice']) && $request['invoice']['total'] === '50.00'
            && $request['invoice']['return_url'] === route('cashier.callback', ['qnbpay', $checkout->payment()->id]));

        // Back from the hosted page: checkstatus decides.
        $this->post(route('cashier.callback', ['qnbpay', $checkout->payment()->id]), []);
        $this->assertTrue($checkout->payment()->fresh()->isSucceeded());
    }

    public function test_cards_are_listed_and_deleted_locally(): void
    {
        $this->fakeQnbpay([]);
        [$user, $card] = $this->customerWithStoredCard();
        $gateway = app(QnbpayGateway::class);

        $this->assertSame([], $gateway->listCards($user->cashierCustomerProfile()));

        $user->deletePaymentMethod($card);
        $this->assertCount(0, $user->fresh()->paymentMethods);
        Http::assertNothingSent();
    }

    public function test_token_is_refreshed_after_401(): void
    {
        $calls = 0;

        Http::fake([
            '*/api/token' => function () use (&$calls) {
                $calls++;

                return Http::response(['status_code' => 100, 'data' => ['token' => 'jwt-'.$calls, 'is_3d' => 1]]);
            },
            '*/api/checkstatus' => Http::sequence()
                ->push(['message' => 'Unauthenticated.'], 401)
                ->push(['status_code' => 32, 'status_description' => 'Success', 'transaction_status' => 'FAILED']),
        ]);

        $result = app(QnbpayGateway::class)->findPayment(\CashierCore\Gateway\Data\PaymentLookup::byIdempotencyKey('ck_1'));

        $this->assertNull($result);
        $this->assertSame(2, $calls);
    }

    /**
     * A customer with a card stored by an earlier payment.
     *
     * @return array{0: User, 1: PaymentMethod}
     */
    protected function customerWithStoredCard(): array
    {
        $user = $this->createCustomer();
        $customer = $user->cashierCustomer('qnbpay');
        $customer->forceFill(['reference' => 'cust-1'])->save();

        $card = $user->paymentMethods()->create([
            'gateway' => 'qnbpay', 'customer_id' => $customer->id, 'token' => 'card-1', 'brand' => 'VISA', 'last_four' => '9303', 'is_default' => true,
        ]);

        return [$user->fresh(), $card];
    }
}
