<?php
namespace MelloDesk\Api;

use MelloDesk\Db;
use MelloDesk\Plugin;
use MelloDesk\Queue;
use MelloDesk\Settings;
use MelloDesk\Crm\Woo;
use MelloDesk\Mail\Mailer;
use MelloDesk\Support\Tickets;
use MelloDesk\Support\Router;
use MelloDesk\Support\Hours;
use MelloDesk\Support\Notify;
use MelloDesk\Support\Docs;

defined( 'ABSPATH' ) || exit;

/** Boot, search, notifications, team, settings and tools. */
class SystemApi extends Base {

	const SECRETS = array( 'ses_secret', 'sendgrid_key', 'mailgun_key', 'postmark_token', 'brevo_key', 'smtp_pass', 'imap_pass', 'oauth_google_secret', 'oauth_ms_secret' );

	public static function routes() {
		self::route( 'GET', '/boot', array( __CLASS__, 'boot' ), 'support' );
		self::route( 'POST', '/ping', array( __CLASS__, 'ping' ), 'support' );
		self::route( 'GET', '/search', array( __CLASS__, 'search' ), 'support' );
		self::route( 'GET', '/notifications', array( __CLASS__, 'notifications' ), 'support' );
		self::route( 'POST', '/notifications/read', array( __CLASS__, 'notifications_read' ), 'support' );
		self::route( 'PUT', '/me', array( __CLASS__, 'me_save' ), 'support' );

		self::route( 'GET', '/settings', array( __CLASS__, 'settings' ), 'manage' );
		self::route( 'PUT', '/settings', array( __CLASS__, 'settings_save' ), 'manage' );
		self::route( 'POST', '/settings/clear', array( __CLASS__, 'clear_secret' ), 'manage' );
		self::route( 'POST', '/team/(?P<id>\d+)', array( __CLASS__, 'team_save' ), 'manage' );
		self::route( 'POST', '/team/invite', array( __CLASS__, 'team_invite' ), 'manage' );
		self::route( 'POST', '/tools/(?P<tool>[a-z_]+)', array( __CLASS__, 'tool' ), 'manage' );
		self::route( 'POST', '/queue/run', array( __CLASS__, 'run_queue' ), 'support' );
		self::route( 'GET', '/log', array( __CLASS__, 'log' ), 'manage' );
		self::route( 'POST', '/log/clear', array( __CLASS__, 'log_clear' ), 'manage' );
		self::route( 'GET', '/system-info', array( __CLASS__, 'system_info' ), 'manage' );
	}

	public static function team() {
		$out = array();
		foreach ( Router::team() as $id ) {
			$u = get_userdata( $id );
			if ( ! $u ) {
				continue;
			}
			$seen  = (int) get_user_meta( $id, 'mellodesk_seen', true );
			$out[] = array(
				'id'      => (int) $id,
				'name'    => $u->display_name,
				'first'   => $u->first_name ?: $u->display_name,
				'login'   => $u->user_login,
				'email'   => $u->user_email,
				'avatar'  => \MelloDesk\Avatars::url( $id, 64 ),
				'status'  => get_user_meta( $id, 'mellodesk_status', true ) === 'away' ? 'away' : 'available',
				'online'  => $seen > time() - 180,
				'manage'  => user_can( $id, 'mellodesk_manage' ) || user_can( $id, 'manage_options' ),
				'open'    => Tickets::count_folder( 'mine', $id ),
			);
		}
		return $out;
	}

