<?php
/**
 * WooCommerce → License keys: find, add, turn off and free up keys.
 *
 * @package JM_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class JMLS_Admin {

	const SLUG = 'jmls-licenses';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_jmls_action', array( __CLASS__, 'action' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'order_box' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'License keys', 'jm-license-server' ), __( 'License keys', 'jm-license-server' ), 'manage_woocommerce', self::SLUG, array( __CLASS__, 'page' ) );
	}

	private static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	private static function action_url( $do, $id, $extra = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'jmls_action', 'do' => $do, 'id' => (int) $id ), $extra ), admin_url( 'admin-post.php' ) ), 'jmls_action' );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$q    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rows = JMLS_DB::search( $q, 100 );
		$msg  = isset( $_GET['jmls_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['jmls_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$products = wc_get_products( array( 'limit' => -1, 'status' => array( 'publish', 'private', 'draft' ), 'meta_key' => '_jmls_enabled', 'meta_value' => 'yes' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'License keys', 'jm-license-server' ); ?></h1>
			<?php if ( $msg ) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
			<form method="get" style="margin:14px 0;"><input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<input type="search" name="s" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Key, email or order number', 'jm-license-server' ); ?>" style="min-width:280px;"> <button class="button"><?php esc_html_e( 'Search', 'jm-license-server' ); ?></button>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Key', 'jm-license-server' ); ?></th><th><?php esc_html_e( 'Product', 'jm-license-server' ); ?></th><th><?php esc_html_e( 'Customer', 'jm-license-server' ); ?></th><th><?php esc_html_e( 'Order', 'jm-license-server' ); ?></th><th><?php esc_html_e( 'Sites', 'jm-license-server' ); ?></th><th><?php esc_html_e( 'Status', 'jm-license-server' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'No license keys yet. They are created automatically when someone buys a product with "Create license keys" turned on.', 'jm-license-server' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $l ) : ?>
					<?php
					$p    = wc_get_product( $l['product_id'] );
					$acts = JMLS_DB::activations( $l['id'] );
					?>
					<tr>
						<td><code><?php echo esc_html( $l['license_key'] ); ?></code><?php echo $l['note'] ? '<br><small>' . esc_html( $l['note'] ) . '</small>' : ''; ?></td>
						<td><?php echo esc_html( $p ? $p->get_name() : $l['slug'] ); ?><?php echo $l['plan'] ? ' <span style="display:inline-block;padding:0 6px;border-radius:3px;background:#03002e;color:#fff;font-size:11px;">' . esc_html( JMLS_DB::plan_label( $l['plan'] ) ) . '</span>' : ''; ?></td>
						<td><?php echo esc_html( $l['email'] ); ?></td>
						<td><?php echo $l['order_id'] ? '<a href="' . esc_url( admin_url( 'post.php?post=' . (int) $l['order_id'] . '&action=edit' ) ) . '">#' . (int) $l['order_id'] . '</a>' : '—'; ?></td>
						<td>
							<?php foreach ( $acts as $a ) : ?>
								<div><?php echo esc_html( $a['site'] ); ?> <small>(<?php echo esc_html( $a['version'] ? 'v' . $a['version'] . ', ' : '' ); ?><?php /* translators: %s: time ago */ printf( esc_html__( 'seen %s ago', 'jm-license-server' ), esc_html( human_time_diff( strtotime( $a['last_seen'] . ' UTC' ) ) ) ); ?>)</small> <a href="<?php echo esc_url( self::action_url( 'free', $l['id'], array( 'site' => $a['site'] ) ) ); ?>"><?php esc_html_e( 'remove', 'jm-license-server' ); ?></a></div>
							<?php endforeach; ?>
							<small><?php echo esc_html( JMLS_DB::usage( $l, count( $acts ) ) ); ?></small>
						</td>
						<td><?php echo 'active' === $l['status'] ? '<span style="color:#008a20;">' . esc_html__( 'Active', 'jm-license-server' ) . '</span>' : '<span style="color:#b32d2e;">' . esc_html__( 'Turned off', 'jm-license-server' ) . '</span>'; ?></td>
						<td>
							<?php if ( 'active' === $l['status'] ) : ?>
								<a href="<?php echo esc_url( self::action_url( 'revoke', $l['id'] ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Turn this key off? Updates stop on its sites.', 'jm-license-server' ) ); ?>')"><?php esc_html_e( 'Turn off', 'jm-license-server' ); ?></a>
							<?php else : ?>
								<a href="<?php echo esc_url( self::action_url( 'restore', $l['id'] ) ); ?>"><?php esc_html_e( 'Turn back on', 'jm-license-server' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $products ) : ?>
			<h2 style="margin-top:30px;"><?php esc_html_e( 'Add a key by hand', 'jm-license-server' ); ?></h2>
			<p><?php esc_html_e( 'For giveaways, reviewers or your own sites. Keys from orders are made automatically.', 'jm-license-server' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="jmls_action"><input type="hidden" name="do" value="add">
				<?php wp_nonce_field( 'jmls_action' ); ?>
				<select name="product"><?php foreach ( $products as $p ) : ?><option value="<?php echo (int) $p->get_id(); ?>"><?php echo esc_html( $p->get_name() ); ?></option><?php endforeach; ?></select>
				<input type="email" name="email" placeholder="<?php esc_attr_e( 'Email (optional)', 'jm-license-server' ); ?>">
				<input type="number" name="sites" value="1" min="0" style="width:70px;" title="<?php esc_attr_e( 'Sites (0 = unlimited)', 'jm-license-server' ); ?>">
				<input type="text" name="note" placeholder="<?php esc_attr_e( 'Note, e.g. "my own site"', 'jm-license-server' ); ?>">
				<button class="button button-primary"><?php esc_html_e( 'Create key', 'jm-license-server' ); ?></button>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you can\'t do that.', 'jm-license-server' ) );
		}
		check_admin_referer( 'jmls_action' );
		// phpcs:disable WordPress.Security.NonceVerification -- Checked just above.
		$do  = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$id  = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		$msg = '';
		if ( 'revoke' === $do ) {
			JMLS_DB::set_status( $id, 'revoked' );
			$msg = __( 'Key turned off.', 'jm-license-server' );
		} elseif ( 'restore' === $do ) {
			JMLS_DB::set_status( $id, 'active' );
			$msg = __( 'Key turned back on.', 'jm-license-server' );
		} elseif ( 'free' === $do ) {
			JMLS_DB::deactivate( $id, JMLS_DB::site( sanitize_text_field( wp_unslash( $_REQUEST['site'] ?? '' ) ) ) );
			$msg = __( 'Site removed from the key.', 'jm-license-server' );
		} elseif ( 'add' === $do ) {
			$p = wc_get_product( absint( $_POST['product'] ?? 0 ) );
			if ( $p ) {
				$lid = JMLS_DB::create(
					array(
						'license_key' => JMLS_DB::new_key( $p->get_meta( '_jmls_prefix' ) ),
						'product_id'  => $p->get_id(),
						'slug'        => (string) $p->get_meta( '_jmls_slug' ),
						'email'       => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
						'max_sites'   => isset( $_POST['sites'] ) && '' !== $_POST['sites'] ? absint( $_POST['sites'] ) : 1, // 0 = unlimited.
						'note'        => sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ),
					)
				);
				$l   = JMLS_DB::get( $lid );
				/* translators: %s: license key */
				$msg = sprintf( __( 'Created %s', 'jm-license-server' ), $l['license_key'] );
			}
		}
		// phpcs:enable
		wp_safe_redirect( self::url( array( 'jmls_msg' => rawurlencode( $msg ) ) ) );
		exit;
	}

	public static function order_box() {
		foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
			add_meta_box( 'jmls-order', __( 'License keys', 'jm-license-server' ), array( __CLASS__, 'render_order_box' ), $screen, 'side' );
		}
	}

	public static function render_order_box( $post_or_order ) {
		$id   = $post_or_order instanceof WP_Post ? $post_or_order->ID : ( is_object( $post_or_order ) ? $post_or_order->get_id() : 0 );
		$keys = JMLS_DB::for_order( $id );
		if ( ! $keys ) {
			echo '<p>' . esc_html__( 'No license keys for this order.', 'jm-license-server' ) . '</p>';
			return;
		}
		foreach ( $keys as $l ) {
			echo '<p><code>' . esc_html( $l['license_key'] ) . '</code><br><small>' . esc_html( 'active' === $l['status'] ? __( 'Active', 'jm-license-server' ) : __( 'Turned off', 'jm-license-server' ) ) . ' · ' . esc_html( JMLS_DB::usage( $l, count( JMLS_DB::activations( $l['id'] ) ) ) ) . ' ' . esc_html__( 'sites', 'jm-license-server' ) . '</small></p>';
		}
		echo '<p><a href="' . esc_url( self::url( array( 's' => $id ) ) ) . '">' . esc_html__( 'Manage keys', 'jm-license-server' ) . '</a></p>';
	}
}
