<?php
namespace MelloDesk\Support;

use MelloDesk\Db;

defined( 'ABSPATH' ) || exit;

/** Conversation data helpers. A "ticket" is one conversation: email, chat, form or API. */
class Tickets {

	const STATUSES   = array( 'open' => 'Active', 'pending' => 'Pending', 'closed' => 'Closed', 'spam' => 'Spam' );
	const ACTIVE     = array( 'open', 'pending' );
	const PRIORITIES = array( 'low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent' );
	const CHANNELS   = array( 'email' => 'Email', 'chat' => 'Chat', 'form' => 'Contact form', 'portal' => 'Customer portal', 'phone' => 'Phone', 'api' => 'API' );
	const CATEGORIES = array(
		'presale'  => 'Before buying',
		'howto'    => 'How do I…',
		'bug'      => 'Something is broken',
		'order'    => 'Order / shipping',
		'wismo'    => 'Where is my order',
		'cancel'   => 'Cancel an order',
		'return'   => 'Return / exchange',
		'damaged'  => 'Damaged or wrong item',
		'billing'  => 'Billing / payment',
		'refund'   => 'Refund',
		'thanks'   => 'Just saying thanks',
		'other'    => 'Other',
	);
	/** Messages the customer can see. */
	const PUBLIC_KINDS = array( 'customer', 'reply', 'ai' );

	/** Folders: the inbox (email and forms) and Live chat (chats until they move to email). */
	const FOLDERS = array(
		'reply'      => 'Needs reply',
		'waiting'    => 'Waiting on customer',
		'unassigned' => 'Unassigned',
		'mine'       => 'Mine',
		'assigned'   => 'Assigned',
		'chats'      => 'Live now',
		'missed'     => 'Missed',
		'allchats'   => 'All chats',
		'snoozed'    => 'Snoozed',
		'closed'     => 'Closed',
		'spam'       => 'Spam',
		'all'        => 'All conversations',
		'everything' => 'Search',
	);

	public static function get( $id ) {
		return Db::row( 'tickets', $id );
	}

	public static function by_token( $token ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', Db::t( 'tickets' ), strtolower( (string) $token ) ) );
	}

	/** What people see: "#12" for support tickets, "Chat #12" for chats (each has its own count). */
	public static function ref( $t ) {
		$n = $t->number ?? null;
		if ( ! $n ) {
			return '#' . $t->id;
		}
		return ( ! empty( $t->is_chat ) ? 'Chat #' : '#' ) . $n;
	}

	/** In email subjects, so a reply finds its conversation: [Ticket #12] or [Chat #12]. (Older emails used [#id].) */
	public static function reference( $t ) {
		if ( empty( $t->number ) ) {
			return '[#' . $t->id . ']';
		}
		return '[' . ( ! empty( $t->is_chat ) ? 'Chat' : 'Ticket' ) . ' #' . $t->number . ']';
	}

	/** A ticket from what someone typed or what a subject holds: "#12", "12", "Chat #12", "[Ticket #12]". */
	public static function by_ref( $text ) {
		global $wpdb;
		if ( preg_match( '/^\s*\[?\s*(ticket|chat)?\s*#?\s*(\d+)\s*\]?\s*$/i', (string) $text, $m ) ) {
			$chat = strtolower( $m[1] ) === 'chat' ? 1 : 0;
			$id   = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE is_chat = %d AND number = %d', Db::t( 'tickets' ), $chat, (int) $m[2] ) );
			return $id ? self::get( (int) $id ) : null;
		}
		return null;
	}

	/** Next free number for support tickets or chats. Retries if two arrive at the same moment. */
	private static function give_number( $id, $chat ) {
		global $wpdb;
		$t = Db::t( 'tickets' );
		for ( $i = 0; $i < 6; $i++ ) {
			$next = 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(number) FROM %i WHERE is_chat = %d', $t, $chat ) );
			$prev = $wpdb->suppress_errors( true );
			$ok   = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET number = %d WHERE id = %d AND number IS NULL', $t, $next, $id ) );
			$wpdb->suppress_errors( $prev );
			if ( $ok ) {
				return $next;
			}
		}
		return null;
	}

	public static function signature( $t, $extra = '' ) {
		return Db::sign( 'ticket|' . $t->id . '|' . $t->token . '|' . $extra );
	}

