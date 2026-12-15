# Cashier QNBpay

[QNBpay](https://qnbpay.com.tr) gateway driver for **[cashier-core](https://github.com/kenarsuleyman/cashier-core)**, a Laravel Cashier-style subscription billing engine.

- **Subscriptions** (trials, proration, quantities, coupons, dunning, receipts…) are run by cashier-core's own engine.
- **This package** stores cards while the customer pays with 3D Secure (`paySmart3D` with `is_stored_card`), charges them without the customer for renewals (`PayByToken`), runs 3D Secure with a stored card (`PayByToken3D`) and the hosted payment page (`purchase/link`). It also handles refunds (settled later by QNBpay), `checkstatus` lookups, and `hash_key`-verified post-backs and webhooks.
- **It talks to the QNBpay REST API directly** through Laravel's HTTP client, with a cached Bearer token that is refreshed on 401.

Requires PHP 8.3+ and Laravel 12 or 13.

Version 0.x: the API may still change between minor versions. Tested against QNBpay's test environment, not yet with live payments.

## Installation

```bash
composer require kenarsuleyman/cashier-core kenarsuleyman/cashier-qnbpay
php artisan vendor:publish --tag=cashier-migrations
php artisan migrate
```

```dotenv
CASHIER_GATEWAY=qnbpay
QNBPAY_SANDBOX=true             # false (default) in production
QNBPAY_APP_ID=...               # "APP KEY" in the panel
QNBPAY_APP_SECRET=...
QNBPAY_MERCHANT_KEY='...'       # single-quoted: merchant keys contain "$"
QNBPAY_SALE_WEBHOOK_KEY=        # recommended, see Webhooks
QNBPAY_REFUND_WEBHOOK_KEY=
```

- **Host:** `test.qnbpay.com.tr` or `portal.qnbpay.com.tr`, picked from `QNBPAY_SANDBOX`.
- **Validation:** the configuration is checked when the gateway is first used. Missing credentials, or the test host while not in sandbox (and the reverse), throw `GatewayMisconfigured`.
- **Health check:** `php artisan cashier:doctor` checks the credentials and whether the merchant may charge stored cards without 3D Secure (`is_3d`).
- **Logging:** set `CASHIER_LOGGER` to a log channel to log every API call, with the card number, CVV, app secret and merchant key masked.

Then follow the cashier-core README: add the `Billable` trait, define prices in `config/cashier-prices.php`, and schedule `cashier:bill`.

## Cards are stored only with a payment

QNBpay has no card API. A card is stored when the customer pays with it and asks to keep it, and QNBpay answers with its `card_id`:

```php
// A subscription: the first payment stores the card for the renewals.
return $user->newSubscription('default', 'pro-monthly')->checkout(['card' => $cardData]);

// Add a card: the minimum amount is charged, the card stored, and the charge refunded.
return $user->setupPaymentMethod(['card' => $cardData]);

// A one-off 3D Secure payment that keeps the card.
return $user->pay(4900, ['card' => $cardData, 'save_card' => true]);
```

- `addPaymentMethod($cardData)` throws `InvalidGatewayRequest`, pointing to these.
- Cards are listed from your database; deleting one forgets it locally. The `card_id` stays at QNBpay, usable only together with the customer's `card_customer_id`.

## Requirements on your QNBpay account

- **Card token payments without 3D must be allowed** (token `is_3d` 0 or 1). Renewals charge the stored card without the customer. Otherwise QNBpay answers status 79 (or 34): the engine reports "requires action" and sends the customer to the pay page.
- **Card storage** (`is_stored_card`) must be enabled for the merchant.

## How payments map to QNBpay

| cashier-core | QNBpay |
|---|---|
| Idempotency key of each attempt | `invoice_id` (QNBpay rejects a reused one with status 3) |
| Customer reference | `card_customer_id` = the local `cashier_customers.id` |
| Off-session charge (renewals, `charge()`) | `POST /api/PayByToken` with `card_id` + `card_customer_id` (no CVV) |
| On-session payment with a new card | `paySmart3D`, with `is_stored_card=1` when the card is kept |
| On-session payment with a stored card | `PayByToken3D` |
| On-session payment without a card | `purchase/link` (hosted page; does **not** return a reusable card) |
| Post-back (`return_url` / `cancel_url`) | `hash_key` must decrypt to `status|total|invoice_id|order_id|currency`; the result is confirmed with `checkstatus`, and the stored card's `card_id` is attached |
| Reconciliation of unknown outcomes | `checkstatus` by `invoice_id` (`32` = not found) |
| Refunds | `/api/refund` by `invoice_id`, partial allowed. `101` = accepted, settled later (see below); `100` = refunded |

**Declines.**
- **Hard** (not retried until the card changes): bank codes `04 14 41 43 54 57 62 …`; QNBpay `44`, `60`, `76`, `77`, `87`, `108`; an unknown card token.
- **Soft** (retried on the dunning schedule): everything else, e.g. `51`.
- **Requires action:** `34`, `79`.
- **Unknown** (reconciled through `checkstatus`, never resent): `3`, `69`, `99`, timeouts and 5xx.
- **Rejected requests** (validation, hash or credential errors) throw `InvalidGatewayRequest`, naming the fields.

## Refunds settle later

QNBpay accepts a refund (`101`) and its team completes it later. Such a refund is `pending` in cashier-core:
- it already counts against the refundable amount, so it can't be refunded twice;
- `refunded_amount` and `PaymentRefunded` wait until QNBpay confirms;
- the **refund webhook** settles it, or the billing run looks it up with `checkstatus` (`total_refunded_amount`);
- a rejected refund fires `RefundFailed`.

## Webhooks

1. In the QNBpay panel (Ayarlar → Entegrasyon & API → Ekle), add a "Satış Web Hook" and an "İade Web Hook" key pointing to `https://your-app.com/cashier/webhook/qnbpay`.
2. Put the key names in `QNBPAY_SALE_WEBHOOK_KEY` / `QNBPAY_REFUND_WEBHOOK_KEY`. They are sent with every payment and refund.
3. Webhooks are verified by decrypting their `hash_key`. The refund webhook is the fastest way to settle refunds; payments are finalized by the post-back and the billing run anyway.

## Several merchant accounts

Add connections to `config/cashier-qnbpay.php`. Each one overrides the default settings, for example `'storeB' => ['app_id' => …, 'app_secret' => …, 'merchant_key' => …]`.

Then use the gateway name `qnbpay:storeB`. Cards, payments and renewals stay on that account, and each connection caches its own token.

## Extras

`Qnbpay::gateway()` returns the typed driver (`QnbpayGateway`), so its extras are autocompleted. Pass a connection name for another account.

```php
use CashierQnbpay\Qnbpay;
use CashierCore\Gateway\Data\Money;

$qnbpay = Qnbpay::gateway();
$qnbpay->installmentOptions(Money::of(10000, 'TRY'), '402278');   // getpos
$qnbpay->client()->is3d();                                          // 0 non-3D only, 1 both, 2 3D only
```

## Code layout

| Path | Purpose |
|---|---|
| `QnbpayGateway` | Implements the cashier-core contract (and `ReconcilesRefunds`) and delegates to the operations |
| `QnbpayConfig` | Validated settings of one connection |
| `Operations/Cards` | Cards stored with a payment: the `card_customer_id`, and what is kept of a new card until its `card_id` comes back |
| `Operations/Payments` | Token charges (`PayByToken`), refunds, `checkstatus` (payments and refunds) |
| `Operations/OnSessionPayments` | 3D Secure (`paySmart3D`, `PayByToken3D`) and `purchase/link`. The flow and the new card are kept in the payment's `gateway_state` |
| `Operations/Webhooks` | `hash_key`-verified sale and refund webhooks |
| `Operations/Health` | `cashier:doctor` checks |
| `Api/QnbpayClient`, `Api/HashKey` | JSON transport with the cached token, AES `hash_key` |
| `Api/Responses/*` | Typed responses (`PaymentResponse::paid()`, `declined()`, `storedCardId()`, `CheckStatusResponse::refunded()`…) |
| `Api/Requests/PaymentPayload` | The payment body, card fields and the payment link |
| `Mapping/ResultMapper` | Responses to `ChargeResult` / `RefundResult`, including the decline classification |

## Testing

```bash
composer install            # uses ../cashier-core if you have it checked out
vendor/bin/phpunit          # offline: the QNBpay API is faked with Http::fake()
vendor/bin/phpunit --group live   # QNBpay test environment; needs QNBPAY_SANDBOX_APP_ID / _APP_SECRET / _MERCHANT_KEY
```

The public test merchant from the QNBpay docs works for the live suite. Against `test.qnbpay.com.tr` it runs:
- the token and installments;
- a 3D Secure subscription checkout that stores the card, walking QNB's ACS simulator (it shows the code to enter);
- the renewal through `cashier:bill`, charging the stored card with `PayByToken`;
- `checkstatus` (found and not found), a refund (pending) and its lookup;
- the payment link.

## License

MIT. See [LICENSE](LICENSE).
