<?php
namespace MelloDesk\Support;

use MelloDesk\Log;
use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Mail\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * Getting an answer to the customer. Live chat → shown in the widget. Everything else (or a chat
 * whose visitor has left) → email, threaded with the customer's email, with a one-click rating row.
 */
class Replies {

	public static function reply_address( $t ) {
		$from = Settings::get( 'support_from_email' );
		if ( ! Settings::get( 'support_plus_address', 0 ) || strpos( $from, '@' ) === false ) {
			return $from;
		}
		list( $local, $domain ) = explode( '@', $from, 2 );
		return $local . '+' . $t->token . '@' . $domain;
	}

	public static function subject( $t ) {
		return 'Re: ' . preg_replace( '/^(re|fwd?):\s*/i', '', $t->subject ) . ' ' . Tickets::reference( $t );
	}

	/** Is the chat visitor still looking at the widget? */
	public static function visitor_here( $t ) {
		return $t->channel === 'chat' && $t->chat_state === 'live' && $t->visitor_seen_at && strtotime( $t->visitor_seen_at . ' UTC' ) > time() - 90;
	}

	/** Deliver one public message by the best route. */
	public static function deliver( $message_id, array $cc = array() ) {
		$m = Db::row( 'ticket_messages', $message_id );
		$t = $m ? Tickets::get( $m->ticket_id ) : null;
		if ( ! $t ) {
			return false;
		}
		if ( self::visitor_here( $t ) ) {
			Db::update( 'ticket_messages', $m->id, array( 'delivery' => 'chat' ) );
			return true;
		}
		return self::send( $message_id, $cc );
	}

	/** Email one conversation message. Returns true when it went out. */
	public static function send( $message_id, array $cc = array() ) {
		global $wpdb;
		$m = Db::row( 'ticket_messages', $message_id );
		$t = $m ? Tickets::get( $m->ticket_id ) : null;
		if ( ! $t ) {
			return false;
		}
		$last_in = $wpdb->get_var( $wpdb->prepare( "SELECT message_id FROM %i WHERE ticket_id = %d AND kind = 'customer' AND message_id IS NOT NULL ORDER BY id DESC LIMIT 1", Db::t( 'ticket_messages' ), $t->id ) );
		$rich    = Rich::is_html( $m );
		$body    = $rich ? Rich::to_text( $m->body ) : rtrim( $m->body );
		$main    = $rich ? Rich::email( $m->body ) : self::html_body( $body );
		$sig     = $m->kind === 'reply' && $m->user_id ? trim( (string) get_user_meta( $m->user_id, 'mellodesk_signature', true ) ) : '';
		if ( $sig !== '' && strpos( $body, $sig ) === false ) {
			$body .= "\n\n" . $sig;
			$main .= ( $rich ? '<p style="margin:0 0 12px">' . nl2br( esc_html( $sig ) ) . '</p>' : '<br><br>' . self::html_body( $sig ) );
		}
		$files   = Db::unjson( $m->attachments );
		$user    = $m->user_id ? get_userdata( $m->user_id ) : null;
		$html    = '<div>' . $main . '</div>';
		$text    = $body;
		$attach  = $files ? self::attachable( $files ) : array();
		if ( $attach ) {
			$files = array(); // they travel as real attachments, so no link list
		}
		if ( $files ) {
			$html .= '<p style="font-size:13px;color:#57534e;margin-top:16px">Attachments:<br>';
			$text .= "\n\nAttachments:";
			foreach ( $files as $f ) {
				$html .= '📎 <a href="' . esc_url( $f['url'] ) . '">' . esc_html( $f['name'] ) . '</a><br>';
				$text .= "\n- " . $f['name'] . ': ' . $f['url'];
			}
			$html .= '</p>';
		}
		if ( Settings::get( 'csat_enabled', 1 ) && $m->kind === 'reply' ) {
			$html .= self::rating_row( $t );
		}
		$html .= '<p style="font-size:12px;color:#8a837c;margin-top:24px">' . esc_html( Tickets::reference( $t ) ) . ' · Just reply to this email.</p>';
		$text .= "\n\n-- \n" . Tickets::reference( $t ) . ' · Just reply to this email.';

		$headers = array( 'X-Mellodesk-Stream' => 'transactional', 'X-Mellodesk-Ticket' => (string) $t->id );
		if ( $last_in ) {
			$headers['In-Reply-To'] = '<' . trim( $last_in, '<>' ) . '>';
		}
		$refs = self::references( $t, $m->id );
		if ( $refs ) {
			$headers['References'] = $refs; // the whole thread, so Outlook and Apple Mail keep it together too
		}
		if ( $m->kind === 'ai' || $m->kind === 'system' ) {
			$headers['Auto-Submitted'] = 'auto-replied';
		}
		// Copies: who the agent chose for this reply; a resend reuses them; else the conversation's CC list.
		if ( ! $cc && ! empty( $m->cc ) ) {
			$cc = explode( ',', $m->cc );
		} elseif ( ! $cc && $m->kind !== 'system' ) {
			$cc = Inbox::cc_list( $t );
		}
		$cc = array_values( array_filter( array_map( 'sanitize_email', array_map( 'trim', $cc ) ), function ( $e ) use ( $t ) {
			return is_email( $e ) && strtolower( $e ) !== strtolower( (string) $t->email );
		} ) );
		$from = Settings::get( 'support_from_email' );
		$own  = Mailer::new_message_id( $from );
		try {
			$id = Mailer::send( array(
				'to'         => $t->email,
				'to_name'    => (string) $t->name,
				'from'       => $from,
				'from_name'  => $user && Chat::public_name( $user ) !== '' ? Chat::public_name( $user ) . ' (' . Settings::get( 'support_from_name' ) . ')' : Settings::get( 'support_from_name' ),
				'reply_to'   => self::reply_address( $t ),
				'subject'    => self::subject( $t ),
				'html'       => $html,
				'text'       => $text,
				'headers'    => $headers,
				'message_id' => $own,
				'cc'         => $cc,
				'files'      => $attach,
				'layout'     => 'customer',
				'preheader'  => mb_substr( preg_replace( '/\s+/', ' ', $body ), 0, 120 ),
			), 'support' );
			Db::update( 'ticket_messages', $m->id, array( 'delivery' => 'sent', 'message_id' => mb_substr( trim( $id ?: $own, '<>' ), 0, 250 ), 'error' => null, 'cc' => $cc ? implode( ',', $cc ) : null ) );
			if ( $t->channel === 'chat' && $t->chat_state !== 'live' && $t->chat_state !== 'email' && in_array( $m->kind, array( 'reply', 'ai' ), true ) ) {
				Tickets::save( $t->id, array( 'chat_state' => 'email' ) ); // the chat continues by email: it moves to the inbox
				Chat::close_key( Tickets::get( $t->id ) ); // answers by email may come back from the real owner of the address
			}
			return true;
		} catch ( \Throwable $e ) {
			Log::error( 'send', 'Reply not sent: ' . $e->getMessage(), array( 'ticket' => (int) $t->id, 'message' => (int) $m->id ) );
			Db::update( 'ticket_messages', $m->id, array( 'delivery' => 'failed', 'error' => mb_substr( $e->getMessage(), 0, 250 ), 'cc' => $cc ? implode( ',', $cc ) : null ) ); // "Try again" reaches the same people
			return false;
		}
	}

