<?php

namespace CashierQnbpay\Operations;

use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierQnbpay\Api\HashKey;
use CashierQnbpay\Api\QnbpayClient;
use CashierQnbpay\Api\Requests\PaymentPayload;
use CashierQnbpay\Mapping\ResultMapper;
use Illuminate\Http\Request;

/**
 * Payments the customer completes in the browser: 3D Secure with a new card (paySmart3D)
 * or a stored one (PayByToken3D), and the hosted payment page (purchase/link).
 *
 * Verified on the test host: with response_method=POST the bank's result is posted to
 * return_url (success) or cancel_url (failure) with status_code, payment_status, invoice_id,
 * order_id, md_status, card_id (the stored card, when is_stored_card was sent) and a hash_key
 * that decrypts to "status|total|invoice_id|order_id|currency".
 */
final class OnSessionPayments
{
    public const FLOW_3DS = '3ds';

    public const FLOW_LINK = 'link';

    public function __construct(
        private QnbpayClient $client,
        private HashKey $hash,
        private PaymentPayload $payload,
        private Cards $cards,
        private Payments $payments,
        private ResultMapper $mapper,
    ) {
    }

    public function begin(OnSessionChargeRequest $request): PendingAction
    {
        $body = array_merge(
            $this->payload->make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->description, $request->installments),
            ['return_url' => $request->returnUrl, 'cancel_url' => $request->returnUrl, 'response_method' => 'POST'],
        );

        if ($request->source === null) {
            return $this->link($request, $body);
        }

        $state = ['flow' => self::FLOW_3DS];

        if ($request->source instanceof CardToken) {
            if ($request->saveCard) {
                $state['savedCard'] = $request->source->toArray();
            }

            return PendingAction::html($this->client->postForHtml('/api/PayByToken3D', $body + $this->payload->storedCard($request->source)),
                $request->idempotencyKey, state: $state);
        }

        /** @var CardData $card */
        $card = $request->source;
        $storeFor = null;

        if ($request->saveCard) {
            $storeFor = $this->cards->customerId($request->customer);
            $state['newCard'] = $this->cards->describe($card, $storeFor);
        }

        return PendingAction::html($this->client->postForHtml('/api/paySmart3D', $body + $this->payload->newCard($card, $storeFor)),
            $request->idempotencyKey, state: $state);
    }

    public function complete(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        // The post-back carries a hash_key: "status|total|invoice_id|order_id|currency".
        $hash = $this->hash->decryptPayment($callback->input('hash_key'));

        if (! $hash || $hash['invoice_id'] !== $context->idempotencyKey) {
            if ($context->state('flow') === self::FLOW_LINK && ! $callback->has('hash_key')) {
                // The hosted page may come back without a result: checkstatus decides.
                return $this->confirm($callback, $context);
            }

            throw InvalidSignature::callback('qnbpay');
        }

        return $this->confirm($callback, $context);
    }

    private function confirm(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        // Never trust the redirect alone: confirm with checkstatus.
        $result = $this->payments->find(PaymentLookup::byIdempotencyKey($context->idempotencyKey, $context->amount))
            ?? ChargeResult::failed($context->idempotencyKey, (string) $callback->input('status_code', 'failed'),
                (string) $callback->input('status_description', 'Payment not completed'), DeclineType::Authentication);

        if (! $result->successful()) {
            return $result;
        }

        // card_id is not covered by the hash; a wrong one is bound to our card_customer_id
        // and fails at the first charge ("Card token cannot be solved").
        if (($new = $context->state('newCard')) && ($cardId = (string) $callback->input('card_id')) !== '') {
            return $this->mapper->withSavedCard($result, $this->cards->token($cardId, $new));
        }

        if ($saved = $context->state('savedCard')) {
            return $this->mapper->withSavedCard($result, CardToken::fromArray($saved));
        }

        return $result;
    }

    private function link(OnSessionChargeRequest $request, array $body): PendingAction
    {
        $response = $this->client->post('/purchase/link', $this->payload->link($request->amount, $request->customer, $body));

        if (! $response->ok() || ! $response->get('link')) {
            throw $this->mapper->invalidRequest($response);
        }

        return PendingAction::redirect($response->get('link'), $request->idempotencyKey, raw: $response->toArray(), state: ['flow' => self::FLOW_LINK]);
    }
}
