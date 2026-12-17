<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/** Small helpers around $wpdb. All dates are stored in UTC (like WordPress' *_gmt columns). */
class Db {

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'mellodesk_' . $name;
	}

	public static function now( $offset_seconds = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset_seconds );
	}

	public static function ago( $seconds ) {
		return gmdate( 'Y-m-d H:i:s', time() - (int) $seconds );
	}

	public static function row( $table, $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t( $table ), $id ) );
	}

	public static function insert( $table, array $data ) {
		global $wpdb;
		$wpdb->insert( self::t( $table ), $data );
		return (int) $wpdb->insert_id;
	}

	public static function update( $table, $id, array $data ) {
		global $wpdb;
		return $wpdb->update( self::t( $table ), $data, array( 'id' => (int) $id ) );
	}

	public static function increment( $table, $id, $column, $by = 1 ) {
		global $wpdb;
		$column = preg_replace( '/[^a-z_]/', '', $column );
		return $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %i + %f WHERE id = %d', self::t( $table ), $column, $column, $by, $id ) );
	}

	/** "IN (%d,%d,...)" with values. */
	/**
	 * Placeholders for an IN (...) list, e.g. ph( array( 3, 5 ) ) => "%d,%d". Pass the same values to
	 * $wpdb->prepare(). An empty list gives "NULL" (matches nothing) and needs no values.
	 */
	public static function ph( array $values, $type = '%d' ) {
		return $values ? implode( ',', array_fill( 0, count( $values ), $type === '%s' ? '%s' : '%d' ) ) : 'NULL';
	}

	/** Clean integer ids for ph() / prepare(). */
	public static function ids( array $ids ) {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}


	public static function json( $value ) {
		return wp_json_encode( $value );
	}

	public static function unjson( $value, $default = array() ) {
		if ( $value === null || $value === '' ) {
			return $default;
		}
		$v = json_decode( (string) $value, true );
		return is_array( $v ) ? $v : $default;
	}

	/** Human time in the site's time zone. */
	public static function local( $utc, $format = null ) {
		if ( ! $utc ) {
			return '—';
		}
		$format = $format ?: get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		return wp_date( $format, strtotime( $utc . ' UTC' ) );
	}

	public static function since( $utc ) {
		if ( ! $utc ) {
			return '—';
		}
		return sprintf( '%s ago', human_time_diff( strtotime( $utc . ' UTC' ), time() ) );
	}

	/** Signs links (unsubscribe, tracking, survey) so nobody can forge them. */
	public static function sign( $data, $len = 20 ) {
		$key = (string) get_option( 'mellodesk_secret' ) ?: wp_salt( 'auth' ); // the secret is made on activation; wp_salt() also works when wp-config.php lacks AUTH_KEY
		return substr( hash_hmac( 'sha256', (string) $data, $key ), 0, $len );
	}

	/** True when $sig is the signature sign() gives for $data (constant-time compare). */
	public static function verify( $data, $sig, $len = 20 ) {
		return is_string( $sig ) && hash_equals( self::sign( $data, $len ), $sig );
	}
}
