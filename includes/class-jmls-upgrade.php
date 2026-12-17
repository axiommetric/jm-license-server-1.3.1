<?php
/**
 * Upgrade products: the buyer enters the key they already have, and when the
 * order is paid that key moves to the product's plan (for example Pro → Pro+).
 * No new key is made and the key keeps its number of sites. A refund puts the
 * key back on its old plan.
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_Upgrade {

	const FIELD = 'jmls_upgrade_key';
	const META  = '_jmls_upgrade_key';

	public static function init() {
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'field' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate' ), 10, 3 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'cart_data' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'show_in_cart' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_item' ), 10, 3 );
	}

	private static function is_upgrade( $product ) {
		return $product && 'yes' === $product->get_meta( '_jmls_enabled' ) && 'yes' === $product->get_meta( '_jmls_upgrade' );
	}

	/** The key box on the upgrade product's page. */
	public static function field() {
		global $product;
		if ( ! self::is_upgrade( $product ) ) {
			return;
		}
		echo '<p class="form-row jmls-upgrade-key" style="margin:0 0 12px;"><label for="jmls_upgrade_key" style="display:block;font-weight:600;margin:0 0 4px;">' . esc_html__( 'Your current license key', 'jm-license-server' ) . '</label>';
		echo '<input type="text" id="jmls_upgrade_key" name="' . esc_attr( self::FIELD ) . '" class="input-text" style="width:100%;max-width:420px;text-transform:uppercase;" placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" required>';
		echo '<span style="display:block;font-size:0.9em;opacity:0.8;margin-top:4px;">' . esc_html__( 'It\'s in your purchase email and under My Account → License keys. This key gets upgraded; you don\'t get a new one.', 'jm-license-server' ) . '</span></p>';
	}

	/** Find the key to upgrade, or a WP_Error that explains what's wrong. */
	public static function find( $key, $product ) {
		$l = JMLS_DB::by_key( $key );
		if ( ! $l ) {
			return new WP_Error( 'jmls', __( 'That license key wasn\'t found. Check it was copied exactly, including the dashes.', 'jm-license-server' ) );
		}
		if ( ! JMLS_DB::covers( $l, (string) $product->get_meta( '_jmls_slug' ) ) ) {
			return new WP_Error( 'jmls', __( 'That key is for a different plugin.', 'jm-license-server' ) );
		}
		if ( 'active' !== $l['status'] ) {
			return new WP_Error( 'jmls', __( 'That key is turned off, so it can\'t be upgraded. Contact us and we\'ll sort it out.', 'jm-license-server' ) );
		}
		if ( $l['plan'] === (string) $product->get_meta( '_jmls_plan' ) ) {
			return new WP_Error( 'jmls', __( 'That key is already on this plan.', 'jm-license-server' ) );
		}
		if ( 'yes' === $product->get_meta( '_jmls_upgrade_match' ) && (int) $l['max_sites'] !== JMLS_DB::product_sites( $product ) ) {
			$sites = JMLS_DB::unlimited( $l ) ? __( 'unlimited sites', 'jm-license-server' ) : sprintf( /* translators: %d: number of sites */ _n( '%d site', '%d sites', (int) $l['max_sites'], 'jm-license-server' ), (int) $l['max_sites'] );
			/* translators: %s: e.g. "3 sites" */
			return new WP_Error( 'jmls', sprintf( __( 'That key is for %s. Pick the upgrade for that size.', 'jm-license-server' ), $sites ) );
		}
		return $l;
	}

	public static function validate( $ok, $product_id, $qty ) {
		$product = wc_get_product( $product_id );
		if ( ! self::is_upgrade( $product ) ) {
			return $ok;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's add-to-cart form.
		$key = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		if ( '' === $key ) {
			wc_add_notice( __( 'Enter the license key you want to upgrade.', 'jm-license-server' ), 'error' );
			return false;
		}
		$l = self::find( $key, $product );
		if ( is_wp_error( $l ) ) {
			wc_add_notice( $l->get_error_message(), 'error' );
			return false;
		}
		if ( $qty > 1 ) {
			wc_add_notice( __( 'An upgrade is for one key at a time.', 'jm-license-server' ), 'error' );
			return false;
		}
		return $ok;
	}

	public static function cart_data( $data, $product_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's add-to-cart form.
		if ( isset( $_POST[ self::FIELD ] ) && self::is_upgrade( wc_get_product( $product_id ) ) ) {
			$data[ self::FIELD ] = strtoupper( sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		return $data;
	}

	public static function show_in_cart( $rows, $item ) {
		if ( ! empty( $item[ self::FIELD ] ) ) {
			$rows[] = array(
				'name'  => __( 'Upgrading key', 'jm-license-server' ),
				'value' => $item[ self::FIELD ],
			);
		}
		return $rows;
	}

	public static function order_item( $item, $cart_key, $values ) {
		if ( ! empty( $values[ self::FIELD ] ) ) {
			$item->add_meta_data( self::META, $values[ self::FIELD ], true );
		}
	}

	/** Paid: move the key to the new plan (once). */
	public static function apply( $order, $item, $product ) {
		if ( $item->get_meta( '_jmls_upgraded' ) ) {
			return;
		}
		$l = self::find( (string) $item->get_meta( self::META ), $product );
		if ( is_wp_error( $l ) ) {
			/* translators: %s: reason */
			$order->add_order_note( sprintf( __( 'License upgrade not applied: %s Fix the key under WooCommerce → License keys.', 'jm-license-server' ), $l->get_error_message() ) );
			return;
		}
		$new = (string) $product->get_meta( '_jmls_plan' );
		$item->update_meta_data( '_jmls_upgraded', $l['id'] );
		$item->update_meta_data( '_jmls_old_plan', $l['plan'] );
		$item->save();
		JMLS_DB::set_plan( $l['id'], $new );
		/* translators: 1: license key, 2: plan name */
		$order->add_order_note( sprintf( __( 'Your license key %1$s is now on the %2$s plan. Your site picks up the new features within a few minutes (or click "Check license" on the plugin\'s License page).', 'jm-license-server' ), $l['license_key'], JMLS_DB::plan_label( $new ) ), true );
	}

	/** Refunded or cancelled: put upgraded keys back on their old plan. */
	public static function undo( $order ) {
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			$id = (int) $item->get_meta( '_jmls_upgraded' );
			if ( $id ) {
				JMLS_DB::set_plan( $id, (string) $item->get_meta( '_jmls_old_plan' ) );
				$item->delete_meta_data( '_jmls_upgraded' );
				$item->save();
				$l = JMLS_DB::get( $id );
				/* translators: %s: license key */
				$order->add_order_note( sprintf( __( 'Upgrade undone: key %s is back on its old plan.', 'jm-license-server' ), $l ? $l['license_key'] : '#' . $id ) );
			}
		}
	}
}
