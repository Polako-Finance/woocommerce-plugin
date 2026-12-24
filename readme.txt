=== Polako Gateway for WooCommerce ===
Contributors: polakofinance, ginmitch
Tags: credit card, polako finance, subscriptions, serbia, payment gateway
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.1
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
* **A payment link** for an order taken by phone or e-mail, or one the buyer
  abandoned — send it however you like; it does not expire.
* **The acquirer's payment marks** as a shortcode, placed where you want them.
* **Serbian, Russian and English**, following your store's own language
  setting. There is nothing to choose and no language pack to download.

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

= Can my buyers pay by IPS QR, not just by card? =

Yes, if IPS QR is switched on for your company in the Polako Finance dashboard.
Which methods appear on the payment page is decided there, not in this plugin:
enable one and it shows up for your buyers on their next payment, with no plugin
setting and no update. Card with 3-D Secure is simply what most merchants have
switched on, which is why the plugin is often assumed to be card-only.

= Can I send a customer a link to pay? =

Yes. The order screen has a Polako Finance panel with a link you can send by
e-mail, chat or SMS, and *Order actions → Send the Polako Finance payment link*
e-mails it for you. WooCommerce's own customer-invoice e-mail carries it too.

It stays valid for as long as the order is unpaid — the payment page is created
when the buyer opens the link, not when you send it, so it cannot go stale in
an inbox. Once the order is paid, the link simply shows the buyer their order.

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

= 1.2.0 =
The settings screen, the store checks and everything a buyer reads now follow
your store's language: Serbian, Russian or English. Nothing to configure. Until
now the plugin could not load a translation at all, so a store set to Serbian
still read English.

= 1.1.0 =
Adds a payment link you can send for an unpaid order. Nothing to configure.

= 1.0.0 =
A rewrite. Nothing to do on upgrade: the old test-mode setting becomes the
environment setting and the old notification address keeps working. Four classes
of order that used to fail at checkout now go through — see the changelog.

== Changelog ==

= 1.2.1 - 2026-12-24 =
 * Fixed: a staging connection key could never connect. The plugin sent staging requests to stage.infra.polako-finance.com, which no longer answers, so Connect said Polako Finance was unavailable. It now uses stg-api.infra.polako-finance.com. Production keys were not affected
 * Fixed: a partial refund by amount could be refused for a basket it fitted. Whole units were taken first, and the fraction left was then added to the first line even when those units had used it up, so 1 290.00 back from 5 × 249.99 and 2 × 1 290.00 asked 1 290.00 of the 1 249.95 line and the platform answered 400. An amount equal to some units of one product now refunds those units, and a fraction goes only where a line has room for it

= 1.2.0 - 2026-12-02 =
 * The plugin speaks Serbian and Russian: every one of its 231 strings, in the settings screen, the store checks, the order screen and what the buyer reads. It follows the store's own language setting — nothing to choose
 * Fixed: the plugin never loaded a translation at all. It declared a Text Domain and a Domain Path in its header but called neither load_plugin_textdomain() nor passed a path to wp_set_script_translations(), so WordPress looked only where it keeps translations for plugins from wordpress.org — and this one is installed from a zip. Any translation, ours or a merchant's own, was ignored
 * Fixed: on a Polako Finance system without the self-registration endpoint, Connect told the merchant "could not find this payment" — a 404 about a route read as a 404 about a payment. It now says the addresses have to be sent by hand, and that the key is fine
 * The release zip no longer carries the build rig: package-lock.json alone was 806 KB of the download, and src/, composer.lock and webpack.config.js are not read at runtime either

= 1.1.0 - 2026-12-02 =
 * A payment link for an unpaid order: a panel on the order screen, an order action that e-mails it, and the link inside WooCommerce's own customer-invoice e-mail
 * The link does not expire — the payment page is created when the buyer opens it, not when you send it
 * Documented that the methods on the payment page, IPS QR among them, are chosen in the dashboard and need no plugin setting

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
