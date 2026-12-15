<?php
namespace MelloDesk\Crm;

use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Queue;

defined( 'ABSPATH' ) || exit;

/** WooCommerce: customers and orders flow into the CRM; the conversation sidebar shows their orders. */
class Woo {

	const OPTIN_FIELD = 'mellodesk/optin';

	public static function active() {
		return class_exists( 'WooCommerce' );
	}

	public static function hooks() {
		if ( ! self::active() || ! Settings::get( 'woo_sync', 1 ) ) {
			return;
		}
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'order_paid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'order_paid' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'order_refunded' ), 20, 2 );

	}

	/** A paid order: update the person, their totals, the timeline, and start automations. */
	public static function order_paid( $order_id, $silent = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( '_mellodesk_counted' ) ) {
			return;
		}
		$email = $order->get_billing_email();
		if ( ! $email ) {
			return;
		}
		$id = Contacts::upsert( array(
			'email'      => $email,
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'phone'      => $order->get_billing_phone(),
			'company'    => $order->get_billing_company(),
			'city'       => $order->get_billing_city(),
			'country'    => $order->get_billing_country(),
			'wp_user_id' => $order->get_customer_id(),
		), 'subscribed', 'woocommerce' );
		if ( ! $id ) {
			return;
		}
		$c       = Contacts::get( $id );
		$total   = (float) $order->get_total();
		$created = $order->get_date_created() ? gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ) : Db::now();
		$first   = $c->first_order_at && $c->first_order_at < $created ? $c->first_order_at : $created;
		$last    = $c->last_order_at && $c->last_order_at > $created ? $c->last_order_at : $created;
		Contacts::set_order_stats( $id, (float) $c->total_spent + $total, (int) $c->orders_count + 1, $first, $last );

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name();
		}
		$order->update_meta_data( '_mellodesk_counted', 1 );
		$order->save_meta_data();

		global $wpdb;
		$wpdb->insert( Db::t( 'activities' ), array(
			'contact_id' => $id,
			'type'       => 'order',
			'title'      => mb_substr( 'Order #' . $order->get_order_number() . ': ' . implode( ', ', $items ) . ' (' . self::money( $total ) . ')', 0, 250 ),
			'meta'       => Db::json( array( 'order_id' => $order->get_id() ) ),
			'created_at' => $created,
		) );

		if ( (float) Settings::get( 'vip_spent', 500 ) > 0 && (float) $c->total_spent + $total >= (float) Settings::get( 'vip_spent', 500 ) && ! $c->vip ) {
			Contacts::update( $id, array( 'vip' => 1 ) );
		}
	}

	public static function order_refunded( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund || ! $order->get_meta( '_mellodesk_counted' ) ) {
			return;
		}
		$c = Contacts::by_email( $order->get_billing_email() );
		if ( ! $c ) {
			return;
		}
		$amount = abs( (float) $refund->get_amount() );
		Contacts::update( $c->id, array( 'total_spent' => max( 0, (float) $c->total_spent - $amount ) ) );
		Contacts::log( $c->id, 'order', 'Refund on order #' . $order->get_order_number() . ' (' . self::money( $amount ) . ')' );
	}

	/** Bring in existing customers and orders, 100 orders per background job. */
	/**
	 * First run on a store that already has orders: count past orders once, in the
	 * background, so customer cards (and the AI) don't say "0 orders" for loyal buyers.
	 * Orders already counted are skipped, so this never double-counts.
	 */
	public static function maybe_backfill() {
		if ( ! self::active() || get_option( 'mellodesk_woo_backfill_started' ) || get_option( 'mellodesk_woo_backfill_finished' ) ) {
			return;
		}
		add_option( 'mellodesk_woo_backfill_started', time(), '', 'no' );
		update_option( 'mellodesk_woo_backfill_done', 0, false );
		Queue::now( 'mellodesk_woo_backfill', array( 1 ) );
	}

	public static function backfill( $page = 1 ) {
		if ( ! self::active() ) {
			return;
		}
		$page   = max( 1, (int) $page );
		$orders = wc_get_orders( array(
			'status'  => array( 'wc-processing', 'wc-completed' ),
			'limit'   => 100,
			'paged'   => $page,
			'orderby' => 'date',
			'order'   => 'ASC',
			'return'  => 'ids',
			'type'    => 'shop_order',
		) );
		Contacts::$quiet = true;
		foreach ( $orders as $oid ) {
			self::order_paid( $oid, true );
		}
		Contacts::$quiet = false;
		$done = (int) get_option( 'mellodesk_woo_backfill_done', 0 ) + count( $orders );
		update_option( 'mellodesk_woo_backfill_done', $done, false );
		if ( count( $orders ) === 100 ) {
			Queue::now( 'mellodesk_woo_backfill', array( $page + 1 ) );
		} else {
			update_option( 'mellodesk_woo_backfill_finished', time(), false );
		}
	}

	/** Last orders of a person, for the support panel and the AI. */
	public static function orders_for( $email, $limit = 5 ) {
		if ( ! self::active() || ! $email ) {
			return array();
		}
		$out = array();
		foreach ( wc_get_orders( array( 'billing_email' => $email, 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order' ) ) as $o ) {
			$items = array();
			foreach ( $o->get_items() as $i ) {
				$items[] = $i->get_name() . ' × ' . $i->get_quantity();
			}
			$out[] = array(
				'id'       => $o->get_id(),
				'number'   => $o->get_order_number(),
				'date'     => $o->get_date_created() ? $o->get_date_created()->date_i18n( get_option( 'date_format' ) ) : '',
				'status'   => wc_get_order_status_name( $o->get_status() ),
				'total'    => \MelloDesk\Crm\Woo::plain( wc_price( $o->get_total(), array( 'currency' => $o->get_currency() ) ) ),
				'items'    => $items,
				'tracking' => $o->get_meta( '_tracking_number' ),
				'url'      => $o->get_edit_order_url(),
			);
		}
		return $out;
	}

	/** wc_price() HTML → plain text with real characters (৳, €, …) and normal spaces. */
	public static function plain( $html ) {
		return trim( str_replace( "\xC2\xA0", ' ', html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	public static function money( $v ) {
		if ( function_exists( 'wc_price' ) ) {
			return self::plain( wc_price( (float) $v ) );
		}
		return number_format_i18n( (float) $v, 2 );
	}
}
