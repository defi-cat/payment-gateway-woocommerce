<?php
/**
 * Plugin Name:       PayGateway for WooCommerce
 * Plugin URI:        https://github.com/defi-cat/payment-gateway-woocommerce
 * Description:       Accept crypto payments (USDT on Ethereum, Polygon, BNB Chain and TRON, plus native Bitcoin) at WooCommerce checkout via PayGateway's hosted payment page.
 * Version:           1.0.0
 * Author:            PayGateway
 * Author URI:        https://github.com/defi-cat
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paygateway-wc
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   9.9
 */

// Direct hits on the file get nothing — this only means something inside WP.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PAYGATEWAY_WC_VERSION', '1.0.0' );
define( 'PAYGATEWAY_WC_PLUGIN_FILE', __FILE__ );

/**
 * WooCommerce stores orders in custom tables now (HPOS). Declaring
 * compatibility up front stops WooCommerce warning merchants that this
 * plugin might break their store — everything order-related below goes
 * through the CRUD API (`$order->update_meta_data()`, `wc_get_orders()`),
 * never direct postmeta access, so the declaration is honest.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

/**
 * Load after WooCommerce so WC_Payment_Gateway exists to be extended.
 * A store without WooCommerce active simply gets an inert plugin rather
 * than a fatal on activation.
 */
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		require_once __DIR__ . '/includes/class-paygateway-client.php';
		require_once __DIR__ . '/includes/class-wc-paygateway-gateway.php';

		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'WC_PayGateway_Gateway';
				return $gateways;
			}
		);
	}
);
