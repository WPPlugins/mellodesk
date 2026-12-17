<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/**
 * Webhooks (no login, a secret token in the URL instead):
 *   POST /wp-json/mellodesk/v1/inbound/{token}             incoming support email (SES/Postmark/Mailgun/SendGrid/JSON)
 *   POST /wp-json/mellodesk/v1/tickets/{token}             open a ticket from anywhere {email,name,subject,message,order_id}
 */
class Rest {

	const NS = 'mellodesk/v1';

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		Api\InboxApi::routes();
		Api\CustomersApi::routes();
		Api\KbApi::routes();
		Api\ReportsApi::routes();
		Api\SystemApi::routes();
		Api\StoreApi::routes();
		Api\MailboxApi::routes();
		Api\EmailApi::routes();
		Api\SetupApi::routes();
		Api\AiApi::routes();
		Support\Chat::routes();
		register_rest_route( self::NS, '/inbound/(?P<token>[A-Za-z0-9]+)', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'inbound' ),
			'permission_callback' => array( __CLASS__, 'can_post' ),
		) );
		register_rest_route( self::NS, '/cron/(?P<token>[a-f0-9]+)', array(
			'methods'             => array( 'GET', 'POST' ),
			'callback'            => array( __CLASS__, 'cron' ),
			'permission_callback' => array( __CLASS__, 'can_cron' ),
		) );
		register_rest_route( self::NS, '/tickets/(?P<token>[A-Za-z0-9]+)', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'ticket' ),
			'permission_callback' => array( __CLASS__, 'can_post' ),
		) );
	}

	/** permission_callback for the inbound-mail and ticket webhooks: the secret token in the address. */
	public static function can_post( \WP_REST_Request $r ) {
		return self::token_ok( $r['token'], 'inbound_token' ) ? true : new \WP_Error( 'rest_forbidden', 'not found', array( 'status' => 404 ) );
	}

	/** permission_callback for the server cron address: the site's own signature in the address. */
	public static function can_cron( \WP_REST_Request $r ) {
		return Db::verify( 'cron', (string) $r['token'], 24 ) ? true : new \WP_Error( 'rest_forbidden', 'not found', array( 'status' => 404 ) );
	}

	/** Server cron: runs due jobs at most once every 50 seconds, however often it is called. */
	public static function cron() {
		if ( get_transient( 'mellodesk_cron_ran' ) ) {
			return self::text( 'ok: ran less than a minute ago' );
		}
		set_transient( 'mellodesk_cron_ran', 1, 50 );
		update_option( 'mellodesk_cron_seen', time(), false );
		return self::text( 'ok: ' . Queue::run_due( 'Server cron' ) . ' jobs ran' );
	}

	private static function token_ok( $given, $key ) {
		return hash_equals( (string) Settings::get( $key ), (string) $given );
	}

	private static function text( $s, $code = 200 ) {
		return new \WP_REST_Response( $s, $code );
	}

	public static function inbound( \WP_REST_Request $r ) {
		if ( ! self::token_ok( $r['token'], 'inbound_token' ) ) {
			return self::text( 'not found', 404 );
		}
		return self::text( Support\Inbound::handle( $r ) );
	}

	public static function ticket( \WP_REST_Request $r ) {
		if ( ! self::token_ok( $r['token'], 'inbound_token' ) ) {
			return self::text( 'not found', 404 );
		}
		$t = Support\Inbox::receive( array(
			'email'     => sanitize_email( (string) $r->get_param( 'email' ) ),
			'name'      => sanitize_text_field( (string) $r->get_param( 'name' ) ),
			'subject'   => sanitize_text_field( (string) $r->get_param( 'subject' ) ),
			'body'      => sanitize_textarea_field( (string) $r->get_param( 'message' ) ),
			'order_ref' => sanitize_text_field( (string) $r->get_param( 'order_id' ) ),
			'channel'   => 'api',
			'force_new' => true,
		) );
		return new \WP_REST_Response( $t ? array( 'ticket' => (int) $t->id, 'reference' => Support\Tickets::reference( $t ) ) : array( 'error' => 'email and message are required' ), $t ? 201 : 422 );
	}
}
