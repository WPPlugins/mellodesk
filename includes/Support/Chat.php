<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Settings;
use MelloDesk\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoints behind the site widget: help search, contact form and live chat.
 * Live chat is plain polling (every few seconds) — it works on any host, no extra server.
 * A chat is a conversation with channel "chat"; the visitor holds a signed key for it.
 */
class Chat {

	public static function routes() {
		// Public on purpose: the widget is for site visitors who are not signed in. Routes that act on a
		// chat check the visitor's signed chat key in permission_callback (see can_use_chat()).
		$r = function ( $method, $path, $cb, $perm = '__return_true' ) {
			register_rest_route( Rest::NS, '/widget' . $path, array(
				'methods'             => $method,
				'callback'            => function ( \WP_REST_Request $req ) use ( $cb ) {
					try {
						return rest_ensure_response( call_user_func( array( __CLASS__, $cb ), $req ) );
					} catch ( \RuntimeException $e ) {
						return new \WP_Error( 'mellodesk_widget', $e->getMessage(), array( 'status' => 400 ) );
					}
				},
				'permission_callback' => $perm,
			) );
		};
		$chat = array( __CLASS__, 'can_use_chat' );
		$r( 'GET', '/config', 'config' );
		$r( 'GET', '/search', 'search' );
		$r( 'GET', '/article/(?P<id>\d+)', 'article' );
		$r( 'POST', '/article/(?P<id>\d+)/vote', 'vote' );
		$r( 'POST', '/contact', 'contact' );
		$r( 'GET', '/my-orders', 'my_orders' );
		$r( 'POST', '/chat/start', 'start' );
		$r( 'GET', '/chat/poll', 'poll', $chat );
		$r( 'POST', '/chat/send', 'send', $chat );
		$r( 'POST', '/chat/typing', 'typing', $chat );
		$r( 'POST', '/chat/end', 'end', $chat );
		$r( 'POST', '/chat/rate', 'rate', $chat );
	}

	/* ---------- Helpers ---------- */

	/**
	 * Close the visitor's chat key for good. Called whenever anything that did not come through this
	 * chat joins it (an email, a merge, another customer), because the visitor's email is not verified:
	 * the key must never show what the real owner of that address writes or receives.
	 */
	public static function close_key( $t ) {
		if ( ! $t || $t->channel !== 'chat' ) {
			return;
		}
		$cf = Db::unjson( $t->custom_fields );
		if ( empty( $cf['_chat_closed'] ) ) {
			$cf['_chat_closed'] = 1;
			Tickets::save( $t->id, array( 'custom_fields' => Db::json( $cf ) ) );
		}
	}

