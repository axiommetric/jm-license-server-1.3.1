<?php
/**
 * License keys and the sites they're activated on.
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_DB {

	const VERSION = '2';

	public static function licenses() {
		global $wpdb;
		return $wpdb->prefix . 'jmls_licenses';
	}

	/** Sites a license allows: 0 = unlimited. */
	public static function unlimited( $l ) {
		return 0 === (int) $l['max_sites'];
	}

	/** "3 of 5", or "3 (unlimited)". */
	public static function usage( $l, $used ) {
		/* translators: 1: sites in use, 2: allowed */
		return self::unlimited( $l ) ? sprintf( __( '%d (unlimited)', 'jm-license-server' ), $used ) : sprintf( __( '%1$d of %2$d', 'jm-license-server' ), $used, (int) $l['max_sites'] );
	}

	/** Sites per license from a product (0 = unlimited; never set = 1). */
	public static function product_sites( $product ) {
		if ( 'yes' === $product->get_meta( '_jmls_unlimited' ) ) {
			return 0;
		}
		return max( 1, (int) $product->get_meta( '_jmls_sites' ) );
	}

	public static function sites() {
		global $wpdb;
		return $wpdb->prefix . 'jmls_sites';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::licenses() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_key varchar(64) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				slug varchar(100) NOT NULL DEFAULT '',
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				email varchar(190) NOT NULL DEFAULT '',
				max_sites int(11) NOT NULL DEFAULT 1,
				plan varchar(20) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'active',
				note text NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY license_key (license_key),
				KEY order_id (order_id),
				KEY user_id (user_id),
				KEY email (email)
			) {$c};"
		);
		dbDelta(
			'CREATE TABLE ' . self::sites() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_id bigint(20) unsigned NOT NULL,
				site varchar(255) NOT NULL,
				activated_at datetime NOT NULL,
				last_seen datetime NOT NULL,
				version varchar(20) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY license_id (license_id),
				KEY site (site(190))
			) {$c};"
		);
		update_option( 'jmls_db_version', self::VERSION, false );
	}

	public static function maybe_install() {
		if ( get_option( 'jmls_db_version' ) !== self::VERSION ) {
			self::install();
		}
	}

	/** "https://www.Example.com/blog/" → "example.com/blog" — one site, however it's typed. */
	public static function site( $url ) {
		$url  = strtolower( trim( (string) $url ) );
		$url  = preg_replace( '#^https?://#', '', $url );
		$url  = preg_replace( '#^www\.#', '', $url );
		$url  = preg_replace( '#[?\#].*$#', '', $url );
		return substr( rtrim( $url, '/' ), 0, 255 );
	}

	/** A new random key, e.g. APSS-7KQ2-M9XD-4TPF-H8WN (no 0/O/1/I to misread). */
	public static function new_key( $prefix = '' ) {
		global $wpdb;
		$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		do {
			$parts = array();
			for ( $p = 0; $p < 4; $p++ ) {
				$s = '';
				for ( $i = 0; $i < 4; $i++ ) {
					$s .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
				}
				$parts[] = $s;
			}
			$key = ( $prefix ? strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $prefix ) ) . '-' : '' ) . implode( '-', $parts );
		} while ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE license_key = %s', self::licenses(), $key ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $key;
	}

	public static function create( array $f ) {
		global $wpdb;
		$f = wp_parse_args(
			$f,
			array(
				'license_key' => '',
				'product_id'  => 0,
				'slug'        => '',
				'order_id'    => 0,
				'user_id'     => 0,
				'email'       => '',
				'max_sites'   => 1,
				'plan'        => '',
				'status'      => 'active',
				'note'        => '',
			)
		);
		$f['created_at'] = current_time( 'mysql', true );
		$wpdb->insert( self::licenses(), $f ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::licenses(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function by_key( $key ) {
		global $wpdb;
		$key = strtoupper( trim( (string) $key ) );
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE license_key = %s', self::licenses(), $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function for_order( $order_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', self::licenses(), $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function for_customer( $user_id, $email ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d OR ( email = %s AND email <> %s ) ORDER BY id DESC', self::licenses(), $user_id, $email, '' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Change a key's plan ('' = the product's base plan). */
	/** A product's plugin folder name changed: keys sold for it follow the new name. */
	public static function rename_slug( $old, $new, $product_id ) {
		global $wpdb;
		$wpdb->update( self::licenses(), array( 'slug' => sanitize_title( $new ) ), array( 'slug' => sanitize_title( $old ), 'product_id' => (int) $product_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Same plugin? Exact match, or a key sold under the old AxiomSocial folder
	 * name used with the renamed AxiomSoftware plugin (and the other way round).
	 */
	public static function same_slug( $a, $b ) {
		if ( $a === $b ) {
			return true;
		}
		$n = static function ( $s ) {
			return preg_replace( '/^axiomsocial-/', 'axiomsoftware-', (string) $s );
		};
		return (bool) apply_filters( 'jmls_same_slug', $n( $a ) === $n( $b ), $a, $b );
	}

	/**
	 * Whether a license works in a plugin: its own plugin, or one its product bundles.
	 *
	 * @param array  $l    The license row.
	 * @param string $slug The plugin folder name asking.
	 * @return bool
	 */
	public static function covers( $l, $slug ) {
		if ( self::same_slug( $l['slug'], $slug ) ) {
			return true;
		}
		foreach ( JMLS_Product::bundle( (int) $l['product_id'] ) as $b ) {
			if ( self::same_slug( $b, $slug ) ) {
				return true;
			}
		}
		return false;
	}

	public static function set_plan( $id, $plan ) {
		global $wpdb;
		$wpdb->update( self::licenses(), array( 'plan' => self::clean_plan( $plan ) ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** "Pro+" → "pro-plus"; lowercase letters, numbers and dashes only. */
	public static function clean_plan( $plan ) {
		$plan = strtolower( str_replace( '+', '-plus', trim( (string) $plan ) ) );
		return substr( trim( preg_replace( '/[^a-z0-9-]+/', '-', $plan ), '-' ), 0, 20 );
	}

	/** "pro-plus" → "Pro+", for screens and emails. */
	public static function plan_label( $plan ) {
		$plan = (string) $plan;
		if ( '' === $plan ) {
			return '';
		}
		return ucwords( str_replace( array( '-plus', '-' ), array( '+', ' ' ), $plan ) );
	}

	/** Every active key bought with this email address (newest first). */
	public static function active_for_email( $email ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return array();
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE LOWER(email) = %s AND status = %s ORDER BY id DESC', self::licenses(), $email, 'active' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function set_status( $id, $status ) {
		global $wpdb;
		$wpdb->update( self::licenses(), array( 'status' => $status ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function activations( $license_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE license_id = %d ORDER BY id', self::sites(), $license_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function activation( $license_id, $site ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE license_id = %d AND site = %s', self::sites(), $license_id, $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function activate( $license_id, $site, $version = '' ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( self::sites(), array( 'license_id' => $license_id, 'site' => $site, 'activated_at' => $now, 'last_seen' => $now, 'version' => $version ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function seen( $activation_id, $version = '' ) {
		global $wpdb;
		$f = array( 'last_seen' => current_time( 'mysql', true ) );
		if ( $version ) {
			$f['version'] = substr( $version, 0, 20 );
		}
		$wpdb->update( self::sites(), $f, array( 'id' => (int) $activation_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function deactivate( $license_id, $site = null ) {
		global $wpdb;
		$where = array( 'license_id' => (int) $license_id );
		if ( null !== $site ) {
			$where['site'] = $site;
		}
		$wpdb->delete( self::sites(), $where ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function search( $q = '', $limit = 50, $offset = 0 ) {
		global $wpdb;
		if ( '' === $q ) {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::licenses(), $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE license_key LIKE %s OR email LIKE %s OR order_id = %d ORDER BY id DESC LIMIT %d OFFSET %d', self::licenses(), $like, $like, absint( $q ), $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
