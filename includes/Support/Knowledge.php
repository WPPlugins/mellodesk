<?php
namespace MelloDesk\Support;

use MelloDesk\Db;
use MelloDesk\Knowledge\Search;

defined( 'ABSPATH' ) || exit;

/**
 * Help center helpers: article search (through the knowledge index), slugs, excerpts and the light
 * markdown used for article bodies.
 */
class Knowledge {

	/**
	 * Help center articles that fit a question, best first (whole articles, for lists and links).
	 * Uses the knowledge index (Knowledge\Search); a hit in any section of an article counts.
	 *
	 * @return object[] Article rows: id, title, slug, body, category_id, score.
	 */
	public static function search( $text, $limit = 4, $public_only = false ) {
		global $wpdb;
		$best = array();
		foreach ( Search::run( (string) $text, array( 'limit' => $limit * 2, 'public_only' => $public_only, 'sources' => array( 'article' ) ) ) as $hit ) {
			$id = (int) $hit->source_id;
			if ( ! isset( $best[ $id ] ) ) {
				$best[ $id ] = $hit->score;
			}
		}
		$best = array_slice( $best, 0, $limit, true );
		if ( ! $best ) {
			return array();
		}
		$ids  = array_keys( $best );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Db::ph() gives only "%d,%d…" placeholders; the ids are in the args.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title, slug, body, category_id FROM %i WHERE status = \'published\' AND id IN (' . Db::ph( $ids ) . ')', array_merge( array( Db::t( 'kb_articles' ) ), $ids ) ) );
		// phpcs:enable
		foreach ( $rows as $a ) {
			$a->score = $best[ (int) $a->id ];
		}
		usort( $rows, function ( $x, $y ) use ( $ids ) {
			return array_search( (int) $x->id, $ids, true ) <=> array_search( (int) $y->id, $ids, true );
		} );
		return $rows;
	}

	public static function slug( $title, $id = 0 ) {
		global $wpdb;
		$base = sanitize_title( $title ) ?: 'article';
		$slug = $base;
		for ( $i = 2; $i < 50; $i++ ) {
			$hit = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s AND id <> %d', Db::t( 'kb_articles' ), $slug, $id ) );
			if ( ! $hit ) {
				break;
			}
			$slug = $base . '-' . $i;
		}
		return $slug;
	}

	public static function excerpt( $body, $len = 160 ) {
		$body = preg_replace( '/\[([^\]]+)\]\([^)]+\)/', '$1', (string) $body );
		$body = preg_replace( '/(\*\*|__|^#{1,6}\s+|^\s*[-*]\s+)/m', '', $body );
		$t = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $body ) ) );
		return mb_strlen( $t ) > $len ? mb_substr( $t, 0, $len - 1 ) . '…' : $t;
	}

	/** Light markdown for public pages: paragraphs, ## headings, - lists, **bold**, links. */
	public static function render( $body ) {
		$out   = array();
		$list  = false;
		foreach ( preg_split( "/\n{2,}/", str_replace( "\r\n", "\n", (string) $body ) ) as $block ) {
			$block = trim( $block );
			if ( $block === '' ) {
				continue;
			}
			$lines = explode( "\n", $block );
			if ( preg_match( '/^(#{2,3})\s+(.+)$/', $lines[0], $m ) ) {
				$out[] = '<h' . strlen( $m[1] ) . '>' . self::inline( $m[2] ) . '</h' . strlen( $m[1] ) . '>';
				array_shift( $lines );
				if ( ! $lines ) {
					continue;
				}
			}
			if ( count( array_filter( $lines, function ( $l ) { return preg_match( '/^\s*[-*]\s+/', $l ); } ) ) === count( $lines ) ) {
				$out[] = '<ul>' . implode( '', array_map( function ( $l ) { return '<li>' . self::inline( preg_replace( '/^\s*[-*]\s+/', '', $l ) ) . '</li>'; }, $lines ) ) . '</ul>';
				continue;
			}
			if ( count( array_filter( $lines, function ( $l ) { return preg_match( '/^\s*\d+[.)]\s+/', $l ); } ) ) === count( $lines ) ) {
				$out[] = '<ol>' . implode( '', array_map( function ( $l ) { return '<li>' . self::inline( preg_replace( '/^\s*\d+[.)]\s+/', '', $l ) ) . '</li>'; }, $lines ) ) . '</ol>';
				continue;
			}
			$out[] = '<p>' . implode( '<br>', array_map( array( __CLASS__, 'inline' ), $lines ) ) . '</p>';
		}
		return implode( "\n", $out );
	}

	public static function inline( $s ) {
		$s = esc_html( $s );
		$s = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s );
		$s = preg_replace( '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/', '<a href="$2">$1</a>', $s );
		$s = preg_replace( '~(?<!href=")(https?://[^\s<]+)~', '<a href="$1">$1</a>', $s );
		return $s;
	}
}
