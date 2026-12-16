<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Publicly;
use MelloDesk\Crm\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * A conversation's life. Every change goes through here so the timeline, notifications and
 * workflows hear about it through one hook: do_action( 'mellodesk_event', $event, $ticket_id, $data ).
 */
class Desk {

	/** True while Quick setup runs its test ticket: no assignment, no auto reply, nobody notified. */
	public static $quiet = false;

	const EVENTS = array(
		'ticket_created'   => 'A new conversation starts',
		'customer_replied' => 'The customer replies',
		'agent_replied'    => 'A teammate replies',
		'note_added'       => 'A note is added',
		'status_changed'   => 'The status changes',
		'assigned'         => 'The conversation is assigned',
		'tag_added'        => 'A tag is added',
		'chat_started'     => 'A live chat starts',
		'rated'            => 'The customer rates the help',
		'reopened'         => 'A closed conversation is reopened',
		'chat_ended'       => 'A live chat ends',
		'hourly'           => 'Every hour (time-based checks)',
	);

	public static function event( $event, $ticket_id, array $data = array() ) {
		do_action( 'mellodesk_event', $event, (int) $ticket_id, $data );
	}

	/** The customer wrote (new conversation or a reply). */
	public static function customer_wrote( $t, $body, $message_id = null, $is_new = false, array $attachments = array() ) {
		$upd    = array( 'last_customer_at' => Db::now() );
		$thanks = false;
		$reopen = false;
		if ( ! $is_new ) {
			// "Thanks!" on a closed conversation keeps it closed (setting: thanks_keep_closed).
			$thanks = $t->status === 'closed' && Settings::get( 'thanks_keep_closed', 1 ) && ! $attachments && self::is_thanks( $body );
			if ( ! $thanks && in_array( $t->status, array( 'pending', 'closed' ), true ) ) {
				$reopen           = $t->status === 'closed';
				$upd['status']    = 'open';
				$upd['closed_at'] = null;
				if ( $reopen ) {
					$upd['reopen_count'] = (int) ( $t->reopen_count ?? 0 ) + 1;
				}
			}
			if ( $t->snoozed_until && $t->snooze_unless_reply ) {
				$upd['snoozed_until'] = null;
			}
		}
		Tickets::save( $t->id, $upd );
		$mid = Tickets::add_message( $t->id, 'customer', $body, array( 'message_id' => $message_id, 'attachments' => $attachments ) );

		if ( $t->contact_id ) {
			Contacts::log( $t->contact_id, 'support', ( $is_new ? 'Started conversation #' : 'Wrote again on #' ) . $t->id . ': ' . mb_substr( $t->subject, 0, 120 ), array( 'ticket_id' => (int) $t->id ), 0 );
			Contacts::touch( $t->contact_id, $is_new );
		}
		$t = Tickets::get( $t->id );
		if ( $t->status === 'spam' ) {
			return $mid; // blocked sender: keep it, do nothing else
		}
		if ( $thanks ) {
			self::system( $t, 'The customer only said thanks, so the conversation stays closed.' );
			return $mid;
		}
		if ( $reopen ) {
			self::event( 'reopened', $t->id, array( 'count' => (int) $t->reopen_count ) );
		}
		if ( $is_new ) {
			if ( ! self::$quiet ) {
				Router::route( $t );
				if ( $t->channel !== 'chat' ) {
					AutoReply::maybe( Tickets::get( $t->id ) );
				}
			}
			self::event( 'ticket_created', $t->id, array( 'channel' => $t->channel ) );
			if ( $t->channel === 'chat' ) {
				self::event( 'chat_started', $t->id );
			}
		} else {
			self::event( 'customer_replied', $t->id );
		}
		do_action( 'mellodesk_customer_wrote', (int) $t->id, (bool) $is_new );
		return $mid;
	}

