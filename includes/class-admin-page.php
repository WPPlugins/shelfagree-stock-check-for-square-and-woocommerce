<?php
/**
 * The WooCommerce > Shelfagree screen.
 *
 * @package Shelfagree
 */

namespace Shelfagree;

defined( 'ABSPATH' ) || exit;

final class Admin_Page {

	const SLUG       = 'shelfagree';
	const CAPABILITY = 'manage_woocommerce';
	/** Results are kept briefly so they can be shown and exported, then they expire. */
	const KEEP       = 15 * MINUTE_IN_SECONDS;
	/** Rows shown for each kind of problem, so a long list can never hide another kind. */
	const SHOW_ROWS  = 200;

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_action( 'admin_post_shelfagree_run', array( __CLASS__, 'run' ) );
		add_action( 'admin_post_shelfagree_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_shelfagree_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_shelfagree_connected', array( __CLASS__, 'connected' ) );
		add_action( 'admin_post_shelfagree_disconnect', array( __CLASS__, 'disconnect' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Shelfagree', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Shelfagree', 'shelfagree-stock-check-for-square-and-woocommerce' ), self::CAPABILITY, self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function styles( $hook ) {
		if ( 'woocommerce_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'shelfagree', plugins_url( 'assets/admin.css', SHELFAGREE_FILE ), array(), SHELFAGREE_VERSION );
			wp_enqueue_script( 'shelfagree', plugins_url( 'assets/admin.js', SHELFAGREE_FILE ), array(), SHELFAGREE_VERSION, true );
		}
	}

	/** Plain explanation for each issue type: title, what to do, urgency. */
	public static function types() {
		return array(
			Comparer::OVERSELL      => array( __( 'Sold out in Square, still for sale online', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Check the shelf. If it is gone, set the online stock to 0. If not, correct the count in Square.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'high' ),
			Comparer::HIDDEN_SALE   => array( __( 'In stock in Square, sold out online', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Update the online stock so customers can buy it.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'high' ),
			Comparer::DIFFERENT     => array( __( 'Different stock counts', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Count the shelf, then correct the shop that is wrong.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'medium' ),
			Comparer::DUPLICATE     => array( __( 'Same SKU used more than once', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Give every product its own SKU. Until then these cannot be compared.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'medium' ),
			Comparer::NO_SKU        => array( __( 'No SKU', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Add the same SKU in both shops so the product can be matched.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'medium' ),
			Comparer::SHARED        => array( __( 'Variations share one stock count online', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Manage stock on each variation in WooCommerce so it can be compared.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'low' ),
			Comparer::NO_COUNT      => array( __( 'No count recorded in Square', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Enter a stock count in Square.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'low' ),
			Comparer::WOO_UNTRACKED => array( __( 'Stock is not tracked online', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Turn on stock management for this product in WooCommerce.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'low' ),
			Comparer::SQ_UNTRACKED  => array( __( 'Stock is not tracked in Square', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Turn on stock tracking for this item in Square.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'low' ),
			Comparer::ONLY_WOO      => array( __( 'Only in WooCommerce', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Fine if you only sell it online. If not, check that the SKUs match.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'low' ),
			Comparer::ONLY_SQUARE   => array( __( 'Only in Square', 'shelfagree-stock-check-for-square-and-woocommerce' ), __( 'Fine if you only sell it in store. If not, check that the SKUs match.', 'shelfagree-stock-check-for-square-and-woocommerce' ), 'low' ),
		);
	}

	/** A key in wp-config.php is for our own testing; shops use the Connect button. */
	private static function fixed_key() {
		return defined( 'SHELFAGREE_SQUARE_TOKEN' ) && is_string( SHELFAGREE_SQUARE_TOKEN ) ? SHELFAGREE_SQUARE_TOKEN : '';
	}

	private static function client() {
		$token = self::fixed_key() ? self::fixed_key() : Connection::token();
		return $token ? new Square_Client( $token, Connection::environment() ) : null;
	}

	/** The message to show. If Square no longer accepts the connection, it is removed so the owner can connect again. */
	private static function explain( Square_Exception $e ) {
		if ( 401 === $e->getCode() && ! self::fixed_key() ) {
			Connection::forget();
			return Connection::ended();
		}
		return $e->getMessage();
	}

	private static function home() {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	private static function notice( $text, $good = false ) {
		set_transient( 'shelfagree_notice_' . get_current_user_id(), array( $text, $good ), self::KEEP );
	}

	public static function connect() {
		self::allow();
		check_admin_referer( 'shelfagree_connect' );
		wp_redirect( Connection::start( get_current_user_id(), admin_url( 'admin-post.php' ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Always one of Square's two fixed addresses.
		exit;
	}

	/** Square's answer. The one-time state replaces the usual nonce, because the link comes from outside. */
	public static function connected() {
		self::allow();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Connection::finish() verifies the state.
		$input = array();
		foreach ( array( 'state', 'code', 'error' ) as $name ) {
			$input[ $name ] = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
		}
		// phpcs:enable
		try {
			Connection::finish( get_current_user_id(), $input['state'], $input['code'], $input['error'] );
			delete_transient( self::key() );
			self::notice( __( 'Square is connected.', 'shelfagree-stock-check-for-square-and-woocommerce' ), true );
		} catch ( Square_Exception $e ) {
			self::notice( $e->getMessage() );
		}
		self::home();
	}

	public static function disconnect() {
		self::allow();
		check_admin_referer( 'shelfagree_disconnect' );
		Connection::forget();
		self::notice( __( 'Square is disconnected and its data was deleted from this site. To remove the permission in Square as well, open My Applications in your Square Dashboard.', 'shelfagree-stock-check-for-square-and-woocommerce' ), true );
		self::home();
	}

	private static function key() {
		return 'shelfagree_result_' . get_current_user_id();
	}

	private static function allow() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'shelfagree-stock-check-for-square-and-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	public static function run() {
		self::allow();
		check_admin_referer( 'shelfagree_run' );
		$example = ! empty( $_POST['example'] );
		$result  = array();
		try {
			if ( $example ) {
				$data   = require __DIR__ . '/example-data.php';
				$result = Comparer::compare( $data['square'], $data['woo'] );
				$place  = '';
				$chosen = '';
			} else {
				$client = self::client();
				if ( ! $client ) {
					throw new Square_Exception( esc_html__( 'Square is not connected yet.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
				}
				if ( function_exists( 'set_time_limit' ) ) {
					set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Large shops need several pages.
				}
				$chosen    = isset( $_POST['location'] ) ? sanitize_text_field( wp_unslash( $_POST['location'] ) ) : '';
				$locations = array_column( $client->locations(), 'name', 'id' );
				if ( ! isset( $locations[ $chosen ] ) ) {
					throw new Square_Exception( esc_html__( 'Please choose one of your Square locations.', 'shelfagree-stock-check-for-square-and-woocommerce' ) );
				}
				$place  = $locations[ $chosen ];
				$result = Comparer::compare( $client->stock( $chosen ), Woo_Source::stock() );
			}
			$result['example']  = $example;
			$result['location'] = $place;
			$result['location_id'] = $chosen;
			$result['time']     = time();
		} catch ( Square_Exception $e ) {
			delete_transient( self::key() );
			self::notice( self::explain( $e ) );
			self::home();
		}
		set_transient( self::key(), $result, self::KEEP );
		self::home();
	}

	public static function export() {
		self::allow();
		check_admin_referer( 'shelfagree_export' );
		$result = get_transient( self::key() );
		if ( empty( $result['summary'] ) ) {
			wp_die( esc_html__( 'These results have expired. Please run the check again.', 'shelfagree-stock-check-for-square-and-woocommerce' ), '', array( 'response' => 410, 'back_link' => true ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="shelfagree-' . gmdate( 'Y-m-d-Hi', $result['time'] ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		foreach ( self::csv_rows( $result ) as $row ) {
			fputcsv( $out, $row, ',', '"', '' );
		}
		exit;
	}

	public static function csv_rows( array $result ) {
		$types = self::types();
		$rows  = array( array( 'Problem', 'Product', 'SKU', 'Square', 'WooCommerce', 'What to do' ) );
		foreach ( $result['issues'] as $issue ) {
			$rows[] = array_map(
				array( __CLASS__, 'csv_safe' ),
				array( $types[ $issue['type'] ][0], $issue['name'], $issue['sku'], self::square_text( $issue ), self::woo_text( $issue ), $types[ $issue['type'] ][1] )
			);
		}
		return $rows;
	}

	/** Stops a product name such as "=HYPERLINK(...)" running as a formula in a spreadsheet. */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && ! is_numeric( $value ) && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	private static function number( $qty ) {
		return rtrim( rtrim( number_format( (float) $qty, 5, '.', '' ), '0' ), '.' );
	}

	/** Square also marks items sold out when the count is 0; then the 0 itself is the clearer thing to show. */
	private static function sold_out_by_hand( array $issue ) {
		return $issue['square_sold_out'] && ( null === $issue['square_qty'] || $issue['square_qty'] > 0 );
	}

	private static function square_text( array $issue ) {
		if ( 'woo' === $issue['side'] ) {
			return '';
		}
		if ( self::sold_out_by_hand( $issue ) ) {
			return __( 'Sold out', 'shelfagree-stock-check-for-square-and-woocommerce' ); // Any count left over is not for sale.
		}
		return null === $issue['square_qty'] ? '' : self::number( $issue['square_qty'] );
	}

	private static function woo_text( array $issue ) {
		if ( 'square' === $issue['side'] ) {
			return '';
		}
		if ( null !== $issue['woo_qty'] ) {
			return self::number( $issue['woo_qty'] );
		}
		if ( Comparer::DUPLICATE === $issue['type'] ) {
			return '';
		}
		return $issue['woo_in_stock'] ? __( 'In stock', 'shelfagree-stock-check-for-square-and-woocommerce' ) : __( 'Sold out', 'shelfagree-stock-check-for-square-and-woocommerce' );
	}

	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$client    = null;
		$locations = array();
		$error     = '';
		try {
			$client = self::client();
			if ( $client ) {
				$locations = $client->locations();
			}
		} catch ( Square_Exception $e ) {
			$error  = self::explain( $e );
			$client = 401 === $e->getCode() && ! self::fixed_key() ? null : $client;
		}
		$result = get_transient( self::key() );
		$has    = ! empty( $result['summary'] );
		$notice = get_transient( 'shelfagree_notice_' . get_current_user_id() );
		delete_transient( 'shelfagree_notice_' . get_current_user_id() );
		if ( ! $error && $notice && ! $notice[1] ) {
			$error = $notice[0];
		}
		?>
		<div class="shelfagree">
			<header class="sc-top">
				<div class="sc-brand">
					<svg viewBox="0 0 32 32" width="32" height="32" aria-hidden="true" focusable="false"><rect width="32" height="32" rx="7" fill="#0b5d52"/><path d="M8 10.5h9M8 16h5M8 21.5h5" stroke="#9fd8cc" stroke-width="2.4" stroke-linecap="round"/><path d="m16.5 19.5 3 3 5.5-7" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
					<h1><?php esc_html_e( 'Shelfagree', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></h1>
					<?php if ( 'sandbox' === Connection::environment() ) : ?>
						<span class="sc-mode"><?php esc_html_e( 'Practice mode', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></span>
					<?php endif; ?>
				</div>
				<?php if ( $has ) : ?>
					<div class="sc-actions">
						<?php if ( $result['issues'] ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="shelfagree_export">
								<?php wp_nonce_field( 'shelfagree_export', '_wpnonce', false ); ?>
								<button class="sc-button"><?php esc_html_e( 'Export CSV', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></button>
							</form>
						<?php endif; ?>
						<?php self::run_form( $client, $locations, $result['location_id'], __( 'Check again', 'shelfagree-stock-check-for-square-and-woocommerce' ) ); ?>
					</div>
				<?php endif; ?>
				<div class="sc-progress" hidden></div>
			</header>
			<hr class="wp-header-end">

			<div class="sc-page">
				<?php if ( $error ) : ?>
					<div class="sc-error" role="alert"><?php echo esc_html( $error ); ?></div>
				<?php elseif ( $notice ) : ?>
					<div class="sc-good" role="status"><?php echo esc_html( $notice[0] ); ?></div>
				<?php endif; ?>
				<?php
				if ( $has ) {
					self::results( $result );
				} else {
					self::welcome( $client, $locations );
				}
				?>
				<?php if ( $client && ! self::fixed_key() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sc-foot">
						<input type="hidden" name="action" value="shelfagree_disconnect">
						<?php wp_nonce_field( 'shelfagree_disconnect', '_wpnonce', false ); ?>
						<?php esc_html_e( 'Connected to Square, read only.', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>
						<button><?php esc_html_e( 'Disconnect', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private static function run_form( $client, array $locations, $current, $label ) {
		if ( $client && ! $locations ) {
			return; // The error message already explains why no check is possible.
		}
		if ( ! $client ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="shelfagree_connect">
				<?php wp_nonce_field( 'shelfagree_connect', '_wpnonce', false ); ?>
				<button class="sc-button is-primary"><?php esc_html_e( 'Connect to Square', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></button>
			</form>
			<?php
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sc-run">
			<input type="hidden" name="action" value="shelfagree_run">
			<?php wp_nonce_field( 'shelfagree_run', '_wpnonce', false ); ?>
			<?php if ( $client ) : ?>
				<label class="screen-reader-text" for="sc-location"><?php esc_html_e( 'Square location', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></label>
				<select id="sc-location" name="location">
					<?php foreach ( $locations as $location ) : ?>
						<option value="<?php echo esc_attr( $location['id'] ); ?>"<?php echo $current === $location['id'] ? ' selected' : ''; ?>><?php echo esc_html( $location['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<button class="sc-button is-primary" data-busy="<?php esc_attr_e( 'Checking…', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>"><?php echo esc_html( $label ); ?></button>
			<?php else : ?>
				<button class="sc-button" name="example" value="1"><?php esc_html_e( 'See an example', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></button>
			<?php endif; ?>
		</form>
		<?php
	}

	private static function welcome( $client, array $locations ) {
		?>
		<section class="sc-welcome">
			<div>
				<h2><?php esc_html_e( 'Find the products where Square and your online shop disagree', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></h2>
				<p><?php echo esc_html( $client ? __( 'Choose a location to compare. The check only reads: it never changes stock in either shop.', 'shelfagree-stock-check-for-square-and-woocommerce' ) : __( 'Sign in to Square once and allow Shelfagree to read your products, stock counts and locations. It cannot see payments or customers, and it never changes stock.', 'shelfagree-stock-check-for-square-and-woocommerce' ) ); ?></p>
				<div class="sc-actions"><?php self::run_form( $client, $locations, '', __( 'Check stock', 'shelfagree-stock-check-for-square-and-woocommerce' ) ); ?></div>
			</div>
			<table class="sc-sample" aria-label="<?php esc_attr_e( 'Example of a result', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>">
				<tr><td></td><th scope="col">Square</th><th scope="col"><?php esc_html_e( 'Online', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th></tr>
				<tr class="is-bad"><th scope="row"><?php esc_html_e( 'Sage mug', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th><td>0</td><td>3</td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Pillar candle', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th><td>12</td><td>12</td></tr>
				<tr class="is-off"><th scope="row"><?php esc_html_e( 'Olive soap', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th><td>24</td><td>31</td></tr>
			</table>
		</section>
		<?php
	}

	private static function results( array $result ) {
		$types   = self::types();
		$summary = $result['summary'];
		$total   = count( $result['issues'] );
		$levels  = array(
			'high'   => 0,
			'medium' => 0,
			'low'    => 0,
		);
		foreach ( $result['issues'] as $issue ) {
			++$levels[ $types[ $issue['type'] ][2] ];
		}

		$hint = '';
		if ( $levels['high'] ) {
			/* translators: %s: number of products. */
			$headline = sprintf( _n( '%s product needs fixing now', '%s products need fixing now', $levels['high'], 'shelfagree-stock-check-for-square-and-woocommerce' ), number_format_i18n( $levels['high'] ) );
		} elseif ( ! $summary['compared'] ) {
			if ( ! $summary['square_total'] ) {
				$headline = __( 'No products found in Square', 'shelfagree-stock-check-for-square-and-woocommerce' );
				$hint     = __( 'Check that you chose the right location and that it has products in Square.', 'shelfagree-stock-check-for-square-and-woocommerce' );
			} elseif ( ! $summary['woo_total'] ) {
				$headline = __( 'No products found in WooCommerce', 'shelfagree-stock-check-for-square-and-woocommerce' );
				$hint     = __( 'Add products to your online shop, then check again.', 'shelfagree-stock-check-for-square-and-woocommerce' );
			} else {
				$headline = __( 'No products could be matched', 'shelfagree-stock-check-for-square-and-woocommerce' );
				$hint     = __( 'Products are matched by SKU. Use the same SKU in both shops, then check again.', 'shelfagree-stock-check-for-square-and-woocommerce' );
			}
		} elseif ( $total ) {
			$headline = __( 'Nothing urgent, a few things to check', 'shelfagree-stock-check-for-square-and-woocommerce' );
		} else {
			$headline = __( 'Every product agrees', 'shelfagree-stock-check-for-square-and-woocommerce' );
		}
		$place = $result['example'] ? __( 'Example with made-up products', 'shelfagree-stock-check-for-square-and-woocommerce' ) : $result['location'];
		?>
		<section class="sc-summary">
			<div>
				<h2><?php echo esc_html( $headline ); ?></h2>
				<p>
					<?php
					/* translators: 1: shop name, 2: time. */
					echo esc_html( sprintf( __( '%1$s, checked at %2$s', 'shelfagree-stock-check-for-square-and-woocommerce' ), $place, wp_date( get_option( 'time_format' ), $result['time'] ) ) );
					?>
				</p>
				<?php if ( $hint ) : ?>
					<p><?php echo esc_html( $hint ); ?></p>
				<?php endif; ?>
			</div>
			<?php self::bar( $summary, $levels['high'] ); ?>
		</section>
		<?php
		if ( ! $total ) {
			return;
		}

		$groups = self::groups( $result['issues'] );
		$headings = array(
			'high'   => __( 'Fix now', 'shelfagree-stock-check-for-square-and-woocommerce' ),
			'medium' => __( 'Check', 'shelfagree-stock-check-for-square-and-woocommerce' ),
			'low'    => __( 'Good to know', 'shelfagree-stock-check-for-square-and-woocommerce' ),
		);
		$images   = self::images( $groups );
		?>
		<div class="sc-body">
			<nav class="sc-side" aria-label="<?php esc_attr_e( 'Filter by problem', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>" hidden>
				<button type="button" data-type="all" aria-pressed="true"><span><?php esc_html_e( 'All problems', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></span><b><?php echo esc_html( number_format_i18n( $total ) ); ?></b></button>
				<?php foreach ( $headings as $level => $heading ) : ?>
					<?php if ( $levels[ $level ] ) : ?>
						<h3 class="is-<?php echo esc_attr( $level ); ?>"><?php echo esc_html( $heading ); ?></h3>
						<?php foreach ( array_keys( $groups ) as $key ) : ?>
							<?php if ( $types[ $key ][2] === $level ) : ?>
								<button type="button" data-type="<?php echo esc_attr( $key ); ?>" aria-pressed="false"><span><?php echo esc_html( $types[ $key ][0] ); ?></span><b><?php echo esc_html( number_format_i18n( $summary['by_type'][ $key ] ) ); ?></b></button>
							<?php endif; ?>
						<?php endforeach; ?>
					<?php endif; ?>
				<?php endforeach; ?>
			</nav>
			<div class="sc-main">
				<input type="search" class="sc-search" placeholder="<?php esc_attr_e( 'Search by product or SKU', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>" aria-label="<?php esc_attr_e( 'Search by product or SKU', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>" hidden>
				<?php foreach ( $groups as $key => $issues ) : ?>
					<section class="sc-group is-<?php echo esc_attr( $types[ $key ][2] ); ?>" data-type="<?php echo esc_attr( $key ); ?>">
						<h3 id="sc-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $types[ $key ][0] ); ?></h3>
						<p><?php echo esc_html( $types[ $key ][1] ); ?></p>
						<table aria-labelledby="sc-<?php echo esc_attr( $key ); ?>">
							<thead><tr>
								<th scope="col"><?php esc_html_e( 'Product', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th>
								<th scope="col" class="sc-num"><?php esc_html_e( 'Square', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th>
								<th scope="col" class="sc-num"><?php esc_html_e( 'Online', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th>
								<th scope="col" class="sc-num"><?php esc_html_e( 'Difference', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></th>
							</tr></thead>
							<tbody>
							<?php
							foreach ( $issues as $issue ) {
								self::row( $issue, isset( $images[ $issue['edit_id'] ] ) ? $images[ $issue['edit_id'] ] : '' );
							}
							?>
							</tbody>
						</table>
						<?php if ( $summary['by_type'][ $key ] > self::SHOW_ROWS ) : ?>
							<p class="sc-more"><?php echo esc_html( sprintf( /* translators: 1: rows shown, 2: total rows. */ __( 'Showing the first %1$s of %2$s. Export the CSV to see them all.', 'shelfagree-stock-check-for-square-and-woocommerce' ), number_format_i18n( self::SHOW_ROWS ), number_format_i18n( $summary['by_type'][ $key ] ) ) ); ?></p>
						<?php endif; ?>
					</section>
				<?php endforeach; ?>
				<p class="sc-none" hidden><?php esc_html_e( 'No products match your search.', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?></p>
			</div>
		</div>
		<?php
	}

	/** Issues by type, at most SHOW_ROWS of each. */
	public static function groups( array $issues ) {
		$groups = array();
		foreach ( $issues as $issue ) {
			if ( ! isset( $groups[ $issue['type'] ] ) || count( $groups[ $issue['type'] ] ) < self::SHOW_ROWS ) {
				$groups[ $issue['type'] ][] = $issue;
			}
		}
		return $groups;
	}

	/** One bar showing how the matched products split up. The numbers are always written out beside it. */
	private static function bar( array $summary, $high ) {
		if ( ! $summary['compared'] ) {
			return;
		}
		$parts = array(
			'agree' => array( $summary['matching'], __( 'agree', 'shelfagree-stock-check-for-square-and-woocommerce' ) ),
			'high'  => array( $high, __( 'to fix now', 'shelfagree-stock-check-for-square-and-woocommerce' ) ),
			'other' => array( $summary['compared'] - $summary['matching'] - $high, __( 'to check', 'shelfagree-stock-check-for-square-and-woocommerce' ) ),
		);
		?>
		<div class="sc-split">
			<p><?php echo esc_html( sprintf( /* translators: %s: number of products. */ _n( '%s product found in both shops', '%s products found in both shops', $summary['compared'], 'shelfagree-stock-check-for-square-and-woocommerce' ), number_format_i18n( $summary['compared'] ) ) ); ?></p>
			<div class="sc-track" aria-hidden="true">
				<?php foreach ( $parts as $key => $part ) : ?>
					<?php if ( $part[0] ) : ?>
						<i class="is-<?php echo esc_attr( $key ); ?>" style="flex-grow:<?php echo (int) $part[0]; ?>"></i>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<ul>
				<?php foreach ( $parts as $key => $part ) : ?>
					<li class="is-<?php echo esc_attr( $key ); ?>"><b><?php echo esc_html( number_format_i18n( $part[0] ) ); ?></b> <?php echo esc_html( $part[1] ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/** Small product pictures, loaded together so a long list does not mean hundreds of queries. */
	private static function images( array $groups ) {
		$ids = array();
		foreach ( $groups as $issues ) {
			foreach ( $issues as $issue ) {
				if ( $issue['edit_id'] ) {
					$ids[ $issue['edit_id'] ] = (int) get_post_thumbnail_id( $issue['edit_id'] );
				}
			}
		}
		$ids = array_filter( $ids );
		_prime_post_caches( array_values( array_unique( $ids ) ), false, true );
		return array_filter(
			array_map(
				static function ( $id ) {
					return wp_get_attachment_image_url( $id, 'thumbnail' );
				},
				$ids
			)
		);
	}

	private static function row( array $issue, $image ) {
		$link = $issue['edit_id'] ? get_edit_post_link( $issue['edit_id'] ) : '';
		$note = $issue['sku'];
		if ( 'both' !== $issue['side'] && in_array( $issue['type'], array( Comparer::DUPLICATE, Comparer::NO_SKU ), true ) ) {
			$side = 'square' === $issue['side'] ? __( 'in Square', 'shelfagree-stock-check-for-square-and-woocommerce' ) : __( 'online', 'shelfagree-stock-check-for-square-and-woocommerce' );
			$note = '' === $note ? $side : $note . ', ' . $side;
		}
		$letter     = wp_html_excerpt( ltrim( $issue['name'], " =\"'(<" ), 1 );
		$difference = self::difference( $issue );
		?>
		<tr class="sc-row">
			<td class="sc-product">
				<?php if ( $image ) : ?>
					<img src="<?php echo esc_url( $image ); ?>" alt="" width="44" height="44" loading="lazy">
				<?php else : ?>
					<span class="sc-letter" aria-hidden="true"><?php echo esc_html( $letter ); ?></span>
				<?php endif; ?>
				<div>
					<?php if ( $link ) : ?>
						<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $issue['name'] ); ?></a>
					<?php else : ?>
						<strong><?php echo esc_html( $issue['name'] ); ?></strong>
					<?php endif; ?>
					<small><?php echo esc_html( $note ); ?></small>
				</div>
			</td>
			<td class="sc-num" data-label="<?php esc_attr_e( 'Square', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>"><?php echo esc_html( self::or_dash( self::square_text( $issue ) ) ); ?></td>
			<td class="sc-num" data-label="<?php esc_attr_e( 'Online', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>"><?php echo esc_html( self::or_dash( self::woo_text( $issue ) ) ); ?></td>
			<td class="sc-num" data-label="<?php esc_attr_e( 'Difference', 'shelfagree-stock-check-for-square-and-woocommerce' ); ?>"><?php echo '' === $difference ? '—' : '<b class="sc-diff">' . esc_html( $difference ) . '</b>'; ?></td>
		</tr>
		<?php
	}

	/** How many more (+) or fewer (−) WooCommerce shows than Square. */
	public static function difference( array $issue ) {
		if ( self::sold_out_by_hand( $issue ) || null === $issue['square_qty'] || null === $issue['woo_qty'] || Comparer::SHARED === $issue['type'] ) {
			return '';
		}
		$difference = (float) $issue['woo_qty'] - (float) $issue['square_qty'];
		if ( abs( $difference ) < 0.00001 ) {
			return '0';
		}
		return ( $difference > 0 ? '+' : '−' ) . self::number( abs( $difference ) );
	}

	private static function or_dash( $text ) {
		return '' === $text ? '—' : $text;
	}
}
