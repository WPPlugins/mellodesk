<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/**
 * Diagnostic log: the last problems MelloDesk hit in the background (a mailbox that could not be
 * checked, a reply that could not be sent, an AI request that failed), so "a ticket didn't arrive"
 * can be traced without server access. Shown in Settings → Tools and in "Copy system info".
 *
 * Kept in one option that is not autoloaded, newest first, at most MAX entries. The same problem
 * happening again (a mailbox that fails every minute) bumps the newest entry's count instead of
 * filling the log. Entries never hold passwords, tokens or message bodies: callers pass only an
 * error message and ids, and everything is redacted and clipped again here.
 */
class Log {

	const OPTION = 'mellodesk_log';
	const MAX    = 200;
	const AREAS  = array( 'mailbox', 'send', 'form', 'chat', 'setup', 'rest', 'queue', 'ai' );

	public static function hooks() {
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'job_failed' ), 10, 2 );
		add_action( 'action_scheduler_failed_action', array( __CLASS__, 'job_timed_out' ), 10, 2 );
	}

	/** Something failed and needs attention (a reply was not sent, the mailbox could not be read). */
	public static function error( $area, $message, array $context = array() ) {
		self::add( 'error', $area, $message, $context );
	}

	/** Something odd that MelloDesk worked around (one email skipped, a team notice not sent). */
	public static function warning( $area, $message, array $context = array() ) {
		self::add( 'warning', $area, $message, $context );
	}

	/** @return array<int, array{at:int, level:string, area:string, message:string, context:array, count:int}> Newest first. */
	public static function entries() {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	public static function clear() {
		delete_option( self::OPTION );
	}

	/** Plain-text lines for "Copy system info", newest first. */
	public static function text( $limit = 50 ) {
		$out = array();
		foreach ( array_slice( self::entries(), 0, $limit ) as $e ) {
			$ctx = array();
			foreach ( $e['context'] as $k => $v ) {
				$ctx[] = $k . '=' . $v;
			}
			$out[] = gmdate( 'Y-m-d H:i', $e['at'] ) . ' UTC ' . $e['level'] . ' [' . $e['area'] . '] ' . $e['message']
				. ( $ctx ? ' (' . implode( ', ', $ctx ) . ')' : '' )
				. ( $e['count'] > 1 ? ' ×' . $e['count'] : '' );
		}
		return implode( "\n", $out );
	}

	/** One of our background jobs threw (Action Scheduler marks it failed). */
	public static function job_failed( $action_id, $e ) {
		$hook = self::job_hook( $action_id );
		if ( $hook !== '' ) {
			self::error( 'queue', 'Background job ' . $hook . ' failed: ' . ( $e instanceof \Throwable ? $e->getMessage() : '' ) );
		}
	}

	/** One of our background jobs ran out of time. */
	public static function job_timed_out( $action_id, $timeout ) {
		$hook = self::job_hook( $action_id );
		if ( $hook !== '' ) {
			self::error( 'queue', 'Background job ' . $hook . ' stopped after ' . (int) $timeout . ' seconds.' );
		}
	}

	/** Our job's hook name, or '' for other plugins' jobs. */
	private static function job_hook( $action_id ) {
		if ( ! class_exists( '\ActionScheduler' ) ) {
			return '';
		}
		try {
			$hook = (string) \ActionScheduler::store()->fetch_action( (int) $action_id )->get_hook();
		} catch ( \Throwable $e ) {
			return ''; // the job row is gone: nothing to name
		}
		return strpos( $hook, 'mellodesk_' ) === 0 ? $hook : '';
	}

	private static function add( $level, $area, $message, array $context ) {
		$entry = array(
			'at'      => time(),
			'level'   => $level,
			'area'    => in_array( $area, self::AREAS, true ) ? $area : 'setup',
			'message' => self::clip( self::redact( (string) $message ), 300 ),
			'context' => self::context( $context ),
			'count'   => 1,
		);
		$list  = self::entries();
		$first = $list[0] ?? null;
		if ( $first && $first['level'] === $entry['level'] && $first['area'] === $entry['area'] && $first['message'] === $entry['message'] && $first['context'] === $entry['context'] ) {
			$entry['count'] = (int) $first['count'] + 1;
			array_shift( $list );
		}
		array_unshift( $list, $entry );
		update_option( self::OPTION, array_slice( $list, 0, self::MAX ), false );
	}

	/** At most 6 short scalar values, e.g. ticket and message ids. */
	private static function context( array $context ) {
		$out = array();
		foreach ( array_slice( $context, 0, 6, true ) as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$out[ sanitize_key( (string) $k ) ] = self::clip( self::redact( (string) $v ), 100 );
			}
		}
		return $out;
	}

	/**
	 * Hide secrets and personal data that error messages sometimes carry: "password=…", "Bearer …",
	 * long key-like strings, and email addresses (kept as j…@example.com so the domain still helps).
	 */
	public static function redact( $text ) {
		$text = preg_replace( '/\bBearer\s+\S+/i', 'Bearer [hidden]', $text );
		$text = preg_replace( '/\b(pass(?:word)?|pwd|secret|token|api[_-]?key|key|auth(?:orization)?)(\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|\S+)/i', '$1$2[hidden]', $text );
		$text = preg_replace( '/\b(sk|pk|rk|xox[a-z]?|ya29|SG|key)[-_.][A-Za-z0-9_\-.]{12,}/', '[hidden]', $text );
		$text = preg_replace( '/\b[A-Za-z0-9+\/_\-]{32,}={0,2}/', '[hidden]', $text );
		return preg_replace_callback( '/\b([A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})\b/', function ( $m ) {
			return $m[1] . '…@' . $m[2];
		}, $text );
	}

	private static function clip( $text, $max ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}
}
