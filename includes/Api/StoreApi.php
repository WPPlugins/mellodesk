<?php
namespace MelloDesk\Api;

use MelloDesk\Crm\Woo;
use MelloDesk\Store\Orders;
use MelloDesk\Store\Adapters;

defined( 'ABSPATH' ) || exit;

/** The customer's WooCommerce side, shown next to a conversation (read only: changes are made on the order screen). */
class StoreApi extends Base {

	public static function routes() {
		self::route( 'GET', '/store/customer', array( __CLASS__, 'customer' ), 'support' );
	}

	/** Everything live about a customer's store side, with the actions each order allows. */
	public static function customer( \WP_REST_Request $r ) {
		$email = sanitize_email( (string) $r->get_param( 'email' ) );
		if ( ! Woo::active() || ! $email ) {
			return array( 'woo' => Woo::active(), 'orders' => array() );
		}
		$orders = array();
		foreach ( Orders::latest( $email, 6 ) as $o ) {
			$d             = Orders::describe( $o, true );
			$d['url']      = $o->get_edit_order_url();
			$d['licenses'] = Adapters\Licenses::for_order( $o );
			foreach ( $d['downloads'] as &$dl ) {
				unset( $dl['url'] );
			}
			unset( $dl );
			$orders[] = $d;
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return array(
			'woo'           => true,
			// Changes are made on the WooCommerce order screen; people without access only get read-only details here.
			'can_edit'      => current_user_can( 'edit_shop_orders' ),
			'orders'        => $orders,
			'all_url'       => $hpos ? admin_url( 'admin.php?page=wc-orders&s=' . rawurlencode( $email ) ) : admin_url( 'edit.php?post_type=shop_order&s=' . rawurlencode( $email ) ),
			'subscriptions' => Adapters\Subscriptions::for_email( $email ),
			'bookings'      => Adapters\Bookings::for_email( $email ),
			'memberships'   => Adapters\Memberships::for_email( $email ),
		);
	}
}
