<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/** Every way a customer reaches us ends here: email, the website form, the API. */
class Inbox {

	/** @param array $in email, name, subject, body, channel, message_id, in_reply_to, references[], to[], order_ref, attachments[], page_url, chat */
	public static function receive( array $in ) {
		global $wpdb;
		$email = strtolower( trim( (string) ( $in['email'] ?? '' ) ) );
		$body  = Mime::strip_quoted( (string) ( $in['body'] ?? '' ) );
		if ( trim( $body ) === '' && ! empty( $in['email_files'] ) ) {
			$body = '(The customer sent ' . count( $in['email_files'] ) . ' file' . ( count( $in['email_files'] ) > 1 ? 's' : '' ) . ' without a message.)';
		}
		if ( ! is_email( $email ) || trim( $body ) === '' ) {
			return null;
		}
		if ( $email === strtolower( Settings::get( 'support_from_email' ) ) || preg_match( '/^(mailer-daemon|postmaster|no-?reply|bounce)/', $email ) ) {
			return null; // our own mail or a robot: never answer it (no mail loops)
		}
		$mid = self::id( $in['message_id'] ?? null );
		$m   = Db::t( 'ticket_messages' );
		if ( $mid ) {
			$tid = $wpdb->get_var( $wpdb->prepare( 'SELECT ticket_id FROM %i WHERE message_id = %s LIMIT 1', $m, $mid ) );
			if ( $tid ) {
				return Tickets::get( $tid ); // same email delivered twice
			}
		}
		$t       = empty( $in['force_new'] ) ? self::find( $email, $in ) : null;
		$cc      = self::others( $email, (array) ( $in['cc'] ?? array() ) );
		$files   = (array) ( $in['attachments'] ?? array() );
		$skipped = array();
		if ( ! empty( $in['email_files'] ) ) {
			$files = array_merge( $files, Uploads::from_email( (array) $in['email_files'], $skipped ) );
		}
		if ( ! $t ) {
			$contact = Context::contact_for( $email, $in['name'] ?? null );
			$subject = trim( (string) ( $in['subject'] ?? '' ) ) ?: mb_substr( preg_replace( '/\s+/', ' ', $body ), 0, 80 );
			$subject = trim( preg_replace( '/\s*\[(?:(?:ticket|chat)\s+)?#\d+\]\s*/i', ' ', $subject ) );
			$id      = Tickets::create( array(
				'subject'    => mb_substr( sanitize_text_field( $subject ), 0, 190 ),
				'email'      => $email,
				'name'       => mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 150 ) ?: ( $contact ? trim( $contact->first_name . ' ' . $contact->last_name ) : null ),
				'contact_id' => $contact ? $contact->id : null,
				'channel'    => sanitize_key( $in['channel'] ?? 'email' ),
				'order_ref'  => ! empty( $in['order_ref'] ) ? mb_substr( sanitize_text_field( $in['order_ref'] ), 0, 100 ) : null,
				'page_url'   => ! empty( $in['page_url'] ) ? mb_substr( esc_url_raw( $in['page_url'] ), 0, 250 ) : null,
				'chat_state' => ( $in['channel'] ?? '' ) === 'chat' ? 'live' : null,
				'identity'   => self::identity( $in ),
				'customer_user_id' => self::owner( $email, $in ),
				'visitor_seen_at' => ( $in['channel'] ?? '' ) === 'chat' ? Db::now() : null,
				'priority'   => self::vip( $contact ) ? 'high' : 'normal',
				'status'     => $contact && $contact->status === 'blocked' ? 'spam' : 'open',
				'cc'         => $cc ? implode( ',', $cc ) : null,
			) );
			Desk::customer_wrote( Tickets::get( $id ), mb_substr( $body, 0, 20000 ), $mid, true, $files );
		} else {
			if ( $t->channel === 'chat' && ( $in['channel'] ?? 'email' ) !== 'chat' ) {
				// Mail (or any other channel) joined a chat: from now on it continues by email, and the
				// visitor's chat key is closed, because the chat email was never verified.
				Chat::close_key( $t );
				if ( $t->chat_state !== 'live' ) {
					Tickets::save( $t->id, array( 'chat_state' => 'email' ) ); // they answered a chat by email: it moves to the inbox
				}
				$t = Tickets::get( $t->id );
			}
			if ( $t->customer_user_id && self::owner( $t->email, $in ) !== (int) $t->customer_user_id ) {
				// Someone other than the account that opened it wrote into this thread (by email, or another
				// login): it leaves that account's My Account list, so an account email can't be used to read mail.
				Tickets::save( $t->id, array( 'customer_user_id' => null ) );
				$t = Tickets::get( $t->id );
			}
			if ( $cc ) { // people the customer added to the thread stay on it
				$keep = array_values( array_unique( array_merge( self::cc_list( $t ), $cc ) ) );
				Tickets::save( $t->id, array( 'cc' => implode( ',', array_slice( $keep, 0, 10 ) ) ) );
			}
			Desk::customer_wrote( $t, mb_substr( $body, 0, 20000 ), $mid, false, $files );
		}
		$out = Tickets::get( $t ? $t->id : $id );
		if ( $skipped && $out ) {
			Desk::system( $out, 'Not saved from the email: ' . implode( ', ', $skipped ) . '. Ask the customer for another way to send them.' );
		}
		return $out;
	}

	/** Big spenders get high priority from the start. */
	private static function vip( $c ) {
		return $c && ( $c->vip || ( (float) Settings::get( 'vip_spent', 500 ) > 0 && (float) $c->total_spent >= (float) Settings::get( 'vip_spent', 500 ) ) );
	}

	/** Address token first, then email threading, then [#123] in the subject. */
	private static function find( $email, array $in ) {
		global $wpdb;
		foreach ( (array) ( $in['to'] ?? array() ) as $to ) {
			if ( preg_match( '/\+([a-z0-9]{16})@/i', (string) $to, $m ) ) {
				$t = Tickets::by_token( $m[1] );
				if ( $t && ! in_array( $t->status, array( 'spam' ), true ) && ! $t->merged_into && ( $t->status !== 'closed' || strtotime( (string) $t->closed_at . ' UTC' ) > time() - 30 * DAY_IN_SECONDS ) ) {
					return $t;
				}
			}
		}
		$ids = array_filter( array_map( array( __CLASS__, 'id' ), array_merge( array( (string) ( $in['in_reply_to'] ?? '' ) ), (array) ( $in['references'] ?? array() ) ) ) );
		if ( $ids ) {
			$hit = self::by_ids( $ids );
			$t   = $hit ? Tickets::get( $hit->ticket_id ) : null;
			if ( $t && ! in_array( $t->status, array( 'spam' ), true ) && ! $t->merged_into && ( $t->status !== 'closed' || strtotime( (string) $t->closed_at . ' UTC' ) > time() - 30 * DAY_IN_SECONDS ) && $t->email === $email ) {
				return $t;
			}
		}
		if ( preg_match( '/\[(?:ticket|chat)\s+#\d+\]/i', (string) ( $in['subject'] ?? '' ), $rm ) ) {
			$hit = Tickets::by_ref( $rm[0] );
			if ( $hit && $hit->status !== 'spam' && ! $hit->merged_into && ( $hit->status !== 'closed' || strtotime( (string) $hit->closed_at . ' UTC' ) > time() - 30 * DAY_IN_SECONDS ) && strtolower( $hit->email ) === $email ) {
				return $hit;
			}
		}
		if ( preg_match( '/\[#(\d+)\]/', (string) ( $in['subject'] ?? '' ), $m ) ) {
			$t = Tickets::get( (int) $m[1] );
			if ( $t && ! in_array( $t->status, array( 'spam' ), true ) && ! $t->merged_into && ( $t->status !== 'closed' || strtotime( (string) $t->closed_at . ' UTC' ) > time() - 30 * DAY_IN_SECONDS ) && $t->email === $email ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * The WordPress account that may see this conversation in My Account → Support: only the signed-in
	 * person who opened it themselves (portal, form or chat), under their own account email. Mail that
	 * arrives by email never gets an owner, so changing an account email cannot open someone's mail.
	 */
	private static function owner( $email, array $in ) {
		$u = wp_get_current_user();
		if ( ! $u || ! $u->ID || ! in_array( $in['channel'] ?? 'email', array( 'portal', 'form', 'chat' ), true ) ) {
			return null;
		}
		return strtolower( $u->user_email ) === strtolower( (string) $email ) ? (int) $u->ID : null;
	}

	/** How sure we are the writer owns the email: email channel / logged in / nobody checked. */
	public static function identity( array $in ) {
		if ( ! empty( $in['identity'] ) ) {
			return sanitize_key( $in['identity'] );
		}
		$u = wp_get_current_user();
		if ( $u && $u->ID && strtolower( $u->user_email ) === strtolower( (string) ( $in['email'] ?? '' ) ) ) {
			return 'login';
		}
		return in_array( $in['channel'] ?? 'email', array( 'email', 'api', 'manual' ), true ) ? 'email' : 'none';
	}

	/**
	 * Our message for any of these Message-IDs. Email services (SES, Postmark, SendGrid…) tell us their own id
	 * when we send, and the customer's mail program quotes it with the service's domain: match on that part too.
	 */
	public static function by_ids( array $ids ) {
		global $wpdb;
		$keys = array();
		foreach ( $ids as $id ) {
			$id     = (string) self::id( $id );
			$local  = strstr( $id, '@', true );
			$keys[] = $id;
			if ( $local && strlen( $local ) >= 12 ) {
				$keys[] = $local;
				$first  = strstr( $local, '.', true );
				if ( $first && strlen( $first ) >= 16 ) {
					$keys[] = $first; // SendGrid: <x-message-id>.filter…@…
				}
			}
		}
		$keys = array_values( array_unique( array_filter( $keys ) ) );
		if ( ! $keys ) {
			return null;
		}
		$ph = Db::ph( $keys, '%s' );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%s,%s…" placeholders.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE message_id IN ($ph) ORDER BY id DESC LIMIT 1", array_merge( array( Db::t( 'ticket_messages' ) ), $keys ) ) );
	}

	/** A bounce report for one of our replies: mark it and tell the team in the conversation. */
	public static function bounce( array $b ) {
		$b = array(
			'ids'    => array_values( array_filter( array_map( function ( $v ) {
				return sanitize_text_field( str_replace( array( '<', '>' ), ' ', (string) $v ) );
			}, (array) ( $b['ids'] ?? array() ) ) ) ),
			'to'     => sanitize_email( (string) ( $b['to'] ?? '' ) ),
			'reason' => sanitize_text_field( (string) ( $b['reason'] ?? '' ) ),
		);
		$m = ! empty( $b['ids'] ) ? self::by_ids( $b['ids'] ) : null;
		if ( ! $m || ! in_array( $m->kind, array( 'reply', 'ai', 'system' ), true ) ) {
			return null;
		}
		$t = Tickets::get( $m->ticket_id );
		if ( ! $t ) {
			return null;
		}
		$who    = $b['to'] ?: $t->email;
		$reason = $b['reason'] !== '' ? rtrim( $b['reason'], ' .' ) : 'the receiving server refused it';
		Db::update( 'ticket_messages', $m->id, array( 'delivery' => 'bounced', 'error' => mb_substr( 'Bounced: ' . $reason, 0, 250 ) ) );
		if ( strtolower( $who ) === strtolower( (string) $t->email ) ) {
			Desk::system( $t, 'The reply did not reach ' . $who . ' (' . $reason . '). Check the address, or reach the customer another way.' );
			if ( in_array( $t->status, array( 'pending', 'closed' ), true ) ) {
				Tickets::save( $t->id, array( 'status' => 'open' ) ); // someone has to look at it again
			}
		} else {
			Desk::system( $t, 'The copy to ' . $who . ' did not arrive (' . $reason . ').' );
			$left = array_values( array_diff( self::cc_list( $t ), array( strtolower( $who ) ) ) );
			Tickets::save( $t->id, array( 'cc' => $left ? implode( ',', $left ) : null ) );
		}
		return $t;
	}

	/** The ticket's CC list. */
	public static function cc_list( $t ) {
		return array_values( array_filter( array_map( 'strtolower', array_map( 'trim', explode( ',', (string) ( $t->cc ?? '' ) ) ) ), 'is_email' ) );
	}

	/** Addresses on the customer's email other than theirs and ours. */
	public static function others( $email, array $list ) {
		$ours = strtolower( (string) Settings::get( 'support_from_email' ) );
		$mine = array_filter( array( $ours, strtolower( (string) Settings::get( 'imap_user' ) ), strtolower( (string) Settings::get( 'from_email' ) ) ) );
		// Any address on our own domains (info@, sales@ forwarding into the mailbox) is us, not a person to copy.
		// Shared mail services (gmail.com …) are never "our" domain, even when the support address is on one.
		$doms = array( preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) );
		foreach ( array( $ours, strtolower( (string) Settings::get( 'imap_user' ) ) ) as $a ) {
			$doms[] = substr( strrchr( $a, '@' ) ?: '', 1 );
		}
		$doms = array_filter( array_unique( $doms ), function ( $d ) {
			return $d !== '' && strpos( $d, '.' ) !== false && ! preg_match( '/^(g(oogle)?mail|yahoo|ymail|outlook|hotmail|live|msn|icloud|me|mac|aol|proton(mail)?|pm|gmx|yandex|mail|zoho|fastmail|hey|tutanota)\./', $d );
		} );
		$out  = array();
		foreach ( $list as $a ) {
			$a = strtolower( trim( (string) $a ) );
			$plain = preg_replace( '/\+[^@]*@/', '@', $a );
			if ( ! is_email( $a ) || $a === $email || in_array( $plain, $mine, true ) || in_array( $a, $mine, true ) || in_array( substr( strrchr( $a, '@' ), 1 ), $doms, true ) || preg_match( '/^(no-?reply|mailer-daemon|postmaster)@/', $a ) ) {
				continue;
			}
			$out[] = $a;
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 10 );
	}

	public static function id( $id ) {
		$id = trim( (string) $id, " \t\r\n<>" );
		return $id !== '' ? mb_substr( $id, 0, 250 ) : null;
	}
}
