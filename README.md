# PayGateway for WooCommerce

Accept crypto at WooCommerce checkout: USDT on **Ethereum, Polygon, BNB
Chain and TRON**, plus **native Bitcoin** — priced in your store's own
currency, settled to wallets only you control.

The customer is redirected to PayGateway's hosted payment page (carrying
your branding), picks a network, and pays by QR or wallet. The order
completes automatically via a signed webhook once the payment confirms at
chain finality.

## How it works

```
Checkout submit
   └─ plugin creates an invoice priced in your store currency
      (quoted to USDT once — the price can't drift mid-payment)
        └─ customer redirected to the hosted checkout
             └─ pays on the network of their choice
                  └─ signed webhook → order marked paid at chain finality
```

The redirect back to your thank-you page is treated as UX only. The
**webhook is the sole source of truth** — it is HMAC-SHA256 signed and
verified against the raw request body before the store acts on anything.

## Setup

1. Copy this folder to `wp-content/plugins/` (or upload the zip) and
   activate the plugin.
2. WooCommerce → Settings → Payments → the crypto gateway entry.
3. Set **API base URL** to the endpoint your provider gave you. There is
   deliberately no default — an empty value fails loudly rather than
   quietly sending your invoices to somebody else's platform.
4. Paste an API key + secret from your provider's dashboard. Start with a
   `pk_test_` key — simulated payments run the entire flow, webhook
   included, with zero real crypto.
5. In your provider's dashboard → Webhooks, add an endpoint pointing at
   the URL shown on the settings screen
   (`https://your-store.com/?wc-api=paygateway`) and paste its `whsec_`
   secret back into the plugin.
6. Enable the gateway and place a test order.

## Order lifecycle mapping

| Webhook event | WooCommerce effect |
|---|---|
| `invoice.paid` | `payment_complete()` — with a loud `[TEST MODE]` prefix on simulated payments |
| `invoice.underpaid` | Order **on hold** + note with received / required / shortfall |
| `invoice.confirming` | Order note ("detected, awaiting confirmation depth") |
| `invoice.expired` | Note and the order stays retryable — or cancelled, if you enable that setting |

Deliveries are retried by the platform on a backoff schedule, so every
handler is idempotent; a replayed `invoice.paid` on a settled order does
nothing.

## Notes for whitelabel operators

**API base URL** — required, no default. Point it at your own deployment.
The checkout URL follows via the `paygateway_wc_checkout_base_url` filter.

**Provider name** — sets the brand a merchant sees. It replaces the name
in the payment-method title, the enable/disable label, every order note
("<name>: UNDERPAID — received …"), and API error messages. Save and
reload the settings screen for the method title to update, since
WooCommerce reads it while constructing the gateway.

One string is NOT runtime-configurable: the plugin's own name in the
WordPress Plugins list comes from the file header of
`payment-gateway-for-woocommerce.php`, which WordPress parses statically.
An operator shipping their own build edits that header once.

The `X-PayGateway-Signature` webhook header is a wire-protocol constant
and stays as-is — renaming it would break every existing integration.

## Development

`dev/harness.php` exercises the API client and webhook signature
verification outside WordPress against a local backend:

```bash
php dev/harness.php http://localhost:5000 pk_test_... sk_test_...
```

## License

GPL-2.0-or-later (WordPress plugin convention).
