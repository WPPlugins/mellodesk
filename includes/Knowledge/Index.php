<?php
namespace MelloDesk\Knowledge;

use MelloDesk\Db;
use MelloDesk\Support\Rich;

defined( 'ABSPATH' ) || exit;

/**
 * The knowledge index (MEL-22): help center articles and saved replies, cut into small pieces
 * ("chunks") in the table `mellodesk_kb_chunks`, so a search finds the paragraph that answers a
 * question instead of a whole long article. Keyword only (Free); see Search.
 *
 * How it stays up to date:
 *  - Saving or deleting an article or saved reply in the app updates that one document at once
 *    (actions `mellodesk_article_saved` / `_deleted`, `mellodesk_macro_saved` / `_deleted`).
 *  - Anything that writes the tables directly (imports, starter content, other code) is caught by
 *    sync(): it compares a cheap fingerprint of each source table (row count, highest id, newest
 *    updated_at) and re-reads only a source that changed. Search::run() calls it before every
 *    search. A plugin update clears the fingerprints (Install::activate), so the next search
 *    re-reads everything (activate can run before WordPress is fully loaded, so it does not index).
 *  - Re-reading is cheap: a chunk whose text did not change is not written again (hash).
 */
class Index {

	/** Characters per chunk: big enough to hold an answer, small enough to send several to the AI. */
	const CHUNK = 1200;
	/** At most this many chunks per document, so one giant article cannot fill the table. */
	const MAX_PARTS = 60;
	/** Fingerprints of the sources at the last sync. */
	const OPTION = 'mellodesk_kb_index';

	/** Sources in Free: type => label. */
	const SOURCES = array(
		'article' => 'Help center',
		'macro'   => 'Saved reply',
	);

	public static function hooks() {
		add_action( 'mellodesk_article_saved', array( __CLASS__, 'article_changed' ) );
		add_action( 'mellodesk_article_deleted', array( __CLASS__, 'article_changed' ) );
		add_action( 'mellodesk_macro_saved', array( __CLASS__, 'macro_changed' ) );
		add_action( 'mellodesk_macro_deleted', array( __CLASS__, 'macro_changed' ) );
	}

	public static function article_changed( $id ) {
		self::refresh( 'article', (int) $id );
	}

	public static function macro_changed( $id ) {
		self::refresh( 'macro', (int) $id );
	}

	/** Re-index one document after the app changed it, and remember the source's new fingerprint. */
	public static function refresh( $type, $id ) {
		self::index_one( $type, $id );
		$state          = self::state();
		$state[ $type ] = self::fingerprint( $type );
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Bring the index in line with the tables. Only a source whose fingerprint changed is re-read.
	 *
	 * @param bool $force Re-read every source (after a plugin update the chunk format may have changed).
	 * @return int Documents re-read.
	 */
	public static function sync( $force = false ) {
		$state = $force ? array() : self::state();
		$done  = 0;
		foreach ( array_keys( self::SOURCES ) as $type ) {
			$fp = self::fingerprint( $type );
			if ( ( $state[ $type ] ?? '' ) === $fp ) {
				continue;
			}
			$done          += self::rebuild( $type );
			$state[ $type ] = $fp;
		}
		update_option( self::OPTION, $state, false );
		return $done;
	}

	/** Re-read every document of one source and drop chunks of documents that are gone. Returns documents read. */
	private static function rebuild( $type ) {
		global $wpdb;
		$ids = self::ids( $type );
		foreach ( $ids as $id ) {
			self::index_one( $type, $id );
		}
		$have = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT source_id FROM %i WHERE source = %s', Db::t( 'kb_chunks' ), $type ) ) );
		foreach ( array_diff( $have, $ids ) as $gone ) {
			self::remove( $type, $gone );
		}
		return count( $ids );
	}

	/** Index one document, or remove it when it is gone, a draft, or empty. Returns its number of chunks. */
	public static function index_one( $type, $id ) {
		$doc = self::document( $type, (int) $id );
		if ( ! $doc || trim( $doc['body'] ) === '' ) {
			self::remove( $type, $id );
			return 0;
		}
		return self::store( $type, (int) $id, $doc );
	}

	/**
	 * One document as the index wants it: title, body (plain text, "## " headings kept), public.
	 * No links are stored: an article's address depends on the help center page, so callers build it
	 * when they need it (Support\Docs::article_url).
	 *
	 * @return array|null Null when the document should not be in the index.
	 */
	public static function document( $type, $id ) {
		if ( $type === 'article' ) {
			$a = Db::row( 'kb_articles', $id );
			if ( ! $a || $a->status !== 'published' ) {
				return null;
			}
			return array(
				'title'  => (string) $a->title,
				'body'   => self::plain( (string) $a->body ),
				'public' => $a->visibility !== 'internal', // internal articles help the team (AI drafts), never visitors
			);
		}
		if ( $type === 'macro' ) {
			$m = Db::row( 'macros', $id );
			if ( ! $m ) {
				return null;
			}
			return array(
				'title'  => (string) $m->title,
				'body'   => ( $m->format ?? '' ) === 'html' ? Rich::to_text( $m->body ) : (string) $m->body,
				'public' => false, // saved replies are the team's own wording
			);
		}
		return null;
	}

	/** Article markdown without link syntax: "[text](url)" becomes "text (url)", so words are searchable. */
	private static function plain( $body ) {
		return (string) preg_replace( '/\[([^\]]+)\]\((https?:[^)\s]+)\)/', '$1 ($2)', $body );
	}

	/** Ids of the documents that belong in the index. */
	private static function ids( $type ) {
		global $wpdb;
		if ( $type === 'article' ) {
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'published' ORDER BY id", Db::t( 'kb_articles' ) ) ) );
		}
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id', Db::t( 'macros' ) ) ) );
	}

	/** Changes whenever a row of the source is added, removed or saved through the app (which sets updated_at). */
	private static function fingerprint( $type ) {
		global $wpdb;
		$table = Db::t( $type === 'article' ? 'kb_articles' : 'macros' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) n, MAX(id) max_id, MAX(updated_at) last FROM %i', $table ), ARRAY_A );
		return md5( wp_json_encode( $row ) . '|' . self::CHUNK );
	}

	private static function state() {
		$s = get_option( self::OPTION );
		return is_array( $s ) ? $s : array();
	}

	/** Replace the chunks of one document. A chunk whose text did not change is left alone. */
	private static function store( $type, $id, array $doc ) {
		global $wpdb;
		$table = Db::t( 'kb_chunks' );
		$old   = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT id, part, hash FROM %i WHERE source = %s AND source_id = %d', $table, $type, $id ) ) as $r ) {
			$old[ (int) $r->part ] = $r;
		}
		$chunks = self::chunk( $doc['body'] );
		foreach ( $chunks as $i => $c ) {
			$hash = md5( $doc['title'] . '|' . $c['heading'] . '|' . $c['body'] . '|' . (int) $doc['public'] );
			if ( isset( $old[ $i ] ) && $old[ $i ]->hash === $hash ) {
				unset( $old[ $i ] );
				continue;
			}
			$row = array(
				'source'     => $type,
				'source_id'  => $id,
				'part'       => $i,
				'title'      => mb_substr( $doc['title'], 0, 250 ),
				'heading'    => mb_substr( $c['heading'], 0, 250 ),
				'body'       => $c['body'],
				'is_public'  => $doc['public'] ? 1 : 0,
				'hash'       => $hash,
				'updated_at' => Db::now(),
			);
			if ( isset( $old[ $i ] ) ) {
				Db::update( 'kb_chunks', (int) $old[ $i ]->id, $row );
				unset( $old[ $i ] );
			} else {
				Db::insert( 'kb_chunks', $row );
			}
		}
		foreach ( $old as $gone ) { // the document got shorter
			$wpdb->delete( $table, array( 'id' => (int) $gone->id ) );
		}
		return count( $chunks );
	}

