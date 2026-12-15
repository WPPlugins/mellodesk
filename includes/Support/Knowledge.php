<?php
namespace MelloDesk\Support;

use MelloDesk\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the knowledge base articles that fit a question. Word matching, title counts more.
 * Good for a few hundred articles; swap for embeddings later without changing callers.
 */
class Knowledge {

	const STOP = array( 'the', 'and', 'for', 'you', 'your', 'with', 'this', 'that', 'have', 'from', 'but', 'not', 'are', 'was', 'can', 'how', 'what', 'when', 'why', 'does', 'did', 'will', 'there', 'they', 'them', 'our', 'any', 'all', 'please', 'thanks', 'thank', 'hello', 'dear', 'get', 'got', 'its', 'just', 'would', 'could', 'should', 'into', 'about', 'some', 'also', 'still', 'need', 'want', 'like' );

	public static function search( $text, $limit = 4, $public_only = false ) {
		global $wpdb;
		// At most 8 words from the first 200 characters, so a long query cannot make the search heavy.
		$words = array_slice( array_unique( self::words( mb_substr( (string) $text, 0, 200 ) ) ), 0, 8 );
		if ( ! $words ) {
			return array();
		}
		// Only articles that contain at least one of the words are read (at most 200), never the whole table.
		// The words are letters and digits only (see words()), so they are safe in one REGEXP alternation.
		$re   = implode( '|', $words );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, slug, body, category_id FROM %i WHERE status = 'published' AND (%d = 0 OR visibility = 'public') AND (title REGEXP %s OR body REGEXP %s) ORDER BY views DESC, id DESC LIMIT 200", Db::t( 'kb_articles' ), $public_only ? 1 : 0, $re, $re ) );
		$scored = array();
		foreach ( $rows as $a ) {
			$title = self::words( $a->title );
			$body  = array_count_values( self::words( $a->body ) );
			$score = 0;
			foreach ( $words as $w ) {
				$score += in_array( $w, $title, true ) ? 3 : 0;
				$score += min( 3, $body[ $w ] ?? 0 );
			}
			if ( $score >= 3 ) {
				$a->score = $score;
				$scored[] = $a;
			}
		}
		usort( $scored, function ( $x, $y ) {
			return $y->score <=> $x->score;
		} );
		return array_slice( $scored, 0, $limit );
	}

	public static function words( $text ) {
		preg_match_all( '/[\p{L}\p{N}]{3,}/u', mb_strtolower( (string) $text ), $m );
		return array_values( array_filter( $m[0], function ( $w ) {
			return ! in_array( $w, self::STOP, true );
		} ) );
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
