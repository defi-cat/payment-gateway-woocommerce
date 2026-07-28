<?php
/**
 * Gateway logic test with WordPress/WooCommerce stubbed out.
 *
 * Not a substitute for a real store install — it exists to prove the
 * order-lifecycle decisions (idempotency, the stale-invoice guard,
 * underpaid → on-hold, expiry policy) without needing MySQL and a full
 * WordPress. The stubs implement only what the gateway actually calls.
 *
 *   php dev/gateway-test.php
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

error_reporting( E_ALL );

// ---------------------------------------------------------------- stubs
define( 'ABSPATH', __DIR__ . '/' );

function __( $text, $domain = null ) { return $text; }
function esc_html( $t ) { return $t; }
function home_url( $p = '' ) { return 'https://store.example.com' . $p; }
function wp_json_encode( $d ) { return json_encode( $d ); }
function wp_unslash( $v ) { return $v; }
function absint( $v ) { return abs( (int) $v ); }
function get_woocommerce_currency() { return $GLOBALS['__currency']; }
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function apply_filters( $tag, $value ) { return $value; }
function wc_add_notice( ...$a ) { $GLOBALS['__notices'][] = $a[0]; }
function wc_get_order( $id ) { return $GLOBALS['__orders_by_id'][ $id ] ?? null; }
function wc_get_orders( $args ) {
	foreach ( $GLOBALS['__orders_by_id'] as $order ) {
		if ( $order->get_meta( $args['meta_key'] ) === $args['meta_value'] ) {
			return array( $order );
		}
	}
	return array();
}

class WC_Payment_Gateway {
	public $id, $title, $description, $method_title, $method_description, $has_fields, $supports;
	public $form_fields = array();
	public $settings = array();
	public function init_form_fields() {}
	public function init_settings() {}
	public function get_option( $key, $default = '' ) {
		return $this->settings[ $key ] ?? $default;
	}
	public function is_available() { return true; }
	public function get_return_url( $order ) { return 'https://store.example.com/thanks/' . $order->get_id(); }
	public function process_admin_options() {}
}

class WC_Order {
	private $id, $meta = array(), $status = 'pending', $notes = array(), $paid = false;
	public function __construct( $id ) {
		$this->id = $id;
		// Self-register so wc_get_order()/wc_get_orders() stubs find it.
		$GLOBALS['__orders_by_id'][ $id ] = $this;
	}
	public function get_id() { return $this->id; }
	public function get_order_number() { return (string) $this->id; }
	public function get_total() { return '24.99'; }
	public function get_billing_email() { return 'buyer@example.com'; }
	public function get_checkout_payment_url() { return 'https://store.example.com/pay/' . $this->id; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function get_meta( $k ) { return $this->meta[ $k ] ?? ''; }
	public function save() {}
	public function needs_payment() { return ! $this->paid && ! in_array( $this->status, array( 'cancelled' ), true ); }
	public function payment_complete( $txn = '' ) { $this->paid = true; $this->status = 'processing'; }
	public function update_status( $status, $note = '' ) { $this->status = $status; if ( $note ) { $this->notes[] = $note; } }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	// test inspection
	public function status() { return $this->status; }
	public function notes() { return $this->notes; }
	public function is_paid() { return $this->paid; }
}

require __DIR__ . '/../includes/class-paygateway-client.php';
require __DIR__ . '/../includes/class-wc-paygateway-gateway.php';

$pass = 0;
$fail = 0;
function check( $name, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $name\n"; }
	else { $fail++; echo "  FAIL  $name  $detail\n"; }
}

function make_gateway( array $settings = array() ) {
	$g = new WC_PayGateway_Gateway();
	$g->settings = array_merge(
		array(
			'enabled'    => 'yes',
			'api_key'    => 'pk_test_x',
			'api_secret' => 'sk_test_x',
		),
		$settings
	);
	return $g;
}

$GLOBALS['__orders_by_id'] = array();
$GLOBALS['__notices'] = array();

// ---- availability follows currency support ------------------------------
echo "[is_available]\n";
$g = make_gateway();
$GLOBALS['__currency'] = 'USD';
check( 'available in USD', $g->is_available() );
$GLOBALS['__currency'] = 'CHF';
check( 'hidden in unsupported currency', ! $g->is_available() );
$GLOBALS['__currency'] = 'INR';
check( 'available in INR', $g->is_available() );
$g2 = make_gateway( array( 'api_key' => '' ) );
check( 'hidden without credentials', ! $g2->is_available() );

// ---- checkout URL mapping ----------------------------------------------
echo "[checkout_url]\n";
$m = new ReflectionMethod( 'WC_PayGateway_Gateway', 'checkout_url' );
$m->setAccessible( true );
$g3 = make_gateway( array( 'api_base_url' => 'https://payment-gateway-backend-teal.vercel.app' ) );
check(
	'primary deployment maps to hosted checkout',
	'https://payment-checkout-ui.vercel.app/checkout/abc-123' === $m->invoke( $g3, 'abc-123' )
);

// ---- webhook: paid ------------------------------------------------------
echo "[invoice.paid]\n";
$order = new WC_Order( 501 );
$order->update_meta_data( '_paygateway_invoice_id', 'inv-1' );

$on_paid = new ReflectionMethod( 'WC_PayGateway_Gateway', 'on_paid' );
$on_paid->setAccessible( true );
$g = make_gateway();

$on_paid->invoke( $g, $order, array( 'invoice_id' => 'inv-1', 'paid_amount' => '25.01', 'currency' => 'USDT', 'chain' => 'POLYGON', 'net_amount' => '24.76' ) );
check( 'order completes on paid', $order->is_paid() );
check( 'note records amount/chain', strpos( implode( ' ', $order->notes() ), 'POLYGON' ) !== false );

$notes_before = count( $order->notes() );
$on_paid->invoke( $g, $order, array( 'invoice_id' => 'inv-1', 'paid_amount' => '25.01' ) );
check( 'replayed paid webhook is a no-op', count( $order->notes() ) === $notes_before );

$t = new WC_Order( 502 );
$on_paid->invoke( $g, $t, array( 'invoice_id' => 'inv-t', 'is_test' => true, 'paid_amount' => '5' ) );
check( 'test payments loudly labelled', strpos( implode( ' ', $t->notes() ), 'TEST MODE' ) !== false );

// ---- webhook: underpaid -------------------------------------------------
echo "[invoice.underpaid]\n";
$u = new WC_Order( 503 );
$on_under = new ReflectionMethod( 'WC_PayGateway_Gateway', 'on_underpaid' );
$on_under->setAccessible( true );
$on_under->invoke( $g, $u, array( 'invoice_id' => 'inv-u', 'received_amount' => 60, 'required_amount' => 100, 'shortfall' => 40 ) );
check( 'underpaid goes on hold', 'on-hold' === $u->status() );
check( 'shortfall in the note', strpos( implode( ' ', $u->notes() ), '40' ) !== false );
$on_under->invoke( $g, $u, array( 'invoice_id' => 'inv-u', 'received_amount' => 60 ) );
// on-hold orders still "need payment" in WooCommerce, so a replay
// re-noting is acceptable; what matters is it never completes the order.
check( 'underpaid never completes the order', ! $u->is_paid() );

// ---- webhook: expired ---------------------------------------------------
echo "[invoice.expired]\n";
$e1 = new WC_Order( 504 );
$e1->update_meta_data( '_paygateway_invoice_id', 'inv-new' );
$on_exp = new ReflectionMethod( 'WC_PayGateway_Gateway', 'on_expired' );
$on_exp->setAccessible( true );

$on_exp->invoke( $g, $e1, array( 'invoice_id' => 'inv-OLD' ) );
check( 'stale attempt expiry ignored', 'pending' === $e1->status() && ! $e1->notes() );

$on_exp->invoke( $g, $e1, array( 'invoice_id' => 'inv-new' ) );
check( 'default: expiry notes, keeps order retryable', 'pending' === $e1->status() && count( $e1->notes() ) === 1 );

$gc = make_gateway( array( 'cancel_expired' => 'yes' ) );
$e2 = new WC_Order( 505 );
$e2->update_meta_data( '_paygateway_invoice_id', 'inv-c' );
$on_exp->invoke( $gc, $e2, array( 'invoice_id' => 'inv-c' ) );
check( 'opt-in: expiry cancels the order', 'cancelled' === $e2->status() );

$paid_order = new WC_Order( 506 );
$paid_order->payment_complete();
$on_exp->invoke( $gc, $paid_order, array( 'invoice_id' => 'x' ) );
check( 'expiry never touches a paid order', 'processing' === $paid_order->status() );

// ---- order lookup -------------------------------------------------------
echo "[find_order]\n";
$find = new ReflectionMethod( 'WC_PayGateway_Gateway', 'find_order' );
$find->setAccessible( true );
$found = $find->invoke( $g, array( 'invoice_id' => 'inv-1', 'order_id' => '999999' ) );
check( 'meta lookup wins over order_id', $found && 501 === $found->get_id() );
$found2 = $find->invoke( $g, array( 'invoice_id' => 'inv-unknown', 'order_id' => '503' ) );
check( 'falls back to order number', $found2 && 503 === $found2->get_id() );
$found3 = $find->invoke( $g, array( 'invoice_id' => 'nope', 'order_id' => '424242' ) );
check( 'unknown invoice yields null', null === $found3 );

// ---- process_payment failure path --------------------------------------
// Unreachable API: the customer must get a checkout notice and a clean
// failure result — never a fatal or a half-created order state.
echo "[process_payment failure]\n";
$GLOBALS['__currency'] = 'USD';
$go = make_gateway(
	array(
		'api_base_url' => 'http://127.0.0.1:9', // nothing listens on port 9
	)
);
$po     = new WC_Order( 601 );
$result = $go->process_payment( 601 );
check( 'unreachable API returns failure', is_array( $result ) && 'failure' === $result['result'] );
check( 'customer sees a notice', ! empty( $GLOBALS['__notices'] ) );
check( 'order not marked pending-with-invoice', '' === $po->get_meta( '_paygateway_invoice_id' ) );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