	/** Who is using the app and what they can see. Loaded once, refreshed by ping. */
	public static function boot() {
		$u = wp_get_current_user();
		update_user_meta( $u->ID, 'mellodesk_seen', time() );
		return array(
			'user'      => array( 'id' => $u->ID, 'name' => $u->display_name, 'first' => $u->first_name ?: $u->display_name, 'email' => $u->user_email, 'avatar' => \MelloDesk\Avatars::url( $u->ID, 64 ), 'status' => get_user_meta( $u->ID, 'mellodesk_status', true ) === 'away' ? 'away' : 'available', 'email_notes' => get_user_meta( $u->ID, 'mellodesk_email_notes', true ) !== 'no', 'signature' => (string) get_user_meta( $u->ID, 'mellodesk_signature', true ), 'fullscreen' => \MelloDesk\Admin\Menu::fullscreen( $u->ID ) ),
			'can'       => array( 'support' => Plugin::can( 'support' ), 'manage' => Plugin::can( 'manage' ) ),
			'site'      => array( 'name' => get_bloginfo( 'name' ), 'url' => home_url(), 'admin' => admin_url(), 'timezone' => wp_timezone_string(), 'currency' => Woo::active() && function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '$' ),
			'woo'       => Woo::active(),
			'team'      => self::team(),
			'tags'      => array_map( function ( $t ) {
				return array( 'name' => $t->name, 'color' => $t->color );
			}, \MelloDesk\Crm\Contacts::all_tags() ),
			'fields'    => array( 'ticket' => array_values( (array) Settings::get( 'ticket_fields', array() ) ), 'contact' => array_values( (array) Settings::get( 'contact_fields', array() ) ) ),
			'counts'    => Tickets::folder_counts( $u->ID ),
			'unread'    => Notify::unread( $u->ID ),
			'mail_problem' => Plugin::can( 'manage' ) ? (string) get_option( 'mellodesk_mail_alerted', '' ) : '',
			'setup'     => Plugin::can( 'manage' ) ? \MelloDesk\Setup::badge() + array( 'seen' => (bool) get_user_meta( $u->ID, 'mellodesk_setup_seen', true ) ) : null,
			'ai'        => array( 'ready' => \MelloDesk\Ai\Ai::ready(), 'tones' => \MelloDesk\Ai\Rewrite::tones() ), // AI buttons show only when the owner added a key (Settings → AI)
			'open_now'  => Hours::open_now(),
			'docs_url'  => Docs::url(),
			'labels'    => array(
				'statuses'   => Tickets::STATUSES,
				'priorities' => Tickets::PRIORITIES,
				'channels'   => Tickets::CHANNELS,
				'categories' => Tickets::CATEGORIES,
				'folders'    => Tickets::FOLDERS,
			),
			'version'   => MELLODESK_VERSION,
			'wp'        => get_bloginfo( 'version' ), // for "Copy details" when a screen fails
		);
	}

	/** Every 15–30 s from the app: presence + fresh counters. */
	public static function ping( \WP_REST_Request $r ) {
		$uid = get_current_user_id();
		update_user_meta( $uid, 'mellodesk_seen', time() );
		$out = array( 'counts' => Tickets::folder_counts( $uid ), 'unread' => Notify::unread( $uid ), 'mail_problem' => Plugin::can( 'manage' ) ? (string) get_option( 'mellodesk_mail_alerted', '' ) : '' );
		if ( Plugin::can( 'manage' ) ) {
			$out['setup'] = \MelloDesk\Setup::badge() + array( 'seen' => (bool) get_user_meta( $uid, 'mellodesk_setup_seen', true ) );
		}
		if ( self::bool( $r, 'team' ) ) {
			$out['team'] = self::team();
		}
		self::mailbox_while_open();
		return $out;
	}

	/**
	 * While someone has MelloDesk open, check the mailbox about once a minute, without waiting for
	 * WP-Cron (which only runs when the site gets a visit). One ping a minute claims the slot, so many
	 * tabs and teammates do not check more often; Mailbox::fetch() also holds its own lock.
	 * The check runs after the answer is sent where PHP-FPM allows it, so the ping stays fast.
	 *
	 * @return bool Whether a check was started.
	 */
	public static function mailbox_while_open() {
		if ( \MelloDesk\Mail\Mailbox::mode() === 'webhook' ) {
			return false;
		}
		$st = \MelloDesk\Mail\Mailbox::state();
		if ( ! empty( $st['last_check'] ) && $st['last_check'] > time() - 60 ) {
			return false;
		}
		if ( get_transient( 'mellodesk_ping_fetch' ) ) {
			return false;
		}
		set_transient( 'mellodesk_ping_fetch', 1, 55 );
		add_action( 'shutdown', array( __CLASS__, 'mailbox_check_now' ), 1000 );
		return true;
	}

