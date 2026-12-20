<?php
namespace MelloDesk\Support;

use MelloDesk\Log;
use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Mail\Mailer;

defined( 'ABSPATH' ) || exit;

/** The bell for teammates, plus an optional email. */
class Notify {

	public static function hooks() {
		add_action( 'mellodesk_event', array( __CLASS__, 'on_event' ), 20, 3 );
	}

	public static function on_event( $event, $ticket_id, $data ) {
		if ( $event !== 'customer_replied' ) {
			return;
		}
		$t = Tickets::get( $ticket_id );
		if ( $t && $t->assignee_id ) {
			self::add( $t->assignee_id, $t->id, ( $t->name ?: $t->email ) . ' replied on ' . Tickets::ref( $t ) . ': ' . $t->subject, 'reply' );
		}
	}

	public static function add( $user_id, $ticket_id, $text, $why = '', $link = null ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return;
		}
		// Do not stack the same unread note.
		$dupe = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d AND ticket_id = %d AND read_at IS NULL AND text = %s', Db::t( 'notifications' ), $user_id, $ticket_id, mb_substr( $text, 0, 250 ) ) );
		if ( $dupe ) {
			return;
		}
		Db::insert( 'notifications', array( 'user_id' => $user_id, 'ticket_id' => $ticket_id ?: null, 'text' => mb_substr( $text, 0, 250 ), 'link' => $link ? mb_substr( $link, 0, 120 ) : null, 'created_at' => Db::now() ) );
		if ( Settings::get( 'notify_email', 1 ) && in_array( $why, array( 'assigned', 'mention', 'reply' ), true ) && get_user_meta( $user_id, 'mellodesk_email_notes', true ) !== 'no' && $user_id !== get_current_user_id() ) {
			$u = get_userdata( $user_id );
			if ( $u ) {
				$url = admin_url( 'admin.php?page=mellodesk#/conversations/' . (int) $ticket_id );
				try {
					Mailer::send( array(
						'to'        => $u->user_email,
						'from'      => Settings::get( 'support_from_email' ),
						'from_name' => 'Mello',
						'subject'   => $text,
						'html'      => '<p style="font-family:Arial,sans-serif;font-size:15px">' . esc_html( $text ) . '</p><p><a href="' . esc_url( $url ) . '" style="font-family:Arial,sans-serif">Open the conversation</a></p>',
						'text'      => $text . "\n\n" . $url,
						'headers'   => array( 'Auto-Submitted' => 'auto-generated' ),
						'layout'    => 'team',
					), 'support' );
				} catch ( \Throwable $e ) { // a failed notice never breaks the inbox
					Log::warning( 'send', 'Team email notice not sent: ' . $e->getMessage() );
				}
			}
		}
	}

	/** @name in a note pings that teammate. */
	public static function mentions( $t, $body, $by ) {
		if ( ! preg_match_all( '/@([\p{L}\p{N}._-]{2,40})/u', (string) $body, $m ) ) {
			return;
		}
		$who = get_userdata( $by );
		foreach ( Router::team() as $id ) {
			$u = get_userdata( $id );
			if ( ! $u || $id === (int) $by ) {
				continue;
			}
			$handles = array_map( 'mb_strtolower', array( $u->user_login, $u->user_nicename, (string) $u->first_name, str_replace( ' ', '', $u->display_name ) ) );
			foreach ( $m[1] as $h ) {
				if ( in_array( mb_strtolower( $h ), $handles, true ) ) {
					self::add( $id, $t->id, ( $who ? $who->display_name : 'Someone' ) . ' mentioned you on ' . Tickets::ref( $t ) . ': ' . $t->subject, 'mention' );
					break;
				}
			}
		}
	}

	public static function for_user( $user_id, $limit = 30 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d', Db::t( 'notifications' ), $user_id, $limit ) );
	}

	public static function unread( $user_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND read_at IS NULL', Db::t( 'notifications' ), $user_id ) );
	}

	public static function mark_read( $user_id, $ids = null ) {
		global $wpdb;
		if ( ! $ids ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET read_at = %s WHERE user_id = %d AND read_at IS NULL', Db::t( 'notifications' ), Db::now(), $user_id ) );
			return;
		}
		$ids = Db::ids( (array) $ids );
		$ph  = Db::ph( $ids );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET read_at = %s WHERE user_id = %d AND read_at IS NULL AND id IN ($ph)", array_merge( array( Db::t( 'notifications' ), Db::now(), $user_id ), $ids ) ) );
	}
}
