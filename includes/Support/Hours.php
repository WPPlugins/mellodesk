<?php
namespace MelloDesk\Support;

use MelloDesk\Settings;

defined( 'ABSPATH' ) || exit;

/** Office hours, in the site's time zone. */
class Hours {

	const DAYS = array( 'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday' );

	public static function enabled() {
		return (bool) Settings::get( 'hours_enabled', 0 );
	}

	/** Open right now? Always true when office hours are off. */
	public static function open_now( $ts = null ) {
		if ( ! self::enabled() ) {
			return true;
		}
		$d    = new \DateTime( '@' . ( $ts ?: time() ) );
		$d->setTimezone( wp_timezone() );
		$day  = strtolower( $d->format( 'D' ) );
		if ( self::is_holiday( $d->format( 'Y-m-d' ) ) ) {
			return false;
		}
		$span = ( (array) Settings::get( 'hours', array() ) )[ $day ] ?? null;
		if ( ! is_array( $span ) || count( $span ) < 2 ) {
			return false;
		}
		$now = $d->format( 'H:i' );
		return $now >= $span[0] && $now < $span[1];
	}

	/** Days off (Eid, national holidays…): one per line, "2026-12-16" or "2026-12-16 Victory Day", or a range "2027-03-19 to 2027-03-23". */
	public static function holidays() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		$cache = array();
		foreach ( preg_split( '/\r?\n/', (string) Settings::get( 'holidays', '' ) ) as $line ) {
			if ( preg_match( '/^\s*(\d{4}-\d{2}-\d{2})(?:\s*(?:to|-|–)\s*(\d{4}-\d{2}-\d{2}))?/', $line, $m ) ) {
				$from = strtotime( $m[1] . ' 00:00:00 UTC' );
				$to   = ! empty( $m[2] ) ? strtotime( $m[2] . ' 00:00:00 UTC' ) : $from;
				for ( $x = $from, $k = 0; $x && $x <= $to && $k < 60; $x += DAY_IN_SECONDS, $k++ ) {
					$cache[ gmdate( 'Y-m-d', $x ) ] = true;
				}
			}
		}
		return $cache;
	}

	public static function is_holiday( $ymd ) {
		return isset( self::holidays()[ $ymd ] );
	}

	/** Timestamp when we open next (now if open). */
	public static function next_open( $ts = null ) {
		$ts = $ts ?: time();
		if ( self::open_now( $ts ) ) {
			return $ts;
		}
		$hours = (array) Settings::get( 'hours', array() );
		$d     = new \DateTime( '@' . $ts );
		$d->setTimezone( wp_timezone() );
		for ( $i = 0; $i < 40; $i++ ) {
			$day  = strtolower( $d->format( 'D' ) );
			$span = self::is_holiday( $d->format( 'Y-m-d' ) ) ? null : ( $hours[ $day ] ?? null );
			if ( is_array( $span ) && count( $span ) >= 2 ) {
				list( $h, $m ) = array_map( 'intval', explode( ':', $span[0] ) );
				$open          = ( clone $d )->setTime( $h, $m );
				if ( $open->getTimestamp() > $ts ) {
					return $open->getTimestamp();
				}
			}
			$d->modify( '+1 day' )->setTime( 0, 0 );
		}
		return $ts;
	}

	public static function next_open_text() {
		if ( ! self::enabled() || self::open_now() ) {
			return 'soon';
		}
		$next = self::next_open();
		return wp_date( ( $next - time() > 6 * DAY_IN_SECONDS ? 'l j F ' : 'l ' ) . get_option( 'time_format' ), $next );
	}

	/** Seconds of open time between two timestamps (for SLA in business hours). Hour steps are precise enough. */
	public static function business_seconds( $from, $to ) {
		if ( ! self::enabled() ) {
			return max( 0, $to - $from );
		}
		$s = 0;
		for ( $t = $from; $t < $to; $t += 900 ) {
			if ( self::open_now( $t ) ) {
				$s += min( 900, $to - $t );
			}
		}
		return $s;
	}

	/** Add N open hours to a timestamp. */
	public static function add_business_hours( $from, $hours ) {
		if ( ! self::enabled() ) {
			return $from + $hours * HOUR_IN_SECONDS;
		}
		$left = $hours * HOUR_IN_SECONDS;
		$t    = $from;
		for ( $i = 0; $i < 4000 && $left > 0; $i++ ) {
			if ( self::open_now( $t ) ) {
				$left -= 900;
			}
			$t += 900;
		}
		return $t;
	}
}