	/** A short "thanks / ok / got it" with nothing else in it. */
	public static function is_thanks( $body ) {
		$s = trim( preg_replace( '/^>.*$/m', '', (string) $body ) );
		$s = preg_split( '/\n\s*(--|on .+wrote:|from:|sent from my)/i', $s )[0];
		$s = trim( $s );
		if ( $s === '' || mb_strlen( $s ) > 80 || strpos( $s, '?' ) !== false || strpos( $s, '؟' ) !== false ) {
			return false;
		}
		$plain = mb_strtolower( preg_replace( '/[\p{P}\p{S}\s]+/u', ' ', $s ) );
		$plain = trim( $plain );
		$words = array( 'thanks', 'thank you', 'thank u', 'thanx', 'thx', 'ty', 'tnx', 'tq', 'ok', 'okay', 'okk', 'kk', 'k', 'got it', 'great', 'perfect', 'awesome', 'cool', 'noted', 'received', 'all good', 'solved', 'resolved', 'works now', 'it works', 'cheers', 'much appreciated', 'appreciate it', 'many thanks', 'thanks a lot', 'thank you so much', 'thanks so much', 'dhonnobad', 'dhonnobaad', 'donnobad', 'thik ache', 'thik ase', 'ok vai', 'ok bhai', 'thanks vai', 'thanks bhai', 'ধন্যবাদ', 'অনেক ধন্যবাদ', 'ঠিক আছে', 'ওকে', 'আচ্ছা', 'পেয়েছি', 'পেয়েছি', 'শুকরিয়া', 'جزاك الله خيرا', 'شكرا', 'gracias', 'merci', 'danke', 'shukriya', 'dhanyavaad' );
		$rest  = ' ' . $plain . ' ';
		foreach ( $words as $w ) {
			$rest = str_replace( ' ' . $w . ' ', ' ', $rest );
			$rest = str_replace( ' ' . $w . ' ', ' ', $rest );
		}
		$rest = trim( preg_replace( '/\b(very|so|much|a lot|again|for|your|the|help|team|you|all|vai|bhai|apu|sir|maam|madam|dear|guys|everything|now|it|is|that|this|really|just|and|ভাই|আপু|স্যার|আপনাকে|আপনাদের|সাহায্যের|জন্য|খুব|অনেক)\b/u', ' ', $rest ) );
		$rest = trim( preg_replace( '/(ভাই|আপু|স্যার|আপনাকে|আপনাদের|সাহায্যের|জন্য|খুব|অনেক)/u', ' ', $rest ) );
		return $rest === '' && $plain !== '';
	}

	/** A person sends a reply. $status = what the conversation becomes after it (open | pending | closed). */
	public static function reply( $t, $body, $user_id, $status = null, array $attachments = array(), array $cc = array(), $format = null ) {
		$draft = Tickets::last_message( $t->id, array( 'draft' ) );
		if ( $draft && ! $draft->user_id && $user_id ) {
			do_action( 'mellodesk_draft_replaced', $t, $draft->body, $format === 'html' ? Rich::to_text( $body ) : $body, $user_id ); // the AI learns from what people changed
		}
		Tickets::delete_drafts( $t->id );
		$id = Tickets::add_message( $t->id, 'reply', $body, array( 'user_id' => $user_id, 'delivery' => 'queued', 'attachments' => $attachments, 'format' => $format ) );
		$ok = Replies::deliver( $id, $cc );
		self::replied( $t, $user_id, false );
		$t = Tickets::get( $t->id );
		if ( ! $t->assignee_id && $user_id ) {
			Tickets::save( $t->id, array( 'assignee_id' => $user_id ) );
		}
		if ( ! $status ) {
			$status = $t->channel === 'chat' && $t->chat_state === 'live' ? 'open' : 'pending';
		}
		if ( $status !== $t->status ) {
			self::set_status( Tickets::get( $t->id ), $status, $user_id );
		}
		return $ok;
	}

