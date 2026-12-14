<?php

namespace CashierQnbpay\Operations;

use CashierCore\Enums\WebhookType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierQnbpay\Api\HashKey;
use Illuminate\Http\Request;

/**
 * The sale and refund webhooks (keys set in the merchant panel and sent as sale_web_hook_key /
 * refund_web_hook_key), verified by decrypting their hash_key, which holds the invoice id
 * ("status|total|invoice_id|order_id|currency").
 *
 * Sale: payment_status 1 succeeded, 0 failed. Refund: invoice_id, order_id, amount, status.
 */
final class Webhooks
{
    public function __construct(private HashKey $hash)
    {
    }

    public function parse(Request $request): WebhookEvent
    {
        $payload = $request->all();

        if ($payload === [] && $request->getContent()) {
            $payload = (array) json_decode($request->getContent(), true);
        }

        $invoiceId = (string) ($payload['invoice_id'] ?? '');
        $decrypted = $this->hash->decrypt($payload['hash_key'] ?? null);
        $parts = $decrypted !== null ? explode('|', $decrypted) : [];

        if ($invoiceId === '' || ! in_array($invoiceId, $parts, true)) {
            throw InvalidSignature::webhook('qnbpay');
        }

        $orderId = $payload['order_id'] ?? $payload['order_no'] ?? null;
        $orderId = $orderId !== null ? (string) $orderId : null;

        if (isset($payload['payment_status']) || isset($payload['status_code'])) {
            // The signed status: 1 / 0 for payments.
            $paid = in_array(strtoupper($parts[0] ?? ''), ['1', 'COMPLETED'], true) && (string) ($payload['payment_status'] ?? '1') === '1';

            return new WebhookEvent($paid ? WebhookType::PaymentSucceeded : WebhookType::PaymentFailed, $orderId, $invoiceId, null, $payload);
        }

        $status = strtolower((string) ($payload['status'] ?? ''));
        $type = match (true) {
            str_contains($status, 'complet') || str_contains($status, 'success') => WebhookType::Refunded,
            str_contains($status, 'fail') || str_contains($status, 'reject') || str_contains($status, 'cancel') => WebhookType::RefundFailed,
            default => WebhookType::Other,
        };

        $currency = strlen($parts[4] ?? '') === 3 ? $parts[4] : 'TRY';
        $amount = is_numeric($payload['amount'] ?? null) ? Money::fromDecimal((string) $payload['amount'], $currency) : null;

        return new WebhookEvent($type, $orderId, $invoiceId, $amount, $payload, gatewayRefundId: ($payload['ref_no'] ?? null) ?: null);
    }
}
