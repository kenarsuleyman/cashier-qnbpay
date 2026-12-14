<?php

namespace CashierQnbpay\Operations;

use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\RefundLookup;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierQnbpay\Api\HashKey;
use CashierQnbpay\Api\QnbpayClient;
use CashierQnbpay\Api\Requests\PaymentPayload;
use CashierQnbpay\Api\Responses\CheckStatusResponse;
use CashierQnbpay\Api\Responses\PaymentResponse;
use CashierQnbpay\Exceptions\QnbpayApiException;
use CashierQnbpay\Mapping\ResultMapper;
use CashierQnbpay\QnbpayConfig;

/**
 * Off-session token charges (PayByToken), refunds and checkstatus lookups.
 *
 * Idempotency: our key is the invoice_id. QNBpay rejects a reused invoice_id (status 3), which
 * the mapper reports as Unknown so the engine reconciles it through checkstatus.
 */
final class Payments
{
    public function __construct(
        private QnbpayConfig $config,
        private QnbpayClient $client,
        private HashKey $hash,
        private PaymentPayload $payload,
        private ResultMapper $mapper,
    ) {
    }

    /**
     * Verified on the test host: PayByToken needs only card_id + card_customer_id
     * (no CVV, no expiry, no customer present), although its parameter table lists them.
     */
    public function charge(ChargeRequest $request): ChargeResult
    {
        $body = $this->payload->make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->description, $request->installments)
            + $this->payload->storedCard($request->card);

        try {
            $response = $this->client->post('/api/PayByToken', $body, PaymentResponse::class);
        } catch (QnbpayApiException $e) {
            return ChargeResult::unknown($request->idempotencyKey, $e->getMessage());
        }

        return $this->mapper->payment($request->idempotencyKey, $request->amount, $response);
    }

    /**
     * Verified on the test host: a refund answers 101 ("our team will complete the refund");
     * the refund webhook or findRefund() settles it. Never send amount 0: QNBpay refunds everything.
     */
    public function refund(RefundRequest $request): RefundResult
    {
        $amount = $request->amount->toDecimalString(trimZeros: false);

        try {
            $response = $this->client->post('/api/refund', array_filter([
                'invoice_id' => $request->paymentIdempotencyKey,
                // Verified: a string (a JSON number is rejected).
                'amount' => $amount,
                'merchant_key' => $this->config->merchantKey,
                'refund_web_hook_key' => $this->config->refundWebhookKey,
                'hash_key' => $this->hash->generate([$amount, $request->paymentIdempotencyKey, $this->config->merchantKey]),
            ], fn ($value) => $value !== null));
        } catch (QnbpayApiException $e) {
            // The outcome is unknown: keep it pending, the reconciler looks it up.
            return RefundResult::pending($request->amount, raw: ['error' => $e->getMessage()]);
        }

        return $this->mapper->refund($request->amount, $response);
    }

    public function find(PaymentLookup $lookup): ?ChargeResult
    {
        $invoiceId = (string) $lookup->idempotencyKey;

        return $this->mapper->status($invoiceId, $this->checkStatus($invoiceId), $lookup->expectedAmount);
    }

    public function findRefund(RefundLookup $lookup): ?RefundResult
    {
        return $this->mapper->refundStatus($lookup, $this->checkStatus($lookup->paymentIdempotencyKey));
    }

    private function checkStatus(string $invoiceId): CheckStatusResponse
    {
        return $this->client->post('/api/checkstatus', [
            'merchant_key' => $this->config->merchantKey,
            'invoice_id' => $invoiceId,
            // Verified: required by the endpoint.
            'include_pending_status' => true,
            'hash_key' => $this->hash->generate([$invoiceId, $this->config->merchantKey]),
        ], CheckStatusResponse::class);
    }
}
