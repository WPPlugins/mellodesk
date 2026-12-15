<?php
namespace MelloDesk\Store;

use MelloDesk\Db;
use MelloDesk\Rest;
use MelloDesk\Settings;
use MelloDesk\Support\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * "Track my order" in the help widget: the visitor proves the order is theirs (order number + email,
 * the same check WooCommerce's own order tracking uses) and sees its status, tracking and downloads.
 */
class SelfService {

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		// Order lookup is public on purpose (guests check an order with its number and email, like
		// WooCommerce's own order tracking). Viewing an order needs the signed token from that lookup.
		$r = function ( $method, $path, $cb, $perm = '__return_true' ) {
			register_rest_route( Rest::NS, '/widget' . $path, array(
				'methods'             => $method,
				'callback'            => function ( \WP_REST_Request $req ) use ( $cb ) {
					try {
						return rest_ensure_response( call_user_func( array( __CLASS__, $cb ), $req ) );
					} catch ( \RuntimeException $e ) {
						return new \WP_Error( 'mellodesk_widget', $e->getMessage(), array( 'status' => 400 ) );
					}
				},
				'permission_callback' => $perm,
			) );
		};
		$r( 'POST', '/order/lookup', 'lookup' );
		$r( 'GET', '/order', 'show', function ( \WP_REST_Request $req ) {
			try {
				self::from_token( $req->get_param( 'token' ) );
				return true;
			} catch ( \RuntimeException $e ) {
				return new \WP_Error( 'mellodesk_order', $e->getMessage(), array( 'status' => 403 ) );
			}
		} );
	}

	/* ---------- Token: proves the visitor checked the order ---------- */

	public static function token( \WC_Order $o ) {
		$exp = time() + 2 * HOUR_IN_SECONDS;
		$raw = $o->get_id() . '.' . $exp;
		return $raw . '.' . Db::sign( 'order|' . $raw, 24 );
	}

	private static function from_token( $token ) {
		$p = explode( '.', (string) $token );
		if ( count( $p ) !== 3 || (int) $p[1] < time() || ! hash_equals( Db::sign( 'order|' . $p[0] . '.' . $p[1], 24 ), $p[2] ) ) {
			throw new \RuntimeException( 'Please look up your order again.' );
		}
		$o = wc_get_order( (int) $p[0] );
		if ( ! $o ) {
			throw new \RuntimeException( 'Order not found.' );
		}
		return $o;
	}

	public static function lookup( \WP_REST_Request $r ) {
		if ( ! class_exists( 'WooCommerce' ) || ! Settings::get( 'self_track', 1 ) ) {
			throw new \RuntimeException( 'Order tracking is not available.' );
		}
		if ( trim( (string) $r->get_param( 'website' ) ) !== '' ) {
			throw new \RuntimeException( 'Please try again.' );
		}
		Chat::limit( 'orderlookup', 8, 10 );
		$email = sanitize_email( (string) $r->get_param( 'email' ) );
		$num   = sanitize_text_field( (string) $r->get_param( 'number' ) );
		$o     = is_email( $email ) && $num !== '' ? Orders::find( $num, $email ) : null;
		if ( ! $o ) {
			throw new \RuntimeException( 'We could not find that order. Check the order number and use the email you ordered with.' );
		}
		return array( 'token' => self::token( $o ), 'order' => self::view( $o ) );
	}

	public static function show( \WP_REST_Request $r ) {
		$o = self::from_token( $r->get_param( 'token' ) );
		return array( 'order' => self::view( $o ) );
	}

	/** What the customer sees, and which buttons they get. */
	public static function view( \WC_Order $o ) {
		$d     = Orders::describe( $o, true );
		$st    = $o->get_status();
		$steps = array(
			array( 'key' => 'placed', 'label' => 'Ordered', 'done' => true, 'date' => $d['date'] ),
			array( 'key' => 'paid', 'label' => 'Paid', 'done' => (bool) $d['paid'] || in_array( $st, array( 'processing', 'completed' ), true ), 'date' => $d['paid'] ),
		);
		if ( $d['needs_shipping'] ) {
			$steps[] = array( 'key' => 'shipped', 'label' => 'Shipped', 'done' => (bool) $d['tracking'] || $st === 'completed', 'date' => $d['tracking'][0]['date'] ?? '' );
		}
		$steps[] = array( 'key' => 'done', 'label' => $d['needs_shipping'] ? 'Delivered / complete' : 'Complete', 'done' => $st === 'completed', 'date' => $d['completed'] );
		// Payment and download links only for the signed-in customer who owns the order. A visitor who only
		// typed the order number and email sees the status; the links stay in their emails and My Account.
		$owner     = self::is_owner( $o );
		$downloads = array();
		foreach ( (array) ( $d['downloads'] ?? array() ) as $dl ) {
			if ( empty( $dl['product'] ) ) {
				continue;
			}
			$downloads[] = array( 'product' => $dl['product'], 'file' => $dl['file'], 'remaining' => $dl['remaining'], 'expires' => $dl['expires'], 'expired' => $dl['expired'], 'url' => $owner && Settings::get( 'self_download_links', 1 ) && ! $dl['expired'] && $dl['paid'] ? $dl['url'] : '' );
		}
		return array(
			'number'    => $d['number'],
			'status'    => $d['status'],
			'status_key'=> $st,
			'date'      => $d['date'],
			'total'     => $d['total'],
			'items'     => array_map( function ( $i ) {
				return array( 'name' => $i['name'], 'qty' => $i['qty'] );
			}, $d['items'] ),
			'tracking'  => $d['tracking'],
			'steps'     => in_array( $st, array( 'cancelled', 'refunded', 'failed' ), true ) ? array() : $steps,
			'notes'     => $d['notes_to_customer'] ?? array(),
			'refunded'  => $d['refunded'],
			'downloads' => $downloads,
			'pay_url'   => $owner && $o->needs_payment() ? $o->get_checkout_payment_url() : '',
			'signed_in' => $owner,
			'actions'   => self::allowed( $o ),
		);
	}

	/** True when the signed-in user is the customer on this order. */
	public static function is_owner( \WC_Order $o ) {
		$uid = get_current_user_id();
		return $uid > 0 && (int) $o->get_customer_id() === $uid;
	}

	/** Order changes from the widget (cancel, address, downloads) are not part of this version. */
	public static function allowed( \WC_Order $o ) {
		return array();
	}

}
