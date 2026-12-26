# Feature matrix: QNBpay (apidocs.qnbpay.com.tr) vs what cashier-core needs

**Sources** (in `.reference/`, gitignored):
- `qnbpay-docs/`: https://apidocs.qnbpay.com.tr, mirrored 2026-12-14.
  - The site is a Vue SPA.
  - `raw/pages/*.html`: all 26 routes rendered with headless Chrome.
  - `tr/*.md`: the same pages as Markdown.
  - `raw/chunks/*.js`: the per-page bundles.
  - `params/*.md`: the parameter tables. They are draw.io diagrams ("Text Outline"), extracted from the chunks.
- `probes/*.php`: calls made against the test host with the **public test merchant** from the docs (merchant 20158, `#/mrcInformations`).

**Status:** the driver is implemented and **verified on the test host on 2026-12-14** (marked 🧪). Covered:
- the token;
- storing a card while paying, by 2D and by 3D through QNB's ACS simulator;
- off-session token charges;
- 3D with a stored card;
- idempotency, lookup and a partial refund;
- creating a payment link.

The live suite (`--group live`) repeats the 3D → renewal → refund path. Not tried: webhooks (they need a public URL) and paying on the hosted page.

---

## 1. What QNBpay is

**QNBpay runs on a white-labelled payment platform.**
- Some field examples in the docs still carry another brand's name; the webhook tables show the status field under two names.
- Every endpoint lives under `/ccpayment/api/` (`token`, `getpos`, `paySmart2D`, `paySmart3D`, `checkstatus`, `refund`), plus `/ccpayment/purchase/link`.
- Requests and some responses carry a `hash_key`: AES-256-CBC of pipe-joined fields, as `iv:salt:data` (§ 3).

**But the backend is being rewritten.** The test host answers from two stacks:

| Stack | Endpoints (🧪) | How it looks |
|---|---|---|
| New (.NET) | `PayByToken`, `PayByToken3D`, `paySmart2D` (with a body), `paySmart3D`, `checkstatus`, `refund` (with a body), `purchase/link` | RFC 9110 validation errors (`"errors": {...}`, `traceId`). **Strict JSON types**: `items` must be an array, refund `amount` a string |
| Older (PHP) | `payByCardTokenNonSecure`, `payByCardToken` (undocumented) | Flat `status_code` / `status_description` errors |
| Broken / absent | `saveCard`, `deleteCard`, `editCard`, `getCardTokens` (GET and POST) | HTTP 500 "Server Error", even with a correctly hashed body |

**Hosts**

| Environment | URL |
|---|---|
| Test | `https://test.qnbpay.com.tr/ccpayment` |
| Live | `https://portal.qnbpay.com.tr/ccpayment` |

**Auth:** `POST /api/token` with `app_id` and `app_secret` returns a Bearer token. The test merchant has `is_3d=1`, so both 2D and 3D are allowed 🧪.

---

## 2. Card storage happens only while paying

QNBpay documents **no card-storage API**. A card is stored only **while paying**:
- Send `is_stored_card=1` plus our `card_customer_id` with a payment.
- The response carries `secure_card_data: {card_id, status}` 🧪.
- After that:
  - `PayByToken` (no 3D) charges `card_id` + `card_customer_id`;
  - `PayByToken3D` does the same with 3D on every payment.

What the test host showed 🧪:
- `paySmart2D` + `is_stored_card=1` approved and returned `secure_card_data.card_id` (a UUID).
- **`PayByToken` with only `card_id` + `card_customer_id` approved: no CVV, no expiry, no customer.** The parameter table lists `cvv` and `expiry_year` as required, but **that table is wrong**; the request sample omits both.
- A wrong `card_customer_id` gives `status_code 1` "Card token cannot be solved", so a token is bound to our customer id.
- The undocumented `saveCard` / `getCardTokens` / `deleteCard` / `editCard` paths still exist on the older stack but return HTTP 500. Either they were never ported, or the test merchant lacks the permission. **Ask QNBpay.**

---

## 3. Against cashier-core's contract

| cashier-core needs | QNBpay | Notes |
|---|---|---|
| Customer reference | `card_customer_id`, ours | An opaque per-billable id, as in the Garanti / Ziraat plans |
| `saveCard(CardData)` without paying | ❌ | No API. Store on the first payment, or with a small auth + void (to decide) |
| `listCards` | ❌ | Keep cards locally (`card_id` plus the masked `credit_card_no` from the response) |
| `deleteCard` | ❌ | Forget locally; the token stays at QNBpay |
| `charge` (off-session, renewals) | ✅ 🧪 `PayByToken`, no CVV | `invoice_id` = idempotency key |
| Idempotency | ✅ 🧪 | A reused `invoice_id` gives `status_code 3`, "The invoice ID already processed". Reconcile with `checkstatus` |
| 3DS on-session, new card | ✅ 🧪 `paySmart3D` (+ `is_stored_card`) | The post-back carries `card_id`, but `credit_card_no` is empty, so keep brand and last four from the card entered. The card charges off-session afterwards 🧪 |
| 3DS on-session, saved card | ✅ 🧪 `PayByToken3D` | Returns the bank form; the post-back has the same fields |
| Hosted checkout | ✅ 🧪 `purchase/link` ("QNBpay ile Ödeme") | `invoice` must be a JSON **object** (a string is rejected 🧪). Returns `link` + `order_id`. Card saving there is unknown |
| `findPayment` | ✅ 🧪 `checkstatus` (needs `include_pending_status`) | `transaction_status`: `COMPLETED`, `FAILED`, `AWAITINGREFUND`…; unknown invoice gives `status_code 32` + "No Request found"; a payment the bank failed can give `status_code 41` + "Order Failed" with `transaction_status` null |
| `refund` (full / partial) | ⚠️ 🧪 **asynchronous** | Partial refund answered `status_code 101`, "Your refund request created successfully. Our team will complete the refund process". The payment then shows `AWAITINGREFUND` with `total_refunded_amount 0`. Completion arrives through the **refund webhook** |
| Webhooks | ✅ sale and refund | Both carry `hash_key` (`status|total|invoice_id|order_id|currency`). URLs are registered under keys in the merchant panel and selected per request with `sale_web_hook_key` / `refund_web_hook_key` |
| Signed responses | ⚠️ | 🧪 The payment response's `hash_key` decrypts to **our own request fields** (`total|installments|currency|merchant_key|invoice_id`), not to a status, so it proves nothing about the result. Trust `status_code` over TLS, plus `checkstatus` |
| Pre-auth / capture | ✅ `transaction_type=PreAuth` (20 days), `/api/complete`, `/api/confirmPayment` | |
| Installments, BIN, commissions | ✅ `getpos`, installment and commission APIs | |
| Native recurring | ❌ none documented | `checkstatus` still returns `recurring_*` fields (a platform leftover) |

