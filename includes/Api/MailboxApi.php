<?php
namespace MelloDesk\Api;

use MelloDesk\Crypt;
use MelloDesk\Settings;
use MelloDesk\Mail\Connect;
use MelloDesk\Mail\Detect;
use MelloDesk\Mail\Health;
use MelloDesk\Mail\Mailbox;
use MelloDesk\Mail\OAuth;

defined( 'ABSPATH' ) || exit;

/** The mailbox setup wizard and the email health panel. */
class MailboxApi extends Base {

	public static function routes() {
		self::route( 'GET', '/mailbox', array( __CLASS__, 'show' ), 'manage' );
		self::route( 'POST', '/mailbox/detect', array( __CLASS__, 'detect' ), 'manage' );
		self::route( 'POST', '/mailbox/connect', array( __CLASS__, 'connect' ), 'manage' );
		self::route( 'POST', '/mailbox/dismiss', array( __CLASS__, 'dismiss' ), 'manage' );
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
		);
	}

	/** Step 1 of the wizard: who hosts this address. With provider set, the owner's own answer to "Where is this email hosted?". */
	public static function detect( \WP_REST_Request $r ) {
		$provider = sanitize_key( self::str( $r, 'provider' ) );
		if ( $provider && in_array( $provider, Detect::HOSTED, true ) ) {
			return Detect::for_provider( self::str( $r, 'email' ), $provider );
		}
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
		foreach ( array( 'imap_secure', 'smtp_secure', 'provider' ) as $k ) {
			if ( isset( $raw[ $k ] ) ) {
				$in[ $k ] = sanitize_key( (string) $raw[ $k ] );
			}
		}
		foreach ( array( 'imap_port', 'smtp_port', 'imap_import_days' ) as $k ) {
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

	/**
	 * The one Connect button: find server settings that work (trying the usual ones), then save them.
	 * Nothing is saved unless reading (and sending, when asked) really works.
	 */
	public static function connect( \WP_REST_Request $r ) {
		$in = self::params( $r );
		if ( empty( $in['email'] ) || ! is_email( $in['email'] ) ) {
			return self::fail( 'Type the full email address, like support@yourshop.com.' );
		}
		$in['imap_user'] = ( $in['imap_user'] ?? '' ) ?: $in['email'];
		if ( ( $in['imap_pass'] ?? '' ) === '' && ! ( Settings::get( 'imap_pass' ) && Settings::get( 'imap_user' ) === $in['imap_user'] ) ) {
			return self::fail( 'Type the password of this mailbox.' );
		}
		$found = Connect::find( $in );
		if ( ! $found['ok'] ) {
			return $found; // 200 with ok=false: the wizard shows the plain error and its fix
		}
		list( $in['imap_host'], $in['imap_port'], $in['imap_secure'] ) = $found['imap'];
		if ( $found['smtp'] ) {
			list( $in['smtp_host'], $in['smtp_port'], $in['smtp_secure'] ) = $found['smtp'];
			$in['smtp_user'] = $in['smtp_user'] ?? $in['imap_user'];
		}
		Mailbox::save_imap( $in );
		try {
			Mailbox::fetch(); // sets the starting point now, so email that arrives after this moment is brought in
		} catch ( \Throwable $e ) { // shown by the health panel
		}
		return array_merge( $found, array( 'message' => 'Mailbox connected. New email shows up in Mello within a minute.' ) );
	}

	public static function dismiss() {
		Health::dismiss();
		return array( 'ok' => true, 'health' => Health::status() );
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
