<?php
namespace MelloDesk\Mail;

use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Support\Notify;

defined( 'ABSPATH' ) || exit;

/**
 * Is email working? The worst mail problem is a silent one: nothing arrives and nobody notices.
 * Checked every hour; managers are told once per problem (in Mello and by email),
 * and the app shows a banner until it is fixed.
 */
class Health {

	const ALERTED = 'mellodesk_mail_alerted';

	/** When the current mailbox setup was saved: problems from before it are not shown (they were about the old setup). */
	const SINCE = 'mellodesk_mail_since';

	/** When a manager last pressed Dismiss on the email problems. */
	const DISMISSED = 'mellodesk_mail_dismissed';

	/** A new setup was saved: forget old problems and their alert. */
	public static function new_setup() {
		update_option( self::SINCE, time(), false );
		delete_option( self::ALERTED );
	}

	/** "Dismiss": hide the send problems seen so far. New ones show again. */
	public static function dismiss() {
		update_option( self::DISMISSED, time(), false );
		delete_option( self::ALERTED ); // the hourly check raises it again if a problem is still going on
	}

	public static function status() {
		global $wpdb;
		$mode  = Mailbox::mode();
		$st    = Mailbox::state();
		$last  = (int) max( (int) get_option( 'mellodesk_inbound_last_at', 0 ), (int) ( $st['last_mail_at'] ?? 0 ) );
		$t     = Db::t( 'ticket_messages' );
		// Only problems since the current setup and after the last Dismiss count (dates are whole seconds).
		// Dismiss hides what happened up to and including its second; a new setup hides only what came before it.
		$hide  = max( (int) get_option( self::SINCE, 0 ), (int) get_option( self::DISMISSED, 0 ) ? (int) get_option( self::DISMISSED ) + 1 : 0 );
		$from  = max( time() - DAY_IN_SECONDS, $hide );
		$from7 = max( time() - 7 * DAY_IN_SECONDS, $hide );
		$sent  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE delivery IN ('sent','chat') AND created_at > %s", $t, Db::ago( DAY_IN_SECONDS ) ) );
		// A reply that went out after a failure means sending was fixed: older failures no longer count.
		$ok_at = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM %i WHERE delivery = 'sent' AND kind IN ('reply','ai','system')", $t ) );
		$after = max( gmdate( 'Y-m-d H:i:s', $from ), $ok_at );
		$fails = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MAX(created_at) AS at FROM %i WHERE delivery = 'failed' AND created_at >= %s", $t, $after ) );
		$err   = $wpdb->get_var( $wpdb->prepare( "SELECT error FROM %i WHERE delivery = 'failed' AND created_at >= %s ORDER BY id DESC LIMIT 1", $t, $after ) );
		// The newest send attempt: if it failed and nothing went out since, replies are not reaching anyone.
		$tries = $wpdb->get_results( $wpdb->prepare( "SELECT delivery, error, created_at FROM %i WHERE delivery IN ('sent','failed') AND kind IN ('reply','ai','system') AND created_at >= %s ORDER BY id DESC LIMIT 2", $t, gmdate( 'Y-m-d H:i:s', $from7 ) ) );
		$lastf = $tries ? $tries[0] : null;
		// One hiccup is not a problem; two failures in a row, or a failure with nothing sent all day, is.
		$stuck = $lastf && $lastf->delivery === 'failed' && strtotime( $lastf->created_at . ' UTC' ) > time() - DAY_IN_SECONDS && ( ( isset( $tries[1] ) && $tries[1]->delivery === 'failed' ) || ! (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE delivery = 'sent' AND created_at > %s", $t, Db::ago( DAY_IN_SECONDS ) ) ) );
		$bounc = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MAX(created_at) AS at FROM %i WHERE delivery = 'bounced' AND created_at >= %s", $t, gmdate( 'Y-m-d H:i:s', $from7 ) ) );
		$oauth = OAuth::account();
		$skip  = $st['last_skipped'] ?? null;
		$out   = array(
			'mode'        => $mode,
			'account'     => $mode === 'oauth' && $oauth ? array( 'provider' => $oauth['provider'], 'email' => $oauth['email'] ) : ( $mode === 'imap' ? array( 'email' => Settings::get( 'imap_user' ), 'host' => Settings::get( 'imap_host' ) ) : null ),
			'last_mail'   => $last ?: null,
			'last_check'  => $st['last_check'] ?? null,
			'error'       => (string) ( $st['last_error'] ?? '' ),
			'error_since' => (int) ( $st['error_since'] ?? 0 ) ?: null,
			'fetched'     => (int) ( $st['fetched_total'] ?? 0 ),
			'sent_24h'    => $sent,
			'failed_24h'  => (int) $fails->n, // failures still going on (since setup, Dismiss and the last good send)
			'failed_at'   => $fails->at ? strtotime( $fails->at . ' UTC' ) : null,
			'send_error'  => (string) $err,
			'driver'      => Mailer::driver( 'support' ),
			'bounced_7d'  => (int) $bounc->n,
			'bounced_at'  => $bounc->at ? strtotime( $bounc->at . ' UTC' ) : null,
			'last_send'   => $lastf ? array( 'ok' => $lastf->delivery === 'sent', 'stuck' => $stuck, 'error' => (string) $lastf->error, 'at' => strtotime( $lastf->created_at . ' UTC' ) ) : null,
			'skipped'     => ! empty( $skip['at'] ) && $skip['at'] > $from7 ? $skip : null,
		);
		$out['problem'] = self::problem( $out );
		return $out;
	}

	/** One plain sentence when something is wrong, else ''. */
	public static function problem( array $s ) {
		if ( in_array( $s['mode'], array( 'imap', 'oauth' ), true ) && $s['error'] && $s['error_since'] && $s['error_since'] < time() - 15 * MINUTE_IN_SECONDS ) {
			return 'Mello cannot read the support mailbox since ' . human_time_diff( $s['error_since'] ) . ': ' . $s['error'];
		}
		if ( ! empty( $s['last_send']['stuck'] ) && $s['last_send']['at'] > time() - DAY_IN_SECONDS ) {
			return 'Replies are not reaching customers: ' . $s['last_send']['error'];
		}
		if ( $s['failed_24h'] >= 3 ) {
			return $s['failed_24h'] . ' replies could not be sent in the last 24 hours' . ( $s['send_error'] ? ' (' . $s['send_error'] . ')' : '' ) . '.';
		}
		$quiet = (int) Settings::get( 'mail_quiet_hours', 48 );
		if ( $quiet > 0 && $s['last_mail'] && $s['last_mail'] < time() - $quiet * HOUR_IN_SECONDS ) {
			return 'No customer email arrived for ' . human_time_diff( $s['last_mail'] ) . '. If that is unusual, send a test email.';
		}
		return '';
	}

	/** Every hour: tell managers once when a problem starts, and once when it is fixed. */
	public static function hourly() {
		$s       = self::status();
		$problem = $s['problem'];
		$was     = (string) get_option( self::ALERTED, '' );
		if ( $problem && ! $was ) {
			update_option( self::ALERTED, $problem, false );
			self::tell( 'Email problem: ' . $problem );
		} elseif ( ! $problem && $was ) {
			delete_option( self::ALERTED );
			self::tell( 'Email works again.' );
		}
		return $problem;
	}

	private static function tell( $text ) {
		$url = admin_url( 'admin.php?page=mellodesk#/settings/mailbox' );
		foreach ( get_users( array( 'capability__in' => array( 'mellodesk_manage', 'manage_options' ), 'fields' => 'ID', 'number' => 20 ) ) as $uid ) {
			Notify::add( (int) $uid, 0, mb_substr( $text, 0, 240 ) );
		}
		// Email may be the broken part, so this goes through WordPress's own mail as well.
		wp_mail( get_option( 'admin_email' ), '[Mello] ' . mb_substr( $text, 0, 120 ), $text . "\n\n" . $url );
	}
}