	/** permission_callback for chat routes: only the holder of a valid, open chat key. */
	public static function can_use_chat( \WP_REST_Request $r ) {
		try {
			self::ticket_from_key( $r->get_param( 'key' ) );
			return true;
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'mellodesk_chat_closed', $e->getMessage(), array( 'status' => 403 ) );
		}
	}

	public static function key( $t ) {
		return $t->id . '.' . Tickets::signature( $t, 'chat' );
	}

	private static function ticket_from_key( $key ) {
		$parts = explode( '.', (string) $key, 2 );
		$t     = count( $parts ) === 2 ? Tickets::get( (int) $parts[0] ) : null;
		if ( ! $t || ! hash_equals( Tickets::signature( $t, 'chat' ), $parts[1] ) ) {
			throw new \RuntimeException( 'This chat is not available any more.' );
		}
		// A chat key opens its own chat and nothing else. After any merge (this chat into another
		// conversation, or another conversation into this chat) the key is closed: the visitor's email
		// is not verified, so it must never open messages that came from somewhere else.
		if ( $t->merged_into || ! empty( Db::unjson( $t->custom_fields )['_chat_closed'] ) ) {
			throw new \RuntimeException( 'This chat has ended. We will reply by email.' );
		}
		return $t;
	}

	public static function limit( $what, $max, $minutes, $message = 'Too many messages. Please wait a few minutes and try again.' ) {
		$ip  = md5( \MelloDesk\Request::ip() . $what );
		$hit = (int) get_transient( 'mellodesk_rl_' . $ip );
		if ( $hit >= $max ) {
			throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for a REST error.
		}
		set_transient( 'mellodesk_rl_' . $ip, $hit + 1, $minutes * MINUTE_IN_SECONDS );
	}

	private static function bot( \WP_REST_Request $r ) {
		return trim( (string) $r->get_param( 'website' ) ) !== '';
	}

	public static function chat_open() {
		return Settings::get( 'widget_chat', 1 ) && Hours::open_now() && Router::online();
	}

	public static function agent_card( $user_id ) {
		$u = $user_id ? get_userdata( $user_id ) : null;
		if ( ! $u ) {
			return null;
		}
		return array( 'name' => self::public_name( $u ), 'avatar' => \MelloDesk\Avatars::url( $u->ID, 64 ) );
	}

	/**
	 * The name visitors may see: the first name, or the display name when it is not the login name or an
	 * email address. Otherwise nothing ("Support" is shown), so a login name is never made public.
	 */
	public static function public_name( $u ) {
		$first = trim( (string) $u->first_name );
		if ( $first !== '' ) {
			return $first;
		}
		$shown = trim( (string) $u->display_name );
		return $shown !== '' && strcasecmp( $shown, (string) $u->user_login ) !== 0 && ! is_email( $shown ) ? $shown : '';
	}

	public static function config() {
		$online = Router::online();
		$cards  = array();
		if ( Settings::get( 'widget_avatars', 1 ) ) {
			foreach ( array_slice( $online ?: Router::team(), 0, 3 ) as $id ) {
				$cards[] = self::agent_card( $id );
			}
		}
		$u = wp_get_current_user();
		return array(
			'color'        => Settings::get( 'widget_color', '#1f5c56' ),
			'position'     => Settings::get( 'widget_position', 'right' ),
			'label'        => Settings::get( 'widget_label', 'Help' ),
			'title'        => Settings::get( 'widget_title' ),
			'greeting'     => Settings::get( 'widget_greeting' ),
			'docs'         => (bool) Settings::get( 'widget_docs', 1 ) && self::has_docs(),
			'chat'         => (bool) Settings::get( 'widget_chat', 1 ),
			'chat_open'    => self::chat_open(),
			'offline'      => Settings::get( 'widget_chat_offline', 'form' ),
			'ask_name'     => (bool) Settings::get( 'widget_ask_name', 1 ),
			'agents'       => array_values( array_filter( $cards ) ),
			'status_text'  => self::status_text( $online ),
			'next_open'    => Hours::open_now() ? '' : Hours::next_open_text(),
			'csat'         => (bool) Settings::get( 'csat_enabled', 1 ),
			'docs_url'     => Docs::url(),
			'user'         => $u->exists() ? array( 'name' => $u->display_name, 'email' => $u->user_email ) : null,
			'woo'          => class_exists( 'WooCommerce' ),
			'track'        => class_exists( 'WooCommerce' ) && (bool) Settings::get( 'self_track', 1 ),
			'banner'       => '',
			'chat_files'   => true,
			'form'         => Form::public_schema(),
		);
	}

	private static function status_text( $online ) {
		if ( ! Settings::get( 'widget_chat', 1 ) ) {
			return 'We usually reply within a few hours.';
		}
		if ( ! Hours::open_now() ) {
			return 'We are offline. We will be back ' . Hours::next_open_text() . '.';
		}
		if ( $online ) {
			return 'We are online and usually reply in a few minutes.';
		}
		return 'Leave a message and we will email you back.';
	}

	private static function has_docs() {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE status = 'published' AND visibility = 'public' LIMIT 1", Db::t( 'kb_articles' ) ) );
	}

	/* ---------- Help articles ---------- */

	public static function search( \WP_REST_Request $r ) {
		global $wpdb;
		self::limit( 'search', 60, 5, 'Too many searches. Please wait a minute and try again.' );
		$q    = mb_substr( trim( sanitize_text_field( (string) $r->get_param( 'q' ) ) ), 0, 200 );
		$rows = $q !== ''
			? Knowledge::search( $q, 8, true )
			: $wpdb->get_results( $wpdb->prepare( "SELECT id, title, slug, body FROM %i WHERE status = 'published' AND visibility = 'public' ORDER BY views DESC, used_count DESC, id DESC LIMIT 6", Db::t( 'kb_articles' ) ) );
		return array( 'articles' => array_map( function ( $a ) {
			return array( 'id' => (int) $a->id, 'title' => $a->title, 'excerpt' => Knowledge::excerpt( $a->body, 120 ), 'url' => Docs::article_url( $a ) );
		}, $rows ) );
	}

	public static function article( \WP_REST_Request $r ) {
		global $wpdb;
		$a = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND status = 'published' AND visibility = 'public'", Db::t( 'kb_articles' ), (int) $r['id'] ) );
		if ( ! $a ) {
			throw new \RuntimeException( 'Article not found.' );
		}
		Db::increment( 'kb_articles', $a->id, 'views' );
		return array( 'id' => (int) $a->id, 'title' => $a->title, 'html' => wp_kses_post( Knowledge::render( $a->body ) ), 'url' => Docs::article_url( $a ) );
	}

	public static function vote( \WP_REST_Request $r ) {
		global $wpdb;
		$id = (int) $r['id'];
		// Only published, public articles can be rated, and each visitor counts once per article a day.
		$ok = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND status = 'published' AND visibility = 'public'", Db::t( 'kb_articles' ), $id ) );
		if ( ! $ok ) {
			throw new \RuntimeException( 'Article not found.' );
		}
		self::limit( 'vote', 30, 10 );
		$once = 'mellodesk_vote_' . md5( \MelloDesk\Request::ip() . '|' . $id );
		if ( get_transient( $once ) ) {
			return array( 'ok' => true );
		}
		set_transient( $once, 1, DAY_IN_SECONDS );
		$col = $r->get_param( 'helpful' ) ? 'helpful_yes' : 'helpful_no';
		Db::increment( 'kb_articles', $id, $col );
		return array( 'ok' => true );
	}

	/** The signed-in customer's own orders, for the order picker. */
	public static function my_orders() {
		return array( 'orders' => Form::my_orders() );
	}

	/* ---------- Contact form ---------- */

	public static function contact( \WP_REST_Request $r ) {
		if ( self::bot( $r ) ) {
			return array( 'ok' => true, 'reference' => '' );
		}
		self::limit( 'contact', 5, 10 );
		// The widget sends the same support form: fixed fields by name, the owner's own fields in f[].
		$values = array();
		foreach ( (array) $r->get_param( 'f' ) as $k => $v ) {
			$values[ sanitize_key( $k ) ] = is_array( $v ) ? array_map( 'sanitize_text_field', array_map( 'strval', $v ) ) : sanitize_textarea_field( (string) $v );
		}
		foreach ( array( 'name', 'email', 'subject', 'message', 'order', 'product' ) as $k ) {
			if ( $r->get_param( $k ) !== null ) {
				$values[ $k ] = sanitize_textarea_field( (string) $r->get_param( $k ) );
			}
		}
		$values['topic'] = sanitize_key( (string) $r->get_param( 'topic' ) );
		$values['page']  = esc_url_raw( (string) $r->get_param( 'page' ) );
		$res = Form::submit( $values, $r->get_file_params(), 'widget' );
		return array( 'ok' => true, 'reference' => $res['reference'] );
	}

	/* ---------- Live chat ---------- */

	public static function start( \WP_REST_Request $r ) {
		if ( self::bot( $r ) ) {
			throw new \RuntimeException( 'Please try again.' );
		}
		self::limit( 'chat', 6, 10 );
		$email = sanitize_email( (string) $r->get_param( 'email' ) );
		$msg   = sanitize_textarea_field( (string) $r->get_param( 'message' ) );
		if ( ! is_email( $email ) ) {
			throw new \RuntimeException( 'Please enter your email, so we can reach you if the chat drops.' );
		}
		if ( trim( $msg ) === '' ) {
			throw new \RuntimeException( 'Write a message to start the chat.' );
		}
		if ( ! Settings::get( 'widget_chat', 1 ) ) {
			throw new \RuntimeException( 'Chat is turned off.' );
		}
		$t = Inbox::receive( array(
			'email'     => $email,
			'name'      => sanitize_text_field( (string) $r->get_param( 'name' ) ),
			'subject'   => 'Chat: ' . mb_substr( preg_replace( '/\s+/', ' ', $msg ), 0, 70 ),
			'body'      => $msg,
			'page_url'  => esc_url_raw( (string) $r->get_param( 'page' ) ),
			'channel'   => 'chat',
			'force_new' => true,
		) );
		if ( ! $t ) {
			throw new \RuntimeException( 'We could not start the chat. Please use the contact form.' );
		}
		if ( ! Router::online() ) {
			Desk::system( $t, 'Nobody was online when this chat started. The customer was told we will reply by email.' );
		}
		return array_merge( array( 'key' => self::key( $t ) ), self::state( $t, 0 ) );
	}

	/** Messages the visitor sees, after a message id. */
	public static function state( $t, $after ) {
		$out = array();
		foreach ( Tickets::messages( $t->id, array( 'customer', 'reply' ), $after ) as $m ) {
			// Only what was said in this chat: the visitor's chat messages (no email Message-ID) and our
			// replies delivered in the chat. Never emails, even if they belong to the same conversation.
			if ( $m->kind === 'customer' ? ! empty( $m->message_id ) : $m->delivery !== 'chat' ) {
				continue;
			}
			$who   = $m->kind === 'customer' ? null : self::agent_card( $m->user_id );
			$out[] = array(
				'id'    => (int) $m->id,
				'from'  => $m->kind === 'customer' ? 'me' : 'them',
				'body'  => Rich::text_of( $m ),
				'html'  => Rich::html_of( $m ),
				'files' => Db::unjson( $m->attachments ),
				'choices' => array(),
				'who'   => $who,
				'at'    => gmdate( 'c', strtotime( $m->created_at . ' UTC' ) ),
			);
		}
		$wait  = (int) Settings::get( 'chat_wait_minutes', 3 );
		$nobody = ! $t->first_responded_at && strtotime( $t->created_at . ' UTC' ) < time() - $wait * MINUTE_IN_SECONDS;
		return array(
			'messages' => $out,
			'state'    => $t->chat_state === 'live' && $t->status !== 'closed' ? 'live' : 'ended',
			'typing'   => (bool) get_transient( 'mellodesk_typing_a_' . $t->id ),
			'agent'    => self::agent_card( $t->assignee_id ),
			'waiting'  => $nobody,
			'email'    => $t->email,
			'rated'    => $t->csat,
		);
	}

	public static function poll( \WP_REST_Request $r ) {
		$t = self::ticket_from_key( $r->get_param( 'key' ) );
		Tickets::save( $t->id, array( 'visitor_seen_at' => Db::now() ) );
		return self::state( Tickets::get( $t->id ), (int) $r->get_param( 'after' ) );
	}

	public static function send( \WP_REST_Request $r ) {
		self::limit( 'chatmsg', 40, 5 );
		$t    = self::ticket_from_key( $r->get_param( 'key' ) );
		$body = sanitize_textarea_field( (string) $r->get_param( 'body' ) );
		$files = Uploads::from_request( $r );
		if ( trim( $body ) === '' && ! $files ) {
			throw new \RuntimeException( 'Write a message first.' );
		}
		if ( $t->status === 'spam' ) {
			return self::state( $t, (int) $r->get_param( 'after' ) );
		}
		if ( $t->chat_state !== 'live' ) {
			Tickets::save( $t->id, array( 'chat_state' => 'live' ) );
		}
		Tickets::save( $t->id, array( 'visitor_seen_at' => Db::now() ) );
		delete_transient( 'mellodesk_typing_v_' . $t->id );
		Desk::customer_wrote( Tickets::get( $t->id ), mb_substr( $body, 0, 10000 ), null, false, $files );
		return self::state( Tickets::get( $t->id ), (int) $r->get_param( 'after' ) );
	}

	public static function typing( \WP_REST_Request $r ) {
		self::limit( 'chattyping', 200, 5 );
		$t = self::ticket_from_key( $r->get_param( 'key' ) );
		set_transient( 'mellodesk_typing_v_' . $t->id, 1, 8 );
		return array( 'ok' => true );
	}

	public static function end( \WP_REST_Request $r ) {
		self::limit( 'chatend', 20, 10 );
		$t = self::ticket_from_key( $r->get_param( 'key' ) );
		if ( $t->chat_state === 'live' ) {
			Tickets::save( $t->id, array( 'chat_state' => 'ended' ) );
			Desk::system( $t, 'The customer ended the chat.' );
			Desk::event( 'chat_ended', $t->id, array( 'by' => 'customer' ) );
		}
		return self::state( Tickets::get( $t->id ), (int) $r->get_param( 'after' ) );
	}

	/** Visitor gone for 10 minutes → the chat becomes a normal conversation; replies go by email. */
	public static function sweep() {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE channel = 'chat' AND chat_state = 'live' AND (visitor_seen_at IS NULL OR visitor_seen_at < %s) LIMIT 100", Db::t( 'tickets' ), Db::ago( 10 * MINUTE_IN_SECONDS ) ) );
		foreach ( $ids as $id ) {
			Tickets::save( $id, array( 'chat_state' => 'ended' ) );
			Desk::system( Tickets::get( $id ), 'The visitor left the chat. Replies now go by email.' );
			Desk::event( 'chat_ended', (int) $id, array( 'by' => 'left' ) );
		}
		return count( $ids );
	}

	public static function rate( \WP_REST_Request $r ) {
		self::limit( 'chatrate', 10, 10 );
		$t = self::ticket_from_key( $r->get_param( 'key' ) );
		Desk::rate( $t, (string) $r->get_param( 'rating' ), (string) $r->get_param( 'comment' ) );
		return array( 'ok' => true );
	}
}
