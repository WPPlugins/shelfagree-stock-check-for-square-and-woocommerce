<?php
/**
 * Plugin Name:       Shelfagree – Stock Check for Square and WooCommerce
 * Description:       Finds stock differences between Square and WooCommerce. It only reads: it never changes stock in either shop.
 * Version:           0.1.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            TokenRunway
 * Author URI:        https://tokenrunway.dev
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shelfagree-stock-check-for-square-and-woocommerce
 * WC tested up to:   11.4
 *
 * Not affiliated with or endorsed by Square or WooCommerce.
 *
 * @package Shelfagree
 */

defined( 'ABSPATH' ) || exit;

define( 'SHELFAGREE_FILE', __FILE__ );
define( 'SHELFAGREE_VERSION', '0.1.0' );

require_once __DIR__ . '/includes/class-square-exception.php';
require_once __DIR__ . '/includes/class-square-client.php';
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-woo-source.php';
require_once __DIR__ . '/includes/class-comparer.php';
require_once __DIR__ . '/includes/class-admin-page.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SHELFAGREE_FILE, true );
		}
	}
);

add_action( \Shelfagree\Connection::HOOK, array( '\Shelfagree\Connection', 'keep' ) );
register_activation_hook( __FILE__, array( '\Shelfagree\Connection', 'schedule' ) );
register_deactivation_hook( __FILE__, array( '\Shelfagree\Connection', 'unschedule' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( is_admin() && class_exists( 'WooCommerce' ) ) {
			\Shelfagree\Admin_Page::register();
		}
	}
);
