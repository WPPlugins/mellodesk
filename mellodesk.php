<?php
/**
 * Plugin Name:       MelloDesk – AI Support: Live Chat, Tickets & Help Desk for WooCommerce
 * Description:       Answer every WooCommerce customer faster. AI help desk with live chat, support tickets and AI reply drafts that read the order.
 * Version:           1.3.0
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:            Toufiq Abedin
 * Author URI:        https://profiles.wordpress.org/toufiqabedin/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mellodesk
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'MELLODESK_VERSION', '1.3.0' );
define( 'MELLODESK_DB_VERSION', '4' );
define( 'MELLODESK_FILE', __FILE__ );
define( 'MELLODESK_DIR', plugin_dir_path( __FILE__ ) );
define( 'MELLODESK_URL', plugin_dir_url( __FILE__ ) );

// Action Scheduler runs the background work (mailbox checks, imports, hourly tasks).
// If WooCommerce or another plugin ships a newer copy, Action Scheduler picks the newest one by itself.
require_once MELLODESK_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

spl_autoload_register( function ( $class ) {
	if ( strpos( $class, 'MelloDesk\\' ) !== 0 ) {
		return;
	}
	$path = MELLODESK_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( 'MelloDesk\\' ) ) ) . '.php';
	if ( is_readable( $path ) ) {
		require_once $path;
	}
} );

register_activation_hook( __FILE__, array( 'MelloDesk\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'MelloDesk\\Install', 'deactivate' ) );

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', array( 'MelloDesk\\Plugin', 'boot' ) );