	public static function remove( $type, $id ) {
		global $wpdb;
		$wpdb->delete( Db::t( 'kb_chunks' ), array( 'source' => $type, 'source_id' => (int) $id ) );
	}

	/** Chunks and documents per source, for System info. */
	public static function status() {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT source, COUNT(*) chunks, COUNT(DISTINCT source_id) docs FROM %i GROUP BY source', Db::t( 'kb_chunks' ) ) ) as $r ) {
			$out[ $r->source ] = array( 'docs' => (int) $r->docs, 'chunks' => (int) $r->chunks );
		}
		return $out;
	}

	/**
	 * Split at "## " / "### " headings, then at paragraphs, so each chunk stays under CHUNK characters
	 * and carries the heading of its section.
	 *
	 * @return array[] heading, body
	 */
	public static function chunk( $text ) {
		$text = trim( str_replace( "\r", '', (string) $text ) );
		$out  = array();
		foreach ( preg_split( '/^(?=#{2,3} +)/m', $text ) as $section ) {
			$section = trim( $section );
			if ( $section === '' ) {
				continue;
			}
			$heading = '';
			if ( preg_match( '/^#{2,3} +(.*)$/m', $section, $m ) && strpos( $section, $m[0] ) === 0 ) {
				$heading = trim( $m[1] );
				$section = trim( (string) substr( $section, strlen( $m[0] ) ) );
				if ( $section === '' ) {
					$section = $heading;
				}
			}
			$buf = '';
			foreach ( preg_split( "/\n{2,}/", $section ) as $para ) {
				$para = trim( $para );
				while ( mb_strlen( $para ) > self::CHUNK ) {
					// A very long paragraph: cut at a sentence end near the limit.
					$cut = mb_strrpos( mb_substr( $para, 0, self::CHUNK ), '. ' );
					$cut = $cut && $cut > self::CHUNK / 2 ? $cut + 1 : self::CHUNK;
					if ( $buf !== '' ) {
						$out[] = array( 'heading' => $heading, 'body' => $buf );
						$buf   = '';
					}
					$out[] = array( 'heading' => $heading, 'body' => trim( mb_substr( $para, 0, $cut ) ) );
					$para  = trim( mb_substr( $para, $cut ) );
				}
				if ( $para === '' ) {
					continue;
				}
				if ( $buf !== '' && mb_strlen( $buf ) + mb_strlen( $para ) > self::CHUNK ) {
					$out[] = array( 'heading' => $heading, 'body' => $buf );
					$buf   = '';
				}
				$buf .= ( $buf === '' ? '' : "\n\n" ) . $para;
			}
			if ( $buf !== '' ) {
				$out[] = array( 'heading' => $heading, 'body' => $buf );
			}
		}
		return array_slice( $out, 0, self::MAX_PARTS );
	}
}
