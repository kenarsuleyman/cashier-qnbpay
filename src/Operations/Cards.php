<?php

namespace CashierQnbpay\Operations;

use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierQnbpay\QnbpayConfig;
use CashierQnbpay\Support\CustomerFields;

/**
 * Stored cards. QNBpay has no card API: a card is stored only while paying
 * (is_stored_card=1 + our card_customer_id), and the answer carries its card_id.
 * Cards are listed from the local database; deleting one only forgets it locally.
 */
final class Cards
{
    public function __construct(private QnbpayConfig $config)
    {
    }

    public function saveWithoutPayment(): never
    {
        throw InvalidGatewayRequest::fromResponse('qnbpay', null,
            'QNBpay stores cards only with a payment. Use $user->setupPaymentMethod([\'card\' => $card]) (charged and refunded), '
            .'pay([\'card\' => $card, \'save_card\' => true]) or newSubscription(…)->checkout([\'card\' => $card]).');
    }

    /**
     * The card_customer_id cards are stored for: the gateway reference once the customer
     * has a card, else the local cashier customer id.
     */
    public function customerId(CustomerProfile $customer): string
    {
        return CustomerFields::customerNumber($customer);
    }

    /**
     * What we know about a card the customer is entering, kept in the payment's state
     * until QNBpay answers with its card_id (the 3D answer carries no masked number).
     */
    public function describe(CardData $card, string $customerId): array
    {
        return [
            'customerReference' => $customerId,
            'brand' => CustomerFields::brand($card->digits()),
            'lastFour' => $card->lastFour(),
            'bin' => $card->bin(),
            'expiryMonth' => (int) $card->expiryMonth,
            'expiryYear' => (int) (strlen($card->expiryYear) === 2 ? '20'.$card->expiryYear : $card->expiryYear),
            'alias' => $card->alias,
        ];
    }

    public function token(string $cardId, array $described): CardToken
    {
        return new CardToken(
            gateway: $this->config->gateway,
            customerReference: $described['customerReference'],
            token: $cardId,
            brand: $described['brand'] ?? null,
            lastFour: $described['lastFour'] ?? null,
            expiryMonth: $described['expiryMonth'] ?? null,
            expiryYear: $described['expiryYear'] ?? null,
            bin: $described['bin'] ?? null,
            alias: $described['alias'] ?? null,
        );
    }
}
