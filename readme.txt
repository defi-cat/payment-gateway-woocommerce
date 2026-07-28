=== PayGateway for WooCommerce ===
Contributors: paygateway
Tags: crypto, payments, usdt, bitcoin, woocommerce
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept USDT (Ethereum, Polygon, BNB Chain, TRON) and native Bitcoin at WooCommerce checkout, priced in your store's own currency.

== Description ==

PayGateway adds a crypto payment method to WooCommerce checkout. The customer is redirected to a hosted payment page carrying your branding, picks their network, and pays by QR or straight from their wallet. Your order completes automatically — but only once the payment is confirmed at chain finality, so a blockchain reorganisation can never un-pay an order you already shipped.

* **Priced in your currency.** Orders in USD, EUR, GBP, INR, AUD, CAD or JPY are quoted to USDT once at invoice creation — the customer's price cannot drift while they pay.
* **Five networks, one integration.** USDT on Ethereum, Polygon, BNB Chain and TRON, plus native Bitcoin (auto-quoted from the USDT amount).
* **Signed webhooks.** Every notification is HMAC-SHA256 signed and verified against the raw request body before your store acts on it.
* **Honest edge cases.** Underpaid orders go on hold with the exact shortfall in the order notes; expired windows leave the order retryable (or cancel it, your choice); test-mode payments are labelled loudly.
* **Non-custodial.** Funds go to addresses only you can sweep — the gateway never holds your money.

== Installation ==

1. Upload the plugin and activate it.
2. WooCommerce → Settings → Payments → PayGateway (Crypto).
3. Paste your API key and secret from the PayGateway dashboard (use a pk_test_ key first — simulated payments exercise the full flow with zero real crypto).
4. In the PayGateway dashboard, add a webhook endpoint pointing at the URL shown in the settings page, and paste its whsec_ secret back into the plugin.
5. Enable the gateway and place a test order.

== Frequently Asked Questions ==

= Which currencies can my store use? =

USD, EUR, GBP, INR, AUD, CAD or JPY. In any other store currency the payment method hides itself at checkout rather than failing.

= Are refunds supported? =

Not from inside WooCommerce. Crypto transfers cannot be pulled back, so refunds are a manual send from your own wallet — the plugin deliberately does not show a refund button that could not work.

= What happens if a customer underpays? =

The order is placed on hold with the received amount, the required amount and the shortfall in the order notes. Nothing is fulfilled automatically.

== Changelog ==

= 1.0.0 =
* Initial release: hosted checkout redirect, fiat pricing, signed webhook handling for paid/underpaid/confirming/expired, HPOS compatibility.
