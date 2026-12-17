<?php
namespace MelloDesk\Admin;

use MelloDesk\Plugin;
use MelloDesk\Api\SystemApi;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * The admin is one React app (assets/app). Every WordPress menu item opens the same app on its own route,
 * so links like page=mellodesk&ticket=5 open the right screen.
 */
class Menu {

	/** WordPress page slug => app route. */
	const PAGES = array(
		'mellodesk'           => array( '/conversations', 'Inbox', 'support' ),
		'mellodesk-customers' => array( '/customers', 'Customers', 'support' ),
		'mellodesk-docs'      => array( '/docs', 'Help docs', 'support' ),
		'mellodesk-reports'   => array( '/reports', 'Reports', 'support' ),
		'mellodesk-settings'  => array( '/settings', 'Settings', 'manage' ),
	);

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MELLODESK_FILE ), function ( $links ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=mellodesk-settings' ) ) . '">Settings</a>' );
			return $links;
		} );
	}

	private static function is_ours() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: only picks which screen or message to show, changes nothing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return isset( self::PAGES[ $page ] ) ? $page : null;
	}

	/** Full screen (WordPress menu and toolbar hidden) is each person's choice; off until they turn it on. */
	public static function fullscreen( $user_id = null ) {
		return get_user_meta( $user_id ?: get_current_user_id(), 'mellodesk_fullscreen', true ) === 'yes';
	}

	public static function body_class( $classes ) {
		if ( ! self::is_ours() ) {
			return $classes;
		}
		return $classes . ' mellodesk-app-screen' . ( self::fullscreen() ? ' mellodesk-fullscreen' : '' );
	}

	public static function menu() {
		if ( ! Plugin::can( 'support' ) ) {
			return;
		}
		$open  = Tickets::count_folder( 'unassigned' ) + Tickets::count_folder( 'mine' );
		$first = 'mellodesk';
		$icon  = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a7aaad" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- inline SVG menu icon as a data URI, as WordPress expects.
		add_menu_page( 'Mello Desk', 'Mello Desk', 'read', $first, array( __CLASS__, 'render' ), $icon, 26 );
		foreach ( self::PAGES as $slug => $p ) {
			if ( ! Plugin::can( $p[2] ) ) {
				continue;
			}
			$label = $p[1];
			if ( $slug === 'mellodesk' && $open ) {
				$label .= ' <span class="awaiting-mod">' . (int) $open . '</span>';
			}
			add_submenu_page( $first, $p[1] . ' – Mello Desk', $label, 'read', $slug, array( __CLASS__, 'render' ) );
		}
	}

	/** Route the app opens on, including old ?ticket=5 style links. */
	private static function start_route( $slug ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: only picks which screen or message to show, changes nothing.
		$id = function ( $k ) {
			return isset( $_GET[ $k ] ) ? absint( wp_unslash( $_GET[ $k ] ) ) : 0;
		};
		if ( $id( 'ticket' ) ) {
			return '/conversations/' . $id( 'ticket' );
		}
		if ( $slug === 'mellodesk-settings' && isset( $_GET['tab'] ) ) {
			return '/settings/' . sanitize_key( wp_unslash( $_GET['tab'] ) );
		}
		// phpcs:enable
		return self::PAGES[ $slug ][0];
	}

	public static function render() {
		$slug = self::is_ours() ?: 'mellodesk';
		echo '<div id="mellodesk-app" data-route="' . esc_attr( self::start_route( $slug ) ) . '"><div class="mellodesk-boot"><div class="mellodesk-boot-spin"></div></div></div>';
		echo '<noscript>Mello Desk needs JavaScript.</noscript>';
	}

	public static function assets() {
		if ( ! self::is_ours() ) {
			return;
		}
		$dir = MELLODESK_DIR . 'assets/app/';
		$ver = MELLODESK_VERSION . '-' . ( file_exists( $dir . 'app.js' ) ? filemtime( $dir . 'app.js' ) : '0' );
		// Plus Jakarta Sans (SIL OFL), bundled: no calls to Google Fonts.
		wp_enqueue_style( 'mellodesk-fonts', MELLODESK_URL . 'assets/fonts/fonts.css', array(), MELLODESK_VERSION );
		wp_enqueue_style( 'mellodesk-app', MELLODESK_URL . 'assets/app/app.css', array( 'mellodesk-fonts' ), $ver );
		// React is WordPress's own copy (wp-includes/js/dist/vendor), shared with the block editor.
		wp_enqueue_script( 'mellodesk-app', MELLODESK_URL . 'assets/app/app.js', array( 'react', 'react-dom', 'react-jsx-runtime', 'wp-i18n' ), $ver, true );
		wp_set_script_translations( 'mellodesk-app', 'mellodesk' ); // screens built from 1.2.0 on use wp.i18n (app-src/src/lib/i18n.js)
		wp_localize_script( 'mellodesk-app', 'MelloDesk', array(
			'root'  => esc_url_raw( rest_url( 'mellodesk/v1/admin' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'boot'  => SystemApi::boot(),
			'pageUrl'   => admin_url( 'admin.php' ),
			'assets'    => MELLODESK_URL . 'assets/app/',
		) );
	}
}
