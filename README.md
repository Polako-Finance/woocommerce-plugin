# Polako Gateway for WooCommerce

Card payments and subscriptions in Serbia, through Polako Finance. Setting the
plugin up is one paste: the connection key from your dashboard carries the
credentials, the plugin checks them, tells Polako Finance where your store
listens, and switches the payment method on.

## What it does

| Piece | Where |
|---|---|
| Payment method at checkout, classic and block | `includes/class-polako-gateway.php`, `includes/class-polako-blocks-support.php` |
| Order → payment session, with fees, shipping, discounts and rounding reconciled to the exact total | `includes/class-polako-order-mapper.php` |
| One notification endpoint for every shape Polako Finance sends — payments, refunds, subscription events, failed card registrations | `includes/class-polako-callback.php` |
| Buyer return: session id in, the buyer's own order page out | `includes/class-polako-return.php` |
| Refunds from the WooCommerce order screen, whole or partial | `WC_Gateway_Polako::process_refund` |
| A payment link the merchant can send, that does not expire | `includes/class-polako-pay-link.php` |
| Background check that catches a notification that never arrived | `includes/class-polako-reconciler.php` |
| Subscriptions through WooCommerce Subscriptions, with the schedule on Polako Finance's side | `includes/class-polako-subscriptions.php` |
| Connect flow, store checks, the three addresses | `includes/class-polako-admin.php` |
| The acquirer's payment marks, as a shortcode | `includes/class-polako-payment-marks.php` |
| API client and every signature | `includes/class-polako-api.php` |
| Logging that redacts buyers and secrets before it writes | `includes/class-polako-logger.php` |

## Setting up a store

1. Install and activate the plugin.
2. **WooCommerce → Settings → Payments → Polako Finance.**
3. Paste the connection key from your dashboard (**Settings → Integrations →
   WooCommerce**) and press **Connect**.

That is the whole setup. Connect verifies the key against the API, registers
this store's notification and return addresses with Polako Finance, and enables
the method. The **Store checks** table below the form tells you if anything
about the store itself still stands in the way — a currency Polako Finance
cannot price, a checkout not on HTTPS, a notification address a security plugin
is blocking.

Verifying costs nothing and leaves nothing behind. It is a signed status call
against a random session id: Polako Finance resolves the platform and checks the
signature *before* it looks the session up, so a "not found" answer is proof
that both halves of the credentials are right. No test order is created.

### Upgrading from 0.1.x

Nothing to do. The old `testmode` checkbox becomes the environment setting, the
old notification address keeps working alongside the new one, and the stored
Platform ID and API key are left where they are.

## How a payment goes

```
buyer presses Pay
  → the order's lines are mapped and reconciled to the exact total
  → POST /v1/session/signed                    (signed order_id|total|currency)
  → buyer is redirected to the Polako Finance payment page
  buyer pays
  → Polako Finance POSTs a signed notification → order marked paid
  → buyer is returned to /wp-json/polako/v1/return?session_id=…
      → signed status call decides the outcome, never the redirect itself
      → buyer lands on their order page
```

Two properties of the platform shape this, and both are handled rather than
hoped about:

- **There is no deduplication on `order_id`.** A second request for the same
  order would open a second live, chargeable session. The plugin claims the
  order in `wp_options` — whose `option_name` column is unique, so the race is
  decided by the database and not by a check-then-write both requests would
  pass — and hands back the session it already has while it is still valid.
- **The payment notification is sent once, with no retry.** A lost one would
  strand a paid order as unpaid forever. Every 15 minutes the background check
  asks Polako Finance about each unpaid order that has a session, and applies
  the answer through the same code path as the notification.

## Subscriptions

