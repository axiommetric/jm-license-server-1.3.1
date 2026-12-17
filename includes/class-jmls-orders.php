<?php
/**
 * Paid orders get license keys; refunded or cancelled orders lose them.
 * Keys are shown on the order page, in My Account and in the order emails.
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_Orders {

	public static function init() {
		// Priority 5: before WooCommerce sends the "order complete" email, so the key is in it.
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'create_keys' ), 5 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'create_keys' ), 5 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'create_keys' ), 5 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'revoke_keys' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'revoke_keys' ) );
		add_action( 'woocommerce_order_fully_refunded', array( __CLASS__, 'revoke_keys' ) );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email' ), 10, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_page' ) );
	}

	public static function create_keys( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->is_paid() ) {
			return;
		}
		$have = array();
		foreach ( JMLS_DB::for_order( $order->get_id() ) as $l ) {
			$have[ (int) $l['product_id'] ] = isset( $have[ (int) $l['product_id'] ] ) ? $have[ (int) $l['product_id'] ] + 1 : 1;
		}
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( ! $product || 'yes' !== $product->get_meta( '_jmls_enabled' ) ) {
				continue;
			}
			if ( 'yes' === $product->get_meta( '_jmls_upgrade' ) ) {
				JMLS_Upgrade::apply( $order, $item, $product );
				continue;
			}
			$need = (int) $item->get_quantity() - ( isset( $have[ $product->get_id() ] ) ? $have[ $product->get_id() ] : 0 );
			for ( $i = 0; $i < $need; $i++ ) {
				$id = JMLS_DB::create(
					array(
						'license_key' => JMLS_DB::new_key( $product->get_meta( '_jmls_prefix' ) ),
						'product_id'  => $product->get_id(),
						'slug'        => (string) $product->get_meta( '_jmls_slug' ),
						'order_id'    => $order->get_id(),
						'user_id'     => (int) $order->get_customer_id(),
						'email'       => (string) $order->get_billing_email(),
						'max_sites'   => JMLS_DB::product_sites( $product ),
						'plan'        => (string) $product->get_meta( '_jmls_plan' ),
					)
				);
				$l = JMLS_DB::get( $id );
				/* translators: 1: license key, 2: product name */
				$order->add_order_note( sprintf( __( 'License key %1$s created for %2$s.', 'jm-license-server' ), $l['license_key'], $product->get_name() ) );
			}
		}
	}

	public static function revoke_keys( $order_id ) {
		$order = wc_get_order( $order_id );
		JMLS_Upgrade::undo( $order );
		foreach ( JMLS_DB::for_order( $order_id ) as $l ) {
			if ( 'active' === $l['status'] ) {
				JMLS_DB::set_status( $l['id'], 'revoked' );
				JMLS_DB::deactivate( $l['id'] );
				if ( $order ) {
					/* translators: %s: license key */
					$order->add_order_note( sprintf( __( 'License key %s turned off (order refunded or cancelled).', 'jm-license-server' ), $l['license_key'] ) );
				}
			}
		}
	}

	/** The keys box, for emails and the order page. */
	public static function keys_html( $order_id, $plain = false ) {
		$keys = array_filter(
			JMLS_DB::for_order( $order_id ),
			function ( $l ) {
				return 'active' === $l['status'];
			}
		);
		if ( ! $keys ) {
			return '';
		}
		if ( $plain ) {
			$out = "\n" . strtoupper( __( 'Your license key', 'jm-license-server' ) ) . "\n";
			foreach ( $keys as $l ) {
				$p    = wc_get_product( $l['product_id'] );
				$out .= ( $p ? $p->get_name() . ': ' : '' ) . $l['license_key'] . ( $l['plan'] ? ' (' . JMLS_DB::plan_label( $l['plan'] ) . ')' : '' ) . "\n";
				$w    = JMLS_Product::works_in( $l );
				$out .= $w ? $w . "\n" : '';
			}
			return $out . __( 'Install the plugin, then enter this key on its License tab to get updates.', 'jm-license-server' ) . "\n\n";
		}
		$out = '<div style="margin:0 0 24px;padding:16px 18px;border:2px solid #03002e;border-radius:8px;"><h2 style="margin:0 0 10px;">' . esc_html( _n( 'Your license key', 'Your license keys', count( $keys ), 'jm-license-server' ) ) . '</h2>';
		foreach ( $keys as $l ) {
			$p    = wc_get_product( $l['product_id'] );
			$w    = JMLS_Product::works_in( $l );
			$out .= '<p style="margin:0 0 8px;">' . ( $p ? esc_html( $p->get_name() ) . '<br>' : '' ) . '<code style="font-size:18px;font-weight:bold;letter-spacing:1px;">' . esc_html( $l['license_key'] ) . '</code>' . ( $w ? '<br><span style="font-size:14px;">' . esc_html( $w ) . '</span>' : '' ) . '</p>';
		}
		$out .= '<p style="margin:8px 0 0;">' . esc_html__( 'Download the plugin below (or any time under My Account → Downloads), install it, then enter this key on its License tab to get updates.', 'jm-license-server' ) . '</p></div>';
		return $out;
	}

	public static function email( $order, $sent_to_admin, $plain ) {
		if ( $order instanceof WC_Order ) {
			echo $plain ? esc_html( self::keys_html( $order->get_id(), true ) ) : self::keys_html( $order->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		}
	}

	public static function order_page( $order ) {
		echo self::keys_html( $order->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}
}
