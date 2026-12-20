<?php
namespace MelloDesk\Knowledge;

use MelloDesk\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Keyword search over the knowledge index (MEL-22). Free has no embeddings: matching is by words.
 *
 *  1. The question becomes weighted terms: its own words (lightly stemmed, so "refunds" meets
 *     "refund") plus a small synonym list ("money back" also looks for "refund"), English and Bangla.
 *  2. SQL picks candidate chunks with LIKE and orders them by a rough count of hits, so only the
 *     best CANDIDATES rows are read into PHP, never the whole table.
 *  3. PHP scores each candidate (title/heading hits count most, then body hits, how many of the
 *     question's words it covers, the exact phrase) and keeps at most two chunks per document and no
 *     near-duplicate text, so one long article cannot crowd out the rest.
 */
class Search {

	const CANDIDATES = 150;
	/** Weaker than this is noise. */
	const MIN_SCORE = 1.2;
	/** A hit scoring less than this share of the best hit is dropped. */
	const MIN_SHARE = 0.2;

	/** Small cross-language synonym map so "money back" finds "refund" without any AI call. */
	const SYNONYMS = array(
		'refund'       => array( 'money back', 'return', 'reimburse', 'chargeback', 'টাকা ফেরত', 'রিফান্ড', 'ফেরত' ),
		'shipping'     => array( 'delivery', 'ship', 'courier', 'deliver', 'ডেলিভারি', 'শিপিং', 'পাঠাবেন' ),
		'track'        => array( 'tracking', 'where is my order', 'where is', 'status', 'ট্র্যাক', 'কোথায়' ),
		'cancel'       => array( 'cancellation', 'stop', 'ক্যান্সেল', 'বাতিল' ),
		'license'      => array( 'licence', 'activation', 'activate', 'key', 'serial', 'লাইসেন্স' ),
		'download'     => array( 'file', 'zip', 'link', 'ডাউনলোড' ),
		'payment'      => array( 'pay', 'card', 'charged', 'invoice', 'bkash', 'পেমেন্ট', 'বিকাশ' ),
		'size'         => array( 'fit', 'measurement', 'chart', 'সাইজ', 'মাপ' ),
		'exchange'     => array( 'swap', 'replace', 'replacement', 'বদল', 'এক্সচেঞ্জ' ),
		'discount'     => array( 'coupon', 'promo', 'code', 'offer', 'ছাড়', 'কুপন' ),
		'warranty'     => array( 'guarantee', 'broken', 'damaged', 'defect', 'ওয়ারেন্টি', 'নষ্ট' ),
		'subscription' => array( 'renewal', 'renew', 'recurring', 'plan', 'সাবস্ক্রিপশন' ),
		'account'      => array( 'login', 'password', 'sign in', 'অ্যাকাউন্ট' ),
		'cost'         => array( 'price', 'charge', 'fee', 'fees', 'চার্জ', 'দাম', 'খরচ' ),
		'time'         => array( 'days', 'business days', 'দিন', 'সময়' ),
	);

	/** Question phrases whose words mean nothing on their own ("how LONG", "how MUCH"). */
	const PHRASES = array(
		'/\bhow\s+long\b/u'               => ' time ',
		'/\bhow\s+(much|many)\b/u'        => ' cost ',
		'/\bhow\s+soon\b/u'               => ' time ',
		'/\b(take|takes|taking|took)\b/u' => ' ',
	);

	const STOP = array( 'the', 'and', 'for', 'you', 'your', 'with', 'this', 'that', 'have', 'from', 'but', 'not', 'are', 'was', 'can', 'how', 'what', 'when', 'why', 'does', 'did', 'will', 'there', 'they', 'them', 'our', 'any', 'all', 'please', 'thanks', 'thank', 'hello', 'dear', 'get', 'got', 'its', 'just', 'would', 'could', 'should', 'into', 'about', 'some', 'also', 'still', 'need', 'want', 'like', 'hi', 'is', 'it', 'my', 'me', 'to', 'of', 'in', 'on', 'an', 'or', 'do', 'be', 'if', 'so', 'am', 'we', 'us', 'has', 'had', 'been', 'were', 'here', 'hey', 'okay', 'yes', 'write', 'sent', 'আমি', 'আমার', 'কি', 'কী', 'এই', 'যে', 'না', 'হবে', 'করে', 'আছে', 'এবং', 'জন্য', 'থেকে', 'কত', 'কেমন', 'কবে' );

	/**
	 * Find the chunks that best answer a question, best first.
	 *
	 * @param string $query Question or conversation text. Only the first 400 characters are used.
	 * @param array  $o     limit (6), public_only (false), sources (null = all, or e.g. array( 'article' )).
	 * @return object[] Chunk rows with a `score`.
	 */
	public static function run( $query, array $o = array() ) {
		global $wpdb;
		$o     = array_merge( array( 'limit' => 6, 'public_only' => false, 'sources' => null ), $o );
		// Addresses and links are not questions: "nadia@example.com" must not search for "example".
		$query = mb_substr( (string) preg_replace( '~\S+@\S+|https?://\S+~', ' ', (string) $query ), 0, 400 );
		$terms = self::terms( $query );
		if ( ! $terms ) {
			return array();
		}
		Index::sync(); // two small queries when nothing changed; catches rows written outside the app

		// Rough SQL order: each strong word found in the title or heading counts 3, in the body 1.
		$score = array();
		$args  = array();
		$where = array();
		foreach ( array_slice( array_keys( array_filter( $terms, function ( $w ) {
			return $w >= 1;
		} ) ), 0, 8 ) as $w ) {
			$like    = '%' . $wpdb->esc_like( $w ) . '%';
			$score[] = '(title LIKE %s OR heading LIKE %s) * 3 + (body LIKE %s)';
			$where[] = '(title LIKE %s OR heading LIKE %s OR body LIKE %s)';
			array_push( $args, $like, $like, $like );
		}
		if ( ! $score ) {
			return array();
		}
		$sources = $o['sources'] ? array_values( array_intersect( (array) $o['sources'], array_keys( Index::SOURCES ) ) ) : array_keys( Index::SOURCES );
		if ( ! $sources ) {
			return array();
		}
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built only from fixed strings and placeholders (Db::ph); every value goes through prepare().
		$sql  = 'SELECT id, source, source_id, part, title, heading, body, is_public, updated_at, (' . implode( ' + ', $score ) . ') rough FROM %i'
			. ' WHERE source IN (' . Db::ph( $sources, '%s' ) . ') AND (%d = 0 OR is_public = 1) AND (' . implode( ' OR ', $where ) . ')'
			. ' ORDER BY rough DESC, id DESC LIMIT %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( Db::t( 'kb_chunks' ) ), $sources, array( $o['public_only'] ? 1 : 0 ), $args, array( self::CANDIDATES ) ) ) );
		// phpcs:enable

		$phrase = mb_strtolower( trim( $query ) );
		$strong = count( array_filter( $terms, function ( $w ) {
			return $w >= 1;
		} ) );
		$scored = array();
		foreach ( (array) $rows as $r ) {
			$r->score = self::score( $r, $terms, $strong, $phrase );
			if ( $r->score >= self::MIN_SCORE ) {
				$scored[] = $r;
			}
		}
		usort( $scored, function ( $a, $b ) {
			return array( $b->score, (int) $b->id ) <=> array( $a->score, (int) $a->id );
		} );
		return self::pick( $scored, (int) $o['limit'] );
	}

	/** How well one chunk answers the question. */
	private static function score( $r, array $terms, $strong, $phrase ) {
		$title = array_map( array( __CLASS__, 'stem' ), self::words( $r->title . ' ' . $r->heading ) );
		$body  = array_count_values( array_map( array( __CLASS__, 'stem' ), self::words( $r->body ) ) );
		$text  = mb_strtolower( $r->title . ' ' . $r->body );
		$kw    = 0;
		$hits  = 0;
		foreach ( $terms as $w => $wt ) {
			$hit = false;
			if ( in_array( $w, $title, true ) ) {
				$kw += 3 * $wt;
				$hit = true;
			}
			if ( ! empty( $body[ $w ] ) ) {
				$kw += min( 3, 1 + log( $body[ $w ] ) ) * $wt;
				$hit = true;
			}
			if ( ! $hit && mb_strlen( $w ) >= 3 && mb_strpos( $text, $w ) !== false ) {
				$kw += 0.5 * $wt; // part of a longer word (Bangla suffixes, compounds)
				$hit = true;
			}
			$hits += $hit && $wt >= 1 ? 1 : 0;
		}
		if ( mb_strlen( $phrase ) > 8 && mb_strpos( mb_strtolower( $r->body ), $phrase ) !== false ) {
			$kw += 4;
		}
		$cover = $strong ? $hits / $strong : 0;
		return round( $kw * ( 0.5 + $cover ), 2 );
	}

	/** At most two chunks per document, no repeated text, nothing far weaker than the best. */
	private static function pick( array $scored, $limit ) {
		$per  = array();
		$seen = array();
		$out  = array();
		$top  = $scored ? $scored[0]->score : 0;
		foreach ( $scored as $r ) {
			if ( $r->score < $top * self::MIN_SHARE ) {
				break;
			}
			$fp = md5( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( mb_substr( (string) $r->body, 0, 400 ) ) ) );
			$k  = $r->source . ':' . $r->source_id;
			if ( isset( $seen[ $fp ] ) || ( $per[ $k ] ?? 0 ) >= 2 ) {
				continue;
			}
			$seen[ $fp ] = true;
			$per[ $k ]   = ( $per[ $k ] ?? 0 ) + 1;
			$out[]       = $r;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/** Lowercase words of two or more letters, stop words out. Keeps Bangla and other scripts whole (letters + marks). */
	public static function words( $text ) {
		preg_match_all( '/[\p{L}\p{M}\p{N}]{2,}/u', mb_strtolower( (string) $text ), $m );
		return array_values( array_filter( $m[0], function ( $w ) {
			return ! in_array( $w, self::STOP, true );
		} ) );
	}

	/** English-only light stemming so "refunds", "refunded" and "refunding" meet. */
	public static function stem( $w ) {
		if ( ! preg_match( '/^[a-z]+$/', $w ) || strlen( $w ) < 5 ) {
			return $w;
		}
		foreach ( array( 'ing', 'ed', 'es', 's' ) as $suf ) {
			if ( substr( $w, -strlen( $suf ) ) === $suf && strlen( $w ) - strlen( $suf ) >= 4 ) {
				return substr( $w, 0, -strlen( $suf ) );
			}
		}
		return $w;
	}

	/**
	 * The query words (weight 1) plus synonyms of any group the query touches (weight 0.6).
	 *
	 * @return array word => weight, at most 30.
	 */
	public static function terms( $query ) {
		$q     = self::rewrite( $query );
		$terms = array();
		foreach ( self::words( $q ) as $w ) {
			$terms[ self::stem( $w ) ] = 1.0;
		}
		foreach ( self::SYNONYMS as $key => $alts ) {
			$hit = isset( $terms[ self::stem( $key ) ] );
			foreach ( $alts as $a ) {
				$hit = $hit || self::has_phrase( $q, $a );
			}
			if ( ! $hit ) {
				continue;
			}
			foreach ( array_merge( array( $key ), $alts ) as $a ) {
				foreach ( self::words( $a ) as $w ) {
					$w = self::stem( $w );
					if ( ! isset( $terms[ $w ] ) ) {
						$terms[ $w ] = 0.6;
					}
				}
			}
		}
		return array_slice( $terms, 0, 30, true );
	}

	/** "how long" means time, "টাকা ফেরত" (money back) means refund: replace such phrases by their group word. */
	private static function rewrite( $query ) {
		$q = mb_strtolower( (string) $query );
		foreach ( self::PHRASES as $re => $to ) {
			$q = (string) preg_replace( $re, $to, $q );
		}
		foreach ( self::SYNONYMS as $key => $alts ) {
			foreach ( $alts as $a ) {
				if ( strpos( $a, ' ' ) !== false && mb_strpos( $q, $a ) !== false ) {
					$q = str_replace( $a, ' ' . $key . ' ', $q );
				}
			}
		}
		return $q;
	}

	/** Whole-word match, so "ship" does not fire inside "relationship". */
	private static function has_phrase( $q, $phrase ) {
		return (bool) preg_match( '/(?<![\p{L}\p{M}\p{N}])' . preg_quote( $phrase, '/' ) . '(?![\p{L}\p{M}\p{N}])/u', $q );
	}
}