	/** Message-IDs of the thread so far (ours and the customer's), oldest first, at most 10. */
	public static function references( $t, $before_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT message_id FROM %i WHERE ticket_id = %d AND id < %d AND message_id IS NOT NULL AND message_id LIKE %s ORDER BY id DESC LIMIT 10", Db::t( 'ticket_messages' ), $t->id, $before_id, '%@%' ) );
		return implode( ' ', array_map( function ( $id ) {
			return '<' . trim( $id, '<>' ) . '>';
		}, array_reverse( $ids ) ) );
	}

	/**
	 * The reply's files as real attachments when the email service takes them and they are small enough together;
	 * else [] and the email lists download links.
	 */
	public static function attachable( array $files ) {
		if ( ! Mailer::attaches( 'support' ) ) {
			return array();
		}
		$up    = wp_upload_dir( null, false );
		$out   = array();
		$total = 0;
		foreach ( $files as $f ) {
			$url = (string) ( $f['url'] ?? '' );
			if ( strpos( $url, $up['baseurl'] ) !== 0 ) {
				return array();
			}
			$path = $up['basedir'] . substr( $url, strlen( $up['baseurl'] ) );
			if ( strpos( $path, '..' ) !== false || ! is_readable( $path ) ) {
				return array();
			}
			$total += (int) filesize( $path );
			if ( $total > Mailer::ATTACH_MAX ) {
				return array();
			}
			$out[] = array( 'path' => $path, 'name' => (string) ( $f['name'] ?? basename( $path ) ), 'type' => (string) ( $f['type'] ?? '' ) );
		}
		return $out;
	}

	/** Plain text with light formatting (**bold**, links, line breaks) → safe HTML. */
	public static function html_body( $text ) {
		$h     = esc_html( $text );
		$h     = preg_replace( '/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $h );
		$links = array();
		$h     = preg_replace_callback( '~\[([^\]\n]{1,300})\]\((https?://[^\s)]+)\)~', function ( $m ) use ( &$links ) {
			$links[] = '<a href="' . esc_url( html_entity_decode( $m[2], ENT_QUOTES ) ) . '">' . $m[1] . '</a>';
			return "\x01" . ( count( $links ) - 1 ) . "\x01";
		}, $h ); // [words](address) from customer emails
		$h     = preg_replace( '~(https?://[^\s<\x01]+)~', '<a href="$1">$1</a>', $h );
		$h     = preg_replace_callback( '~\x01(\d+)\x01~', function ( $m ) use ( $links ) {
			return $links[ (int) $m[1] ];
		}, $h );
		return nl2br( $h );
	}

	public static function rating_url( $t, $r ) {
		return add_query_arg( array( 'mellodesk' => 'csat', 't' => $t->id, 'r' => $r, 'k' => Tickets::signature( $t, 'csat' ) ), home_url( '/' ) );
	}

	/** The one-click rating row. $t = null shows it with dummy links (the design preview). */
	public static function rating_row( $t ) {
		$out = '<table role="presentation" style="margin-top:22px;border-top:1px solid #ece7df;padding-top:14px"><tr><td style="font-size:13px;color:#57534e;padding-bottom:8px" colspan="3">' . esc_html( Settings::get( 'csat_question', 'How would you rate my reply?' ) ) . '</td></tr><tr>';
		foreach ( array( 'great' => array( 'Great', '#15803d' ), 'okay' => array( 'Okay', '#b45309' ), 'bad' => array( 'Not good', '#b91c1c' ) ) as $r => $x ) {
			$out .= '<td style="padding-right:8px"><a href="' . ( $t ? esc_url( self::rating_url( $t, $r ) ) : '#' ) . '" style="display:inline-block;padding:7px 14px;border:1px solid ' . $x[1] . ';border-radius:999px;color:' . $x[1] . ';font-size:13px;text-decoration:none">' . $x[0] . '</a></td>';
		}
		return $out . '</tr></table>';
	}
}
