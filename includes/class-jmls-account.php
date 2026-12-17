<?php
/**
 * My Account → License keys: buyers see their keys and the sites using them,
 * and can free up a site themselves when they move.
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_Account {

	const EP = 'license-keys';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu' ) );
		add_action( 'woocommerce_account_' . self::EP . '_endpoint', array( __CLASS__, 'page' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ) );
	}

	public static function endpoint() {
		add_rewrite_endpoint( self::EP, EP_ROOT | EP_PAGES );
	}

	public static function query_var( $vars ) {
		$vars[ self::EP ] = self::EP;
		return $vars;
	}

	public static function menu( $items ) {
		$out = array();
		foreach ( $items as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'downloads' === $k ) {
				$out[ self::EP ] = __( 'License keys', 'jm-license-server' );
			}
		}
		if ( ! isset( $out[ self::EP ] ) ) {
			$out[ self::EP ] = __( 'License keys', 'jm-license-server' );
		}
		return $out;
	}

	private static function mine() {
		$u = wp_get_current_user();
		return JMLS_DB::for_customer( $u->ID, $u->user_email );
	}

	public static function handle() {
		if ( empty( $_POST['jmls_free_site'] ) || ! is_user_logged_in() ) {
			return;
		}
		check_admin_referer( 'jmls_free_site' );
		$lid  = absint( $_POST['license'] ?? 0 );
		$site = JMLS_DB::site( sanitize_text_field( wp_unslash( $_POST['jmls_free_site'] ) ) );
		foreach ( self::mine() as $l ) {
			if ( (int) $l['id'] === $lid ) {
				JMLS_DB::deactivate( $lid, $site );
				/* translators: %s: site address */
				wc_add_notice( sprintf( __( 'Removed %s. You can now activate your license on another site.', 'jm-license-server' ), $site ) );
			}
		}
		wp_safe_redirect( wc_get_account_endpoint_url( self::EP ) );
		exit;
	}

	public static function page() {
		$keys = self::mine();
		if ( ! $keys ) {
			echo '<p>' . esc_html__( 'You don\'t have any license keys yet.', 'jm-license-server' ) . '</p>';
			return;
		}
		$labels = array(
			'active'  => __( 'Active', 'jm-license-server' ),
			'revoked' => __( 'Turned off', 'jm-license-server' ),
		);
		foreach ( $keys as $l ) {
			$p    = wc_get_product( $l['product_id'] );
			$acts = JMLS_DB::activations( $l['id'] );
			echo '<div style="border:1px solid #e3e8f2;border-radius:10px;padding:16px 18px;margin:0 0 18px;">';
			echo '<p style="margin:0 0 6px;"><strong>' . esc_html( $p ? $p->get_name() : $l['slug'] ) . '</strong> · ' . esc_html( $labels[ $l['status'] ] ?? $l['status'] ) . '</p>';
			echo '<p style="margin:0 0 10px;"><code style="font-size:17px;letter-spacing:1px;">' . esc_html( $l['license_key'] ) . '</code></p>';
			$w = JMLS_Product::works_in( $l );
			if ( $w ) {
				echo '<p style="margin:0 0 6px;">' . esc_html( $w ) . '</p>';
			}
			/* translators: %s: e.g. "1 of 3" or "2 (unlimited)" */
			echo '<p style="margin:0 0 6px;">' . esc_html( sprintf( __( 'Sites in use: %s', 'jm-license-server' ), JMLS_DB::usage( $l, count( $acts ) ) ) ) . '</p>';
			foreach ( $acts as $a ) {
				echo '<form method="post" style="margin:0 0 6px;">';
				wp_nonce_field( 'jmls_free_site' );
				echo '<input type="hidden" name="license" value="' . (int) $l['id'] . '"><input type="hidden" name="jmls_free_site" value="' . esc_attr( $a['site'] ) . '">';
				echo esc_html( $a['site'] ) . ' <button type="submit" class="button" style="margin-left:8px;padding:4px 10px;font-size:13px;" onclick="return confirm(\'' . esc_js( __( 'Remove this site? Updates will stop there until the license is activated again.', 'jm-license-server' ) ) . '\')">' . esc_html__( 'Remove site', 'jm-license-server' ) . '</button>';
				echo '</form>';
			}
			echo '</div>';
		}
	}
}
