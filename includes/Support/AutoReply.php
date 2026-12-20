<?php
namespace MelloDesk\Support;

use MelloDesk\Log;
use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Mail\Mailer;

defined( 'ABSPATH' ) || exit;

/** "We got your message" — once per person per hour, a different text after hours. Never for robots or chats. */
class AutoReply {

	public static function maybe( $t ) {
		if ( ! Settings::get( 'auto_reply', 1 ) || $t->channel === 'chat' ) {
			return false;
		}
		$key = 'mellodesk_ar_' . md5( $t->email );
		if ( get_transient( $key ) ) {
			return false;
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );
		$after = Hours::enabled() && ! Hours::open_now();
		$body  = Tickets::fill( $after ? Settings::get( 'auto_reply_after_hours' ) : Settings::get( 'auto_reply_body' ), $t );
		$body .= "\n\n" . Settings::get( 'support_signature' );
		$id    = Tickets::add_message( $t->id, 'system', "Auto reply sent:\n\n" . $body );
		try {
			Mailer::send( array(
				'to'        => $t->email,
				'to_name'   => (string) $t->name,
				'from'      => Settings::get( 'support_from_email' ),
				'from_name' => Settings::get( 'support_from_name' ),
				'reply_to'  => Replies::reply_address( $t ),
				'subject'   => Settings::get( 'auto_reply_subject', 'We got your message' ) . ' ' . Tickets::reference( $t ),
				'html'      => '<div>' . Replies::html_body( $body ) . '</div>',
				'text'      => $body,
				'headers'   => array( 'Auto-Submitted' => 'auto-replied', 'X-Mellodesk-Ticket' => (string) $t->id ),
				'layout'    => 'customer',
			), 'support' );
			Db::update( 'ticket_messages', $id, array( 'delivery' => 'sent' ) );
			return true;
		} catch ( \Throwable $e ) {
			Log::error( 'send', 'Auto-reply not sent: ' . $e->getMessage(), array( 'ticket' => (int) $t->id ) );
			Db::update( 'ticket_messages', $id, array( 'delivery' => 'failed', 'error' => mb_substr( $e->getMessage(), 0, 250 ) ) );
			return false;
		}
	}
}
