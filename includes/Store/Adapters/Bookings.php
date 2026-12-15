<?php
namespace MelloDesk\Store\Adapters;

defined( 'ABSPATH' ) || exit;

/** WooCommerce Bookings: what is booked and when. */
class Bookings {

	public static function available() {
		return class_exists( 'WC_Booking_Data_Store' );
	}

	public static function for_email( $email ) {
		if ( ! self::available() ) {
			return array();
		}
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array();
		}
		$out = array();
		foreach ( \WC_Booking_Data_Store::get_bookings_for_user( $user->ID, array( 'limit' => 10 ) ) as $b ) {
			$out[] = array(
				'id'      => $b->get_id(),
				'product' => $b->get_product() ? $b->get_product()->get_name() : '',
				'start'   => gmdate( 'Y-m-d H:i', (int) $b->get_start() ),
				'end'     => gmdate( 'Y-m-d H:i', (int) $b->get_end() ),
				'status'  => $b->get_status(),
				'order'   => $b->get_order_id(),
			);
		}
		return $out;
	}
}