	/** Bookkeeping after any answer (person or AI). */
	public static function replied( $t, $user_id = null, $ai = false ) {
		$t    = Tickets::get( $t->id );
		$data = array( 'last_reply_at' => Db::now() );
		if ( ! $t->first_responded_at ) {
			$data['first_responded_at'] = Db::now();
		}
		if ( $ai ) {
			$data['ai_replies'] = (int) $t->ai_replies + 1;
			$data['ai_state']   = 'answered';
			$data['ai_note']    = null;
			if ( $t->status === 'open' && ! ( $t->channel === 'chat' && $t->chat_state === 'live' ) ) {
				$data['status'] = 'pending';
			}
		} elseif ( in_array( $t->ai_state, array( 'drafted', 'handed_off', 'failed' ), true ) ) {
			$data['ai_state'] = null;
			$data['ai_note']  = null;
		}
		Tickets::save( $t->id, $data );
		if ( $t->contact_id ) {
			Contacts::log( $t->contact_id, 'support', ( $ai ? 'AI answered' : 'Answered' ) . ' conversation ' . Tickets::ref( $t ), array( 'ticket_id' => (int) $t->id ), $user_id );
		}
		self::event( 'agent_replied', $t->id, array( 'ai' => (bool) $ai, 'user_id' => (int) $user_id ) );
	}

	public static function note( $t, $body, $user_id, array $attachments = array(), $format = null ) {
		$id = Tickets::add_message( $t->id, 'note', $body, array( 'user_id' => $user_id, 'attachments' => $attachments, 'format' => $format ) );
		Notify::mentions( $t, $format === 'html' ? Rich::to_text( $body ) : $body, $user_id );
		self::event( 'note_added', $t->id, array( 'user_id' => (int) $user_id ) );
		return $id;
	}

	public static function system( $t, $text, $user_id = null ) {
		return Tickets::add_message( $t->id, 'system', $text, array( 'user_id' => $user_id ) );
	}

	public static function set_status( $t, $status, $user_id = null, $quiet = false ) {
		if ( ! isset( Tickets::STATUSES[ $status ] ) || $t->status === $status ) {
			return;
		}
		$data = array( 'status' => $status );
		if ( $status === 'closed' ) {
			$data['closed_at']     = Db::now();
			$data['snoozed_until'] = null;
			if ( $t->channel === 'chat' && $t->chat_state === 'live' ) {
				$data['chat_state'] = 'ended';
			}
		} else {
			$data['closed_at'] = null;
		}
		Tickets::save( $t->id, $data );
		if ( $status === 'closed' || $status === 'spam' ) {
			Tickets::delete_drafts( $t->id );
		}
		if ( ! $quiet ) {
			$who = $user_id ? get_userdata( $user_id ) : null;
			self::system( $t, 'Status changed to ' . Tickets::STATUSES[ $status ] . ( $who ? ' by ' . $who->display_name : '' ) . '.', $user_id );
		}
		if ( $status === 'closed' && $t->contact_id ) {
			Contacts::log( $t->contact_id, 'support', 'Conversation #' . $t->id . ' closed', array( 'ticket_id' => (int) $t->id ), $user_id );
		}
		self::event( 'status_changed', $t->id, array( 'from' => $t->status, 'to' => $status, 'user_id' => (int) $user_id ) );
	}

	public static function assign( $t, $user_id, $by = null, $why = '' ) {
		$user_id = $user_id ? (int) $user_id : null;
		if ( (int) $t->assignee_id === (int) $user_id ) {
			return;
		}
		Tickets::save( $t->id, array( 'assignee_id' => $user_id ) );
		$u   = $user_id ? get_userdata( $user_id ) : null;
		$who = $by ? get_userdata( $by ) : null;
		self::system( $t, ( $u ? 'Assigned to ' . $u->display_name : 'Unassigned' ) . ( $who ? ' by ' . $who->display_name : '' ) . ( $why ? ' (' . $why . ')' : '' ) . '.', $by );
		if ( $user_id && $user_id !== (int) $by ) {
			Notify::add( $user_id, $t->id, ( $who ? $who->display_name . ' assigned you' : 'You were assigned' ) . ' #' . $t->id . ': ' . $t->subject, 'assigned' );
		}
		self::event( 'assigned', $t->id, array( 'user_id' => $user_id, 'by' => (int) $by ) );
	}

	public static function set_priority( $t, $priority, $by = null ) {
		if ( ! isset( Tickets::PRIORITIES[ $priority ] ) || $t->priority === $priority ) {
			return;
		}
		Tickets::save( $t->id, array( 'priority' => $priority ) );
		do_action( 'mellodesk_priority_changed', (int) $t->id );
	}

