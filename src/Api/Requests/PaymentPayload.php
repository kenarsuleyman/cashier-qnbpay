<?php

namespace CashierQnbpay\Api\Requests;

use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierQnbpay\Api\HashKey;
use CashierQnbpay\QnbpayConfig;
use CashierQnbpay\Support\CustomerFields;
use Illuminate\Support\Str;

/**
 * The payment body shared by PayByToken, PayByToken3D, paySmart3D and purchase/link.
 *
 * Our idempotency key is the invoice_id (QNBpay rejects a reused one with status 3).
 * Verified on the test host: "items" must be a JSON array (a JSON string is rejected),
 * and amounts may be decimal strings.
 */
final class PaymentPayload
{
    public function __construct(private QnbpayConfig $config, private HashKey $hash)
    {
    }

    /**
     * @param  list<LineItem>  $items
     */
    public function make(Money $amount, CustomerProfile $customer, array $items, string $invoiceId, string $description, int $installments): array
    {
        $total = $amount->toDecimalString(trimZeros: false);
        $address = $customer->billingAddress;

        return array_filter([
            'merchant_key' => $this->config->merchantKey,
            'invoice_id' => $invoiceId,
            'invoice_description' => Str::limit($description, 200, ''),
            'total' => $total,
            'currency_code' => $amount->currency,
            'installments_number' => $installments,
            'transaction_type' => 'Auth',
            'name' => $customer->firstName,
            'surname' => $customer->lastName,
            'items' => array_map(fn (LineItem $item) => [
                'name' => Str::limit($item->name, 100, ''),
                'price' => $item->amount->toDecimalString(trimZeros: false),
                'quantity' => 1,
                'description' => Str::limit($item->name, 100, ''),
            ], $items),
            'bill_address1' => $address->line1,
            'bill_address2' => $address->line2,
            'bill_city' => $address->city,
            'bill_postcode' => $address->zipCode,
            'bill_country' => $address->country,
            'bill_email' => $customer->email,
            'bill_phone' => CustomerFields::phone($customer),
            'ip' => CustomerFields::ip($customer),
            'sale_web_hook_key' => $this->config->saleWebhookKey,
            'hash_key' => $this->hash->generate([$total, $installments, $amount->currency, $this->config->merchantKey, $invoiceId]),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Pay with a stored card. A card_id only resolves together with the card_customer_id it was stored for.
     */
    public function storedCard(CardToken $card): array
    {
        return ['card_id' => $card->token, 'card_customer_id' => $card->customerReference];
    }

    /**
     * Pay with a new card; when $storeFor is given QNBpay stores it for that card_customer_id.
     */
    public function newCard(CardData $card, ?string $storeFor = null): array
    {
        return array_filter([
            'cc_holder_name' => $card->holderName,
            'cc_no' => $card->digits(),
            'expiry_month' => str_pad($card->expiryMonth, 2, '0', STR_PAD_LEFT),
            'expiry_year' => strlen($card->expiryYear) === 2 ? '20'.$card->expiryYear : $card->expiryYear,
            'cvv' => $card->cvc,
            'is_stored_card' => $storeFor !== null ? 1 : null,
            'card_customer_id' => $storeFor,
        ], fn ($value) => $value !== null);
    }

    /**
     * purchase/link. Verified on the test host: "invoice" must be a JSON object (a string is rejected).
     */
    public function link(Money $amount, CustomerProfile $customer, array $body): array
    {
        $invoice = array_intersect_key($body, array_flip([
            'invoice_id', 'invoice_description', 'total', 'return_url', 'cancel_url', 'items',
            'bill_address1', 'bill_address2', 'bill_city', 'bill_postcode', 'bill_country', 'bill_email', 'bill_phone',
        ]));

        return array_filter([
            'merchant_key' => $this->config->merchantKey,
            'currency_code' => $amount->currency,
            'name' => $customer->firstName,
            'surname' => $customer->lastName,
            'bill_email' => $customer->email,
            'bill_phone' => CustomerFields::phone($customer),
            'sale_web_hook_key' => $this->config->saleWebhookKey,
            'invoice' => $invoice,
        ]);
    }
}