Needs the [WooCommerce Subscriptions](https://woocommerce.com/products/woocommerce-subscriptions/)
extension, a Company ID in the connection key, and the **Subscriptions**
setting switched on.

The schedule belongs to Polako Finance. The gateway declares
`gateway_scheduled_payments`, so WooCommerce Subscriptions does not run renewals
on its own clock — Polako Finance decides when the next charge is due, retries a
decline through its own dunning, and tells the store each time.

**Registering the card is the payment.** The processor's hosted page has no
zero-amount mode: the buyer passes 3-D Secure once and the first period is
captured there and then, as an ordinary sale with a receipt and a refund path.
So the parent order is paid by the registration, the cadence starts one interval
later, and later charges arrive as `charge_succeeded` and become renewal orders.
Nothing asks for a first charge — asking would take a second period.

What has no faithful representation on the platform, and is therefore refused at
checkout with a reason rather than accepted and then behaving unlike what the
buyer agreed to:

| Not supported | Why |
|---|---|
| Free trials | Registering a card takes no money and the platform has no trial concept |
| Sign-up fees | A fee at sign-up would need a second payment flow and a second 3DS |
| Several subscriptions in one basket | A platform subscription is one amount on one cadence |
| A subscription and an ordinary product together | Same reason |
| Any cycle other than daily, weekly, monthly, quarterly, yearly | The platform has five cadences |

Cancelling in WooCommerce — by the merchant or by the buyer in My Account —
stops the charges: the plugin calls the platform's signed cancellation. If that
call fails the subscription carries a warning note and an admin notice appears,
because the alternative is a buyer being charged for something they cancelled.

## What the buyer can pay with

The plugin opens a payment page; **which methods appear on it is decided in your
Polako Finance dashboard, not here.** Enable a method there and it shows up for
buyers coming from this store on their next payment — no plugin setting, no
update, nothing to deploy.

That includes **IPS QR**, Serbia's instant-payment scheme: the buyer scans the
code in their banking app and the money arrives immediately, with no card fee.
Merchants routinely assume this plugin is card-only because nothing here says
otherwise — it is not. Card (Visa, Mastercard, DinaCard) with 3-D Secure is
simply the method most merchants have switched on.

If a method you expect is missing from the payment page, it is switched off for
your company — ask Polako Finance to enable it rather than looking for a
setting in WooCommerce.

## Sending a payment link

For an order taken over the phone, by e-mail, or one the buyer abandoned, the
order screen carries a **Polako Finance** panel with a link you can send however
you like. *Order actions → Send the Polako Finance payment link* e-mails it, and
WooCommerce's own "customer invoice" e-mail carries it too.

The link is deliberately not a link to a payment page. A payment page expires
after the session timeout on your account — twenty minutes by default — so a
link pasted into an e-mail would be dead before it was read. This one points
back at the store and opens the payment page at the moment the buyer clicks it:
valid for as long as the order is unpaid, and the same claim as the checkout
behind it, so clicking twice does not open two chargeable sessions. Once the
order is paid, the link shows the buyer their order instead.

Its capability is the order key, exactly as for WooCommerce's own pay-for-order
links — anyone holding the link can pay that order, and nothing else.

## Payment marks

The acquirer requires its marks on the store. Put them where you want them:

```
[polako_payment_marks]
[polako_payment_marks theme="light"]
[polako_payment_marks audit="yes"]
```

The marks have to sit in **one row**, and the row is about **1192px** wide.
Place the shortcode in a container at least that wide — a footer column with a
narrower maximum width wraps the row onto a second line, which fails the
display requirement. That width belongs to your theme, not to this plugin.

## Currencies and languages

Sessions can be priced in **RSD, EUR, USD, RUB**. In any other store currency the
payment method is hidden from buyers rather than failing at the last step.

The payment page speaks **Serbian, English, Russian**. A store in any other
locale gets Serbian; filter `polako_fallback_language` to choose differently.

## Hooks

| Hook | Use |
|---|---|
| `polako_api_base` (filter) | Point the plugin at another API host |
| `polako_session_payload` (filter) | Adjust the session payload — must keep the lines adding up to the total |
| `polako_fallback_language` (filter) | Language for a store whose locale the payment page does not speak |
| `polako_tax_schema_for_rate` (filter) | Map a tax rate the platform has no schema for |
| `polako_payment_complete` (action) | After an order is marked paid |
| `polako_payment_failed` (action) | After a payment is recorded as failed |

## Development

```bash
npm ci && composer install
npm run build          # translations + webpack + release zip
npm run lint           # prettier + eslint
composer phpcs         # WordPress coding standards
composer test:unit     # the plugin's own logic, no WordPress needed
```

`composer test:unit` runs `php tests/unit/run.php`: no WordPress, no database, no
network. The expected signatures in it were produced by the platform's own code
rather than by this plugin, so a test cannot pass by agreeing with the bug it is
supposed to catch.

## Logging

**WooCommerce → Status → Logs**, source `polako`. Buyer names, e-mail addresses,
phone numbers and postal addresses are never written at any level, and neither
are API keys or signatures — everything goes through one redacting door
(`Polako_Logger`). Set the level to *Everything* while diagnosing, then back.

## External services

This plugin sends order information to the
[Polako Finance](https://polako-finance.com) API to process payments
([privacy policy](https://polako-finance.com/privacy)), and loads the payment
marks from `js.polako-finance.com` on pages that use the shortcode.

## Requirements

- WordPress 6.7+, WooCommerce 9.9+, PHP 7.4+
- HTTPS on the checkout
- Node 20+ and npm 10+ to build

## License

[GPLv3](https://www.gnu.org/licenses/gpl-3.0.html)
