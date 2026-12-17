<?php
/**
 * Plugin Name:       JM License Server
 * Description:       Creates license keys for WooCommerce software products, emails them to buyers, and delivers plugin updates to licensed sites.
 * Version:           1.3.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Joseph Mosley
 * License:           GPL-2.0-or-later
 * Text Domain:       jm-license-server
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'JMLS_VERSION', '1.3.1' );
define( 'JMLS_FILE', __FILE__ );
define( 'JMLS_DIR', plugin_dir_path( __FILE__ ) );

require_once JMLS_DIR . 'includes/class-jmls-db.php';
require_once JMLS_DIR . 'includes/class-jmls-product.php';
require_once JMLS_DIR . 'includes/class-jmls-orders.php';
require_once JMLS_DIR . 'includes/class-jmls-upgrade.php';
require_once JMLS_DIR . 'includes/class-jmls-api.php';
require_once JMLS_DIR . 'includes/class-jmls-account.php';
require_once JMLS_DIR . 'includes/class-jmls-admin.php';

register_activation_hook(
	__FILE__,
	function () {
		JMLS_DB::install();
		JMLS_Account::endpoint();
		flush_rewrite_rules();
	}
);
register_deactivation_hook( __FILE__, 'flush_rewrite_rules' );

add_action( 'plugins_loaded', array( 'JMLS_DB', 'maybe_install' ) );
add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		JMLS_Product::init();
		JMLS_Orders::init();
		JMLS_Upgrade::init();
		JMLS_Account::init();
		JMLS_Admin::init();
	}
);
add_action( 'rest_api_init', array( 'JMLS_API', 'routes' ) );

/**
 * A buyer's licenses, for other plugins on this site (the Support Desk uses it
 * to set ticket priority). Spots: 1 per site, 5 for an unlimited key.
 *
 * @param string $email Buyer's email address.
 * @return array{licenses: array, spots: int, unlimited: bool}
 */
function jmls_customer_summary( $email ) {
	$out = array(
		'licenses'  => array(),
		'spots'     => 0,
		'unlimited' => false,
	);
	foreach ( JMLS_DB::active_for_email( $email ) as $l ) {
		$p                 = function_exists( 'wc_get_product' ) ? wc_get_product( $l['product_id'] ) : null;
		$unl               = JMLS_DB::unlimited( $l );
		$out['licenses'][] = array(
			'key'       => $l['license_key'],
			'slug'      => $l['slug'],
			'product'   => $p ? $p->get_name() : $l['slug'],
			'sites'     => (int) $l['max_sites'],
			'unlimited' => $unl,
			'plan'      => (string) $l['plan'],
			'order_id'  => (int) $l['order_id'],
		);
		$out['spots']     += $unl ? 5 : max( 1, (int) $l['max_sites'] );
		$out['unlimited']  = $out['unlimited'] || $unl;
	}
	return apply_filters( 'jmls_customer_summary', $out, $email );
}