	/** Runs at the end of the ping request. */
	public static function mailbox_check_now() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		\MelloDesk\Mail\Mailbox::tick();
	}

	public static function me_save( \WP_REST_Request $r ) {
		$uid = get_current_user_id();
		if ( $r->get_param( 'status' ) !== null ) {
			update_user_meta( $uid, 'mellodesk_status', self::str( $r, 'status' ) === 'away' ? 'away' : 'available' );
		}
		if ( $r->get_param( 'email_notes' ) !== null ) {
			update_user_meta( $uid, 'mellodesk_email_notes', self::bool( $r, 'email_notes' ) ? 'yes' : 'no' );
		}
		if ( $r->get_param( 'signature' ) !== null ) {
			update_user_meta( $uid, 'mellodesk_signature', self::text( $r, 'signature' ) );
		}
		if ( $r->get_param( 'fullscreen' ) !== null ) {
			update_user_meta( $uid, 'mellodesk_fullscreen', self::bool( $r, 'fullscreen' ) ? 'yes' : 'no' );
		}
		return array( 'ok' => true, 'user' => self::boot()['user'] );
	}

	public static function search( \WP_REST_Request $r ) {
		global $wpdb;
		$s   = self::str( $r, 'q' );
		$out = array( 'contacts' => array(), 'tickets' => array(), 'articles' => array() );
		if ( mb_strlen( $s ) < 2 ) {
			return $out;
		}
		$like = '%' . $wpdb->esc_like( $s ) . '%';
		$hit  = \MelloDesk\Support\Tickets::by_ref( $s );
		$num  = $hit ? (int) $hit->id : 0;
		$out['contacts'] = array_map( array( CustomersApi::class, 'out' ), $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email LIKE %s OR first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name,' ',last_name) LIKE %s OR company LIKE %s ORDER BY last_seen_at DESC LIMIT 6", Db::t( 'contacts' ), $like, $like, $like, $like, $like ) ) );
		$out['tickets']  = array_map( function ( $x ) {
			return array( 'id' => (int) $x->id, 'ref' => \MelloDesk\Support\Tickets::ref( $x ), 'subject' => $x->subject, 'email' => $x->email, 'name' => $x->name, 'status' => $x->status );
		}, $wpdb->get_results( $wpdb->prepare( 'SELECT id, number, is_chat, subject, email, name, status FROM %i WHERE id = %d OR subject LIKE %s OR email LIKE %s OR name LIKE %s OR preview LIKE %s ORDER BY id = %d DESC, id DESC LIMIT 6', Db::t( 'tickets' ), (int) $num, $like, $like, $like, $like, (int) $num ) ) );
		$out['articles'] = array_map( function ( $x ) {
			return array( 'id' => (int) $x->id, 'title' => $x->title );
		}, $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM %i WHERE title LIKE %s ORDER BY id DESC LIMIT 4', Db::t( 'kb_articles' ), $like ) ) );
		return $out;
	}

	public static function notifications() {
		$uid = get_current_user_id();
		return array( 'items' => array_map( function ( $n ) {
			return array( 'id' => (int) $n->id, 'text' => $n->text, 'ticket_id' => $n->ticket_id ? (int) $n->ticket_id : null, 'link' => $n->link ?? null, 'read' => (bool) $n->read_at, 'at' => self::iso( $n->created_at ) );
		}, Notify::for_user( $uid ) ), 'unread' => Notify::unread( $uid ) );
	}

	public static function notifications_read( \WP_REST_Request $r ) {
		Notify::mark_read( get_current_user_id(), self::ints( $r, 'ids' ) ?: null );
		return array( 'ok' => true, 'unread' => Notify::unread( get_current_user_id() ) );
	}

	/* ---------- team ---------- */

	public static function team_save( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		$u  = get_userdata( $id );
		if ( ! $u ) {
			return self::fail( 'User not found.' );
		}
		if ( $r->get_param( 'support' ) !== null ) {
			if ( self::bool( $r, 'support' ) ) {
				$u->add_cap( 'mellodesk_support' );
			} elseif ( $id !== get_current_user_id() && ! user_can( $id, 'manage_options' ) ) {
				$u->remove_cap( 'mellodesk_support' );
				$u->remove_cap( 'mellodesk_manage' );
			}
		}
		if ( $r->get_param( 'manage' ) !== null && ! user_can( $id, 'manage_options' ) ) {
			self::bool( $r, 'manage' ) ? $u->add_cap( 'mellodesk_manage' ) : $u->remove_cap( 'mellodesk_manage' );
		}
		if ( $r->get_param( 'status' ) !== null ) {
			update_user_meta( $id, 'mellodesk_status', self::str( $r, 'status' ) === 'away' ? 'away' : 'available' );
		}
		return array( 'ok' => true, 'team' => self::team(), 'message' => 'Saved.' );
	}

	/** Give an existing WordPress user support access, or create one and email them a link. */
	public static function team_invite( \WP_REST_Request $r ) {
		$email = sanitize_email( self::str( $r, 'email' ) );
		if ( ! is_email( $email ) ) {
			return self::fail( 'Enter a valid email address.' );
		}
		$u = get_user_by( 'email', $email );
		if ( ! $u && ! current_user_can( 'create_users' ) ) {
			return self::fail( 'Only someone who can add users to this site can make a new account. Ask an administrator, or add a person who already has an account.' );
		}
		if ( ! $u ) {
			$login = sanitize_user( current( explode( '@', $email ) ), true ) ?: 'agent';
			while ( username_exists( $login ) ) {
				$login .= wp_rand( 1, 9 );
			}
			$id = wp_insert_user( array( 'user_login' => $login, 'user_email' => $email, 'display_name' => self::str( $r, 'name' ) ?: $login, 'first_name' => self::str( $r, 'name' ), 'user_pass' => wp_generate_password( 24 ), 'role' => 'mellodesk_support_agent' ) );
			if ( is_wp_error( $id ) ) {
				return self::fail( $id->get_error_message() );
			}
			wp_new_user_notification( $id, null, 'user' );
			$msg = 'Account made for ' . $email . '. They got an email to set a password.';
		} else {
			$u->add_cap( 'mellodesk_support' );
			$msg = $u->display_name . ' can now use the inbox.';
		}
		if ( self::bool( $r, 'manage' ) ) {
			get_user_by( 'email', $email )->add_cap( 'mellodesk_manage' );
		}
		return array( 'ok' => true, 'team' => self::team(), 'message' => $msg );
	}

	/* ---------- settings ---------- */

	public static function settings() {
		$s = Settings::all();
		foreach ( self::SECRETS as $k ) {
			$s[ $k ] = '';
		}
		$has = array();
		foreach ( self::SECRETS as $k ) {
			$has[ $k ] = Settings::get( $k ) !== '' && Settings::get( $k ) !== null;
		}
		$pending = 0;
		if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( '\ActionScheduler_Store' ) ) {
			$pending = count( as_get_scheduled_actions( array( 'group' => 'mellodesk', 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500 ), 'ids' ) );
		}
		$counts = array();
		foreach ( array( 'tickets' => 'Conversations', 'ticket_messages' => 'Messages', 'contacts' => 'Customers', 'kb_articles' => 'Help articles' ) as $t => $l ) {
			$counts[] = array( 'label' => $l, 'value' => self::count( $t ) );
		}
		return array(
			'values'  => $s,
			'has'     => $has,
			'options' => array(
				'drivers'  => self::opts( Mailer::DRIVERS ),
				'routing'  => self::opts( Router::MODES ),
				'days'     => Hours::DAYS,
			),
			'urls'    => array(
				'inbound' => rest_url( 'mellodesk/v1/inbound/' . Settings::get( 'inbound_token' ) ),
				'tickets' => rest_url( 'mellodesk/v1/tickets/' . Settings::get( 'inbound_token' ) ),
				'jobs'    => admin_url( 'tools.php?page=action-scheduler&s=mello&status=pending' ),
				'cron'    => \MelloDesk\Queue::cron_url(),
				'cron_command' => \MelloDesk\Queue::cron_command(),
				'users'   => admin_url( 'users.php' ),
				'docs'    => Docs::url(),
				'home'    => home_url( '/' ),
			),
			'woo'     => array( 'active' => Woo::active(), 'backfill_done' => (int) get_option( 'mellodesk_woo_backfill_done', 0 ), 'backfill_finished' => (bool) get_option( 'mellodesk_woo_backfill_finished' ) ),
			'system'  => array( 'pending' => $pending, 'counts' => $counts, 'version' => MELLODESK_VERSION, 'php' => PHP_VERSION, 'wp' => get_bloginfo( 'version' ), 'driver' => Mailer::DRIVERS[ Mailer::driver( 'support' ) ] ?? '', 'timezone' => wp_timezone_string() ),
			'team'    => self::team(),
		);
	}

	private static function clean_fields( $list ) {
		$out  = array();
		$seen = array();
		foreach ( (array) $list as $f ) {
			$label = trim( sanitize_text_field( $f['label'] ?? '' ) );
			if ( $label === '' ) {
				continue;
			}
			$key = sanitize_key( $f['key'] ?? '' ) ?: sanitize_key( str_replace( ' ', '_', strtolower( $label ) ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = 1;
			$type         = in_array( $f['type'] ?? 'text', array( 'text', 'number', 'select', 'date' ), true ) ? $f['type'] : 'text';
			$opts         = array_values( array_filter( array_map( 'trim', array_map( 'sanitize_text_field', (array) ( $f['options'] ?? array() ) ) ), 'strlen' ) );
			$out[]        = array( 'key' => $key, 'label' => $label, 'type' => $type, 'options' => $opts, 'required' => ! empty( $f['required'] ) );
		}
		return $out;
	}

	public static function settings_save( \WP_REST_Request $r ) {
		$defaults = Settings::defaults_list();
		$checks   = array( 'support_plus_address', 'auto_reply', 'hours_enabled', 'routing_skip_away', 'csat_enabled', 'csat_comment', 'notify_email', 'widget_enabled', 'widget_docs', 'widget_chat', 'widget_ask_name', 'widget_avatars', 'gravatar', 'woo_sync', 'self_track', 'self_downloads', 'self_download_links', 'imap_mark_seen', 'thanks_keep_closed', 'delete_data_on_uninstall' );
		$numbers  = array( 'vip_spent', 'close_pending_days', 'chat_wait_minutes', 'mail_quiet_hours', 'imap_port', 'imap_import_days' );
		$areas    = array( 'support_signature', 'company_address', 'auto_reply_body', 'auto_reply_after_hours', 'widget_greeting', 'widget_exclude', 'holidays' );
		$emails   = array( 'from_email', 'support_from_email' );
		$in       = array();
		foreach ( (array) $r->get_param( 'values' ) as $k => $v ) {
			// The mailbox connection is set only by its wizard (tested before saving), never by the general form.
			if ( ! array_key_exists( $k, $defaults ) || in_array( $k, array( 'webhook_token', 'inbound_token', 'mailbox_mode', 'imap_host', 'imap_port', 'imap_secure', 'imap_user', 'imap_pass', 'imap_folder', 'imap_import_days' ), true ) ) {
				continue;
			}
			if ( in_array( $k, self::SECRETS, true ) && trim( (string) $v ) === '' ) {
				continue; // blank keeps the saved secret
			}
			if ( in_array( $k, $checks, true ) ) {
				$in[ $k ] = ! empty( $v ) && $v !== 'false' ? 1 : 0;
			} elseif ( in_array( $k, $numbers, true ) ) {
				$in[ $k ] = max( 0, (float) $v );
			} elseif ( in_array( $k, $areas, true ) ) {
				$in[ $k ] = sanitize_textarea_field( (string) $v );
			} elseif ( in_array( $k, $emails, true ) ) {
				$v = trim( (string) $v );
				if ( $v === (string) Settings::get( $k ) ) {
					continue;
				}
				$e = sanitize_email( $v );
				if ( $v !== '' && ! is_email( $e ) ) {
					return self::fail( ( $k === 'support_from_email' ? 'Support email' : 'From email' ) . ' is not a valid email address: ' . sanitize_text_field( $v ) );
				}
				$in[ $k ] = $e;
			} elseif ( $k === 'hours' ) {
				$h = array();
				foreach ( array_keys( Hours::DAYS ) as $d ) {
					$span    = $v[ $d ] ?? null;
					$h[ $d ] = is_array( $span ) && count( $span ) >= 2 && preg_match( '/^\d\d:\d\d$/', $span[0] ) && preg_match( '/^\d\d:\d\d$/', $span[1] ) && $span[0] < $span[1] ? array( $span[0], $span[1] ) : null;
				}
				$in[ $k ] = $h;
			} elseif ( $k === 'routing_people' ) {
				$in[ $k ] = array_values( array_filter( array_map( 'intval', (array) $v ) ) );
			} elseif ( $k === 'ticket_fields' || $k === 'contact_fields' ) {
				$in[ $k ] = self::clean_fields( $v );
			} elseif ( $k === 'email_design' ) {
				$in[ $k ] = \MelloDesk\Mail\Layout::clean( is_array( $v ) ? $v : array() );
			} elseif ( $k === 'widget_color' ) {
				$in[ $k ] = sanitize_hex_color( (string) $v ) ?: '#1f5c56';
			} else {
				$in[ $k ] = trim( sanitize_text_field( (string) $v ) );
			}
		}
		if ( isset( $in['routing'] ) && ! isset( Router::MODES[ $in['routing'] ] ) ) {
			$in['routing'] = 'off';
		}
		foreach ( array( 'driver', 'support_driver' ) as $dk ) {
			if ( isset( $in[ $dk ] ) && $in[ $dk ] !== '' && ! isset( Mailer::DRIVERS[ $in[ $dk ] ] ) ) {
				$in[ $dk ] = 'wp_mail';
			}
		}
		if ( isset( $in['smtp_pass'] ) && $in['smtp_pass'] !== '' ) {
			$in['smtp_pass'] = \MelloDesk\Crypt::enc( $in['smtp_pass'] );
		}
		Settings::put( $in );
		return array( 'ok' => true, 'message' => 'Settings saved.' );
	}

	public static function clear_secret( \WP_REST_Request $r ) {
		$k = self::str( $r, 'key' );
		if ( in_array( $k, array_merge( self::SECRETS, array( 'ses_key' ) ), true ) ) {
			Settings::put( array( $k => '' ) );
		}
		return array( 'ok' => true, 'message' => 'Removed.' );
	}

	/* ---------- tools ---------- */

	/** "Refresh": run Mello's own jobs that are due now (never other plugins' jobs). */
	public static function run_queue() {
		\MelloDesk\Queue::run_due( 'Mello button' );
		return array( 'ok' => true, 'message' => 'Background jobs ran.' );
	}

	/** Settings → Tools → Problem log, newest first. */
	public static function log() {
		return array( 'items' => array_map( function ( $e ) {
			return array( 'at' => gmdate( 'c', $e['at'] ), 'level' => $e['level'], 'area' => $e['area'], 'message' => $e['message'], 'context' => (object) $e['context'], 'count' => $e['count'] );
		}, \MelloDesk\Log::entries() ) );
	}

	/** "Copy system info" (Quick setup, Settings → Tools): plain text an owner pastes into a support request. */
	public static function system_info() {
		return array( 'text' => \MelloDesk\SiteHealth::text() );
	}

	public static function log_clear() {
		\MelloDesk\Log::clear();
		return array( 'ok' => true, 'message' => 'Problem log cleared.' );
	}

	public static function tool( \WP_REST_Request $r ) {
		switch ( $r['tool'] ) {
			case 'test_email':
				$to    = sanitize_email( self::str( $r, 'to' ) ) ?: wp_get_current_user()->user_email;
				$label = Mailer::DRIVERS[ Mailer::driver( 'support' ) ] ?? '';
				Mailer::send( array(
					'to'        => $to,
					'from'      => Settings::get( 'support_from_email' ),
					'from_name' => Settings::get( 'support_from_name' ),
					'subject'   => 'Mello test (' . $label . ')',
					'html'      => '<p>It works! This test came through <strong>' . esc_html( $label ) . '</strong>.</p>',
					'text'      => 'It works! This test came through ' . $label . '.',
					'layout'    => 'customer',
				), 'support' );
				return array( 'ok' => true, 'message' => 'Test email sent to ' . $to . '. Check the inbox (and spam folder).' );
			case 'woo_backfill':
				update_option( 'mellodesk_woo_backfill_done', 0, false );
				delete_option( 'mellodesk_woo_backfill_finished' );
				Queue::now( 'mellodesk_woo_backfill', array( 1 ) );
				return array( 'ok' => true, 'message' => 'Import of past orders started in the background.' );
			case 'docs_page':
				$id = Docs::ensure_page();
				return array( 'ok' => (bool) $id, 'url' => Docs::url(), 'message' => $id ? 'Your help center page is ready.' : 'Could not create the page.' );
			case 'new_token':
				Settings::put( array( 'inbound_token' => wp_generate_password( 32, false ) ) );
				return array( 'ok' => true, 'message' => 'New secret URL made. Update it at your email provider.' );
		}
		return self::fail( 'Unknown tool.' );
	}
}
