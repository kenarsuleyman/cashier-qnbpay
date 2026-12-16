<?php

namespace CashierQnbpay\Api\Responses;

/**
 * Response of /api/checkstatus (by invoice_id, with include_pending_status).
 *
 * Verified on the test host:
 * - a paid order answers transaction_status "COMPLETED";
 * - after a refund request it answers "AWAITINGREFUND", with total_refund_requested_amount
 *   counting the request and total_refunded_amount only what was refunded;
 * - a payment the bank failed can answer status_code 41 "Order Failed" with transaction_status null;
 * - an unknown invoice id answers status_code 32, transaction_status "FAILED", "No Request found".
 */
class CheckStatusResponse extends QnbpayResponse
{
    public const ORDER_FAILED = 41;

    public function notFound(): bool
    {
        return in_array($this->statusCode(), [31, 32], true);
    }

    public function transactionStatus(): string
    {
        return strtoupper(str_replace([' ', '_', '-'], '', (string) $this->get('transaction_status', '')));
    }

    public function pending(): bool
    {
        return $this->statusCode() === 69 || str_contains($this->transactionStatus(), 'PENDING') || str_contains($this->transactionStatus(), 'PROCESS');
    }

    /** The money was taken: completed, or refunded (fully, partly or awaiting) afterwards. */
    public function completed(): bool
    {
        $status = $this->transactionStatus();

        return $this->ok() && ($status === 'COMPLETED' || str_contains($status, 'REFUND'));
    }

    public function failed(): bool
    {
        return $this->statusCode() === self::ORDER_FAILED
            || ($this->ok() && $this->transactionStatus() === 'FAILED');
    }

    public function amount(): ?string
    {
        $amount = $this->get('transaction_amount') ?: $this->get('product_price');

        return $amount !== null && $amount !== '' ? (string) $amount : null;
    }

    /** What QNBpay has refunded so far (decimal). */
    public function refunded(): string
    {
        return (string) ($this->get('total_refunded_amount') ?: '0');
    }

    /** What has been asked to be refunded so far, settled or not (decimal). */
    public function refundRequested(): string
    {
        return (string) ($this->get('total_refund_requested_amount') ?: '0');
    }

    public function orderId(): ?string
    {
        return ($this->get('order_id') ?: null);
    }

    public function bankCode(): ?string
    {
        $code = trim((string) ($this->get('original_bank_error_code') ?: $this->get('bank_status_code') ?: ''));

        return $code !== '' ? $code : null;
    }

    public function reason(): string
    {
        return (string) ($this->get('reason') ?: $this->get('original_bank_error_description') ?: $this->get('message') ?: 'Payment failed');
    }
}
