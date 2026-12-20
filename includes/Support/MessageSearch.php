<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Log;
use MelloDesk\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Which conversations have a message containing the search text, fast even with a million messages (MEL-147).
 *
 * The answer is always "the message contains this text" (like a plain LIKE search); the index only makes
 * it faster. Messages are read newest first in steps of CHUNK: a common word fills the MAX results within
 * a step or two, so the scan stops early. What the steps did not reach is looked up with a FULLTEXT index
 * on the message text (`body_search`), which is fast exactly when the text is rare. The index is made by
 * ensure_index(): at once on small sites, by a background job on big ones (about 10 s per million
 * messages). Without it (not built yet, or the database cannot) the steps simply go on to the oldest
 * message: complete, only slower on big sites.
 */
class MessageSearch {

	const INDEX  = 'body_search';
	const CHUNK  = 100000; // messages read as plain text per step, newest first
	const STEPS  = 2; // plain-text steps before the index takes over
	const MAX    = 2000; // at most this many conversations come from message text
	const JOB    = 'mellodesk_search_index';
	const FAILED = 'mellodesk_search_index_failed';
	const SMALL  = 50000; // up to this many messages the index is built right away

	/** Words full-text search skips (InnoDB's default list); a required stop word would match nothing. */
	const STOP = array( 'about', 'are', 'com', 'for', 'from', 'how', 'that', 'the', 'this', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www' );

	/** @var bool|null */
	private static $has_index = null;

	/**
	 * Ids of conversations with a message (any kind: customer, reply, note) containing the text, newest first.
	 *
	 * @return int[]
	 */
	public static function ticket_ids( $q ) {
		global $wpdb;
		$t     = Db::t( 'ticket_messages' );
		$like  = '%' . $wpdb->esc_like( (string) $q ) . '%';
		$words = self::words( $q );
		$index = $words && self::has_index();
		$found = array();
		$low   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $t ) );
		$steps = $index ? self::STEPS : PHP_INT_MAX;
		$full  = false;
		while ( $low > 0 && ! $full && $steps-- > 0 ) {
			$from   = max( 0, $low - self::CHUNK );
			$found += array_flip( $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT ticket_id FROM %i WHERE id > %d AND id <= %d AND body LIKE %s', $t, $from, $low, $like ) ) );
			$low    = $from;
			$full   = count( $found ) >= self::MAX;
		}
		if ( $index && $low > 0 && ! $full ) {
			$query  = implode( ' ', array_map( function ( $w ) {
				return '+' . $w . '*';
			}, $words ) );
			$found += array_flip( $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT ticket_id FROM %i WHERE id <= %d AND MATCH(body) AGAINST (%s IN BOOLEAN MODE) AND body LIKE %s ORDER BY ticket_id DESC LIMIT %d', $t, $low, $query, $like, self::MAX ) ) );
		}
		$ids = array_map( 'intval', array_keys( $found ) );
		rsort( $ids );
		return array_slice( $ids, 0, self::MAX );
	}

	/** Search words full-text can use: letters and digits, 3+ characters, no stop words, at most 8. */
	public static function words( $q ) {
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( (string) $q ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( mb_strlen( $w ) >= 3 && ! in_array( $w, self::STOP, true ) ) {
				$out[] = $w;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 8 );
	}

	/** Whether the message table has the FULLTEXT index (asked once per request, or again when $fresh). */
	public static function has_index( $fresh = false ) {
		global $wpdb;
		if ( $fresh || self::$has_index === null ) {
			self::$has_index = (bool) $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', Db::t( 'ticket_messages' ), self::INDEX ) );
		}
		return self::$has_index;
	}

	/** Make the index when it is missing: now on a small site, else in a background job. Tried once a day at most. */
	public static function ensure_index() {
		global $wpdb;
		if ( self::has_index( true ) || (int) get_option( self::FAILED, 0 ) > time() - DAY_IN_SECONDS ) {
			return;
		}
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( 'ticket_messages' ) ) );
		if ( $count <= self::SMALL ) {
			self::build_index();
		} elseif ( ! Queue::pending( self::JOB ) ) {
			Queue::now( self::JOB );
		}
	}

	/** The background job (and small sites): add the FULLTEXT index. Returns whether it exists now. */
	public static function build_index() {
		global $wpdb;
		if ( self::has_index( true ) ) {
			return true;
		}
		$added = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD FULLTEXT KEY %i (body)', Db::t( 'ticket_messages' ), self::INDEX ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- one index on the plugin's own table, made once.
		if ( $added !== false ) {
			self::$has_index = true;
			delete_option( self::FAILED );
			return true;
		}
		update_option( self::FAILED, time(), false );
		Log::warning( 'setup', 'Could not add the search index on message text, so searching message text stays slow on big sites: ' . ( $wpdb->last_error ?: 'unknown database error' ) );
		return false;
	}
}
