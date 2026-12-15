<?php
namespace MelloDesk\Store\Adapters;

defined( 'ABSPATH' ) || exit;

/** WooCommerce Subscriptions: status, next payment, what is on it. */
class Subscriptions {

	public static function available() {
		return function_exists( 'wcs_get_subscriptions' );
	}

	/** "Visa via Stripe (automatic renewal)", or "Manual renewal" when there's no gateway. */
	private static function payment( $s ) {
		$manual = method_exists( $s, 'is_manual' ) && $s->is_manual();
		$title  = trim( (string) $s->get_payment_method_title() );
		if ( '' === $title ) {
			return $manual ? 'Manual renewal' : 'Automatic renewal';
		}
		return $title . ( $manual ? ' (manual renewal)' : ' (automatic renewal)' );
	}

	public static function for_email( $email ) {
		if ( ! self::available() ) {
			return array();
		}
		$user = get_user_by( 'email', $email );
		$subs = $user ? wcs_get_users_subscriptions( $user->ID ) : array();
		if ( ! $subs && function_exists( 'wc_get_orders' ) ) {
			// Guest or different account email: look by the billing email on the subscription.
			$subs = wc_get_orders( array( 'type' => 'shop_subscription', 'billing_email' => $email, 'limit' => 10, 'status' => 'any' ) );
		}
		$out  = array();
		foreach ( $subs as $s ) {
			$items = array();
			foreach ( $s->get_items() as $i ) {
				$items[] = $i->get_name();
			}
			$date  = function ( $k ) use ( $s ) {
				$v = $s->get_date( $k );
				return $v ? substr( $v, 0, 10 ) : '';
			};
			$renewals = method_exists( $s, 'get_related_orders' ) ? $s->get_related_orders( 'all', 'renewal' ) : array();
			$failed   = 0;
			$last_paid = '';
			foreach ( $renewals as $ro ) {
				$ro = is_object( $ro ) ? $ro : wc_get_order( $ro );
				if ( ! $ro ) {
					continue;
				}
				if ( $ro->get_status() === 'failed' ) {
					$failed++;
				} elseif ( ! $last_paid && $ro->get_date_paid() ) {
					$last_paid = $ro->get_date_paid()->date( 'Y-m-d' );
				}
			}
			$out[] = array(
				'id'             => $s->get_id(),
				'url'            => $s->get_edit_order_url(),
				'parent'         => (int) $s->get_parent_id(),
				'status'         => wcs_get_subscription_status_name( $s->get_status() ),
				'items'          => $items,
				'total'          => \MelloDesk\Crm\Woo::plain( wc_price( $s->get_total(), array( 'currency' => $s->get_currency() ) ) ),
				'billing'        => 'every ' . ( (int) $s->get_billing_interval() > 1 ? $s->get_billing_interval() . ' ' : '' ) . $s->get_billing_period() . ( (int) $s->get_billing_interval() > 1 ? 's' : '' ),
				'payment_method' => self::payment( $s ),
				'started'        => $date( 'start' ),
				'trial_end'      => $date( 'trial_end' ),
				'next_payment'   => $date( 'next_payment' ),
				'last_payment'   => $last_paid ?: $date( 'last_order_date_paid' ),
				'end'            => $date( 'end' ),
				'renewals'       => count( $renewals ),
				'failed_renewals'=> $failed,
				'can_cancel'     => $s->can_be_updated_to( 'cancelled' ),
				'can_pause'      => $s->can_be_updated_to( 'on-hold' ),
				'can_resume'     => $s->can_be_updated_to( 'active' ),
			);
		}
		return $out;
	}

}
