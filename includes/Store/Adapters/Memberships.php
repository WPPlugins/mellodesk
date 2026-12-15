<?php
namespace MelloDesk\Store\Adapters;

defined( 'ABSPATH' ) || exit;

/** WooCommerce Memberships: plan and status. */
class Memberships {

	public static function available() {
		return function_exists( 'wc_memberships_get_user_memberships' );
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
		foreach ( wc_memberships_get_user_memberships( $user->ID ) as $m ) {
			$plan  = $m->get_plan();
			$out[] = array(
				'plan'    => $plan ? $plan->get_name() : '',
				'status'  => $m->get_status(),
				'since'   => $m->get_start_date( 'Y-m-d' ),
				'expires' => $m->get_end_date( 'Y-m-d' ) ?: 'never',
			);
		}
		return $out;
	}
}
