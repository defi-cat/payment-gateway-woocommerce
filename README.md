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
   activate **PayGateway for WooCommerce**.
2. WooCommerce → Settings → Payments → **PayGateway (Crypto)**.
3. Paste an API key + secret from the PayGateway dashboard. Start with a
   `pk_test_` key — simulated payments run the entire flow, webhook
   included, with zero real crypto.
4. In the PayGateway dashboard → Webhooks, add an endpoint pointing at
   the URL shown on the settings screen
   (`https://your-store.com/?wc-api=paygateway`) and paste its `whsec_`
   secret back into the plugin.
5. Enable the gateway and place a test order.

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

Point **API base URL** in the settings at your own deployment; the
checkout URL follows via the `paygateway_wc_checkout_base_url` filter.

## Development

`dev/harness.php` exercises the API client and webhook signature
verification outside WordPress against a local backend:

```bash
php dev/harness.php http://localhost:5000 pk_test_... sk_test_...
```

## License

GPL-2.0-or-later (WordPress plugin convention).
