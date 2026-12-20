<?php
namespace MelloDesk\Mail;

use MelloDesk\Log;
use MelloDesk\Crypt;
use MelloDesk\Db;
use MelloDesk\Rest;
use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * "Connect Google" / "Connect Microsoft": the mailbox is read (IMAP) and mail is sent (SMTP) with
 * OAuth tokens instead of a password. Google and Microsoft no longer accept plain passwords.
 *
 * The app's client id and secret come from (first found):
 *   constants MELLODESK_GOOGLE_CLIENT_ID / MELLODESK_GOOGLE_CLIENT_SECRET, MELLODESK_MS_CLIENT_ID / MELLODESK_MS_CLIENT_SECRET,
 *   the "mellodesk_oauth_client" filter, or Settings (bring your own app).
 */
class OAuth {

	const PROVIDERS = array(
		'google'    => array(
			'label' => 'Google',
			'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token' => 'https://oauth2.googleapis.com/token',
			'scope' => 'openid email https://mail.google.com/',
			'extra' => array( 'access_type' => 'offline', 'prompt' => 'consent' ),
			'imap'  => array( 'imap.gmail.com', 993, 'ssl' ),
			'smtp'  => array( 'smtp.gmail.com', 587, 'tls' ),
		),
		'microsoft' => array(
			'label' => 'Microsoft',
			'auth'  => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
			'token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
			'scope' => 'openid email offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send',
			'extra' => array( 'prompt' => 'select_account' ),
			'imap'  => array( 'outlook.office365.com', 993, 'ssl' ),
			'smtp'  => array( 'smtp.office365.com', 587, 'tls' ),
		),
	);

	const OPTION = 'mellodesk_mail_oauth';

	/** Tests replace the token endpoint: callable(provider, params): array */
	public static $http = null;

