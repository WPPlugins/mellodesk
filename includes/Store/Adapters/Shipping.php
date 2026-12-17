<?php
namespace MelloDesk\Store\Adapters;

defined( 'ABSPATH' ) || exit;

/** Physical goods: tracking numbers from the common tracking plugins, or plain order meta. */
class Shipping {

	/** [ [provider, number, url, date] ] */
	public static function tracking( \WC_Order $o ) {
		$out   = array();
		$items = $o->get_meta( '_wc_shipment_tracking_items' );
		foreach ( is_array( $items ) ? $items : array() as $i ) {
			$provider = $i['custom_tracking_provider'] ?? '' ?: ( $i['tracking_provider'] ?? '' );
			$url      = $i['custom_tracking_link'] ?? '';
			$out[] = array(
				'provider' => (string) $provider,
				'number'   => (string) ( $i['tracking_number'] ?? '' ),
				'url'      => esc_url_raw( (string) $url ),
				'date'     => isset( $i['date_shipped'] ) && is_numeric( $i['date_shipped'] ) ? gmdate( 'Y-m-d', (int) $i['date_shipped'] ) : '',
			);
		}
		if ( ! $out && $o->get_meta( '_tracking_number' ) ) {
			$out[] = array( 'provider' => (string) $o->get_meta( '_tracking_provider' ), 'number' => (string) $o->get_meta( '_tracking_number' ), 'url' => esc_url_raw( (string) $o->get_meta( '_tracking_url' ) ), 'date' => '' );
		}
		return apply_filters( 'mellodesk_order_tracking', array_values( array_filter( $out, function ( $t ) {
			return $t['number'] !== '';
		} ) ), $o );
	}
}
