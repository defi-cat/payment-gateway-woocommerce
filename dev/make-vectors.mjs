/**
 * Generates webhook signature test vectors using the BACKEND'S OWN signer,
 * so the PHP verifier is proven against the real producer rather than a
 * reimplementation of it.
 *
 *   node dev/make-vectors.mjs "E:/path/to/payment-gateway-backend"
 */
import { writeFileSync } from "fs";
import { pathToFileURL } from "url";

const backend = process.argv[2];
if (!backend) {
  console.error("usage: node dev/make-vectors.mjs <backend-repo-path>");
  process.exit(1);
}

const { signWebhookPayload } = await import(
  pathToFileURL(`${backend}/src/utils/webhookSignature.js`).href
);

const cases = [
  {
    secret: "whsec_a1b2c3d4e5f60718293a4b5c6d7e8f90",
    payload: {
      event: "invoice.paid",
      invoice_id: "824d2101-28a8-43fa-8383-cf45adca5c9c",
      amount: "18.50000000",
      paid_amount: "18.50000000",
      fee_amount: 0.185,
      net_amount: 18.315,
      currency: "USDT",
      chain: "POLYGON",
      paid_at: "2026-07-26T12:00:00.000Z",
      order_id: "wc-1042",
      customer_email: null,
    },
  },
  {
    secret: "whsec_ffffffffffffffffffffffffffffffff",
    payload: {
      event: "invoice.underpaid",
      invoice_id: "00000000-1111-2222-3333-444444444444",
      amount: "100.00000000",
      received_amount: 60,
      required_amount: 100,
      shortfall: 40,
      currency: "USDT",
      chain: "TRON",
      order_id: null,
      customer_email: "payer@example.com",
      is_test: false,
    },
  },
  // Unicode + exotic spacing: the exact bytes matter, which is the whole
  // reason verification must use the raw body.
  {
    secret: "whsec_0123456789abcdef0123456789abcdef",
    payload: {
      event: "invoice.expired",
      invoice_id: "aaaabbbb-cccc-dddd-eeee-ffff00001111",
      order_id: "café-«42»-☕",
      expired_at: "2026-07-26T13:37:00.000Z",
    },
  },
];

const vectors = cases.map(({ secret, payload }) => {
  // The backend signs JSON.stringify(payload) and axios sends exactly
  // those bytes — reproduce that byte-for-byte.
  const body = JSON.stringify(payload);
  return { secret, body, signature: signWebhookPayload(payload, secret) };
});

writeFileSync(
  new URL("./signature-vectors.json", import.meta.url),
  JSON.stringify(vectors, null, 2)
);
console.log(`wrote ${vectors.length} vectors`);