	public static function snooze( $t, $until_utc, $unless_reply = true, $by = null ) {
		Tickets::save( $t->id, array( 'snoozed_until' => $until_utc, 'snooze_unless_reply' => $unless_reply ? 1 : 0 ) );
		self::system( $t, 'Snoozed until ' . Db::local( $until_utc ) . ( $unless_reply ? ' (wakes up earlier if the customer replies)' : '' ) . '.', $by );
	}

	public static function unsnooze( $t, $by = null ) {
		Tickets::save( $t->id, array( 'snoozed_until' => null ) );
	}

	/** Snoozed conversations whose time came: back to the inbox, as Active. */
	public static function wake_snoozed() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE snoozed_until IS NOT NULL AND snoozed_until <= %s AND status IN ('open','pending')", Db::t( 'tickets' ), Db::now() ) );
		foreach ( $ids as $id ) {
			$t = Tickets::get( $id );
			Tickets::save( $id, array( 'snoozed_until' => null, 'status' => 'open' ) );
			self::system( $t, 'Woke up from snooze.' );
			if ( $t->assignee_id ) {
				Notify::add( $t->assignee_id, $t->id, 'Snooze is over: #' . $t->id . ' ' . $t->subject, 'snooze' );
			}
		}
		return count( $ids );
	}

	/** Pending for N days with no answer from the customer → closed. */
	public static function close_pending() {
		global $wpdb;
		$days = (int) Settings::get( 'close_pending_days', 7 );
		if ( $days < 1 ) {
			return 0;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'pending' AND snoozed_until IS NULL AND last_activity_at < %s LIMIT 200", Db::t( 'tickets' ), Db::ago( $days * DAY_IN_SECONDS ) ) );
		foreach ( $ids as $id ) {
			self::set_status( Tickets::get( $id ), 'closed', null );
		}
		return count( $ids );
	}

	/** Move everything from $from into $into and close $from. */
	public static function merge( $from, $into, $by = null ) {
		global $wpdb;
		if ( (int) $from->id === (int) $into->id ) {
			throw new \RuntimeException( 'Pick a different conversation to merge into.' );
		}
		$wpdb->update( Db::t( 'ticket_messages' ), array( 'ticket_id' => $into->id ), array( 'ticket_id' => $from->id ) );
		// Close the visitor's chat key on both sides: it must not open messages from the other conversation.
		foreach ( array( $from, $into ) as $c ) {
			if ( $c->channel === 'chat' ) {
				$cf                 = Db::unjson( $c->custom_fields );
				$cf['_chat_closed'] = 1;
				Tickets::save( $c->id, array( 'custom_fields' => Db::json( $cf ), 'chat_state' => 'email' ) );
			}
		}
		if ( (int) $from->customer_user_id !== (int) $into->customer_user_id ) {
			// Messages from someone else now sit in this thread: it leaves the customer's My Account list.
			Tickets::save( $into->id, array( 'customer_user_id' => null ) );
		}
		Tickets::add_tags( $into->id, Tickets::tags_of( $from->id ) );
		Tickets::save( $from->id, array( 'status' => 'closed', 'closed_at' => Db::now(), 'merged_into' => $into->id ) );
		$who = $by ? get_userdata( $by ) : null;
		self::system( $into, 'Merged conversation ' . Tickets::ref( $from ) . ' (“' . $from->subject . '”) into this one' . ( $who ? ' — ' . $who->display_name : '' ) . '.', $by );
		Tickets::save( $into->id, array( 'last_activity_at' => Db::now(), 'status' => 'open' ) );
	}

	/** Send a copy of the conversation to someone outside the team. */
	public static function forward( $t, $to, $note, $by ) {
		$lines = array();
		foreach ( Tickets::messages( $t->id, Tickets::PUBLIC_KINDS ) as $m ) {
			$lines[] = '— ' . ( $m->kind === 'customer' ? ( $t->name ?: $t->email ) : 'Support' ) . ', ' . Db::local( $m->created_at ) . "\n" . Rich::text_of( $m );
		}
		$body = trim( $note ) . "\n\n---------- Conversation #" . $t->id . ': ' . $t->subject . " ----------\n\n" . implode( "\n\n", $lines );
		\MelloDesk\Mail\Mailer::send( array(
			'to'        => $to,
			'from'      => Settings::get( 'support_from_email' ),
			'from_name' => Settings::get( 'support_from_name' ),
			'subject'   => 'Fwd: ' . $t->subject . ' ' . Tickets::reference( $t ),
			'html'      => '<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.5">' . nl2br( esc_html( $body ) ) . '</div>',
			'text'      => $body,
		), 'support' );
		$who = get_userdata( $by );
		self::note( $t, 'Forwarded to ' . $to . ( trim( $note ) ? ":\n" . $note : '' ), $by );
	}

	/** The one-click rating from the survey email or the chat. */
	public static function rate( $t, $rating, $comment = '' ) {
		if ( ! in_array( $rating, array( 'great', 'okay', 'bad' ), true ) ) {
			return false;
		}
		$first = $t->csat === null;
		$data  = array( 'csat' => $rating, 'csat_at' => Db::now() );
		$comment = sanitize_textarea_field( (string) $comment );
		if ( $comment !== '' ) {
			$data['csat_comment'] = mb_substr( $comment, 0, 2000 );
		}
		Tickets::save( $t->id, $data );
		if ( $first || $comment !== '' ) {
			self::system( $t, 'Customer rated the help: ' . ucfirst( $rating ) . ( $comment !== '' ? ' — “' . mb_substr( $comment, 0, 300 ) . '”' : '' ) . '.' );
		}
		if ( $first ) {
			if ( $t->contact_id ) {
				Contacts::log( $t->contact_id, 'support', 'Rated conversation ' . Tickets::ref( $t ) . ': ' . $rating, array(), 0 );
				Contacts::update( $t->contact_id, array( 'happiness' => array( 'great' => 3, 'okay' => 2, 'bad' => 1 )[ $rating ] ) );
			}
			if ( $rating === 'bad' && $t->assignee_id ) {
				Notify::add( $t->assignee_id, $t->id, 'Not-good rating on #' . $t->id . ': ' . $t->subject, 'rating' );
			}
			self::event( 'rated', $t->id, array( 'rating' => $rating ) );
		}
		return true;
	}

	public static function csat_page( $tid, $sig, $rating ) {
		$t = Tickets::get( $tid );
		if ( ! $t || ! in_array( $rating, array( 'great', 'okay', 'bad' ), true ) || ! hash_equals( Tickets::signature( $t, 'csat' ), (string) $sig ) ) {
			Publicly::page( 'Link not valid', '<p>This link is not valid any more.</p>' );
		}
		$ua = \MelloDesk\Request::server( 'HTTP_USER_AGENT' );
		if ( $ua === '' || preg_match( '/bot|crawl|spider|preview|scanner|safelinks|proofpoint|mimecast|barracuda|python|curl|wget/i', $ua ) ) {
			Publicly::page( 'Thank you', '<p>Thanks for answering.</p>' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- the rating link is signed per ticket (HMAC in the "k" parameter), checked in this function.
		$comment = isset( $_POST['comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['comment'] ) ) : '';
		self::rate( $t, $rating, $comment );
		$labels = array( 'great' => 'Great', 'okay' => 'Okay', 'bad' => 'Not good' );
		$html   = '<p style="font-size:18px">You said: <strong>' . esc_html( $labels[ $rating ] ) . '</strong>. Thank you!</p>';
		if ( $comment !== '' ) {
			$html .= '<p>We got your comment.</p>';
		} elseif ( Settings::get( 'csat_comment', 1 ) ) {
			$html .= '<form method="post" style="margin-top:20px"><label for="c" style="display:block;margin-bottom:6px">' . ( $rating === 'bad' ? 'Sorry about that. What went wrong?' : 'Anything you want to add? (optional)' ) . '</label>'
				. '<textarea id="c" name="comment" rows="4" style="width:100%;padding:10px;border:1px solid #d8d2c7;border-radius:8px;font:inherit"></textarea>'
				. '<p><button type="submit" style="background:#1f5c56;color:#fff;border:0;border-radius:8px;padding:10px 18px;font:inherit;cursor:pointer">Send</button></p></form>';
		}
		Publicly::page( 'Thanks for your rating', $html );
	}
}
