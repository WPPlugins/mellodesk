<?php
namespace MelloDesk\Api;

use MelloDesk\Db;
use MelloDesk\Plugin;
use MelloDesk\Settings;
use MelloDesk\Crm\Woo;
use MelloDesk\Crm\Contacts;
use MelloDesk\Support\Tickets;
use MelloDesk\Support\Desk;
use MelloDesk\Support\Context;
use MelloDesk\Support\Inbox;
use MelloDesk\Support\MessageSearch;
use MelloDesk\Support\Replies;
use MelloDesk\Support\Rich;
use MelloDesk\Support\Uploads;

defined( 'ABSPATH' ) || exit;

/** Conversations: list, read, reply, note, assign, tag, snooze, merge, forward, bulk; saved replies. */
class InboxApi extends Base {

	public static function routes() {
		self::route( 'GET', '/conversations', array( __CLASS__, 'index' ), 'support' );
		self::route( 'POST', '/conversations', array( __CLASS__, 'create' ), 'support' );
		self::route( 'POST', '/conversations/bulk', array( __CLASS__, 'bulk' ), 'support' );
		self::route( 'GET', '/conversations/(?P<id>\d+)', array( __CLASS__, 'show' ), 'support' );
		self::route( 'GET', '/conversations/(?P<id>\d+)/poll', array( __CLASS__, 'poll' ), 'support' );
		self::route( 'PUT', '/conversations/(?P<id>\d+)', array( __CLASS__, 'update' ), 'support' );
		self::route( 'DELETE', '/conversations/(?P<id>\d+)', array( __CLASS__, 'destroy' ), 'manage' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/reply', array( __CLASS__, 'reply' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/note', array( __CLASS__, 'note' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/image', array( __CLASS__, 'image' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/merge', array( __CLASS__, 'merge' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/forward', array( __CLASS__, 'forward' ), 'support' );
		self::route( 'POST', '/conversations/(?P<id>\d+)/resend/(?P<mid>\d+)', array( __CLASS__, 'resend' ), 'support' );

		self::route( 'GET', '/saved-replies', array( __CLASS__, 'macros' ), 'support' );
		self::route( 'POST', '/saved-replies', array( __CLASS__, 'macro_save' ), 'support' );
		self::route( 'PUT', '/saved-replies/(?P<id>\d+)', array( __CLASS__, 'macro_save' ), 'support' );
		self::route( 'DELETE', '/saved-replies/(?P<id>\d+)', array( __CLASS__, 'macro_delete' ), 'support' );
		self::route( 'POST', '/saved-replies/(?P<id>\d+)/used', array( __CLASS__, 'macro_used' ), 'support' );
	}

	private static function find( \WP_REST_Request $r ) {
		$t = Tickets::get( (int) $r['id'] );
		if ( ! $t ) {
			throw new \RuntimeException( 'This conversation was deleted or merged into another one.', 404 );
		}
		return $t;
	}

	public static function person( $id ) {
		$u = $id ? get_userdata( (int) $id ) : null;
		return $u ? array( 'id' => (int) $u->ID, 'name' => $u->display_name, 'avatar' => \MelloDesk\Avatars::url( $u->ID, 48 ) ) : null;
	}

	/** One row in the inbox list. $extra: tags (array) and has_draft keyed by id, preloaded in bulk. */
	public static function out( $t, array $extra = array() ) {
		$now = time();
		return array(
			'id'          => (int) $t->id,
			'ref'         => Tickets::ref( $t ),
			'number'      => (int) ( $t->number ?: $t->id ),
			'is_chat'     => ! empty( $t->is_chat ),
			'subject'     => $t->subject,
			'preview'     => (string) $t->preview,
			'name'        => $t->name ?: '',
			'email'       => $t->email,
			'avatar'      => \MelloDesk\Avatars::url( $t->email, 64, true ),
			'status'      => $t->status,
			'priority'    => $t->priority,
			'channel'     => $t->channel,
			'unverified'  => in_array( $t->identity ?? '', array( 'none', 'login' ), true ), // typed in a chat or form, or a site account's email: WordPress never confirms either
			'category'    => $t->category,
			'mood'        => $t->mood,
			'assignee'    => self::person( $t->assignee_id ),
			'contact_id'  => $t->contact_id ? (int) $t->contact_id : null,
			'tags'        => $extra['tags'] ?? Tickets::tags_of( $t->id ),
			'has_draft'   => $extra['has_draft'] ?? false,
			'last_by'     => $t->last_by,
			'activity_at' => self::iso( $t->last_activity_at ?: $t->updated_at ),
			'created_at'  => self::iso( $t->created_at ),
			'waiting_at'  => $t->last_by === 'customer' && $t->status === 'open' ? self::iso( $t->last_customer_at ) : null,
			'snoozed'     => $t->snoozed_until && strtotime( $t->snoozed_until . ' UTC' ) > $now ? self::iso( $t->snoozed_until ) : null,
			'ai_state'    => $t->ai_state,
			'ai_note'     => $t->ai_note,
			'late'        => Tickets::is_late( $t ),
			'attention'   => Tickets::attention( $t ),
			'due'         => self::iso( $t->first_responded_at ? $t->due_at : ( $t->first_response_due_at ?: $t->due_at ) ),
			'chat'        => $t->channel === 'chat' ? array( 'state' => $t->chat_state, 'here' => Replies::visitor_here( $t ) ) : null,
			'csat'        => $t->csat,
			'order_ref'   => $t->order_ref,
			'merged_into' => $t->merged_into ? (int) $t->merged_into : null,
			'cc'          => Inbox::cc_list( $t ),
		);
	}

	/**
	 * The conversation list. Its SQL text is put together only from the fixed class constants below
	 * (the folder's condition, the filters that are set, the sort); every value is a placeholder. Only
	 * the conditions in use go in, so MySQL can use the indexes on 100,000+ conversations.
	 */
	const FILTERS = array(
		'status'   => 't.status = %s',
		'priority' => 't.priority = %s',
		'channel'  => 't.channel = %s',
		'tag'      => 'EXISTS (SELECT 1 FROM %i x JOIN %i g ON g.id = x.tag_id WHERE x.ticket_id = t.id AND g.name = %s)',
		'contact'  => 't.contact_id = %d',
		'nobody'   => 't.assignee_id IS NULL',
		'assignee' => 't.assignee_id = %d',
	);

	/** Search: the number, subject, customer and preview (5 values); message text is matched by MessageSearch. */
	const SEARCH_SQL = 't.id = %d OR t.subject LIKE %s OR t.email LIKE %s OR t.name LIKE %s OR t.preview LIKE %s';

	/** Sort orders. "rank" (search in every folder) takes the ticket a reference points to and the search text. */
	const ORDERS = array(
		'urgent'  => Tickets::ATTENTION_SQL . " DESC, (t.last_by = 'customer') DESC, FIELD(t.priority,'urgent','high','normal','low'), t.last_customer_at ASC, t.last_activity_at DESC",
		'waiting' => "(t.last_by = 'customer') DESC, FIELD(t.priority,'urgent','high','normal','low'), t.last_customer_at ASC, t.last_activity_at DESC",
		'newest'  => 't.last_activity_at DESC, t.id DESC',
		'oldest'  => 't.last_activity_at ASC, t.id ASC',
		'created' => 't.id DESC',
		'rank'    => 'CASE WHEN t.id = %d THEN 0 WHEN t.subject LIKE %s THEN 1 WHEN (t.name LIKE %s OR t.email LIKE %s) THEN 2 WHEN t.preview LIKE %s THEN 3 ELSE 4 END, t.last_activity_at DESC',
	);

	/**
	 * The list's WHERE: array( SQL, values ).
	 *
	 * @return array{0:string, 1:array}
	 */
	private static function where( \WP_REST_Request $r ) {
		global $wpdb;
		list( $sql, $args ) = Tickets::folder_sql( self::str( $r, 'folder', 'reply' ) );
		$parts = array( $sql );
		$q     = self::str( $r, 'q' );
		if ( $q !== '' ) {
			$hit  = Tickets::by_ref( $q );
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$in      = MessageSearch::ticket_ids( $q ); // conversations whose messages contain the words
			$parts[] = '(' . self::SEARCH_SQL . ( $in ? ' OR t.id IN (' . Db::ph( $in ) . ')' : '' ) . ')';
			$args    = array_merge( $args, array( $hit ? (int) $hit->id : 0, $like, $like, $like, $like ), $in );
		}
		foreach ( array( 'status', 'priority', 'channel' ) as $k ) {
			if ( self::str( $r, $k ) !== '' ) {
				$parts[] = self::FILTERS[ $k ];
				$args[]  = self::str( $r, $k );
			}
		}
		$asg = $r->get_param( 'assignee' ) !== null ? self::str( $r, 'assignee' ) : '';
		if ( $asg === 'none' ) {
			$parts[] = self::FILTERS['nobody'];
		} elseif ( $asg !== '' ) {
			$parts[] = self::FILTERS['assignee'];
			$args[]  = (int) $asg;
		}
		if ( self::str( $r, 'tag' ) !== '' ) {
			$parts[] = self::FILTERS['tag'];
			$args    = array_merge( $args, array( Db::t( 'ticket_tags' ), Db::t( 'tags' ), self::str( $r, 'tag' ) ) );
		}
		if ( self::int( $r, 'contact' ) ) {
			$parts[] = self::FILTERS['contact'];
			$args[]  = self::int( $r, 'contact' );
		}
		return array( implode( ' AND ', $parts ), $args );
	}

	public static function index( \WP_REST_Request $r ) {
		global $wpdb;
		list( $per, $page, $offset ) = self::page_args( $r, 50 );
		$sort   = self::str( $r, 'sort', 'waiting' );
		$folder = self::str( $r, 'folder', 'reply' );
		$q      = self::str( $r, 'q' );
		$mode   = in_array( $sort, array( 'newest', 'oldest', 'waiting', 'created' ), true ) ? $sort : 'newest';
		if ( in_array( $folder, array( 'closed', 'spam', 'all', 'waiting', 'snoozed' ), true ) && $sort === 'waiting' ) {
			$mode = 'newest';
		}
		if ( $q !== '' && $sort === 'waiting' && $folder === 'everything' ) {
			$mode = 'rank'; // like Gmail: best match first, the number itself, then the subject, then the customer, then message text
		} elseif ( $folder === 'reply' && $sort === 'waiting' ) {
			$mode = 'urgent'; // urgent ones first
		}
		$hit   = $mode === 'rank' ? Tickets::by_ref( $q ) : null;
		$like  = '%' . $wpdb->esc_like( $q ) . '%';
		$order = $mode === 'rank' ? array( $hit ? (int) $hit->id : 0, $like, $like, $like, $like ) : array();
		list( $where, $args ) = self::where( $r );
		$tt    = Db::t( 'tickets' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the SQL text is built only from fixed class constants and "%d,%d…" placeholder lists (no input in it); every value goes through a placeholder (passed as one array).
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT t.* FROM %i t WHERE ' . $where . ' ORDER BY ' . self::ORDERS[ $mode ] . ' LIMIT %d OFFSET %d', array_merge( array( $tt ), $args, $order, array( $per, $offset ) ) ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i t WHERE ' . $where, array_merge( array( $tt ), $args ) ) );
		// phpcs:enable
		$ids   = Db::ids( wp_list_pluck( $rows, 'id' ) );
		$ph    = Db::ph( $ids );
		$tags  = array();
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders (Db::ph); the ids are in the args.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT x.ticket_id, g.name FROM %i x JOIN %i g ON g.id = x.tag_id WHERE x.ticket_id IN ($ph) ORDER BY g.name", array_merge( array( Db::t( 'ticket_tags' ), Db::t( 'tags' ) ), $ids ) ) ) as $x ) {
			$tags[ (int) $x->ticket_id ][] = $x->name;
		}
		$drafts = array_flip( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ticket_id FROM %i WHERE kind = 'draft' AND ticket_id IN ($ph)", array_merge( array( Db::t( 'ticket_messages' ) ), $ids ) ) ) ) );
		// phpcs:enable
		return array(
			'items'    => array_map( function ( $t ) use ( $tags, $drafts ) {
				return self::out( $t, array( 'tags' => $tags[ (int) $t->id ] ?? array(), 'has_draft' => isset( $drafts[ (int) $t->id ] ) ) );
			}, $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'pages'    => (int) ceil( $total / $per ),
			'counts'   => Tickets::folder_counts(),
		);
	}

	private static function message_out( $m, $t ) {
		$src = Db::unjson( $m->sources );
		$who = null;
		if ( $m->kind === 'customer' ) {
			$who = array( 'name' => $t->name ?: $t->email, 'avatar' => \MelloDesk\Avatars::url( $t->email, 64, true ) );
		} elseif ( $m->kind === 'ai' || ( $m->kind === 'draft' && ! $m->user_id ) ) {
			$who = array( 'name' => 'Mello', 'avatar' => '', 'ai' => true );
		} elseif ( $m->user_id ) {
			$who = self::person( $m->user_id );
		}
		return array(
			'id'         => (int) $m->id,
			'kind'       => $m->kind,
			'body'       => Rich::is_html( $m ) ? Rich::clean( $m->body ) : $m->body,
			'format'     => Rich::is_html( $m ) ? 'html' : 'text',
			'who'        => $who,
			'files'      => Db::unjson( $m->attachments ),
			'confidence' => $m->confidence === null ? null : (int) $m->confidence,
			'sources'    => array_values( array_map( function ( $a ) {
				return is_array( $a ) ? $a : array( 'title' => (string) $a );
			}, (array) ( $src['articles'] ?? array() ) ) ),
			'lookups'    => array_values( array_map( 'strval', (array) ( $src['tools'] ?? array() ) ) ),
			'run'        => isset( $src['run'] ) ? (int) $src['run'] : null,
			'undo'       => ! empty( $src['undo'] ),
			'store'      => ! empty( $src['store'] ),
			'delivery'   => $m->delivery,
			'cc'         => ! empty( $m->cc ) ? explode( ',', $m->cc ) : array(),
			'error'      => $m->error,
			'at'         => self::iso( $m->created_at ),
		);
	}

	/** Who else has this open right now (and is typing). */
	private static function presence( $tid, $typing = null ) {
		$key  = 'mellodesk_view_' . $tid;
		$map  = get_transient( $key );
		$map  = is_array( $map ) ? $map : array();
		$uid  = get_current_user_id();
		$prev = $map[ $uid ] ?? array( 't' => 0, 'typing' => 0 );
		$map[ $uid ] = array( 't' => time(), 'typing' => $typing === null ? ( $prev['typing'] > time() - 8 ? $prev['typing'] : 0 ) : ( $typing ? time() : 0 ) );
		$out  = array();
		foreach ( $map as $id => $v ) {
			if ( $v['t'] < time() - 15 ) {
				unset( $map[ $id ] );
				continue;
			}
			if ( (int) $id !== $uid && ( $p = self::person( $id ) ) ) {
				$p['typing'] = $v['typing'] > time() - 8;
				$out[]       = $p;
			}
		}
		set_transient( $key, $map, 60 );
		// Live chat: tell the visitor a teammate is typing.
		if ( $typing ) {
			set_transient( 'mellodesk_typing_a_' . $tid, 1, 6 );
		}
		return $out;
	}

	public static function show( \WP_REST_Request $r ) {
		$t = self::find( $r );
		update_user_meta( get_current_user_id(), 'mellodesk_seen', time() );
		$ctx  = Context::for_ticket( $t );
		$msgs = array();
		$draft = null;
		foreach ( Tickets::messages( $t->id ) as $m ) {
			$o = self::message_out( $m, $t );
			if ( $m->kind === 'draft' ) {
				$draft = $o;
				continue;
			}
			$msgs[] = $o;
		}
		$p        = $ctx['panel'];
		$customer = array( 'known' => ! empty( $p['known'] ), 'email' => $t->email, 'name' => $t->name, 'avatar' => \MelloDesk\Avatars::url( $t->email, 96, true ) );
		if ( ! empty( $p['known'] ) ) {
			$customer = array_merge( $customer, CustomersApi::out( $p['contact'] ), array( 'known' => true, 'avatar' => $customer['avatar'] ) );
		}
		return array(
			'ticket'     => self::out( $t ) + array( 'fields' => (object) Db::unjson( $t->custom_fields ), 'summary' => $t->summary, 'page_url' => $t->page_url, 'csat_comment' => $t->csat_comment ),
			'messages'   => $msgs,
			'draft'      => $draft,
			'customer'   => $customer,
			'orders'     => $p['orders'],
			'past'       => array_map( function ( $x ) {
				return array( 'id' => (int) $x->id, 'ref' => Tickets::ref( $x ), 'number' => (int) ( $x->number ?: $x->id ), 'subject' => $x->subject, 'status' => $x->status, 'channel' => $x->channel, 'live' => ( $x->chat_state ?? '' ) === 'live', 'at' => self::iso( $x->created_at ), 'last' => self::iso( $x->last_activity_at ?: $x->created_at ) );
			}, (array) $p['past'] ),
			'viewers'    => self::presence( $t->id ),
			'typing'     => (bool) get_transient( 'mellodesk_typing_v_' . $t->id ),
			'can_delete' => Plugin::can( 'manage' ),
		);
	}

	/** Every few seconds while a conversation is open. */
	public static function poll( \WP_REST_Request $r ) {
		$t     = self::find( $r );
		$after = self::int( $r, 'after' );
		$new   = array();
		$draft = false;
		foreach ( Tickets::messages( $t->id, null, $after ) as $m ) {
			if ( $m->kind === 'draft' ) {
				$draft = true;
				continue;
			}
			$new[] = self::message_out( $m, $t );
		}
		return array(
			'ticket'   => self::out( $t ),
			'messages' => $new,
			'viewers'  => self::presence( $t->id, $r->get_param( 'typing' ) === null ? null : self::bool( $r, 'typing' ) ),
			'typing'   => (bool) get_transient( 'mellodesk_typing_v_' . $t->id ),
			'draft'    => $draft,
		);
	}

	/** Start a conversation: email a customer, or log one that came in by phone. */
	public static function create( \WP_REST_Request $r ) {
		$email = sanitize_email( self::str( $r, 'email' ) );
		$body  = self::text( $r, 'body' );
		$type  = self::str( $r, 'type', 'email' );
		if ( ! is_email( $email ) ) {
			return self::fail( 'Enter the customer’s email address.' );
		}
		if ( trim( $body ) === '' ) {
			return self::fail( 'Write a message.' );
		}
		$subject = self::str( $r, 'subject' ) ?: mb_substr( preg_replace( '/\s+/', ' ', $body ), 0, 80 );
		$uid     = get_current_user_id();
		if ( $type === 'customer' || $type === 'phone' ) {
			// The customer's words, recorded by a teammate (phone call, walk-in, DM).
			$t = Inbox::receive( array( 'email' => $email, 'name' => self::str( $r, 'name' ), 'subject' => $subject, 'body' => $body, 'channel' => $type === 'phone' ? 'phone' : 'email', 'force_new' => true ) );
		} else {
			$c  = Context::contact_for( $email, self::str( $r, 'name' ) );
			$id = Tickets::create( array( 'subject' => mb_substr( $subject, 0, 190 ), 'email' => $email, 'name' => self::str( $r, 'name' ) ?: ( $c ? trim( $c->first_name . ' ' . $c->last_name ) : null ), 'contact_id' => $c ? $c->id : null, 'channel' => 'email', 'assignee_id' => $uid, 'status' => 'pending' ) );
			$t  = Tickets::get( $id );
			Desk::event( 'ticket_created', $t->id, array( 'channel' => 'email', 'outbound' => true ) );
			Desk::reply( $t, $body, $uid, self::str( $r, 'status' ) ?: 'pending', Uploads::from_admin( $r ) );
		}
		if ( ! $t ) {
			return self::fail( 'Could not create the conversation.' );
		}
		if ( $tags = (array) $r->get_param( 'tags' ) ) {
			Tickets::add_tags( $t->id, array_map( 'sanitize_text_field', $tags ) );
		}
		if ( $a = self::int( $r, 'assignee' ) ) {
			Desk::assign( Tickets::get( $t->id ), $a, $uid );
		}
		return array( 'ok' => true, 'id' => (int) $t->id, 'message' => 'Conversation ' . Tickets::ref( Tickets::get( $t->id ) ) . ' created.' );
	}

	public static function update( \WP_REST_Request $r ) {
		$t   = self::find( $r );
		$uid = get_current_user_id();
		if ( $s = self::str( $r, 'status' ) ) {
			Desk::set_status( $t, $s, $uid );
		}
		if ( $p = self::str( $r, 'priority' ) ) {
			Desk::set_priority( Tickets::get( $t->id ), $p, $uid );
		}
		if ( $r->get_param( 'assignee' ) !== null ) {
			Desk::assign( Tickets::get( $t->id ), self::int( $r, 'assignee' ) ?: null, $uid );
		}
		if ( $sub = self::str( $r, 'subject' ) ) {
			Tickets::save( $t->id, array( 'subject' => mb_substr( $sub, 0, 190 ) ) );
		}
		if ( is_array( $r->get_param( 'tags' ) ) ) {
			Tickets::set_tags( $t->id, array_map( 'sanitize_text_field', $r->get_param( 'tags' ) ) );
		}
		if ( is_array( $r->get_param( 'fields' ) ) ) {
			$cf = Db::unjson( $t->custom_fields );
			foreach ( (array) Settings::get( 'ticket_fields', array() ) as $f ) {
				if ( array_key_exists( $f['key'], $r->get_param( 'fields' ) ) ) {
					$cf[ $f['key'] ] = mb_substr( sanitize_text_field( (string) $r->get_param( 'fields' )[ $f['key'] ] ), 0, 500 );
				}
			}
			Tickets::save( $t->id, array( 'custom_fields' => Db::json( $cf ) ) );
		}
		if ( $r->get_param( 'snooze' ) !== null ) {
			$sn = $r->get_param( 'snooze' );
			if ( ! $sn ) {
				Desk::unsnooze( Tickets::get( $t->id ), $uid );
			} else {
				$until = strtotime( (string) ( $sn['until'] ?? '' ) );
				if ( ! $until || $until < time() + 60 ) {
					return self::fail( 'Pick a time in the future.' );
				}
				Desk::snooze( Tickets::get( $t->id ), gmdate( 'Y-m-d H:i:s', $until ), ! isset( $sn['unless_reply'] ) || ! empty( $sn['unless_reply'] ), $uid );
			}
		}
		if ( $r->get_param( 'chat_end' ) ) {
			Tickets::save( $t->id, array( 'chat_state' => 'ended' ) );
			Desk::system( $t, 'Chat ended by ' . wp_get_current_user()->display_name . '.', $uid );
		}
		if ( $email = $r->get_param( 'customer_email' ) ) {
			$email = sanitize_email( $email );
			if ( ! is_email( $email ) ) {
				return self::fail( 'Not a valid email address.' );
			}
			$c = Context::contact_for( $email, $t->name );
			Tickets::save( $t->id, array( 'email' => $email, 'contact_id' => $c ? $c->id : null, 'customer_user_id' => null, 'identity' => 'none' ) ); // the new customer never proved this address, and the old account loses it
			\MelloDesk\Support\Chat::close_key( Tickets::get( $t->id ) ); // the old visitor's chat key must not follow the new customer
			Desk::system( $t, 'Customer changed to ' . $email . '.', $uid );
		}
		return array( 'ok' => true, 'ticket' => self::out( Tickets::get( $t->id ) ) );
	}

	public static function bulk( \WP_REST_Request $r ) {
		$ids = self::ints( $r, 'ids' );
		$op  = self::str( $r, 'op' );
		$val = $r->get_param( 'value' );
		$uid = get_current_user_id();
		if ( ! $ids ) {
			return self::fail( 'Select at least one conversation.' );
		}
		if ( $op === 'delete' && ! Plugin::can( 'manage' ) ) {
			return self::fail( 'Only managers can delete conversations.' );
		}
		$n = 0;
		foreach ( $ids as $id ) {
			$t = Tickets::get( $id );
			if ( ! $t ) {
				continue;
			}
			switch ( $op ) {
				case 'status':
					Desk::set_status( $t, sanitize_key( (string) $val ), $uid );
					break;
				case 'assign':
					Desk::assign( $t, (int) $val ?: null, $uid );
					break;
				case 'priority':
					Desk::set_priority( $t, sanitize_key( (string) $val ), $uid );
					break;
				case 'tag':
					Tickets::add_tags( $t->id, array( sanitize_text_field( (string) $val ) ) );
					break;
				case 'untag':
					Tickets::remove_tags( $t->id, array( sanitize_text_field( (string) $val ) ) );
					break;
				case 'snooze':
					Desk::snooze( $t, gmdate( 'Y-m-d H:i:s', strtotime( (string) $val ) ?: time() + DAY_IN_SECONDS ), true, $uid );
					break;
				case 'delete':
					self::delete_ticket( $t->id );
					break;
				default:
					return self::fail( 'Unknown action.' );
			}
			$n++;
		}
		return array( 'ok' => true, 'message' => 'Updated ' . $n . ' conversation' . ( $n === 1 ? '' : 's' ) . '.' );
	}

	private static function delete_ticket( $id ) {
		\MelloDesk\Privacy::delete_ticket( (int) $id );
	}

	public static function destroy( \WP_REST_Request $r ) {
		$t = self::find( $r );
		self::delete_ticket( $t->id );
		return array( 'ok' => true, 'message' => 'Conversation deleted.' );
	}

	/** The message from the editor: clean HTML when it says so, plain text otherwise. */
	private static function body( \WP_REST_Request $r ) {
		if ( self::str( $r, 'format' ) === 'html' ) {
			$html = Rich::clean( (string) $r->get_param( 'body' ) );
			return array( Rich::is_empty( $html ) ? '' : $html, 'html' );
		}
		return array( self::text( $r, 'body' ), null );
	}

	public static function reply( \WP_REST_Request $r ) {
		$t     = self::find( $r );
		list( $body, $format ) = self::body( $r );
		$files = Uploads::from_admin( $r );
		if ( trim( $body ) === '' && ! $files ) {
			return self::fail( 'Write a reply first.' );
		}
		if ( $t->status === 'spam' ) {
			return self::fail( 'This conversation is in Spam. Move it out of Spam to reply.' );
		}
		// The same reply from the same person a moment ago (double click, flaky network retry): do not email it twice.
		$last = Tickets::last_message( $t->id, array( 'reply' ) );
		if ( $last && (int) $last->user_id === get_current_user_id() && $last->body === $body && ! $files && strtotime( $last->created_at . ' UTC' ) > time() - 60 ) {
			return array( 'ok' => true, 'message' => 'Already sent.', 'ticket' => self::out( Tickets::get( $t->id ) ) );
		}
		$cc = array_values( array_filter( array_map( 'strtolower', array_map( 'trim', preg_split( '/[,;\s]+/', self::str( $r, 'cc' ) ) ) ) ) );
		foreach ( $cc as $e ) {
			if ( ! is_email( $e ) ) {
				return self::fail( 'Not a valid email address for Cc: ' . $e );
			}
		}
		if ( $r->get_param( 'cc' ) !== null ) { // the composer always sends the field: what it shows is the thread's CC list now
			Tickets::save( $t->id, array( 'cc' => $cc ? implode( ',', array_slice( array_unique( $cc ), 0, 10 ) ) : null ) );
			$t = Tickets::get( $t->id );
		}
		$ok = Desk::reply( $t, $body, get_current_user_id(), self::str( $r, 'status' ) ?: null, $files, $cc, $format );
		$t  = Tickets::get( $t->id );
		$m  = Tickets::last_message( $t->id, array( 'reply' ) );
		$to = $m && $m->delivery === 'chat' ? 'in the chat' : 'by email';
		return $ok
			? array( 'ok' => true, 'message' => 'Reply sent ' . $to . '.', 'ticket' => self::out( $t ) )
			: array( 'ok' => false, 'warning' => true, 'message' => 'Saved, but the email could not be sent: ' . ( $m ? $m->error : '' ) . '. Check Settings → Email.', 'ticket' => self::out( $t ) );
	}

	public static function resend( \WP_REST_Request $r ) {
		$t = self::find( $r );
		$m = Db::row( 'ticket_messages', (int) $r['mid'] );
		if ( ! $m || (int) $m->ticket_id !== (int) $t->id || ! in_array( $m->kind, array( 'reply', 'ai' ), true ) ) {
			return self::fail( 'Message not found.' );
		}
		return Replies::send( $m->id ) ? array( 'ok' => true, 'message' => 'Sent.' ) : self::fail( 'Still could not send: ' . Db::row( 'ticket_messages', $m->id )->error );
	}

	/** A picture pasted or dropped into the editor: goes to the media library so emails can show it. */
	public static function image( \WP_REST_Request $r ) {
		self::find( $r );
		$f = $r->get_file_params()['file'] ?? null;
		if ( ! $f || ! empty( $f['error'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return self::fail( 'The picture did not arrive. Try again.' );
		}
		if ( $f['size'] > 5 * MB_IN_BYTES ) {
			return self::fail( 'Pictures can be up to 5 MB.' );
		}
		$type = wp_check_filetype_and_ext( $f['tmp_name'], $f['name'] );
		if ( ! in_array( $type['type'], array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			return self::fail( 'Only JPG, PNG, GIF or WebP pictures can go in a message.' );
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return self::fail( 'You need permission to upload files to the Media Library.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$name = sanitize_file_name( $f['name'] ?: 'image.' . $type['ext'] );
		$id   = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $f['tmp_name'], 'type' => $type['type'], 'size' => $f['size'] ), 0, 'Image in a support reply' );
		if ( is_wp_error( $id ) ) {
			return self::fail( $id->get_error_message() );
		}
		update_post_meta( $id, '_mellodesk_inline', 1 );
		return array( 'ok' => true, 'url' => wp_get_attachment_url( $id ), 'id' => (int) $id );
	}

	public static function note( \WP_REST_Request $r ) {
		$t    = self::find( $r );
		list( $body, $format ) = self::body( $r );
		$files = Uploads::from_admin( $r );
		if ( trim( $body ) === '' && ! $files ) {
			return self::fail( 'Write a note first.' );
		}
		Desk::note( $t, $body, get_current_user_id(), $files, $format );
		return array( 'ok' => true, 'message' => 'Note added.' );
	}

	public static function merge( \WP_REST_Request $r ) {
		$t    = self::find( $r );
		$into = Tickets::get( self::int( $r, 'into' ) );
		if ( ! $into ) {
			return self::fail( 'Pick the conversation to merge into.' );
		}
		Desk::merge( $t, $into, get_current_user_id() );
		return array( 'ok' => true, 'id' => (int) $into->id, 'message' => 'Merged into ' . Tickets::ref( $into ) . '.' );
	}

	public static function forward( \WP_REST_Request $r ) {
		$t  = self::find( $r );
		$to = sanitize_email( self::str( $r, 'to' ) );
		if ( ! is_email( $to ) ) {
			return self::fail( 'Enter an email address to forward to.' );
		}
		Desk::forward( $t, $to, self::text( $r, 'note' ), get_current_user_id() );
		return array( 'ok' => true, 'message' => 'Forwarded to ' . $to . '.' );
	}

	/* ---------- Saved replies ---------- */

	public static function macros() {
		global $wpdb;
		return array_map( function ( $m ) {
			$html = ( $m->format ?? '' ) === 'html';
			return array(
				'id'       => (int) $m->id,
				'title'    => $m->title,
				'body'     => $m->body,
				'format'   => $html ? 'html' : 'text',
				'preview'  => mb_substr( trim( preg_replace( array( '/\*\*(.+?)\*\*/s', '/\s+/' ), array( '$1', ' ' ), $html ? Rich::to_text( $m->body ) : $m->body ) ), 0, 160 ),
				'category' => (string) ( $m->category ?? '' ),
				'used'     => (int) $m->used_count,
			);
		}, $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY used_count DESC, title', Db::t( 'macros' ) ) ) );
	}

	public static function macro_save( \WP_REST_Request $r ) {
		$html = self::str( $r, 'format' ) === 'html';
		$body = $html ? Rich::clean( (string) $r->get_param( 'body' ) ) : self::text( $r, 'body' );
		// Placeholders inside a link address survive the cleaning as %7B%7B…%7D%7D: put them back.
		$body = preg_replace( '/%7B%7B([a-z_]+)%7D%7D/i', '{{$1}}', $body );
		$data = array(
			'title'      => mb_substr( self::str( $r, 'title' ), 0, 150 ),
			'body'       => $body,
			'format'     => $html ? 'html' : '',
			'category'   => mb_substr( self::str( $r, 'category' ), 0, 60 ),
			'updated_at' => Db::now(),
		);
		if ( $data['title'] === '' || ( $html ? Rich::is_empty( $body ) : trim( $body ) === '' ) ) {
			return self::fail( 'A saved reply needs a name and text.' );
		}
		if ( $id = (int) $r['id'] ) {
			Db::update( 'macros', $id, $data );
		} else {
			$id = Db::insert( 'macros', $data );
		}
		do_action( 'mellodesk_macro_saved', (int) $id );
		return array( 'ok' => true, 'id' => $id, 'message' => 'Saved reply saved.' );
	}

	public static function macro_delete( \WP_REST_Request $r ) {
		global $wpdb;
		$wpdb->delete( Db::t( 'macros' ), array( 'id' => (int) $r['id'] ) );
		do_action( 'mellodesk_macro_deleted', (int) $r['id'] );
		return array( 'ok' => true, 'message' => 'Deleted.' );
	}

	public static function macro_used( \WP_REST_Request $r ) {
		Db::increment( 'macros', (int) $r['id'], 'used_count' );
		$t = Tickets::get( self::int( $r, 'ticket' ) );
		$m = Db::row( 'macros', (int) $r['id'] );
		if ( ! $m ) {
			return array( 'ok' => true, 'body' => '' );
		}
		$html = ( $m->format ?? '' ) === 'html';
		$body = $t ? Tickets::fill( $m->body, $t, get_current_user_id(), array(), $html ) : $m->body;
		return array( 'ok' => true, 'body' => $html ? Rich::clean( $body ) : $body, 'format' => $html ? 'html' : 'text' );
	}
}
