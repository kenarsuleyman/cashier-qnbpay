# cashier-qnbpay

The QNBpay **gateway driver for cashier-core** (`../cashier-core`). The subscription engine, invoices, dunning and proration live in cashier-core. This package implements `CashierCore\Contracts\Gateway` (and `ReconcilesRefunds`) in `src/QnbpayGateway.php`.

## Reference material (in `.reference/`, gitignored)
- `.reference/qnbpay-docs/`: https://apidocs.qnbpay.com.tr, mirrored 2026-12-14. The site is a Vue SPA.
  - `tr/*.md`: every page rendered with headless Chrome, as Markdown.
  - `params/*.md`: the parameter tables. They are draw.io diagrams, extracted from `raw/chunks/*.js`.
  - `raw/`: the rendered HTML and the JS bundles.
- `.reference/probes/*.php`: calls made against the test host with the public test merchant (`lib.php` holds its keys and the hash helpers). They record what the docs get wrong.

## Rules
- **Check QNBpay behaviour against `.reference/qnbpay-docs/`, then on the test host.** The test host overrides the docs. Record findings in `docs/feature-matrix.md`.
- **QNBpay has no card API.** Cards are stored only while paying (`is_stored_card=1` + `card_customer_id`). `saveCard()` throws, `listCards()` is empty and `deleteCard()` only forgets locally.
- **Never resend a charge whose outcome is unknown.** QNBpay rejects a reused `invoice_id` with status 3, and the driver reports that as Unknown so the core reconciles it through `checkstatus`.
- **Refunds settle later** (`101`). Return `RefundResult::pending()`; the refund webhook or `findRefund()` (from checkstatus totals) settles it. **Never send refund amount 0**: QNBpay refunds everything.
- **The API response `hash_key` echoes our own request fields.** It is not a result signature, so don't verify it. Only the 3D post-back and the webhooks are signed (`status|total|invoice_id|order_id|currency`).
- **The newer endpoints have strict JSON types.** `items` must be an array, the `purchase/link` `invoice` an object, and the refund `amount` a string. Their validation errors are HTTP 400 with an `errors` object.

## Development
- cashier-core is linked from `../cashier-core` through a path repository when that folder exists; otherwise it comes from Packagist.
- Tests: `php vendor/bin/phpunit`. The QNBpay API is faked with `Http::fake()`. Helpers in `TestCase` reproduce answers recorded on the test host:
  - `fakeQnbpay()` fakes the token endpoint;
  - `paidResponse()`, `completedStatus()`, `threeDsForm()` and `postBack()` build the other answers.
- Live tests: `php vendor/bin/phpunit --group live`. They use the public test merchant, configured in the gitignored local `phpunit.xml`, and only run against `test.qnbpay.com.tr`.
  - 3D Secure goes through QNB's ACS simulator, which displays the code to enter (`lblRandomNum`).
  - `LiveTest::completeThreeDs()` walks the simulator and posts the result to our callback route.
- Layout (see the README's "Code layout"):
  - `src/QnbpayGateway.php`: a thin contract implementation; `QnbpayGateway::make(QnbpayConfig)` wires everything.
  - `src/Operations/*`: the work (Cards, Payments, OnSessionPayments, Webhooks, Health).
  - `src/Api/QnbpayClient.php`: JSON and the token cache. It returns typed `Api/Responses/*` and dispatches core `GatewayCalled` with secrets masked.
  - `src/Api/HashKey.php`: AES `hash_key` generation and decryption, with the verified field orders.
  - `src/Mapping/ResultMapper.php`: the decline mapping and the refund states.
- Helpers stay in this driver. They are deliberately not shared with the other drivers.
- Driver data for on-session payments goes in `PendingAction::$state`, not in reference strings:
  - `flow`;
  - `newCard`: brand, last four and expiry. The 3D answer brings only the `card_id`.
  - `savedCard`.
- Config: `QnbpayConfig::fromConfig()` validates it; there is an explicit `sandbox` flag, and `connections` for several merchant accounts (`qnbpay:name`).
