<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Crm\Contacts;
use MelloDesk\Crm\Woo;

defined( 'ABSPATH' ) || exit;

/** What we know about the customer, as plain lines for the AI and as data for the side panel. Only our own facts. */
class Context {

	public static function for_ticket( $t ) {
		global $wpdb;
		$c = $t->contact_id ? Contacts::get( $t->contact_id ) : null;
		if ( ! $c ) {
			return array( 'lines' => array( 'We have no customer record for ' . $t->email . '. Treat them as a new visitor.' ), 'panel' => array( 'known' => false, 'orders' => array(), 'past' => array() ) );
		}
		$orders = Woo::orders_for( $c->email, 5 );
		// Anything still waiting on us (open / pending, or a live chat) first, then the most recent.
		$past   = $wpdb->get_results( $wpdb->prepare( "SELECT id, number, is_chat, subject, status, channel, chat_state, created_at, last_activity_at FROM %i WHERE contact_id = %d AND id <> %d AND status <> 'spam' ORDER BY ( status IN ('open','pending') OR chat_state = 'live' ) DESC, id DESC LIMIT 8", Db::t( 'tickets' ), $c->id, $t->id ) );

		$lines   = array();
		$lines[] = 'Name: ' . ( Contacts::name( $c ) ) . ' · Email: ' . $c->email . ( $c->company ? ' · Company: ' . $c->company : '' ) . ( $c->country ? ' · Country: ' . $c->country : '' );
		$lines[] = 'Customer since: ' . ( $c->first_order_at ? substr( $c->first_order_at, 0, 10 ) : substr( $c->created_at, 0, 10 ) ) . ' · Orders: ' . (int) $c->orders_count . ' · Total spent: ' . Woo::money( $c->total_spent ) . ( $c->vip ? ' · VIP customer' : '' );
		$tags    = Contacts::tags_of( $c->id );
		if ( $tags ) {
			$lines[] = 'Customer tags: ' . implode( ', ', $tags );
		}
		foreach ( $orders as $o ) {
			$lines[] = 'Order #' . $o['number'] . ' · ' . $o['date'] . ' · ' . $o['total'] . ' · status: ' . $o['status'] . ' · ' . implode( ', ', array_slice( $o['items'], 0, 5 ) ) . ( $o['tracking'] ? ' · tracking: ' . $o['tracking'] : '' );
		}
		foreach ( $past as $p ) {
			$lines[] = 'Earlier ticket #' . $p->id . ' (' . $p->status . ', ' . substr( $p->created_at, 0, 10 ) . '): ' . $p->subject;
		}
		if ( $c->happiness !== null ) {
			$lines[] = 'Last happiness answer: ' . $c->happiness . '/3';
		}
		return array(
			'lines' => $lines,
			'panel' => array( 'known' => true, 'contact' => $c, 'orders' => $orders, 'past' => $past ),
		);
	}

	/** Find or create the customer for an email. */
	public static function contact_for( $email, $name ) {
		$c = Contacts::by_email( $email );
		if ( $c ) {
			return $c;
		}
		$parts = array_pad( explode( ' ', trim( (string) $name ), 2 ), 2, '' );
		Contacts::$quiet = true;
		$id    = Contacts::upsert( array( 'email' => $email, 'first_name' => $parts[0], 'last_name' => $parts[1] ), 'subscribed', 'support' );
		Contacts::$quiet = false;
		return $id ? Contacts::get( $id ) : null;
	}
}
