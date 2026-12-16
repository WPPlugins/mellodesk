<?php
namespace MelloDesk\Api;

use MelloDesk\Crypt;
use MelloDesk\Settings;
use MelloDesk\Mail\Detect;
use MelloDesk\Mail\Health;
use MelloDesk\Mail\Mailbox;
use MelloDesk\Mail\Mailer;
use MelloDesk\Mail\OAuth;

defined( 'ABSPATH' ) || exit;

/** The mailbox setup wizard and the email health panel. */
class MailboxApi extends Base {

	public static function routes() {
		self::route( 'GET', '/mailbox', array( __CLASS__, 'show' ), 'manage' );
		self::route( 'POST', '/mailbox/detect', array( __CLASS__, 'detect' ), 'manage' );
		self::route( 'POST', '/mailbox/test', array( __CLASS__, 'test' ), 'manage' );
		self::route( 'POST', '/mailbox/save', array( __CLASS__, 'save' ), 'manage' );
		self::route( 'POST', '/mailbox/fetch', array( __CLASS__, 'fetch' ), 'manage' );
		self::route( 'POST', '/mailbox/roundtrip', array( __CLASS__, 'roundtrip' ), 'manage' );
		self::route( 'GET', '/mailbox/roundtrip', array( __CLASS__, 'roundtrip_check' ), 'manage' );
		self::route( 'POST', '/mailbox/oauth', array( __CLASS__, 'oauth' ), 'manage' );
		self::route( 'POST', '/mailbox/oauth-app', array( __CLASS__, 'oauth_app' ), 'manage' );
		self::route( 'POST', '/mailbox/disconnect', array( __CLASS__, 'disconnect' ), 'manage' );
	}

	public static function show() {
		return array(
			'health'   => Health::status(),
			'imap'     => array(
				'host' => Settings::get( 'imap_host' ), 'port' => (int) Settings::get( 'imap_port', 993 ), 'secure' => Settings::get( 'imap_secure', 'ssl' ),
				'user' => Settings::get( 'imap_user' ), 'has_pass' => (bool) Settings::get( 'imap_pass' ), 'folder' => Settings::get( 'imap_folder', 'INBOX' ),
				'mark_seen' => (bool) Settings::get( 'imap_mark_seen', 1 ), 'import_days' => (int) Settings::get( 'imap_import_days', 0 ),
			),
			'smtp'     => array( 'host' => Settings::get( 'smtp_host' ), 'port' => (int) Settings::get( 'smtp_port', 587 ), 'secure' => Settings::get( 'smtp_secure', 'tls' ), 'user' => Settings::get( 'smtp_user' ) ),
			'oauth'    => array(
				'google'       => OAuth::available( 'google' ),
				'microsoft'    => OAuth::available( 'microsoft' ),
				'redirect_uri' => OAuth::redirect_uri(),
				'own_app'      => array( 'google_id' => Settings::get( 'oauth_google_id' ), 'ms_id' => Settings::get( 'oauth_ms_id' ), 'google_secret' => (bool) Settings::get( 'oauth_google_secret' ), 'ms_secret' => (bool) Settings::get( 'oauth_ms_secret' ) ),
				'built_in'     => defined( 'MELLODESK_GOOGLE_CLIENT_ID' ) || defined( 'MELLODESK_MS_CLIENT_ID' ),
			),
			'from'     => Settings::get( 'support_from_email' ),
			'quiet_hours' => (int) Settings::get( 'mail_quiet_hours', 48 ),
		);
	}

	public static function detect( \WP_REST_Request $r ) {
		return Detect::guess( self::str( $r, 'email' ) );
	}

	/** Only the mailbox fields, each sanitized for what it is. */
	private static function params( \WP_REST_Request $r ) {
		$raw = (array) ( $r->get_json_params() ?: $r->get_params() );
		$in  = array();
		foreach ( array( 'imap_host', 'imap_user', 'imap_folder', 'smtp_host', 'smtp_user' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				$in[ $k ] = sanitize_text_field( (string) $raw[ $k ] );
			}
		}
		foreach ( array( 'imap_secure', 'smtp_secure', 'provider', 'mode' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				$in[ $k ] = sanitize_key( (string) $raw[ $k ] );
			}
		}
		foreach ( array( 'imap_port', 'smtp_port', 'imap_import_days', 'quiet_hours' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				$in[ $k ] = absint( $raw[ $k ] );
			}
		}
		foreach ( array( 'use_smtp', 'set_from' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				$in[ $k ] = empty( $raw[ $k ] ) ? 0 : 1;
			}
		}
		if ( isset( $raw['email'] ) ) {
			$in['email'] = sanitize_email( (string) $raw['email'] );
		}
		foreach ( array( 'imap_pass', 'smtp_pass' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				// Passwords are not sanitized: they may contain any character and are never shown or put in HTML.
				$in[ $k ] = Mailbox::clean_pass( (string) $raw[ $k ] );
			}
		}
		return $in;
	}

