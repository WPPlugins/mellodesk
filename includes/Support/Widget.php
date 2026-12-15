<?php
namespace MelloDesk\Support;

use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/** The help widget on the site: search answers, send a message, or chat live. [mellodesk_widget] puts it on one page only. */
class Widget {

	private static $forced = false;

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_shortcode( 'mellodesk_widget', function () {
			self::$forced = true;
			self::assets();
			return '';
		} );
	}

	public static function should_show() {
		if ( ! Settings::get( 'widget_enabled', 1 ) || is_admin() ) {
			return false;
		}
		$where = Settings::get( 'widget_pages', 'all' );
		if ( $where === 'shortcode' ) {
			return false;
		}
		if ( $where === 'woo' && ! ( function_exists( 'is_woocommerce' ) && ( is_woocommerce() || is_cart() || is_checkout() || is_account_page() ) ) ) {
			return false;
		}
		$path = (string) wp_parse_url( \MelloDesk\Request::uri(), PHP_URL_PATH );
		foreach ( preg_split( '/[\r\n,]+/', (string) Settings::get( 'widget_exclude', '' ) ) as $rule ) {
			$rule = trim( $rule );
			if ( $rule !== '' && fnmatch( $rule, $path ) ) {
				return false;
			}
		}
		return (bool) apply_filters( 'mellodesk_widget_show', true );
	}

	public static function enqueue() {
		if ( self::should_show() ) {
			self::assets();
		}
	}

	public static function assets() {
		if ( wp_script_is( 'mellodesk-widget', 'enqueued' ) ) {
			return;
		}
		$file = MELLODESK_DIR . 'assets/widget/widget.js';
		$ver  = MELLODESK_VERSION . '-' . ( file_exists( $file ) ? filemtime( $file ) : '0' );
		wp_enqueue_script( 'mellodesk-widget', MELLODESK_URL . 'assets/widget/widget.js', array(), $ver, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_localize_script( 'mellodesk-widget', 'MelloDeskWidget', array(
			'root'   => esc_url_raw( rest_url( 'mellodesk/v1/widget' ) ),
			'nonce'  => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'config' => Chat::config(),
			'page'   => array(
				'checkout'  => function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page(),
				'cart'      => function_exists( 'is_cart' ) && is_cart(),
				'product'   => function_exists( 'is_product' ) && is_product(),
				'cart_total'=> function_exists( 'WC' ) && WC()->cart ? (float) WC()->cart->get_cart_contents_total() : 0,
			),
		) );
	}
}