	public static function hooks() {
		add_action( 'rest_api_init', function () {
			// Public on purpose: Google/Microsoft redirect the browser here without a WordPress nonce.
			// callback() checks the signed, 30-minute "state" and that its user can manage Mello.
			register_rest_route( Rest::NS, '/oauth/callback', array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'callback' ),
				'permission_callback' => '__return_true',
			) );
		} );
	}

	public static function redirect_uri() {
		return rest_url( Rest::NS . '/oauth/callback' );
	}

	public static function client( $provider ) {
		$c = array( 'id' => '', 'secret' => '' );
		if ( $provider === 'google' && defined( 'MELLODESK_GOOGLE_CLIENT_ID' ) ) {
			$c = array( 'id' => MELLODESK_GOOGLE_CLIENT_ID, 'secret' => defined( 'MELLODESK_GOOGLE_CLIENT_SECRET' ) ? MELLODESK_GOOGLE_CLIENT_SECRET : '' );
		} elseif ( $provider === 'microsoft' && defined( 'MELLODESK_MS_CLIENT_ID' ) ) {
			$c = array( 'id' => MELLODESK_MS_CLIENT_ID, 'secret' => defined( 'MELLODESK_MS_CLIENT_SECRET' ) ? MELLODESK_MS_CLIENT_SECRET : '' );
		} else {
			$k = $provider === 'google' ? 'google' : 'ms';
			$c = array( 'id' => trim( (string) Settings::get( 'oauth_' . $k . '_id' ) ), 'secret' => Crypt::dec( Settings::get( 'oauth_' . $k . '_secret' ) ) );
		}
		return apply_filters( 'mellodesk_oauth_client', $c, $provider );
	}

	public static function available( $provider ) {
		$c = self::client( $provider );
		return isset( self::PROVIDERS[ $provider ] ) && $c['id'] !== '' && $c['secret'] !== '';
	}

	/** Where the "Connect" button sends the owner. */
	public static function start_url( $provider, $user_id ) {
		if ( ! self::available( $provider ) ) {
			throw new \RuntimeException( 'Connecting ' . ( self::PROVIDERS[ $provider ]['label'] ?? $provider ) . ' is not set up on this site yet. Add the app’s client ID and secret under “Use your own Google / Microsoft app”.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		$p     = self::PROVIDERS[ $provider ];
		$ts    = time();
		$state = $provider . '.' . (int) $user_id . '.' . $ts . '.' . Db::sign( 'oauth|' . $provider . '|' . $user_id . '|' . $ts, 24 );
		return add_query_arg( array_map( 'rawurlencode', array_merge( array(
			'client_id'     => self::client( $provider )['id'],
			'redirect_uri'  => self::redirect_uri(),
			'response_type' => 'code',
			'scope'         => $p['scope'],
			'state'         => $state,
		), $p['extra'] ) ), $p['auth'] );
	}

	/** Google / Microsoft send the owner back here with a code. */
	public static function callback( \WP_REST_Request $r ) {
		$back = admin_url( 'admin.php?page=mellodesk#/settings/mailbox' );
		$fail = function ( $why ) use ( $back ) {
			return self::redirect( add_query_arg( 'mellodesk_oauth_error', rawurlencode( $why ), $back ) );
		};
		$parts = explode( '.', sanitize_text_field( (string) $r->get_param( 'state' ) ) );
		if ( count( $parts ) !== 4 || ! Db::verify( 'oauth|' . $parts[0] . '|' . $parts[1] . '|' . $parts[2], $parts[3], 24 ) || (int) $parts[2] < time() - 1800 ) {
			return $fail( 'The sign-in link expired. Try again.' );
		}
		if ( $r->get_param( 'error' ) ) {
			return $fail( 'Not connected: ' . sanitize_text_field( (string) ( $r->get_param( 'error_description' ) ?: $r->get_param( 'error' ) ) ) );
		}
		if ( ! user_can( (int) $parts[1], 'mellodesk_manage' ) && ! user_can( (int) $parts[1], 'manage_options' ) ) {
			return $fail( 'Only a manager can connect the mailbox.' );
		}
		try {
			self::exchange( $parts[0], sanitize_text_field( (string) $r->get_param( 'code' ) ) );
		} catch ( \Throwable $e ) {
			Log::error( 'mailbox', 'Mailbox sign-in not finished: ' . $e->getMessage() );
			return $fail( $e->getMessage() );
		}
		return self::redirect( add_query_arg( 'mellodesk_oauth', 'connected', $back ) );
	}

	private static function redirect( $url ) {
		$res = new \WP_REST_Response( null, 302 );
		$res->header( 'Location', $url );
		return $res;
	}

	/** Code → tokens, then make this account the support mailbox. */
	public static function exchange( $provider, $code ) {
		$c   = self::client( $provider );
		$tok = self::token_request( $provider, array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => self::redirect_uri(),
			'client_id'     => $c['id'],
			'client_secret' => $c['secret'],
		) );
		if ( empty( $tok['refresh_token'] ) ) {
			throw new \RuntimeException( 'The account did not give lasting access. Remove Mello from the account’s connected apps and connect again.' );
		}
		$email = self::email_from( $tok );
		if ( ! is_email( $email ) ) {
			throw new \RuntimeException( 'Could not read the email address of the account.' );
		}
		update_option( self::OPTION, array(
			'provider' => $provider,
			'email'    => $email,
			'refresh'  => Crypt::enc( $tok['refresh_token'] ),
			'access'   => Crypt::enc( $tok['access_token'] ?? '' ),
			'expires'  => time() + (int) ( $tok['expires_in'] ?? 3000 ) - 60,
			'at'       => time(),
		), false );
		Mailbox::use_oauth( $provider, $email );
		try {
			Mailbox::fetch();
		} catch ( \Throwable $e ) { // shown by the health panel
		}
		return $email;
	}

	public static function account() {
		$a = get_option( self::OPTION );
		return is_array( $a ) && ! empty( $a['refresh'] ) ? $a : null;
	}

	public static function disconnect() {
		delete_option( self::OPTION );
	}

	/** A fresh access token (refreshed when it is about to expire). */
	public static function access_token() {
		$a = self::account();
		if ( ! $a ) {
			throw new \RuntimeException( 'No Google or Microsoft account is connected.' );
		}
		if ( (int) $a['expires'] > time() + 30 && Crypt::dec( $a['access'] ) !== '' ) {
			return Crypt::dec( $a['access'] );
		}
		$c   = self::client( $a['provider'] );
		$why = Crypt::problem( 'oauth' ) ?: ( $c['secret'] === '' ? Crypt::problem( $a['provider'] === 'google' ? 'oauth_google_secret' : 'oauth_ms_secret' ) : '' );
		if ( $why !== '' ) {
			// MEL-149: saved under the old security keys; asking Google/Microsoft would only fail.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text for the admin app's JSON and the health panel; React escapes it.
			throw new \RuntimeException( $why );
		}
		$tok = self::token_request( $a['provider'], array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => Crypt::dec( $a['refresh'] ),
			'client_id'     => $c['id'],
			'client_secret' => $c['secret'],
		) );
		$a['access']  = Crypt::enc( $tok['access_token'] );
		$a['expires'] = time() + (int) ( $tok['expires_in'] ?? 3000 ) - 60;
		if ( ! empty( $tok['refresh_token'] ) ) {
			$a['refresh'] = Crypt::enc( $tok['refresh_token'] ); // Microsoft rotates them
		}
		update_option( self::OPTION, $a, false );
		return $tok['access_token'];
	}

	private static function token_request( $provider, array $params ) {
		if ( self::$http ) {
			$data = call_user_func( self::$http, $provider, $params );
		} else {
			$res = wp_remote_post( self::PROVIDERS[ $provider ]['token'], array( 'timeout' => 20, 'body' => $params ) );
			if ( is_wp_error( $res ) ) {
				throw new \RuntimeException( 'Could not reach ' . self::PROVIDERS[ $provider ]['label'] . ': ' . $res->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
			}
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		}
		if ( ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$why = is_array( $data ) ? ( $data['error_description'] ?? $data['error'] ?? '' ) : '';
			if ( is_array( $data ) && ( $data['error'] ?? '' ) === 'invalid_grant' ) {
				$why = 'Access was removed or expired. Connect the account again.';
			}
			throw new \RuntimeException( self::PROVIDERS[ $provider ]['label'] . ' said no' . ( $why ? ': ' . $why : '.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return $data;
	}

	private static function email_from( array $tok ) {
		$parts = explode( '.', (string) ( $tok['id_token'] ?? '' ) );
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$claims = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $parts[1] ) % 4 ) % 4 ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads the claims (email) of the Google/Microsoft sign-in token, never code.
		return strtolower( (string) ( $claims['email'] ?? $claims['preferred_username'] ?? '' ) );
	}

	/** base64 "user=…^Aauth=Bearer …^A^A" for SMTP/IMAP XOAUTH2. */
	public static function xoauth2( $email, $token ) {
		return base64_encode( "user={$email}\x01auth=Bearer {$token}\x01\x01" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- XOAUTH2 login string (RFC 7628), not hiding code.
	}
}