	public static function create( array $data ) {
		$data = array_merge( array(
			'token'            => strtolower( wp_generate_password( 16, false ) ),
			'status'           => 'open',
			'priority'         => 'normal',
			'channel'          => 'email',
			'created_at'       => Db::now(),
			'updated_at'       => Db::now(),
			'last_activity_at' => Db::now(),
		), $data );
		$data['is_chat'] = ( $data['channel'] ?? '' ) === 'chat' ? 1 : 0;
		$id = Db::insert( 'tickets', $data );
		if ( $id ) {
			self::give_number( $id, $data['is_chat'] );
		}
		return $id;
	}

	public static function save( $id, array $data ) {
		$data['updated_at'] = Db::now();
		Db::update( 'tickets', $id, $data );
	}

	public static function messages( $ticket_id, $kinds = null, $after_id = 0 ) {
		global $wpdb;
		$kinds = array_values( array_map( 'strval', (array) $kinds ) );
		if ( ! $kinds ) {
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ticket_id = %d AND id > %d ORDER BY id', Db::t( 'ticket_messages' ), $ticket_id, (int) $after_id ) );
		}
		$ph = Db::ph( $kinds, '%s' );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%s,%s…" placeholders.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ticket_id = %d AND id > %d AND kind IN ($ph) ORDER BY id", array_merge( array( Db::t( 'ticket_messages' ), $ticket_id, (int) $after_id ), $kinds ) ) );
	}

	public static function last_message( $ticket_id, array $kinds ) {
		global $wpdb;
		$kinds = array_values( array_map( 'strval', $kinds ) );
		$ph    = Db::ph( $kinds, '%s' );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%s,%s…" placeholders.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE ticket_id = %d AND kind IN ($ph) ORDER BY id DESC LIMIT 1", array_merge( array( Db::t( 'ticket_messages' ), $ticket_id ), $kinds ) ) );
	}

	public static function add_message( $ticket_id, $kind, $body, array $extra = array() ) {
		if ( isset( $extra['attachments'] ) && is_array( $extra['attachments'] ) ) {
			$extra['attachments'] = $extra['attachments'] ? Db::json( array_values( $extra['attachments'] ) ) : null;
		}
		if ( empty( $extra['format'] ) ) {
			unset( $extra['format'] );
		}
		$id = Db::insert( 'ticket_messages', array_merge( array(
			'ticket_id'  => (int) $ticket_id,
			'kind'       => $kind,
			'body'       => $body,
			'created_at' => Db::now(),
		), $extra ) );
		if ( in_array( $kind, array( 'customer', 'reply', 'ai', 'note' ), true ) ) {
			$upd = array( 'last_activity_at' => Db::now() );
			if ( $kind !== 'note' ) {
				$plain          = ( $extra['format'] ?? '' ) === 'html' ? preg_replace( '/\*\*(.+?)\*\*/s', '$1', Rich::to_text( $body ) ) : wp_strip_all_tags( $body );
				$plain          = preg_replace( '~\[([^\]\n]+)\]\(https?://[^\s)]+\)~', '$1', $plain ); // [words](link) → words
				$upd['preview'] = mb_substr( trim( preg_replace( '/\s+/', ' ', $plain ) ), 0, 250 );
				$upd['last_by'] = $kind === 'customer' ? 'customer' : 'agent';
			}
			self::save( $ticket_id, $upd );
		}
		return $id;
	}

	public static function delete_drafts( $ticket_id, $user_id = null ) {
		global $wpdb;
		$where = array( 'ticket_id' => (int) $ticket_id, 'kind' => 'draft' );
		$wpdb->delete( Db::t( 'ticket_messages' ), $where );
	}

	/* ---------- Tags ---------- */

	public static function tags_of( $ticket_id ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT t.name FROM %i t JOIN %i tt ON tt.tag_id = t.id WHERE tt.ticket_id = %d ORDER BY t.name', Db::t( 'tags' ), Db::t( 'ticket_tags' ), $ticket_id ) );
	}

	/** @return string[] tags that were new on this conversation */
	public static function add_tags( $ticket_id, array $names ) {
		global $wpdb;
		$new = array();
		foreach ( \MelloDesk\Crm\Contacts::tag_ids( $names ) as $tid ) {
			if ( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (ticket_id, tag_id) VALUES (%d, %d)', Db::t( 'ticket_tags' ), $ticket_id, $tid ) ) ) {
				$new[] = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', Db::t( 'tags' ), $tid ) );
			}
		}
		if ( $new ) {
			do_action( 'mellodesk_event', 'tag_added', (int) $ticket_id, array( 'tags' => $new ) );
		}
		return $new;
	}

	public static function remove_tags( $ticket_id, array $names ) {
		global $wpdb;
		$ids = Db::ids( \MelloDesk\Crm\Contacts::tag_ids( $names, false ) );
		if ( $ids ) {
			$ph = Db::ph( $ids );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE ticket_id = %d AND tag_id IN ($ph)", array_merge( array( Db::t( 'ticket_tags' ), $ticket_id ), $ids ) ) );
		}
	}

	public static function set_tags( $ticket_id, array $names ) {
		$now  = self::tags_of( $ticket_id );
		$want = array_values( array_unique( array_filter( array_map( 'trim', $names ) ) ) );
		self::remove_tags( $ticket_id, array_diff( $now, $want ) );
		self::add_tags( $ticket_id, array_diff( $want, $now ) );
	}

	/* ---------- Folders ---------- */

	/* Folder conditions as fixed SQL text (no values inside). */
	const INBOX_SQL  = "(channel <> 'chat' OR chat_state = 'email')";
	const AWAKE_SQL  = '(snoozed_until IS NULL OR snoozed_until <= UTC_TIMESTAMP())';
	const ACTIVE_SQL = "status IN ('open','pending') AND merged_into IS NULL AND " . self::INBOX_SQL;
	const LATE_SQL   = "(status = 'open' AND ((first_responded_at IS NULL AND first_response_due_at < UTC_TIMESTAMP()) OR (due_at < UTC_TIMESTAMP())))";
	/** Needs a person soon: the AI gave up, the customer is upset, or we are past the promised time. */
	const ATTENTION_SQL = "(ai_state IN ('handed_off','failed') OR mood = 'angry' OR " . self::LATE_SQL . ')';

	/**
	 * Each folder's condition as fixed SQL text (no values inside, except "mine": the user id, %d).
	 * One plain condition per folder, so MySQL can use the indexes (one CASE over all folders could not).
	 */
	const FOLDER_WHERE = array(
		'reply'      => "(status = 'open' AND " . self::AWAKE_SQL . ' AND merged_into IS NULL AND ' . self::INBOX_SQL . ')',
		'waiting'    => "(status = 'pending' AND " . self::AWAKE_SQL . ' AND merged_into IS NULL AND ' . self::INBOX_SQL . ')',
		'unassigned' => "(status = 'open' AND assignee_id IS NULL AND " . self::AWAKE_SQL . ' AND merged_into IS NULL AND ' . self::INBOX_SQL . ')',
		'mine'       => '(' . self::ACTIVE_SQL . ' AND ' . self::AWAKE_SQL . ' AND assignee_id = %d)',
		'assigned'   => '(' . self::ACTIVE_SQL . ' AND ' . self::AWAKE_SQL . ' AND assignee_id IS NOT NULL)',
		'chats'      => "(channel = 'chat' AND chat_state = 'live' AND status <> 'spam' AND merged_into IS NULL)",
		'missed'     => "(channel = 'chat' AND COALESCE(chat_state, '') NOT IN ('live','email') AND status = 'open' AND merged_into IS NULL AND " . self::AWAKE_SQL . ')',
		'allchats'   => "(channel = 'chat' AND status <> 'spam' AND merged_into IS NULL)",
		'snoozed'    => '(' . self::ACTIVE_SQL . ' AND snoozed_until > UTC_TIMESTAMP())',
		'closed'     => "(status = 'closed' AND " . self::INBOX_SQL . ')',
		'spam'       => "(status = 'spam')",
		'all'        => "(status <> 'spam' AND merged_into IS NULL AND " . self::INBOX_SQL . ')',
		'everything' => "(status <> 'spam' AND merged_into IS NULL)",
		''           => '(' . self::ACTIVE_SQL . ' AND ' . self::AWAKE_SQL . ')',
	);

	/** Folders whose number shows in the sidebar; they all lie within COUNTED_SQL. */
	const COUNTED = array( 'reply', 'waiting', 'unassigned', 'mine', 'assigned', 'chats', 'missed', 'allchats', 'snoozed' );
	const COUNTED_SQL = "(status IN ('open','pending') OR channel = 'chat')";

	/**
	 * A folder's condition and its values: array( SQL, values ). Unknown folders get the active ones.
	 *
	 * @return array{0:string, 1:array}
	 */
	public static function folder_sql( $folder, $user_id = null ) {
		$folder = isset( self::FOLDER_WHERE[ $folder ] ) ? (string) $folder : '';
		return array( self::FOLDER_WHERE[ $folder ], $folder === 'mine' ? array( (int) ( $user_id ?: get_current_user_id() ) ) : array() );
	}

	public static function count_folder( $folder, $user_id = null ) {
		global $wpdb;
		list( $sql, $args ) = self::folder_sql( $folder, $user_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the SQL text is a fixed class constant (no input in it); every value goes through a placeholder.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $sql, array_merge( array( Db::t( 'tickets' ) ), $args ) ) );
	}

	/**
	 * The sidebar numbers in one query over the active tickets and chats only (a few thousand rows even
	 * on a shop with 100,000 old conversations), plus "Needs reply" split into mine / nobody's / urgent.
	 */
	public static function folder_counts( $user_id = null ) {
		global $wpdb;
		$uid  = (int) ( $user_id ?: get_current_user_id() );
		$sums = array();
		foreach ( self::COUNTED as $f ) {
			$sums[] = 'SUM(' . self::FOLDER_WHERE[ $f ] . ') AS ' . $f;
		}
		$reply  = self::FOLDER_WHERE['reply'];
		$sums[] = "SUM($reply AND assignee_id = %d) AS reply_mine";
		$sums[] = "SUM($reply AND assignee_id IS NULL) AS reply_unassigned";
		$sums[] = "SUM($reply AND " . self::ATTENTION_SQL . ') AS reply_urgent';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the SQL text is built only from fixed class constants (no input in it); the user id goes through a placeholder (twice: "mine" and reply_mine).
		$row = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT ' . implode( ', ', $sums ) . ' FROM %i WHERE ' . self::COUNTED_SQL, $uid, $uid, Db::t( 'tickets' ) ) );
		$out = array();
		foreach ( array_keys( self::FOLDERS ) as $f ) {
			$out[ $f ] = in_array( $f, self::COUNTED, true ) ? (int) ( $row[ $f ] ?? 0 ) : null;
		}
		foreach ( array( 'reply_mine', 'reply_unassigned', 'reply_urgent' ) as $k ) {
			$out[ $k ] = (int) ( $row[ $k ] ?? 0 );
		}
		return $out;
	}

	/** Tickets past the promised reply time. */
	public static function count_late() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the SQL text is a fixed class constant (no input in it); every value goes through a placeholder.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . self::LATE_SQL, Db::t( 'tickets' ) ) );
	}

	/** Why it is marked urgent, in a few words (null when it is not). */
	public static function attention( $t ) {
		if ( $t->status !== 'open' ) {
			return null;
		}
		if ( ( $t->ai_state ?? '' ) === 'failed' ) {
			return 'AI could not answer';
		}
		if ( ( $t->ai_state ?? '' ) === 'handed_off' ) {
			return 'AI asked for a person';
		}
		if ( ( $t->mood ?? '' ) === 'angry' ) {
			return 'Upset customer';
		}
		return self::is_late( $t ) ? 'Overdue' : null;
	}

	public static function is_late( $t ) {
		$now = Db::now();
		return $t->status === 'open' && ( ( ! $t->first_responded_at && $t->first_response_due_at && $t->first_response_due_at < $now ) || ( $t->due_at && $t->due_at < $now ) );
	}

	/**
	 * Placeholders a saved reply, auto reply or workflow message can use. key => [label, group, sample].
	 * The editors show this list in their "Insert variable" menu; the preview uses the samples.
	 */
	public static function variables() {
		$site = get_bloginfo( 'name' );
		$u    = wp_get_current_user();
		$me   = $u && $u->exists() ? $u->display_name : 'Sam Rahman';
		$cur  = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '$';
		return array(
			'first_name'    => array( 'Customer first name', 'Customer', 'Sara', 'there' ),
			'name'          => array( 'Customer full name', 'Customer', 'Sara Ahmed', 'their email' ),
			'email'         => array( 'Customer email', 'Customer', 'sara@example.com', '' ),
			'order'         => array( 'Order number', 'Order', '1042', 'line hidden' ),
			'order_status'  => array( 'Order status', 'Order', 'Shipped', 'line hidden' ),
			'order_total'   => array( 'Order total', 'Order', $cur . '2,450', 'line hidden' ),
			'order_date'    => array( 'Order date', 'Order', wp_date( get_option( 'date_format' ) ?: 'j F Y', time() - 3 * DAY_IN_SECONDS ), 'line hidden' ),
			'product'       => array( 'Products in the order', 'Order', 'Linen shirt, Canvas tote', 'line hidden' ),
			'tracking'      => array( 'Tracking (courier and number)', 'Order', 'Pathao 88231904', 'line hidden' ),
			'tracking_link' => array( 'Tracking link', 'Order', 'https://example.com/track/88231904', 'line hidden' ),
			'order_link'    => array( 'Order page in My Account', 'Order', home_url( '/my-account/view-order/1042/' ), 'line hidden' ),
			'pay_link'      => array( 'Payment link (unpaid orders)', 'Order', home_url( '/checkout/order-pay/1042/' ), 'line hidden' ),
			'ticket'        => array( 'Conversation number', 'Conversation', '#1042', '' ),
			'subject'       => array( 'Conversation subject', 'Conversation', 'Where is my order?', '' ),
			'agent'         => array( 'Your name', 'Team', $me, 'store name' ),
			'agent_first'   => array( 'Your first name', 'Team', explode( ' ', $me )[0], 'store name' ),
			'site'          => array( 'Store name', 'Store', $site, '' ),
			'shop_link'     => array( 'Shop link', 'Store', function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ), '' ),
			'account_link'  => array( 'My Account link', 'Store', function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' ), '' ),
			'next_open'     => array( 'When you open next', 'Store', 'Monday 9:00', '' ),
		);
	}

	/** Placeholders that hide their whole line (or paragraph) when there is nothing to put in. */
	const HIDE_EMPTY = array( 'order', 'order_status', 'order_total', 'order_date', 'product', 'tracking', 'tracking_link', 'order_link', 'pay_link', 'coupon', 'cart', 'file_summary', 'choice' );

	/** Sample values, for the preview of a saved reply or an email. */
	public static function sample_map() {
		$map = array();
		foreach ( self::variables() as $k => $v ) {
			$map[ '{{' . $k . '}}' ] = $v[2];
		}
		return $map + array( '{{coupon}}' => 'THANKYOU10', '{{wait_time}}' => 'about 5 minutes', '{{cart}}' => 'Linen shirt', '{{cart_link}}' => home_url( '/cart/' ), '{{choice}}' => '', '{{file_summary}}' => '' );
	}

	/** The conversation's order: the one it names, else the customer's latest. */
	public static function order_of( $t ) {
		if ( isset( $t->_order ) && $t->_order ) {
			return $t->_order;
		}
		if ( ! \MelloDesk\Crm\Woo::active() || empty( $t->email ) ) {
			return null;
		}
		$o = $t->order_ref ? \MelloDesk\Store\Orders::find( $t->order_ref, $t->email ) : null;
		if ( ! $o ) {
			$list = \MelloDesk\Store\Orders::latest( $t->email, 1 );
			$o    = $list[0] ?? null;
		}
		if ( is_object( $t ) ) {
			$t->_order = $o;
		}
		return $o;
	}

	/** Order placeholders, looked up only when the text uses one. */
	private static function order_map( $text, $t ) {
		$wants = preg_match( '/\{\{(order_status|order_total|order_date|order_link|tracking_link|tracking|pay_link|product)\}\}/', (string) $text )
			|| ( empty( $t->order_ref ) && strpos( (string) $text, '{{order}}' ) !== false );
		if ( ! $wants || ! is_object( $t ) ) {
			return array();
		}
		$o = self::order_of( $t );
		if ( ! $o ) {
			return array_fill_keys( array( '{{order_status}}', '{{order_total}}', '{{order_date}}', '{{order_link}}', '{{tracking_link}}', '{{tracking}}', '{{pay_link}}', '{{product}}' ), '' );
		}
		$tracks = class_exists( '\MelloDesk\Store\Adapters\Shipping' ) ? \MelloDesk\Store\Adapters\Shipping::tracking( $o ) : array();
		$items  = array();
		foreach ( $o->get_items() as $i ) {
			$items[] = $i->get_name();
		}
		$link = '';
		foreach ( $tracks as $x ) {
			if ( ! empty( $x['url'] ) ) {
				$link = $x['url'];
				break;
			}
		}
		return array(
			'{{order}}'         => $o->get_order_number(),
			'{{order_status}}'  => wc_get_order_status_name( $o->get_status() ),
			'{{order_total}}'   => \MelloDesk\Crm\Woo::plain( wc_price( $o->get_total(), array( 'currency' => $o->get_currency() ) ) ),
			'{{order_date}}'    => $o->get_date_created() ? wp_date( get_option( 'date_format' ) ?: 'j F Y', $o->get_date_created()->getTimestamp() ) : '',
			'{{order_link}}'    => $o->get_customer_id() ? $o->get_view_order_url() : '',
			'{{tracking_link}}' => $link,
			'{{tracking}}'      => implode( ', ', array_map( function ( $x ) {
				return trim( $x['provider'] . ' ' . $x['number'] . ( $x['url'] ? ' ' . $x['url'] : '' ) );
			}, $tracks ) ),
			'{{pay_link}}'      => $o->needs_payment() ? $o->get_checkout_payment_url() : '',
			'{{product}}'       => implode( ', ', array_slice( $items, 0, 3 ) ),
		);
	}

	/**
	 * Put the conversation's real details into placeholders like {{first_name}}.
	 * $extra: more placeholders (a workflow run adds {{coupon}} and store facts); they win.
	 * $html:  the text is editor HTML, so values are escaped and an empty order line drops its whole paragraph.
	 * $t may be null for the preview: then sample values are used.
	 */
	public static function fill( $text, $t, $user_id = null, array $extra = array(), $html = false ) {
		if ( ! $t ) {
			return self::apply( $text, array_merge( self::sample_map(), $extra ), $html );
		}
		$first = $t->name ? explode( ' ', trim( $t->name ) )[0] : '';
		$user  = $user_id ? get_userdata( $user_id ) : ( ! empty( $t->assignee_id ) ? get_userdata( $t->assignee_id ) : null );
		$map   = array(
			'{{first_name}}'   => $first ?: 'there',
			'{{name}}'         => $t->name ?: $t->email,
			'{{email}}'        => $t->email,
			'{{subject}}'      => $t->subject,
			'{{ticket}}'       => '#' . $t->id,
			'{{order}}'        => (string) $t->order_ref,
			'{{agent}}'        => $user ? $user->display_name : get_bloginfo( 'name' ),
			'{{agent_first}}'  => $user ? ( $user->first_name ?: $user->display_name ) : get_bloginfo( 'name' ),
			'{{site}}'         => get_bloginfo( 'name' ),
			'{{shop_link}}'    => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ),
			'{{account_link}}' => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : home_url( '/' ),
			'{{next_open}}'    => strpos( (string) $text, '{{next_open}}' ) !== false ? Hours::next_open_text() : '',
			'{{cart_link}}'    => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
		);
		$map = array_merge( $map, self::order_map( $text, $t ), $extra );
		return self::apply( $text, $map, $html );
	}

	/** Replace placeholders. A line or paragraph whose order placeholder is empty is left out, unless that leaves nothing. */
	public static function apply( $text, array $map, $html = false ) {
		$text  = (string) $text;
		$empty = array();
		foreach ( self::HIDE_EMPTY as $k ) {
			if ( array_key_exists( '{{' . $k . '}}', $map ) && trim( (string) $map[ '{{' . $k . '}}' ] ) === '' && strpos( $text, '{{' . $k . '}}' ) !== false ) {
				$empty[] = preg_quote( '{{' . $k . '}}', '#' );
			}
		}
		if ( $empty ) {
			$re   = implode( '|', $empty );
			$kept = $html
				? preg_replace( '#<(p|li|h3)\b[^>]*>(?:(?!</\1>).)*?(?:' . $re . ')(?:(?!</\1>).)*</\1>#is', '', $text )
				: preg_replace( '#^[^\n]*(?:' . $re . ')[^\n]*(\n|$)#m', '', $text );
			$left = $html ? Rich::is_empty( preg_replace( '#\{\{[a-z_]+\}\}#', '', (string) $kept ) ) : trim( preg_replace( '#\{\{[a-z_]+\}\}#', '', (string) $kept ) ) === '';
			if ( is_string( $kept ) && ! $left ) {
				$text = $html ? preg_replace( '#<(ul|ol)>\s*</\1>#i', '', $kept ) : preg_replace( "/\n{3,}/", "\n\n", $kept );
			}
		}
		if ( $html ) {
			$map = array_map( function ( $v ) {
				return esc_html( (string) $v );
			}, $map );
		}
		return strtr( $text, array_map( 'strval', $map ) );
	}
}
