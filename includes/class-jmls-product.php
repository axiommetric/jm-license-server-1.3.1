<?php
/**
 * "License & updates" settings on each WooCommerce product.
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_Product {

	public static function fields() {
		return array(
			'_jmls_enabled'     => '',
			'_jmls_slug'        => '',
			'_jmls_prefix'      => '',
			'_jmls_sites'       => 1,
			'_jmls_plan'        => '',
			'_jmls_upgrade'     => '',
			'_jmls_upgrade_match' => '',
			'_jmls_bundle'      => '',
			'_jmls_version'     => '',
			'_jmls_requires'    => '',
			'_jmls_tested'      => '',
			'_jmls_requires_php' => '',
			'_jmls_changelog'   => '',
		);
	}

	public static function init() {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
	}

	public static function tab( $tabs ) {
		$tabs['jmls'] = array(
			'label'    => __( 'License & updates', 'jm-license-server' ),
			'target'   => 'jmls_product_data',
			'class'    => array( 'show_if_simple', 'show_if_downloadable' ),
			'priority' => 75,
		);
		return $tabs;
	}

	public static function panel() {
		global $post;
		$p = wc_get_product( $post->ID );
		echo '<div id="jmls_product_data" class="panel woocommerce_options_panel hidden">';
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => '_jmls_enabled',
				'label'       => __( 'Create license keys', 'jm-license-server' ),
				'description' => __( 'Give buyers a license key and send this plugin\'s updates to licensed sites.', 'jm-license-server' ),
				'value'       => $p ? $p->get_meta( '_jmls_enabled' ) : '',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_jmls_slug',
				'label'       => __( 'Plugin folder name', 'jm-license-server' ),
				'placeholder' => 'axiomsoftware-autopost-and-share-scheduler-pro',
				'desc_tip'    => true,
				'description' => __( 'The plugin\'s folder name (its "slug"). The plugin sends this when it checks its license and looks for updates.', 'jm-license-server' ),
				'value'       => $p ? $p->get_meta( '_jmls_slug' ) : '',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_jmls_prefix',
				'label'       => __( 'Key starts with', 'jm-license-server' ),
				'placeholder' => 'APSS',
				'desc_tip'    => true,
				'description' => __( 'Optional letters at the start of each key, so you can tell products apart.', 'jm-license-server' ),
				'value'       => $p ? $p->get_meta( '_jmls_prefix' ) : '',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_jmls_sites',
				'label'             => __( 'Sites per license', 'jm-license-server' ),
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 1, 'step' => 1 ),
				'value'             => $p ? max( 1, (int) $p->get_meta( '_jmls_sites' ) ) : 1,
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_jmls_unlimited',
				'label'       => __( 'Unlimited sites', 'jm-license-server' ),
				'description' => __( 'Keys from this product work on any number of sites (Sites per license is ignored).', 'jm-license-server' ),
				'value'       => $p && 'yes' === $p->get_meta( '_jmls_unlimited' ) ? 'yes' : '',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_jmls_plan',
				'label'       => __( 'Plan', 'jm-license-server' ),
				'placeholder' => __( 'Leave empty for one plan', 'jm-license-server' ),
				'desc_tip'    => true,
				'description' => __( 'Only for plugins sold in more than one plan, e.g. "Pro" or "Pro+". Every key from this product gets this plan, and the plugin turns its features on or off from it.', 'jm-license-server' ),
				'value'       => $p ? JMLS_DB::plan_label( $p->get_meta( '_jmls_plan' ) ) : '',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_jmls_upgrade',
				'label'       => __( 'Upgrade product', 'jm-license-server' ),
				'description' => __( 'Buying this doesn\'t make a new key. It moves the buyer\'s existing key for this plugin to the Plan above and keeps its number of sites. The buyer enters their key on the product page.', 'jm-license-server' ),
				'value'       => $p && 'yes' === $p->get_meta( '_jmls_upgrade' ) ? 'yes' : '',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_jmls_upgrade_match',
				'label'       => __( 'Only for keys this size', 'jm-license-server' ),
				'description' => __( 'For upgrades priced by license size: only keys with the same number of sites as this product (Sites per license / Unlimited above) can use it.', 'jm-license-server' ),
				'value'       => $p && 'yes' === $p->get_meta( '_jmls_upgrade_match' ) ? 'yes' : '',
			)
		);
		woocommerce_wp_textarea_input(
			array(
				'id'          => '_jmls_bundle',
				'label'       => __( 'Bundle: also unlocks', 'jm-license-server' ),
				'placeholder' => 'axiomcommerce-bulk-sale-toolkit-pro',
				'rows'        => 3,
				'desc_tip'    => true,
				'description' => __( 'For a bundle: the folder names of the other plugins one key from this product also works in, one per line. Leave empty for a single plugin. A bundle product never sends updates itself: each plugin gets its updates from its own product, so keep those up to date.', 'jm-license-server' ),
				'value'       => $p ? implode( "\n", self::bundle( $p ) ) : '',
			)
		);
		echo '</div><div class="options_group">';
		echo '<p style="margin:12px;"><strong>' . esc_html__( 'Latest version', 'jm-license-server' ) . '</strong><br>' . esc_html__( 'When you release an update: replace the file under General → Downloadable files with the new zip, then change the version number here. Licensed sites see the update within 12 hours.', 'jm-license-server' ) . '</p>';
		foreach ( array(
			'_jmls_version'      => array( __( 'Version', 'jm-license-server' ), '1.0.0' ),
			'_jmls_requires'     => array( __( 'Requires WordPress', 'jm-license-server' ), '6.3' ),
			'_jmls_tested'       => array( __( 'Tested up to', 'jm-license-server' ), '7.1' ),
			'_jmls_requires_php' => array( __( 'Requires PHP', 'jm-license-server' ), '7.4' ),
		) as $id => $f ) {
			woocommerce_wp_text_input(
				array(
					'id'          => $id,
					'label'       => $f[0],
					'placeholder' => $f[1],
					'value'       => $p ? $p->get_meta( $id ) : '',
				)
			);
		}
		woocommerce_wp_textarea_input(
			array(
				'id'          => '_jmls_changelog',
				'label'       => __( 'What\'s new', 'jm-license-server' ),
				'placeholder' => __( "One change per line, newest first, e.g.\n1.1.0 – Added the calendar", 'jm-license-server' ),
				'rows'        => 6,
				'value'       => $p ? $p->get_meta( '_jmls_changelog' ) : '',
			)
		);
		echo '</div></div>';
	}

	public static function save( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks the product form nonce before this hook runs.
		$product->update_meta_data( '_jmls_enabled', isset( $_POST['_jmls_enabled'] ) ? 'yes' : '' );
		$old_slug = (string) $product->get_meta( '_jmls_slug' );
		$new_slug = isset( $_POST['_jmls_slug'] ) ? sanitize_title( wp_unslash( $_POST['_jmls_slug'] ) ) : '';
		$product->update_meta_data( '_jmls_slug', $new_slug );
		if ( '' !== $old_slug && '' !== $new_slug && $old_slug !== $new_slug ) {
			// The plugin folder was renamed: move this product's keys over so buyers' keys keep working.
			JMLS_DB::rename_slug( $old_slug, $new_slug, $product->get_id() );
		}
		$product->update_meta_data( '_jmls_prefix', isset( $_POST['_jmls_prefix'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['_jmls_prefix'] ) ) ) ) : '' );
		$product->update_meta_data( '_jmls_sites', isset( $_POST['_jmls_sites'] ) ? max( 1, absint( $_POST['_jmls_sites'] ) ) : 1 );
		$product->update_meta_data( '_jmls_unlimited', isset( $_POST['_jmls_unlimited'] ) ? 'yes' : '' );
		$product->update_meta_data( '_jmls_plan', isset( $_POST['_jmls_plan'] ) ? JMLS_DB::clean_plan( sanitize_text_field( wp_unslash( $_POST['_jmls_plan'] ) ) ) : '' );
		$product->update_meta_data( '_jmls_upgrade', isset( $_POST['_jmls_upgrade'] ) ? 'yes' : '' );
		$product->update_meta_data( '_jmls_upgrade_match', isset( $_POST['_jmls_upgrade_match'] ) ? 'yes' : '' );
		$bundle = isset( $_POST['_jmls_bundle'] ) ? preg_split( '/[\s,]+/', sanitize_textarea_field( wp_unslash( $_POST['_jmls_bundle'] ) ) ) : array();
		$bundle = array_values( array_diff( array_unique( array_filter( array_map( 'sanitize_title', $bundle ) ) ), array( $new_slug ) ) );
		$product->update_meta_data( '_jmls_bundle', implode( ',', $bundle ) );
		foreach ( array( '_jmls_version', '_jmls_requires', '_jmls_tested', '_jmls_requires_php' ) as $k ) {
			$product->update_meta_data( $k, isset( $_POST[ $k ] ) ? preg_replace( '/[^0-9.]/', '', sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '' );
		}
		$product->update_meta_data( '_jmls_changelog', isset( $_POST['_jmls_changelog'] ) ? sanitize_textarea_field( wp_unslash( $_POST['_jmls_changelog'] ) ) : '' );
		// phpcs:enable
	}

	/** The licensed product for a plugin slug, or null. */
	/**
	 * The product that holds a plugin's latest version. Several products can
	 * sell the same plugin (1 site, 3 sites, unlimited): the one with the
	 * newest version number and a zip wins, so forgetting to update one of
	 * them never holds updates back.
	 */
	public static function by_slug( $slug ) {
		$ids  = wc_get_products(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'status'     => array( 'publish', 'private', 'draft' ),
				'meta_key'   => '_jmls_slug', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => sanitize_title( $slug ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'    => 'ID',
				'order'      => 'ASC',
			)
		);
		$best = null;
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p || 'yes' !== $p->get_meta( '_jmls_enabled' ) || 'yes' === $p->get_meta( '_jmls_upgrade' ) || self::bundle( $p ) ) {
				continue; // Bundles hold several zips, so updates always come from each plugin's own product.
			}
			if ( ! $best ) {
				$best = $p;
				continue;
			}
			$has  = '' !== self::file_path( $p );
			$bhas = '' !== self::file_path( $best );
			$c    = version_compare( (string) $p->get_meta( '_jmls_version' ), (string) $best->get_meta( '_jmls_version' ) );
			if ( ( $has && ! $bhas ) || ( $has === $bhas && $c > 0 ) ) {
				$best = $p;
			}
		}
		return $best;
	}

	/**
	 * The other plugins a bundle product's keys also work in (folder names), or an empty array.
	 *
	 * @param WC_Product|int $product The product or its ID.
	 * @return string[]
	 */
	public static function bundle( $product ) {
		$product = is_numeric( $product ) ? wc_get_product( (int) $product ) : $product;
		if ( ! $product ) {
			return array();
		}
		return array_values( array_filter( array_map( 'sanitize_title', explode( ',', (string) $product->get_meta( '_jmls_bundle' ) ) ) ) );
	}

	/**
	 * For a bundle key: "Works in Plugin A and Plugin B." (the plugins' sales page names), or ''.
	 *
	 * @param array $l The license row.
	 * @return string
	 */
	public static function works_in( $l ) {
		$more = self::bundle( (int) $l['product_id'] );
		if ( ! $more ) {
			return '';
		}
		$names = array();
		foreach ( array_merge( array( $l['slug'] ), $more ) as $slug ) {
			$p = self::by_slug( $slug );
			$g = $p ? self::parent_of( $p ) : null;
			$names[] = $g ? $g->get_name() : ( $p ? $p->get_name() : $slug );
		}
		/* translators: %s: list of plugin names */
		return sprintf( __( 'One key for all of these: %s. Enter it in each plugin\'s license box.', 'jm-license-server' ), wp_sprintf_l( '%l', $names ) );
	}

	/** The grouped product a license product is listed under (its sales page), or null. */
	public static function parent_of( $product ) {
		foreach ( wc_get_products( array( 'type' => 'grouped', 'limit' => -1, 'status' => array( 'publish', 'private', 'draft' ) ) ) as $g ) {
			if ( in_array( $product->get_id(), array_map( 'intval', $g->get_children() ), true ) ) {
				return $g;
			}
		}
		return null;
	}

	/** Path to the product's downloadable zip on this server, or ''. */
	public static function file_path( $product ) {
		foreach ( $product->get_downloads() as $d ) {
			$parsed = WC_Download_Handler::parse_file_path( $d->get_file() );
			if ( ! empty( $parsed['file_path'] ) && empty( $parsed['remote_file'] ) && is_readable( $parsed['file_path'] ) ) {
				return $parsed['file_path'];
			}
		}
		return '';
	}
}
