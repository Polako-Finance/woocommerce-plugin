=== Polako Gateway for WooCommerce ===
Contributors: polakofinance, ginmitch
Tags: credit card, polako finance, subscriptions, serbia, payment gateway
Requires at least: 6.7
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Card payments and subscriptions in Serbia. One paste to set up: the connection key does the rest.

== Description ==

Take card payments through Polako Finance, with no setup worth the name. Paste
the connection key from your dashboard, press Connect, and the plugin checks the
key, registers your store with Polako Finance and switches the payment method
on.

= What you get =

* **Card payments** on the classic and the block checkout.
* **Refunds** from the WooCommerce order screen, whole or partial.
* **Subscriptions** through WooCommerce Subscriptions, charged on Polako
  Finance's schedule with its own retries on a decline.
* **A background check** that catches a payment whose notification never
  arrived, so a paid order cannot sit unpaid.
* **Store checks** on the settings screen: currency, HTTPS, the notification
  address, the background job — each with what to do about it.
* **Fiscal receipts** issued by Polako Finance, with your VAT position and the
  store's tax rates carried through per line.
* **The acquirer's payment marks** as a shortcode, placed where you want them.

= Get started =

This extension requires a Polako Finance merchant account.
[Contact us to sign up](https://polako-finance.com).

1. Activate the plugin.
2. WooCommerce → Settings → Payments → Polako Finance.
3. Paste the connection key and press Connect.

= How does it work? =

At checkout the buyer is taken to a secure Polako Finance page to enter their
card details, and returned to your store afterwards. Polako Finance tells the
store the outcome, the order is marked paid, and the fiscal receipt is issued.

= External services =

This plugin sends order information to the
[Polako Finance](https://polako-finance.com) API to process payments
([privacy policy](https://polako-finance.com/privacy)). On pages where the
payment-marks shortcode is used it also loads a script from
`js.polako-finance.com` to draw the marks.

== Frequently Asked Questions ==

= How long does setup take? =

One paste. Everything the plugin needs is in the connection key, and everything
Polako Finance needs about your store is sent automatically when you press
Connect.

= Does this extension support subscriptions? =

Yes, with the WooCommerce Subscriptions extension. Polako Finance holds the card
and owns the schedule: it decides when the next charge is due and retries a
decline on its own. Free trials, sign-up fees and cycles other than daily,
weekly, monthly, quarterly and yearly are not supported — the payment method is
withdrawn at checkout for a basket it cannot charge faithfully, rather than
accepting it and behaving differently from what the buyer agreed to.

= Will my buyer be charged after cancelling? =

No. Cancelling in WooCommerce — by you or by the buyer in My Account — stops the
charges at Polako Finance too. If that ever fails, the subscription gets a
warning note and you get an admin notice, so it can be dealt with rather than
discovered on a chargeback.

= Which currencies can I charge in? =

RSD, EUR, USD and RUB. In any other store currency the method is hidden from
buyers rather than failing at the last step.

= Which languages does the payment page speak? =

Serbian, English and Russian. A store in any other language gets Serbian.

= My payment marks wrap onto two lines. =

The marks have to sit in one row, and the row is about 1192px wide. Put the
shortcode in a container at least that wide, or lift the maximum width on the
block holding it. That width is a property of your theme.

= Do I need an SSL certificate? =

Yes. A
[Secure Sockets Layer (SSL) certificate](https://woocommerce.com/document/ssl-and-https)
is required, and the settings screen will tell you if the checkout is not on
HTTPS.

= Can I accept international payments? =

Yes. Visa, Mastercard and DinaCard, from anywhere in the world.

= Do I need to be a Serbian resident to open a merchant account? =

No, but you will need a Serbian business bank account for your funds to be paid
into.

= Where can I see what the plugin is doing? =

WooCommerce → Status → Logs, source "polako". Buyer names, e-mails, phones and
addresses are never written to the log, and neither are keys or signatures.

= Where can I get support? =

Get in touch via the [website](https://polako-finance.com).

== Upgrade Notice ==

= 1.0.0 =
A rewrite. Nothing to do on upgrade: the old test-mode setting becomes the
environment setting and the old notification address keeps working. Four classes
of order that used to fail at checkout now go through — see the changelog.

== Changelog ==

= 1.0.0 - 2026-12-02 =
 * Setup is one paste: a connection key that carries the credentials, is verified against the API without creating a test order, and registers the store's own addresses
 * Subscriptions, through WooCommerce Subscriptions, charged on Polako Finance's schedule
 * Refunds from the order screen, whole or partial; a refund made in the dashboard is mirrored into the store
 * Background check for a payment notification that never arrived
 * Buyer return resolved from the session id, with the outcome taken from a signed status call and never from the redirect
 * Fixed: order fees were missing from the payload, so any store with a surcharge could not open a session at all
 * Fixed: rounding and negative fees could leave the lines not adding up to the total, which the platform refuses
 * Fixed: a billing country outside the platform's list, and a store locale outside its three languages, both failed the checkout — now handled
 * Fixed: the order total was signed unformatted, so a store set to zero decimals was rejected
 * Fixed: a double click opened a second live payment session for the same order
 * Fixed: the payment session id was discarded, which made refunds and any after-the-fact check impossible
 * Fixed: the JavaScript SDK was loaded on every page with a mistyped attribute and no element to fill; the payment marks are now a shortcode
 * Fixed: the log contained the whole order, including the buyer's name, e-mail, phone and address
 * Fixed: the block checkout crashed on a store where the gateway had been filtered out of the list
 * Store checks extended: credentials, HTTPS, the notification address and the background job, each with what to do about it

= 0.1.4 - 2026-01-07 =
 * Added the JS SDK
 * Added store checks

= 0.1.3 - 2025-12-24 =
 * Fixed Order ID type

= 0.1.2 - 2025-12-17 =
 * Added taxes and discounts support

= 0.1.1 - 2025-12-15 =
 * Added language support

= 0.1.0 - 2025-11-01 =
 * Beta Release

[See changelog for all versions](https://raw.githubusercontent.com/polako-finance/polako-gateway-for-woocommerce/trunk/changelog.txt).
