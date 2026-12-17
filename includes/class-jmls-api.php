<?php
/**
 * The address licensed plugins talk to:
 *   POST /wp-json/jmls/v1/activate    { key, slug, site, version }
 *   POST /wp-json/jmls/v1/deactivate  { key, slug, site }
 *   POST /wp-json/jmls/v1/check       { key, slug, site, version }
 *   GET  /wp-json/jmls/v1/update      ?slug&key&site&version  → version info (+ download link if licensed)
 *   GET  /wp-json/jmls/v1/download    ?slug&key&site&exp&sig   → the zip
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_API {

	const NS = 'jmls/v1';

	public static function routes() {
		foreach ( array( 'activate', 'deactivate', 'check' ) as $r ) {
			register_rest_route( self::NS, '/' . $r, array( 'methods' => 'POST', 'callback' => array( __CLASS__, $r ), 'permission_callback' => '__return_true' ) );
		}
		register_rest_route( self::NS, '/update', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'update' ), 'permission_callback' => '__return_true' ) );
		register_rest_route( self::NS, '/download', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'download' ), 'permission_callback' => '__return_true' ) );
	}

	/** At most 60 requests per 10 minutes from one address, so keys can't be guessed. */
	private static function limited() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$k   = 'jmls_rl_' . md5( $ip );
		$n   = (int) get_transient( $k );
		if ( $n >= (int) apply_filters( 'jmls_rate_limit', 60 ) ) {
			return true;
		}
		set_transient( $k, $n + 1, 10 * MINUTE_IN_SECONDS );
		return false;
	}

	private static function fail( $code, $message, $status = 400 ) {
		return new WP_REST_Response( array( 'success' => false, 'code' => $code, 'message' => $message ), $status );
	}

	/**
	 * Look up a license for a request. Returns [ license, product, site ] or a response.
	 */
	private static function lookup( WP_REST_Request $r ) {
		if ( self::limited() ) {
			return self::fail( 'too_many', __( 'Too many tries. Please wait a few minutes and try again.', 'jm-license-server' ), 429 );
		}
		$key  = strtoupper( trim( (string) $r->get_param( 'key' ) ) );
		$slug = sanitize_title( (string) $r->get_param( 'slug' ) );
		$site = JMLS_DB::site( (string) $r->get_param( 'site' ) );
		if ( '' === $key || '' === $slug || '' === $site ) {
			return self::fail( 'missing', __( 'The license key, plugin or site address is missing.', 'jm-license-server' ) );
		}
		$l = JMLS_DB::by_key( $key );
		if ( ! $l ) {
			return self::fail( 'invalid', __( 'That license key wasn\'t found. Check it was copied exactly, including the dashes.', 'jm-license-server' ), 404 );
		}
		if ( ! JMLS_DB::covers( $l, $slug ) ) {
			return self::fail( 'wrong_product', __( 'That key is for a different product.', 'jm-license-server' ) );
		}
		if ( 'active' !== $l['status'] ) {
			return self::fail( 'revoked', __( 'This license is no longer active (for example, the order was refunded). Contact us if you think that\'s a mistake.', 'jm-license-server' ), 403 );
		}
		return array( $l, JMLS_Product::by_slug( $slug ), $site );
	}

	private static function state( $l, $site ) {
		$acts = JMLS_DB::activations( $l['id'] );
		return array(
			'success'   => true,
			'status'    => $l['status'],
			'site'      => $site,
			'activated' => (bool) JMLS_DB::activation( $l['id'], $site ),
			'sites'     => count( $acts ),
			'max_sites' => (int) $l['max_sites'],
			'plan'      => (string) $l['plan'],
		);
	}

	public static function activate( WP_REST_Request $r ) {
		$x = self::lookup( $r );
		if ( $x instanceof WP_REST_Response ) {
			return $x;
		}
		list( $l, , $site ) = $x;
		$a = JMLS_DB::activation( $l['id'], $site );
		if ( $a ) {
			JMLS_DB::seen( $a['id'], (string) $r->get_param( 'version' ) );
		} else {
			$acts = JMLS_DB::activations( $l['id'] );
			if ( ! JMLS_DB::unlimited( $l ) && count( $acts ) >= (int) $l['max_sites'] ) {
				$on = implode( ', ', wp_list_pluck( $acts, 'site' ) );
				/* translators: %s: site address(es) */
				return self::fail( 'limit', sprintf( __( 'This license is already in use on %s. Deactivate it there first (or in My Account → License keys on our site), then try again.', 'jm-license-server' ), $on ), 403 );
			}
			JMLS_DB::activate( $l['id'], $site, substr( (string) $r->get_param( 'version' ), 0, 20 ) );
		}
		return new WP_REST_Response( array_merge( self::state( $l, $site ), array( 'message' => __( 'License activated. This site will now get updates.', 'jm-license-server' ) ) ) );
	}

	public static function deactivate( WP_REST_Request $r ) {
		$x = self::lookup( $r );
		if ( $x instanceof WP_REST_Response ) {
			return $x;
		}
		list( $l, , $site ) = $x;
		JMLS_DB::deactivate( $l['id'], $site );
		return new WP_REST_Response( array_merge( self::state( $l, $site ), array( 'message' => __( 'License deactivated on this site. You can now use it on another site.', 'jm-license-server' ) ) ) );
	}

	public static function check( WP_REST_Request $r ) {
		$x = self::lookup( $r );
		if ( $x instanceof WP_REST_Response ) {
			return $x;
		}
		list( $l, , $site ) = $x;
		$a = JMLS_DB::activation( $l['id'], $site );
		if ( $a ) {
			JMLS_DB::seen( $a['id'], (string) $r->get_param( 'version' ) );
		}
		return new WP_REST_Response( self::state( $l, $site ) );
	}

	private static function sig( $key, $slug, $site, $exp ) {
		return hash_hmac( 'sha256', $key . '|' . $slug . '|' . $site . '|' . $exp, wp_salt( 'auth' ) . 'jmls' );
	}

	/** Version info for WordPress's update screen. The download link is only included for licensed sites. */
	public static function update( WP_REST_Request $r ) {
		$slug    = sanitize_title( (string) $r->get_param( 'slug' ) );
		$product = JMLS_Product::by_slug( $slug );
		if ( ! $product ) {
			return self::fail( 'unknown', __( 'Unknown plugin.', 'jm-license-server' ), 404 );
		}
		$page = JMLS_Product::parent_of( $product ); // The main sales page, when the licenses are grouped under one.
		$page = $page ? $page : $product;
		$info = array(
			'success'      => true,
			'slug'         => $slug,
			'name'         => $page->get_name(),
			'version'      => (string) $product->get_meta( '_jmls_version' ),
			'requires'     => (string) $product->get_meta( '_jmls_requires' ),
			'tested'       => (string) $product->get_meta( '_jmls_tested' ),
			'requires_php' => (string) $product->get_meta( '_jmls_requires_php' ),
			'homepage'     => get_permalink( $page->get_id() ),
			'description'  => wp_kses_post( wpautop( $page->get_short_description() ) ),
			'changelog'    => wp_kses_post( wpautop( (string) $product->get_meta( '_jmls_changelog' ) ) ),
			'package'      => '',
			'licensed'     => false,
		);
		$img = wp_get_attachment_image_url( $page->get_image_id() ? $page->get_image_id() : $product->get_image_id(), 'medium' );
		if ( $img ) {
			$info['icon'] = $img;
		}
		if ( $r->get_param( 'key' ) ) {
			$x = self::lookup( $r );
			if ( is_array( $x ) ) {
				list( $l, , $site ) = $x;
				$a = JMLS_DB::activation( $l['id'], $site );
				if ( $a ) {
					JMLS_DB::seen( $a['id'], (string) $r->get_param( 'version' ) );
					$exp             = time() + DAY_IN_SECONDS;
					$info['licensed'] = true;
					$info['package']  = add_query_arg(
						array(
							'slug' => $slug,
							'key'  => rawurlencode( $l['license_key'] ),
							'site' => rawurlencode( $site ),
							'exp'  => $exp,
							'sig'  => self::sig( $l['license_key'], $slug, $site, $exp ),
						),
						rest_url( self::NS . '/download' )
					);
				}
			}
		}
		return new WP_REST_Response( $info );
	}

	public static function download( WP_REST_Request $r ) {
		$slug = sanitize_title( (string) $r->get_param( 'slug' ) );
		$key  = strtoupper( (string) $r->get_param( 'key' ) );
		$site = JMLS_DB::site( (string) $r->get_param( 'site' ) );
		$exp  = (int) $r->get_param( 'exp' );
		if ( $exp < time() || ! hash_equals( self::sig( $key, $slug, $site, $exp ), (string) $r->get_param( 'sig' ) ) ) {
			return self::fail( 'expired', __( 'This download link has expired. Check for updates again from your Plugins page.', 'jm-license-server' ), 403 );
		}
		$l = JMLS_DB::by_key( $key );
		if ( ! $l || 'active' !== $l['status'] || ! JMLS_DB::covers( $l, $slug ) || ! JMLS_DB::activation( $l['id'], $site ) ) {
			return self::fail( 'revoked', __( 'This license can\'t download updates.', 'jm-license-server' ), 403 );
		}
		$product = JMLS_Product::by_slug( $slug );
		$path    = $product ? JMLS_Product::file_path( $product ) : '';
		if ( ! $path ) {
			return self::fail( 'no_file', __( 'The update file is missing on our end. Please contact us.', 'jm-license-server' ), 500 );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $slug . '.zip"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
}
