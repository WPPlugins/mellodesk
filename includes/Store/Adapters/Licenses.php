<?php
namespace MelloDesk\Store\Adapters;

defined( 'ABSPATH' ) || exit;

/**
 * Software licenses from "License Manager for WooCommerce" (and any plugin that answers the
 * mellodesk_order_licenses filter). Keys are never shown whole to the AI: last 4 characters only.
 */
class Licenses {

	public static function available() {
		return defined( 'LMFWC_VERSION' ) || class_exists( '\LicenseManagerForWooCommerce\Main' ) || has_filter( 'mellodesk_order_licenses' );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lmfwc_licenses';
	}

	private static function has_table() {
		global $wpdb;
		static $ok = null;
		if ( $ok === null ) {
			$ok = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) );
		}
		return $ok;
	}

	const STATUS = array( 1 => 'sold', 2 => 'delivered', 3 => 'active', 4 => 'inactive', 5 => 'disabled' );

	/** [ [product, key_end, status, expires, activations, max] ] */
	public static function for_order( \WC_Order $o ) {
		global $wpdb;
		$out = array();
		if ( self::has_table() ) {
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, product_id, license_key, expires_at, times_activated, times_activated_max, status FROM %i WHERE order_id = %d', self::table(), $o->get_id() ) ) as $l ) {
				$key   = function_exists( 'lmfwc_decrypt' ) ? (string) lmfwc_decrypt( $l->license_key ) : '';
				$out[] = array(
					'id'          => (int) $l->id,
					'product'     => get_the_title( $l->product_id ),
					'key_end'     => $key !== '' ? '…' . substr( $key, -4 ) : '(hidden)',
					'status'      => self::STATUS[ (int) $l->status ] ?? (string) $l->status,
					'expires'     => $l->expires_at ? substr( $l->expires_at, 0, 10 ) : 'never',
					'expired'     => $l->expires_at && strtotime( $l->expires_at ) < time(),
					'activations' => (int) $l->times_activated,
					'max'         => $l->times_activated_max === null ? 'unlimited' : (int) $l->times_activated_max,
				);
			}
		}
		return apply_filters( 'mellodesk_order_licenses', $out, $o );
	}

	public static function for_email( $email ) {
		$out = array();
		foreach ( \MelloDesk\Store\Orders::latest( $email, 10 ) as $o ) {
			foreach ( self::for_order( $o ) as $l ) {
				$l['order'] = $o->get_order_number();
				$out[]      = $l;
			}
		}
		return $out;
	}


}
