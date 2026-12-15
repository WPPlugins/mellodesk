<?php
namespace MelloDesk\Store;

use MelloDesk\Crm\Woo;

defined( 'ABSPATH' ) || exit;

/** Finding and describing orders, always within what this customer may see. */
class Orders {

	/** An order by its number, only if it belongs to $email. */
	public static function find( $number, $email ) {
		if ( ! Woo::active() ) {
			return null;
		}
		$number = trim( ltrim( (string) $number, '#' ) );
		if ( $number === '' ) {
			return null;
		}
		$order = null;
		if ( ctype_digit( $number ) ) {
			$order = wc_get_order( (int) $number );
		}
		if ( ! $order ) {
			// Sequential order number plugins keep the visible number in meta.
			$found = wc_get_orders( array( 'limit' => 1, 'meta_key' => '_order_number', 'meta_value' => $number, 'type' => 'shop_order' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- custom order numbers (Sequential Order Numbers) are only stored as order meta; one order, limit 1.
			$order = $found[0] ?? null;
		}
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
			return null;
		}
		if ( $email !== null && strtolower( (string) $order->get_billing_email() ) !== strtolower( trim( (string) $email ) ) ) {
			$user = $order->get_user();
			if ( ! $user || strtolower( $user->user_email ) !== strtolower( trim( (string) $email ) ) ) {
				return null;
			}
		}
		return $order;
	}

	public static function latest( $email, $limit = 5 ) {
		if ( ! Woo::active() || ! $email ) {
			return array();
		}
		return wc_get_orders( array( 'billing_email' => $email, 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order' ) );
	}

	public static function is_shipped( \WC_Order $o ) {
		return $o->get_status() === 'completed' || (bool) Adapters\Shipping::tracking( $o );
	}

	public static function needs_shipping( \WC_Order $o ) {
		foreach ( $o->get_items() as $item ) {
			$p = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			if ( $p && $p->needs_shipping() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Plain facts about an order. $full adds things only a verified customer (or the team) may see.
	 */
	public static function describe( \WC_Order $o, $full = true ) {
		$items = array();
		foreach ( $o->get_items() as $item ) {
			$p       = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$items[] = array(
				'name'       => $item->get_name(),
				'qty'        => $item->get_quantity(),
				'product_id' => $item->get_product_id(),
				'kind'       => $p ? ( $p->is_downloadable() ? 'download' : ( $p->is_virtual() ? 'virtual' : 'shipped' ) ) : '',
				'total'      => \MelloDesk\Crm\Woo::plain( wc_price( $item->get_total(), array( 'currency' => $o->get_currency() ) ) ),
			);
		}
		$d = array(
			'number'       => $o->get_order_number(),
			'id'           => $o->get_id(),
			'status'       => wc_get_order_status_name( $o->get_status() ),
			'status_key'   => $o->get_status(),
			'date'         => $o->get_date_created() ? $o->get_date_created()->date( 'Y-m-d H:i' ) : '',
			'paid'         => $o->get_date_paid() ? $o->get_date_paid()->date( 'Y-m-d' ) : '',
			'completed'    => $o->get_date_completed() ? $o->get_date_completed()->date( 'Y-m-d' ) : '',
			'days_in_status' => self::days_in_status( $o ),
			'total'        => \MelloDesk\Crm\Woo::plain( wc_price( $o->get_total(), array( 'currency' => $o->get_currency() ) ) ),
			'items'        => $items,
			'shipping'     => $o->get_shipping_method(),
			'payment'      => $o->get_payment_method_title(),
			'tracking'     => Adapters\Shipping::tracking( $o ),
			'refunded'     => $o->get_total_refunded() > 0 ? \MelloDesk\Crm\Woo::plain( wc_price( $o->get_total_refunded(), array( 'currency' => $o->get_currency() ) ) ) : '',
			'needs_shipping' => self::needs_shipping( $o ),
		);
		$money = function ( $v ) use ( $o ) {
			return \MelloDesk\Crm\Woo::plain( wc_price( $v, array( 'currency' => $o->get_currency() ) ) );
		};
		$d['coupons']  = $o->get_coupon_codes();
		$d['discount'] = (float) $o->get_total_discount() > 0 ? $money( $o->get_total_discount() ) : '';
		$d['shipping_cost'] = $money( $o->get_shipping_total() );
		$d['tax']      = (float) $o->get_total_tax() > 0 ? $money( $o->get_total_tax() ) : '';
		$fees          = array();
		foreach ( $o->get_fees() as $fee ) {
			$fees[] = $fee->get_name() . ': ' . $money( $fee->get_total() );
		}
		if ( $fees ) {
			$d['fees'] = $fees;
		}
		$refunds = array();
		foreach ( $o->get_refunds() as $rf ) {
			$refunds[] = array( 'amount' => $money( $rf->get_amount() ), 'reason' => $rf->get_reason(), 'date' => $rf->get_date_created() ? $rf->get_date_created()->date( 'Y-m-d' ) : '' );
		}
		if ( $refunds ) {
			$d['refunds'] = $refunds;
		}
		if ( $o->get_customer_note() ) {
			$d['customer_note_at_checkout'] = mb_substr( $o->get_customer_note(), 0, 500 );
		}
		if ( $o->get_created_via() ) {
			$d['created_via'] = $o->get_created_via();
		}
		if ( function_exists( 'wcs_order_contains_renewal' ) ) {
			$d['is_renewal'] = wcs_order_contains_renewal( $o );
			$subs            = function_exists( 'wcs_get_subscriptions_for_order' ) ? wcs_get_subscriptions_for_order( $o, array( 'order_type' => 'any' ) ) : array();
			if ( $subs ) {
				$d['subscriptions'] = array_map( function ( $sub ) {
					return '#' . $sub->get_id() . ' (' . wcs_get_subscription_status_name( $sub->get_status() ) . ')';
				}, array_values( $subs ) );
			}
		}
		$notes = array();
		foreach ( wc_get_order_notes( array( 'order_id' => $o->get_id(), 'type' => 'customer', 'limit' => 5 ) ) as $n ) {
			$notes[] = wp_strip_all_tags( $n->content );
		}
		if ( $notes ) {
			$d['notes_to_customer'] = $notes;
		}
		if ( $full ) {
			$d['billing_phone'] = $o->get_billing_phone() ? '…' . substr( preg_replace( '/\D/', '', $o->get_billing_phone() ), -3 ) : '';
			$d['ship_to'] = trim( implode( ', ', array_filter( array( $o->get_shipping_city(), $o->get_shipping_state(), $o->get_shipping_country() ) ) ) );
			$d['downloads'] = Adapters\Downloads::for_order( $o );
		}
		return apply_filters( 'mellodesk_order_facts', $d, $o, $full );
	}

	public static function days_in_status( \WC_Order $o ) {
		$m = $o->get_date_modified() ?: $o->get_date_created();
		return $m ? (int) floor( ( time() - $m->getTimestamp() ) / DAY_IN_SECONDS ) : 0;
	}

	/** One line for prompts and notes. */
	public static function line( array $d ) {
		$items = implode( ', ', array_map( function ( $i ) {
			return $i['name'] . ' × ' . $i['qty'] . ( $i['kind'] ? ' (' . $i['kind'] . ')' : '' );
		}, array_slice( $d['items'], 0, 6 ) ) );
		$s = 'Order #' . $d['number'] . ' · ' . $d['date'] . ' · ' . $d['total'] . ' · status: ' . $d['status'] . ' (' . $d['days_in_status'] . ' days) · ' . $items;
		if ( $d['tracking'] ) {
			$s .= ' · tracking: ' . implode( '; ', array_map( function ( $t ) {
				return trim( $t['provider'] . ' ' . $t['number'] );
			}, $d['tracking'] ) );
		}
		if ( $d['refunded'] ) {
			$s .= ' · refunded: ' . $d['refunded'];
		}
		return $s;
	}
}
