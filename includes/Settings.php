<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/** All plugin settings live in one option, with safe defaults. */
class Settings {

	const OPTION = 'mellodesk_settings';

	private static $cache = null;

	public static function defaults_list() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'example.com';
		$name    = get_bloginfo( 'name' );
		$support = strpos( $host, '.' ) !== false ? 'support@' . $host : get_option( 'admin_email' ); // localhost has no real domain
		return array(
			// Mailbox
			'support_from_name'    => $name . ' Support',
			'support_from_email'   => $support,
			'support_plus_address' => 0,
			'support_signature'    => $name . ' Support',
			'company_address'      => '',
			'email_design'         => array(), // 2.6: Settings → Email design. Only what the owner changed; the rest comes from WooCommerce (Mail\Layout::auto)
			// Sending (support email goes through one provider)
			'driver'               => 'wp_mail',
			'support_driver'       => '',
			'ses_key'              => '',
			'ses_secret'           => '',
			'ses_region'           => 'us-east-1',
			'ses_configuration_set'=> '',
			'sendgrid_key'         => '',
			'mailgun_key'          => '',
			'mailgun_domain'       => '',
			'mailgun_region'       => 'us',
			'postmark_token'       => '',
			'postmark_stream'      => 'outbound',
			'brevo_key'            => '',
			'smtp_host'            => '',
			'smtp_port'            => '587',
			'smtp_secure'          => 'tls',
			'smtp_user'            => '',
			'smtp_pass'            => '',
			'from_name'            => $name,
			'from_email'           => get_option( 'admin_email' ),
			'webhook_token'        => wp_generate_password( 24, false ),
			'inbound_token'        => wp_generate_password( 32, false ),
			// Auto reply & hours
			'auto_reply'           => 1,
			'auto_reply_subject'   => 'We got your message',
			'auto_reply_body'      => "Hi {{first_name}},\n\nThanks for reaching out! We got your message and a real person will reply soon, usually within a few hours.\n\nYou can just reply to this email to add anything else.",
			'auto_reply_after_hours' => "Hi {{first_name}},\n\nThanks for reaching out! Our team is offline right now. We will reply when we are back ({{next_open}}).",
			'hours_enabled'        => 0,
			'hours'                => array(
				'mon' => array( '09:00', '17:00' ), 'tue' => array( '09:00', '17:00' ), 'wed' => array( '09:00', '17:00' ),
				'thu' => array( '09:00', '17:00' ), 'fri' => array( '09:00', '17:00' ), 'sat' => null, 'sun' => null,
			),
			// Routing
			'routing'              => 'off',   // off | round_robin | balanced
			'routing_people'       => array(), // empty = everyone with support access
			'routing_skip_away'    => 1,
			// Satisfaction ratings
			'csat_enabled'         => 1,
			'csat_question'        => 'How would you rate my reply?',
			'csat_comment'         => 1,
			// Conversations
			'close_pending_days'   => 7,
			'notify_email'         => 1,       // email agents on assignment / customer replies
			'ticket_fields'        => array(),
			'contact_fields'       => array(),
			// Site widget (Beacon-like)
			'widget_enabled'       => 1,
			'widget_color'         => '#1f5c56',
			'widget_position'      => 'right',
			'widget_title'         => 'Hi there 👋',
			'widget_greeting'      => 'Ask us anything, or search our help articles.',
			'widget_docs'          => 1,
			'widget_chat'          => 1,
			'widget_chat_offline'  => 'form', // form | hide
			'widget_ask_name'      => 1,
			'widget_pages'         => 'all',  // all | woo | shortcode
			'widget_exclude'       => '',
			'widget_label'         => 'Help',
			'widget_avatars'       => 1,
			'gravatar'             => 0,      // photos from gravatar.com: only when the owner turns it on
			'chat_wait_minutes'    => 3,      // no agent picked up after X minutes → tell visitor we will email
			// Conversations
			'thanks_keep_closed'   => 1,  // 2.2: a plain "thanks" does not reopen a closed conversation
			'holidays'             => '', // 2.2: one per line, e.g. 2026-12-16 Victory Day, or 2027-03-30 to 2027-04-02 Eid
			// WooCommerce
			'woo_sync'             => 1,
			// Customer self-service (order tracking in the widget)
			'self_track'           => 1,
			'self_downloads'       => 1,
			'self_download_links'  => 1,
			// 2.1: the support mailbox (IMAP / Google / Microsoft)
			'mailbox_mode'         => 'webhook', // webhook | imap | oauth
			'imap_host'            => '',
			'imap_port'            => 993,
			'imap_secure'          => 'ssl',
			'imap_user'            => '',
			'imap_pass'            => '',
			'imap_folder'          => 'INBOX',
			'imap_mark_seen'       => 1,
			'imap_import_days'     => 0,
			'mail_quiet_hours'     => 48,
			'oauth_google_id'      => '',
			'oauth_google_secret'  => '',
			'oauth_ms_id'          => '',
			'oauth_ms_secret'      => '',
			'vip_spent'            => 500,
			// Plugins → Delete keeps every conversation unless the owner turns this on (uninstall.php).
			'delete_data_on_uninstall' => 0,
		);
	}

	public static function defaults() {
		$current = get_option( self::OPTION );
		$merged  = array_merge( self::defaults_list(), is_array( $current ) ? $current : array() );
		update_option( self::OPTION, $merged );
		self::$cache = null;
	}

	public static function all() {
		if ( self::$cache === null ) {
			$v           = get_option( self::OPTION );
			self::$cache = array_merge( self::defaults_list_cached(), is_array( $v ) ? $v : array() );
		}
		return self::$cache;
	}

	private static function defaults_list_cached() {
		static $d = null;
		if ( $d === null ) {
			$d = self::defaults_list();
		}
		return $d;
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) && $all[ $key ] !== null ? $all[ $key ] : $default;
	}

	public static function put( array $values ) {
		$all = self::all();
		foreach ( $values as $k => $v ) {
			$all[ $k ] = $v;
		}
		update_option( self::OPTION, $all );
		self::$cache = null;
	}
}