---

### The 3D post-back 🧪
- With `response_method=POST`, QNBpay posts the bank's result to `return_url` (success) or `cancel_url` (failure). Fields:
  - `status_code`, `status_description`, `payment_status`, `md_status`;
  - `invoice_id`, `order_id` / `order_no`, `auth_code`, `transaction_type`;
  - `card_id`, `credit_card_no` (empty), `error_code`, `error`;
  - `original_bank_error_code` (e.g. `V034`, 3D failed), `encrypted_status_description`;
  - `hash_key`.
- **`hash_key` decrypts to `status|total|invoice_id|order_id|currency`** (`1|11.00|…|TRY`), so this is a real result signature, unlike the API responses. It does not cover `card_id`.
- **A request QNBpay refuses itself never reaches the bank** (verified 2026-12-27). `paySmart3D` answers with a form that posts straight to `cancel_url`, and `checkstatus` does not know the invoice (32).
  - Errors in the request come **without** a signature (`hash_key` is empty): `1` "Invalid IP format.", `1` wrong card number or CVV, `56` "Invalid sale webhook key.".
  - `36` "POS not defined" comes signed (`0|total|…`).
- **`ip` must be IPv4.** An IPv6 address, `::ffff:1.2.3.4` included, is refused. The driver sends `127.0.0.1` for a customer without an IPv4 address.
- **The test ACS** is `vpostest.qnb.com.tr/PayforACSSimulator`. It shows the code to enter on the page (`lblRandomNum`); a wrong code three times fails the payment with status 41 / `V034`.

### Refunds 🧪
- `100` "Refund completed successfully" with a `ref_no`: refunded.
- `101`: accepted. `checkstatus` then shows `AWAITINGREFUND`, `total_refund_requested_amount` = the request, and `total_refunded_amount` = 0. Still unsettled when checked again later the same day on the test host; the test environment may never settle refunds.
- `49`: failed.

## 4. Verdict: usable

QNBpay supports what subscriptions need:
- a stored card charged **off-session without CVV**;
- a real idempotency key;
- lookup by our id;
- signed webhooks.

**How the driver is shaped:**
1. **Cards:** cards come from `secure_card_data` on a payment; listing and deleting are local only.
2. **Charges:** `PayByToken` (off-session) and `PayByToken3D`. Send `items` as a JSON array everywhere.
3. **Refunds are asynchronous.** **cashier-core's `RefundResult` has no pending state** (only `succeeded` true/false). It needs one, settled by the refund webhook or by `checkstatus`. **This is a core change.**
4. **The response `hash_key` is not a result signature.** Don't verify it as one.

**Caveats**
1. **The platform is mid-migration (.NET vs the older PHP stack).** Behaviour may shift; the live suite should run often.
2. **Card storage permission on production merchants:** confirm that `is_stored_card` and `PayByToken` without 3D are enabled for the real merchant.
3. **Docs quality:**
   - the PayByToken table wrongly requires `cvv` / `expiry_year`;
   - the PayByToken3D page is headed `Post(/api/PayByToken)`;
   - typos (`isntallments_number`, `qnantity`);
   - another brand's name left in examples;
   - the English tables are machine-translated.

## 5. Open questions
- **Saving without paying:** do the older card endpoints work for real merchants (HTTP 500 on test)? Otherwise, use a ₺1 PreAuth + cancel, or the first real payment.
- ~~**3D:** does the post-back carry `card_id`?~~ Yes (§ "The 3D post-back").
- **Hosted page:** can `purchase/link` store a card?
- **Refunds:** does a refund ever settle on the test host? Does the refund webhook fire there, and what does `checkstatus` show once it is done? Is a same-day full refund (void) also async?
- Can an `invoice_id` be reused after a declined payment?
- Decline codes from `PayByToken` (soft vs hard), and what a 3D-only merchant answers to `PayByToken`.
- Can a stored card be removed at QNBpay at all (KVKK / customer request)?
- Does the sale webhook carry `card_id`, and what does the refund webhook's `hash_key` hold? (Not testable without a public URL.)
