<?php
/**
 * The WooCommerce payment gateway.
 *
 * Flow: checkout → create a PayGateway invoice priced in the store's own
 * fiat currency (quoted to USDT once, server-side, so the customer's
 * price can't drift) → redirect to the hosted checkout → webhook flips
 * the order to paid at chain finality. The redirect back to the store is
 * treated as UX only; the signed webhook is the sole source of truth.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_PayGateway_Gateway extends WC_Payment_Gateway {

	const WEBHOOK_SLUG = 'paygateway';

	/**
	 * Fiat currencies the platform can quote to USDT at invoice creation.
	 * A store in any other currency sees the gateway hidden at checkout
	 * rather than a broken payment attempt.
	 */
	const SUPPORTED_CURRENCIES = array( 'USD', 'EUR', 'GBP', 'INR', 'AUD', 'CAD', 'JPY' );

	/**
	 * Operator brand shown to the merchant. Read straight from the stored
	 * option rather than via get_option(), because init_settings() needs
	 * form_fields to exist and form_fields needs the brand — reading the
	 * raw row breaks that circle.
	 *
	 * Whitelabel note: this covers every string WooCommerce renders at
	 * runtime. The plugin's NAME in the Plugins list comes from the file
	 * header of payment-gateway-for-woocommerce.php, which WordPress
	 * parses statically — an operator shipping their own build edits that
	 * header once.
	 */
	protected $brand;

	protected function load_brand() {
		$stored = get_option( 'woocommerce_paygateway_settings', array() );
		$brand  = is_array( $stored ) && ! empty( $stored['brand_name'] )
			? trim( $stored['brand_name'] )
			: '';
		$this->brand = '' !== $brand ? $brand : 'PayGateway';
	}

	public function __construct() {
		$this->id                 = 'paygateway';
		$this->load_brand();
		/* translators: %s: the payment provider's brand name. */
		$this->method_title       = sprintf( __( '%s (Crypto)', 'paygateway-wc' ), $this->brand );
		$this->method_description = __(
			'Customers pay in USDT (Ethereum, Polygon, BNB Chain, TRON) or native Bitcoin on a hosted checkout page. Orders complete automatically when payment confirms on-chain.',
			'paygateway-wc'
		);
		$this->has_fields         = false;
		// Deliberately NOT declaring 'refunds': crypto payments have no
		// pull-back, and advertising a refund button that can't work is
		// worse than not having one.
		$this->supports = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			array( $this, 'process_admin_options' )
		);

		// https://<store>/?wc-api=paygateway — the URL to register in the
		// provider dashboard's Webhooks tab.
		add_action( 'woocommerce_api_' . self::WEBHOOK_SLUG, array( $this, 'handle_webhook' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'brand_name'        => array(
				'title'       => __( 'Provider name', 'paygateway-wc' ),
				'type'        => 'text',
				'description' => __(
					'Name of the payment provider, as it should appear in this admin and in order notes. Save and reload to apply.',
					'paygateway-wc'
				),
				'default'     => 'PayGateway',
				'desc_tip'    => true,
			),
			'enabled'           => array(
				'title'   => __( 'Enable/Disable', 'paygateway-wc' ),
				'type'    => 'checkbox',
				/* translators: %s: the payment provider's brand name. */
				'label'   => sprintf( __( 'Enable %s crypto payments', 'paygateway-wc' ), $this->brand ),
				'default' => 'no',
			),
			'title'             => array(
				'title'       => __( 'Title', 'paygateway-wc' ),
				'type'        => 'text',
				'description' => __( 'Shown to the customer at checkout.', 'paygateway-wc' ),
				'default'     => __( 'Pay with crypto', 'paygateway-wc' ),
				'desc_tip'    => true,
			),
			'description'       => array(
				'title'       => __( 'Description', 'paygateway-wc' ),
				'type'        => 'text',
				'description' => __( 'Shown under the title at checkout.', 'paygateway-wc' ),
				'default'     => __( 'USDT on Ethereum, Polygon, BNB Chain or TRON — or native Bitcoin. You choose the network on the next page.', 'paygateway-wc' ),
				'desc_tip'    => true,
			),
			'api_key'           => array(
				'title'       => __( 'API key', 'paygateway-wc' ),
				'type'        => 'text',
				'description' => __( 'pk_live_... (or pk_test_... to rehearse with simulated payments). Dashboard → API Keys.', 'paygateway-wc' ),
			),
			'api_secret'        => array(
				'title'       => __( 'API secret', 'paygateway-wc' ),
				'type'        => 'password',
				'description' => __( 'sk_live_... / sk_test_... — shown once when the key is created.', 'paygateway-wc' ),
			),
			'webhook_secret'    => array(
				'title'       => __( 'Webhook signing secret', 'paygateway-wc' ),
				'type'        => 'password',
				/* translators: %s: the store's webhook callback URL. */
				'description' => sprintf(
					__( 'whsec_... — create a webhook endpoint in the dashboard pointing at %s and paste its secret here. Without it, orders will not complete automatically.', 'paygateway-wc' ),
					'<code>' . esc_html( home_url( '/?wc-api=' . self::WEBHOOK_SLUG ) ) . '</code>'
				),
			),
			'expires_in_minutes' => array(
				'title'       => __( 'Payment window (minutes)', 'paygateway-wc' ),
				'type'        => 'number',
				'description' => __( 'How long the customer has to pay before the invoice expires. 1–1440.', 'paygateway-wc' ),
				'default'     => '30',
				'desc_tip'    => true,
			),
			'cancel_expired'    => array(
				'title'       => __( 'Expired invoices', 'paygateway-wc' ),
				'type'        => 'checkbox',
				'label'       => __( 'Cancel the order when its payment window expires unpaid', 'paygateway-wc' ),
				'description' => __( 'Off (recommended): the order stays pending so the customer can retry from their account. On: stock is released immediately on expiry.', 'paygateway-wc' ),
				'default'     => 'no',
			),
			'api_base_url'      => array(
				'title'       => __( 'API base URL', 'paygateway-wc' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %s: the payment provider's brand name. */
					__( 'The API endpoint given to you by %s. Required.', 'paygateway-wc' ),
					$this->brand
				),
				'placeholder' => 'https://api.your-provider.com',
				/* No default. It used to point at the plugin author's own
				   backend, so a merchant on someone else's whitelabel
				   deployment who never edited this field would silently
				   send their invoices to the wrong platform — where their
				   API key is not valid. Empty and required fails loudly
				   instead. */
				'default'     => '',
			),
		);
	}

	/**
	 * Hide the gateway rather than fail mid-checkout when it can't work:
	 * missing credentials, or a store currency the platform can't quote.
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( ! $this->get_option( 'api_key' ) || ! $this->get_option( 'api_secret' ) ) {
			return false;
		}
		return in_array( get_woocommerce_currency(), self::SUPPORTED_CURRENCIES, true );
	}

	private function client() {
		$base_url = trim( (string) $this->get_option( 'api_base_url' ) );
		if ( '' === $base_url ) {
			throw new PayGateway_Api_Exception(
				sprintf(
					/* translators: %s: the payment provider's brand name. */
					__( 'No API base URL configured. Set it in the %s gateway settings.', 'paygateway-wc' ),
					$this->brand
				),
				0
			);
		}

		return new PayGateway_Client(
			$this->get_option( 'api_key' ),
			$this->get_option( 'api_secret' ),
			$base_url,
			30,
			$this->brand
		);
	}

	/**
	 * Checkout submit → invoice → redirect to the hosted payment page.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		$expiry = (int) $this->get_option( 'expires_in_minutes', 30 );
		$expiry = max( 1, min( 1440, $expiry ) );

		try {
			$invoice = $this->client()->create_invoice(
				array(
					// Priced in the store's fiat; the platform quotes it to
					// USDT once at creation. No chain: the customer picks
					// their network on the hosted page.
					'fiat_amount'        => (float) $order->get_total(),
					'fiat_currency'      => get_woocommerce_currency(),
					'currency'           => 'USDT',
					'order_id'           => (string) $order->get_order_number(),
					'customer_email'     => $order->get_billing_email() ?: null,
					'success_url'        => $this->get_return_url( $order ),
					// The order-pay page, not the cart: the order already
					// exists, so "cancel" should offer a retry of THIS
					// order rather than making the customer rebuild it.
					'cancel_url'         => $order->get_checkout_payment_url(),
					'expires_in_minutes' => $expiry,
				)
			);
		} catch ( PayGateway_Api_Exception $e ) {
			wc_add_notice(
				__( 'Could not start the crypto payment: ', 'paygateway-wc' ) . esc_html( $e->getMessage() ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		// Webhooks look orders up by this — it survives order-number
		// plugins that make get_order_number() diverge from the id.
		$order->update_meta_data( '_paygateway_invoice_id', $invoice['invoice_id'] );
		$order->update_status(
			'pending',
			sprintf(
				/* translators: 1: brand name, 2: invoice id, 3: expiry minutes. */
				__( '%1$s invoice %2$s created — awaiting crypto payment (window: %3$d min).', 'paygateway-wc' ),
				$this->brand,
				$invoice['invoice_id'],
				$expiry
			)
		);
		$order->save();

		if ( isset( WC()->cart ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->checkout_url( $invoice['invoice_id'] ),
		);
	}

	/**
	 * Hosted checkout URL for an invoice. Derived from the API base so a
	 * whitelabel operator only has to change one setting; the default pair
	 * belongs to the primary deployment.
	 */
	private function checkout_url( $invoice_id ) {
		$api = $this->get_option( 'api_base_url', '' );
		$map = array(
			'https://payment-gateway-backend-teal.vercel.app' => 'https://payment-checkout-ui.vercel.app',
		);
		$base = isset( $map[ rtrim( $api, '/' ) ] )
			? $map[ rtrim( $api, '/' ) ]
			: apply_filters( 'paygateway_wc_checkout_base_url', 'https://payment-checkout-ui.vercel.app', $api );

		return rtrim( $base, '/' ) . '/checkout/' . rawurlencode( $invoice_id );
	}

	// ------------------------------------------------------------------
	// Webhooks
	// ------------------------------------------------------------------

	/**
	 * /?wc-api=paygateway — signed webhook receiver.
	 *
	 * Responds fast and does the minimum: WooCommerce order state changes
	 * only. Retries arrive with the same payload (backoff up to 12h), so
	 * every branch is idempotent — the invoice id is the dedupe key.
	 */
	public function handle_webhook() {
		$secret = $this->get_option( 'webhook_secret' );
		if ( ! $secret ) {
			status_header( 503 );
			echo wp_json_encode( array( 'error' => 'webhook secret not configured' ) );
			exit;
		}

		$raw       = file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_X_PAYGATEWAY_SIGNATURE'] )
			? wp_unslash( $_SERVER['HTTP_X_PAYGATEWAY_SIGNATURE'] )
			: '';

		if ( ! PayGateway_Client::verify_webhook_signature( $raw, $signature, $secret ) ) {
			// 401 (not 200) so a mis-pasted secret shows up as failed
			// deliveries in the dashboard's log instead of silent loss.
			status_header( 401 );
			echo wp_json_encode( array( 'error' => 'invalid signature' ) );
			exit;
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['event'] ) || empty( $event['invoice_id'] ) ) {
			status_header( 400 );
			echo wp_json_encode( array( 'error' => 'malformed payload' ) );
			exit;
		}

		$order = $this->find_order( $event );
		if ( ! $order ) {
			// Not this store's invoice (e.g. the merchant shares one
			// endpoint across integrations). 200 — a retry can't fix it.
			status_header( 200 );
			echo wp_json_encode( array( 'ignored' => 'no matching order' ) );
			exit;
		}

		switch ( $event['event'] ) {
			case 'invoice.paid':
				$this->on_paid( $order, $event );
				break;

			case 'invoice.underpaid':
				$this->on_underpaid( $order, $event );
				break;

			case 'invoice.confirming':
				if ( $order->needs_payment() ) {
					$order->add_order_note(
						sprintf(
						/* translators: %s: the payment provider's brand name. */
						__( '%s: full amount detected on-chain, waiting for confirmation depth.', 'paygateway-wc' ),
						$this->brand
					)
					);
				}
				break;

			case 'invoice.expired':
				$this->on_expired( $order, $event );
				break;

			// invoice.created is our own creation echo — nothing to do.
		}

		status_header( 200 );
		echo wp_json_encode( array( 'received' => true ) );
		exit;
	}

	/**
	 * Invoice id meta first (immune to order-number plugins), order number
	 * as fallback for payments initiated outside this plugin.
	 *
	 * @param array $event Webhook payload.
	 * @return WC_Order|null
	 */
	private function find_order( array $event ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => '_paygateway_invoice_id',
				'meta_value' => $event['invoice_id'],
			)
		);
		if ( $orders ) {
			return $orders[0];
		}

		if ( ! empty( $event['order_id'] ) ) {
			$order = wc_get_order( absint( $event['order_id'] ) );
			if ( $order ) {
				return $order;
			}
		}

		return null;
	}

	private function on_paid( WC_Order $order, array $event ) {
		// Replayed delivery, or the customer paid two attempts — the order
		// is already settled either way, and completing twice would stack
		// duplicate notes and emails.
		if ( ! $order->needs_payment() ) {
			return;
		}

		$is_test = ! empty( $event['is_test'] );

		$order->add_order_note(
			sprintf(
				/* translators: 1: optional TEST prefix, 2: brand name, 3: paid amount, 4: currency, 5: chain, 6: net amount. */
				__( '%1$s%2$s payment confirmed at chain finality: %3$s %4$s on %5$s (net after platform fee: %6$s).', 'paygateway-wc' ),
				$is_test ? __( '[TEST MODE — simulated payment] ', 'paygateway-wc' ) : '',
				$this->brand,
				isset( $event['paid_amount'] ) ? $event['paid_amount'] : '?',
				isset( $event['currency'] ) ? $event['currency'] : '',
				isset( $event['chain'] ) ? $event['chain'] : '?',
				isset( $event['net_amount'] ) ? $event['net_amount'] : '?'
			)
		);
		$order->payment_complete( $event['invoice_id'] );
	}

	private function on_underpaid( WC_Order $order, array $event ) {
		if ( ! $order->needs_payment() ) {
			return;
		}
		// On-hold, not failed: money HAS arrived, just not enough. A human
		// decides whether to chase the shortfall or refund manually.
		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: 1: brand name, 2: received, 3: required, 4: shortfall. */
				__( '%1$s: UNDERPAID — received %2$s of %3$s (short %4$s). Do not fulfil; contact the customer.', 'paygateway-wc' ),
				$this->brand,
				isset( $event['received_amount'] ) ? $event['received_amount'] : '?',
				isset( $event['required_amount'] ) ? $event['required_amount'] : '?',
				isset( $event['shortfall'] ) ? $event['shortfall'] : '?'
			)
		);
	}

	private function on_expired( WC_Order $order, array $event ) {
		if ( ! $order->needs_payment() ) {
			return;
		}

		// Only act if the expiry is for the order's CURRENT invoice — an
		// earlier abandoned attempt expiring must not cancel an order the
		// customer is actively paying through a newer invoice.
		$current = $order->get_meta( '_paygateway_invoice_id' );
		if ( $current && $current !== $event['invoice_id'] ) {
			return;
		}

		if ( 'yes' === $this->get_option( 'cancel_expired' ) ) {
			$order->update_status(
				'cancelled',
				sprintf(
					/* translators: %s: the payment provider's brand name. */
					__( '%s: payment window expired unpaid — order cancelled (per gateway settings).', 'paygateway-wc' ),
					$this->brand
				)
			);
		} else {
			$order->add_order_note(
				sprintf(
					/* translators: %s: the payment provider's brand name. */
					__( '%s: payment window expired unpaid. The customer can retry from the order-pay page.', 'paygateway-wc' ),
					$this->brand
				)
			);
		}
	}
}