	/** Try reading and (optionally) sending with what the owner typed. Saves nothing. */
	public static function test( \WP_REST_Request $r ) {
		$in  = self::params( $r );
		$out = array( 'imap' => null, 'smtp' => null );
		try {
			$out['imap'] = Mailbox::test( $in );
		} catch ( \Throwable $e ) {
			$out['imap'] = array( 'ok' => false, 'error' => $e->getMessage() );
		}
		if ( ! empty( $in['use_smtp'] ) ) {
			$smtp = array(
				'smtp_host' => $in['smtp_host'] ?? '', 'smtp_port' => $in['smtp_port'] ?? 587, 'smtp_secure' => $in['smtp_secure'] ?? 'tls',
				'smtp_user' => $in['smtp_user'] ?? ( $in['imap_user'] ?? '' ), 'smtp_pass' => ( $in['smtp_pass'] ?? '' ) ?: ( $in['imap_pass'] ?? '' ),
			);
			if ( $smtp['smtp_pass'] === '' ) {
				$smtp['smtp_pass'] = Crypt::dec( Settings::get( 'smtp_pass' ) ) ?: Crypt::dec( Settings::get( 'imap_pass' ) );
			}
			try {
				Mailer::smtp_test( false, $smtp );
				$out['smtp'] = array( 'ok' => true );
			} catch ( \Throwable $e ) {
				$out['smtp'] = array( 'ok' => false, 'error' => $e->getMessage() );
			}
		}
		$out['ok'] = ! empty( $out['imap']['ok'] ) && ( empty( $in['use_smtp'] ) || ! empty( $out['smtp']['ok'] ) );
		return $out;
	}

	public static function save( \WP_REST_Request $r ) {
		$in = self::params( $r );
		if ( ( $in['mode'] ?? 'imap' ) === 'webhook' ) {
			Mailbox::disconnect();
			return array( 'ok' => true, 'message' => 'Mello now waits for email from your provider’s webhook.' );
		}
		if ( isset( $in['quiet_hours'] ) ) {
			Settings::put( array( 'mail_quiet_hours' => max( 0, (int) $in['quiet_hours'] ) ) );
		}
		$t = self::test( $r );
		if ( ! $t['ok'] ) {
			return self::fail( 'Not saved: ' . ( $t['imap']['error'] ?? $t['smtp']['error'] ?? 'the test failed.' ) );
		}
		Mailbox::save_imap( $in );
		try {
			Mailbox::fetch(); // sets the starting point now, so email that arrives after this moment is brought in
		} catch ( \Throwable $e ) { // shown by the health panel
		}
		return array( 'ok' => true, 'message' => 'Mailbox connected. New email shows up in Mello within a minute.' );
	}

	public static function fetch() {
		if ( Mailbox::mode() === 'webhook' ) {
			throw new \RuntimeException( 'No mailbox is connected: email arrives through the webhook.' );
		}
		delete_transient( 'mellodesk_mailbox_lock' );
		$n = Mailbox::fetch( 50 );
		return array( 'ok' => true, 'message' => $n ? $n . ' new email' . ( $n > 1 ? 's' : '' ) . ' brought in.' : 'Checked: no new email.', 'health' => Health::status() );
	}

	public static function roundtrip() {
		$code = Mailbox::roundtrip_start();
		return array( 'ok' => true, 'code' => $code, 'message' => 'Test email sent to ' . Settings::get( 'support_from_email' ) . '. Waiting for it to arrive…' );
	}

	public static function roundtrip_check() {
		return Mailbox::roundtrip_check();
	}

	public static function oauth( \WP_REST_Request $r ) {
		return array( 'url' => OAuth::start_url( self::str( $r, 'provider' ), get_current_user_id() ) );
	}

	/** "Use your own Google / Microsoft app" (until a shared app is built in). */
	public static function oauth_app( \WP_REST_Request $r ) {
		$put = array( 'oauth_google_id' => self::str( $r, 'google_id' ), 'oauth_ms_id' => self::str( $r, 'ms_id' ) );
		foreach ( array( 'google_secret' => 'oauth_google_secret', 'ms_secret' => 'oauth_ms_secret' ) as $k => $opt ) {
			$v = trim( (string) $r->get_param( $k ) );
			if ( $v === '' ) {
				continue; // empty keeps the saved secret
			}
			if ( preg_match( '/[^\x21-\x7e]|[<>"\'\\\\]/', $v ) ) {
				return self::fail( 'That client secret has characters a Google or Microsoft secret never has. Paste it again.' );
			}
			$put[ $opt ] = Crypt::enc( sanitize_text_field( $v ) );
		}
		Settings::put( $put );
		return array( 'ok' => true, 'message' => 'Saved.' );
	}

	public static function disconnect() {
		Mailbox::disconnect();
		return array( 'ok' => true, 'message' => 'Disconnected. Email now arrives only through the webhook.' );
	}
}
