<?php

namespace CashierQnbpay;

use CashierCore\Contracts\ChecksHealth;
use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\ReconcilesRefunds;
use CashierCore\Contracts\SupportsInstallments;
use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundLookup;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierQnbpay\Api\HashKey;
use CashierQnbpay\Api\QnbpayClient;
use CashierQnbpay\Api\Requests\PaymentPayload;
use CashierQnbpay\Mapping\ResultMapper;
use CashierQnbpay\Operations\Cards;
use CashierQnbpay\Operations\Health;
use CashierQnbpay\Operations\OnSessionPayments;
use CashierQnbpay\Operations\Payments;
use CashierQnbpay\Operations\Webhooks;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;

/**
 * QNBpay driver for cashier-core.
 *
 * This class only implements the contract; the work is done by the operations:
 * Cards (stored cards), Payments (token charges, refunds, checkstatus),
 * OnSessionPayments (3D Secure and the payment link) and Webhooks.
 *
 * - Cards are stored only while paying; there is no card API (see Operations\Cards).
 * - Idempotency: our idempotency key is the QNBpay invoice_id. QNBpay rejects a reused
 *   invoice_id (status 3) and payments are looked up with /api/checkstatus.
 * - Refunds are settled later by QNBpay (101): the refund webhook or findRefund() settles them.
 *
 * @see docs/feature-matrix.md for behaviour verified on the test host.
 */
class QnbpayGateway implements ChecksHealth, Gateway, ReconcilesRefunds, SupportsInstallments
{
    public function __construct(
        protected QnbpayConfig $config,
        protected QnbpayClient $client,
        protected Cards $cards,
        protected Payments $payments,
        protected OnSessionPayments $onSession,
        protected Webhooks $webhooks,
        protected Health $health,
    ) {
    }

    public static function make(QnbpayConfig $config, ?HttpFactory $http = null, ?Cache $cache = null): static
    {
        $client = new QnbpayClient($http ?? app(HttpFactory::class), $cache ?? app('cache')->store(), $config);
        $hash = new HashKey($config->appSecret);
        $mapper = new ResultMapper;
        $payload = new PaymentPayload($config, $hash);
        $cards = new Cards($config);
        $payments = new Payments($config, $client, $hash, $payload, $mapper);

        return new static(
            $config,
            $client,
            $cards,
            $payments,
            new OnSessionPayments($client, $hash, $payload, $cards, $payments, $mapper),
            new Webhooks($hash),
            new Health($config, $client),
        );
    }

    public function name(): string
    {
        return $this->config->gateway;
    }

    public function config(): QnbpayConfig
    {
        return $this->config;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            // Cards are stored with a payment: setupPaymentMethod() charges and refunds the minimum.
            saveCardWithoutCharge: false,
            hostedCheckout: true,
            // Not known whether purchase/link can store a card.
            hostedCheckoutReturnsToken: false,
            partialRefunds: true,
            idempotentCharges: true,
            lookupByIdempotencyKey: true,
            signedWebhooks: true,
            // Status 49 lists "wait at least 30 seconds before another refund".
            refundCooldownSeconds: 30,
            currencies: ['TRY', 'USD', 'EUR'],
            minimumCharge: 100,
        );
    }

    // ----------------------------------------------------------------- cards

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        $this->cards->saveWithoutPayment();
    }

    /**
     * QNBpay cannot list cards: the engine keeps them locally.
     */
    public function listCards(CustomerProfile $customer): array
    {
        return [];
    }

    /**
     * QNBpay cannot delete cards: the engine forgets the card locally, and the card_id
     * stays at QNBpay, usable only with our card_customer_id.
     */
    public function deleteCard(CardToken $card): void
    {
    }

    // -------------------------------------------------------------- payments

    public function charge(ChargeRequest $request): ChargeResult
    {
        return $this->payments->charge($request);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        return $this->onSession->begin($request);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        return $this->onSession->complete($callback, $context);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->payments->refund($request);
    }

    public function findRefund(RefundLookup $lookup): ?RefundResult
    {
        return $this->payments->findRefund($lookup);
    }

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        return $this->payments->find($lookup);
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        return $this->webhooks->parse($request);
    }

    public function healthCheck(): array
    {
        return $this->health->check();
    }

    // ----------------------------------------------------------------- extras

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        $response = $this->client->post('/api/getpos', array_filter([
            'credit_card' => $bin,
            'amount' => $amount->toDecimalString(trimZeros: false),
            'currency_code' => $amount->currency,
            'merchant_key' => $this->config->merchantKey,
        ]));

        return $response->ok() ? $response->get('data', []) : throw (new ResultMapper)->invalidRequest($response);
    }

    public function client(): QnbpayClient
    {
        return $this->client;
    }
}
