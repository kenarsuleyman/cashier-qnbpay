<?php

namespace CashierQnbpay\Mapping;

use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\RefundLookup;
use CashierCore\Gateway\Data\RefundResult;
use CashierQnbpay\Api\Responses\CheckStatusResponse;
use CashierQnbpay\Api\Responses\PaymentResponse;
use CashierQnbpay\Api\Responses\QnbpayResponse;

/**
 * QNBpay responses => cashier-core results.
 */
final class ResultMapper
{
    /** Bank (ISO 8583) response codes after which the same card should not be retried. */
    public const HARD_BANK_CODES = ['03', '04', '07', '12', '14', '15', '33', '36', '38', '41', '43', '54', '57', '62'];

    /** Refund answers: 100 refunded, 101 accepted and settled later by QNBpay's team. */
    public const REFUND_ACCEPTED = 101;

    /**
     * A payment response.
     *
     * @throws InvalidGatewayRequest when QNBpay rejected the request itself
     */
    public function payment(string $invoiceId, Money $amount, PaymentResponse $response, ?CardToken $savedCard = null): ChargeResult
    {
        if ($response->paid()) {
            return ChargeResult::succeeded($invoiceId, $response->orderId(), $amount, $savedCard, $response->toArray());
        }

        if ($response->outcomeUnknown()) {
            return ChargeResult::unknown($invoiceId, $response->description() ?? 'Unknown outcome', $response->toArray());
        }

        if ($response->needs3ds()) {
            return ChargeResult::requiresAction($invoiceId, (string) $response->statusCode(), $response->description(), $response->toArray());
        }

        if ($response->declined()) {
            return ChargeResult::failed($invoiceId, $response->failureCode(), $response->failureMessage(), $this->declineType($response->bankCode()), $response->orderId(), $response->toArray());
        }

        if ($response->hardDecline() || $response->softDecline()) {
            return ChargeResult::failed($invoiceId, $response->unknownCardToken() ? 'card_token_invalid' : (string) $response->statusCode(), $response->failureMessage(),
                $response->hardDecline() ? DeclineType::Hard : DeclineType::Soft, null, $response->toArray());
        }

        throw $this->invalidRequest($response);
    }

    /**
     * A checkstatus response; null when QNBpay has no order for the invoice id.
     */
    public function status(string $invoiceId, CheckStatusResponse $response, ?Money $expected = null): ?ChargeResult
    {
        if ($response->notFound()) {
            return null;
        }

        if ($response->completed()) {
            $amount = $response->amount();

            return ChargeResult::succeeded($invoiceId, $response->orderId(),
                $amount !== null ? Money::fromDecimal($amount, $expected?->currency ?? 'TRY') : $expected, null, $response->toArray());
        }

        if ($response->failed()) {
            return ChargeResult::failed($invoiceId, $response->bankCode() ?? 'failed', $response->reason(),
                $this->declineType($response->bankCode()), $response->orderId(), $response->toArray());
        }

        if ($response->pending() || $response->ok()) {
            // Pending, or a status we do not know: never guess, look again later.
            return ChargeResult::unknown($invoiceId, 'Order not settled yet ('.$response->get('transaction_status').').', $response->toArray());
        }

        throw $this->invalidRequest($response);
    }

    /**
     * A refund answer: 100 refunded, 101 accepted (settled later), anything else failed.
     */
    public function refund(Money $amount, QnbpayResponse $response): RefundResult
    {
        $refundId = ($response->get('ref_no') ?: null);

        return match ($response->statusCode()) {
            QnbpayResponse::SUCCESS => RefundResult::succeeded($amount, $refundId, $response->toArray()),
            self::REFUND_ACCEPTED => RefundResult::pending($amount, $refundId, $response->toArray()),
            default => RefundResult::failed($amount, $response->statusCode() ? (string) $response->statusCode() : null,
                $response->description(), $refundId, $response->toArray()),
        };
    }

    /**
     * A pending refund from checkstatus. QNBpay only reports totals per payment, so this refund
     * is refunded once the refunded total covers the refunds settled before it plus this one.
     */
    public function refundStatus(RefundLookup $lookup, CheckStatusResponse $response): ?RefundResult
    {
        if ($response->notFound()) {
            return null;
        }

        if (! $response->ok()) {
            throw $this->invalidRequest($response);
        }

        $needed = $lookup->settledAmount->add($lookup->amount);
        $refunded = Money::fromDecimal($response->refunded(), $lookup->amount->currency);
        $requested = Money::fromDecimal($response->refundRequested(), $lookup->amount->currency);

        if ($refunded->amount >= $needed->amount) {
            return RefundResult::succeeded($lookup->amount, $lookup->gatewayRefundId, $response->toArray());
        }

        if ($requested->amount >= $needed->amount || $response->transactionStatus() === 'AWAITINGREFUND') {
            return RefundResult::pending($lookup->amount, $lookup->gatewayRefundId, $response->toArray());
        }

        // QNBpay holds no request for this refund (never received, or rejected and dropped).
        return null;
    }

    public function declineType(?string $bankCode): DeclineType
    {
        return in_array(str_pad((string) $bankCode, 2, '0', STR_PAD_LEFT), self::HARD_BANK_CODES, true) ? DeclineType::Hard : DeclineType::Soft;
    }

    public function withSavedCard(ChargeResult $result, CardToken $card): ChargeResult
    {
        return ChargeResult::succeeded($result->idempotencyKey, $result->gatewayPaymentId, $result->charged, $card, $result->raw);
    }

    public function invalidRequest(QnbpayResponse $response): InvalidGatewayRequest
    {
        return InvalidGatewayRequest::fromResponse('qnbpay', $response->statusCode() ? (string) $response->statusCode() : (string) $response->httpStatus,
            $response->description(), $response->toArray());
    }
}
