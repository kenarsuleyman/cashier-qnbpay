<?php

namespace CashierQnbpay\Api\Responses;

/**
 * Response of paySmart2D / PayByToken: status_code plus a "data" object with payment_status,
 * the order id, the masked card and, when a card was stored, "secure_card_data": {card_id, status}.
 *
 * Verified on the test host: the response's hash_key decrypts to our own request fields
 * (total|installments|currency|merchant_key|invoice_id), so it says nothing about the outcome
 * and is not checked.
 */
class PaymentResponse extends QnbpayResponse
{
    /** Order or payment failed; the bank's code is in original_bank_error_code. */
    public const PAYMENT_FAILED = 41;

    /** Blocked card, card not allowed, foreign cards not allowed, invalid token or card number. */
    public const HARD_STATUS_CODES = [44, 60, 76, 77, 87, 108];

    /** Merchant daily / monthly limits, minimum amount. */
    public const SOFT_STATUS_CODES = [45, 46, 47, 48];

    /** The invoice id was already processed or is still processing: reconcile with checkstatus. */
    public const UNKNOWN_STATUS_CODES = [3, 69, 99, 404];

    /** The merchant may not use this flow (34) or may not pay with a card token without the customer (79). */
    public const NEEDS_3DS_STATUS_CODES = [34, 79];

    public function paid(): bool
    {
        return $this->ok() && (int) ($this->payload()['payment_status'] ?? 0) === 1;
    }

    /** A bank decline: status 41, or status 100 with payment_status 0. */
    public function declined(): bool
    {
        return $this->statusCode() === self::PAYMENT_FAILED || ($this->ok() && (int) ($this->payload()['payment_status'] ?? 1) === 0);
    }

    public function outcomeUnknown(): bool
    {
        return in_array($this->statusCode(), self::UNKNOWN_STATUS_CODES, true);
    }

    public function needs3ds(): bool
    {
        return in_array($this->statusCode(), self::NEEDS_3DS_STATUS_CODES, true);
    }

    public function hardDecline(): bool
    {
        return in_array($this->statusCode(), self::HARD_STATUS_CODES, true) || $this->unknownCardToken();
    }

    public function softDecline(): bool
    {
        return in_array($this->statusCode(), self::SOFT_STATUS_CODES, true);
    }

    /**
     * Verified: an unknown card_id, or one stored for another card_customer_id,
     * answers status 1 "Card token cannot be solved".
     */
    public function unknownCardToken(): bool
    {
        return $this->statusCode() === 1 && str_contains(strtolower((string) $this->description()), 'card token');
    }

    public function orderId(): ?string
    {
        $id = $this->payload()['order_id'] ?? $this->payload()['order_no'] ?? null;

        return $id !== null ? (string) $id : null;
    }

    /** The card stored with this payment (is_stored_card=1). */
    public function storedCardId(): ?string
    {
        $card = $this->get('secure_card_data');

        return is_array($card) && ($card['card_id'] ?? '') !== '' ? (string) $card['card_id'] : null;
    }

    /** The masked card number, e.g. "40227805****9303". */
    public function maskedCard(): ?string
    {
        return ($this->payload()['credit_card_no'] ?? '') ?: null;
    }

    /** The bank's code, e.g. "51" (some are not numeric, e.g. "V034"). */
    public function bankCode(): ?string
    {
        $code = trim((string) ($this->payload()['original_bank_error_code'] ?? ''));

        return $code !== '' ? $code : null;
    }

    public function failureCode(): string
    {
        return (string) ($this->bankCode() ?? $this->payload()['error_code'] ?? $this->statusCode());
    }

    public function failureMessage(): string
    {
        $data = $this->payload();
        $bank = trim((string) ($data['original_bank_error_description'] ?? ''));

        return $bank !== '' ? $bank : (string) ($data['error'] ?? $this->description() ?? 'The payment was declined.');
    }
}
