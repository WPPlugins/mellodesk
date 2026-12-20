<?php
namespace MelloDesk\Api;

use MelloDesk\Log;
use MelloDesk\Db;
use MelloDesk\Plugin;

defined( 'ABSPATH' ) || exit;

/** Shared helpers for the admin REST API that powers the React app. */
abstract class Base {

	const NS = 'mellodesk/v1';

	/** Register one route: [method, path, callback, area]. */
	protected static function route( $method, $path, $cb, $area ) {
		register_rest_route( self::NS, '/admin' . $path, array(
			'methods'             => $method,
			'callback'            => function ( \WP_REST_Request $r ) use ( $cb ) {
				try {
					$out = call_user_func( $cb, $r );
					return $out instanceof \WP_REST_Response || $out instanceof \WP_Error ? $out : rest_ensure_response( $out );
				} catch ( \Throwable $e ) {
					if ( $e instanceof \Error ) { // a PHP error is a bug, not a message for the person: keep where it happened
						Log::error( 'rest', get_class( $e ) . ': ' . $e->getMessage() . ' in ' . basename( $e->getFile() ) . ':' . $e->getLine(), array( 'route' => $r->get_route() ) );
					}
					return new \WP_Error( 'mellodesk_error', $e->getMessage(), array( 'status' => 404 === $e->getCode() ? 404 : 400 ) ); // throw with code 404 for "not found"
				}
			},
			'permission_callback' => function () use ( $area ) {
				if ( $area === 'any' ) {
					return Plugin::can( 'support' );
				}
				return Plugin::can( $area );
			},
		) );
	}

	protected static function fail( $msg, $status = 400 ) {
		return new \WP_Error( 'mellodesk_error', $msg, array( 'status' => $status ) );
	}

	/** UTC MySQL datetime → ISO 8601 (or null). The browser formats it. */
	public static function iso( $utc ) {
		if ( ! $utc || $utc === '0000-00-00 00:00:00' ) {
			return null;
		}
		return str_replace( ' ', 'T', $utc ) . 'Z';
	}

	protected static function str( \WP_REST_Request $r, $key, $default = '' ) {
		$v = $r->get_param( $key );
		return $v === null ? $default : sanitize_text_field( wp_unslash( (string) $v ) );
	}

	protected static function text( \WP_REST_Request $r, $key, $default = '' ) {
		$v = $r->get_param( $key );
		return $v === null ? $default : sanitize_textarea_field( (string) $v );
	}

	protected static function int( \WP_REST_Request $r, $key, $default = 0 ) {
		$v = $r->get_param( $key );
		return $v === null || $v === '' ? $default : (int) $v;
	}

	protected static function ints( \WP_REST_Request $r, $key ) {
		return array_values( array_filter( array_map( 'intval', (array) $r->get_param( $key ) ) ) );
	}

	protected static function bool( \WP_REST_Request $r, $key ) {
		$v = $r->get_param( $key );
		return ! empty( $v ) && $v !== 'false';
	}

	/** Turn an assoc array into [{value,label}] for selects. */
	public static function opts( array $a ) {
		$out = array();
		foreach ( $a as $k => $v ) {
			$out[] = array( 'value' => (string) $k, 'label' => $v );
		}
		return $out;
	}

	protected static function user_name( $id ) {
		$u = $id ? get_userdata( (int) $id ) : null;
		return $u ? $u->display_name : null;
	}

	protected static function page_args( \WP_REST_Request $r, $per_default = 25 ) {
		$per  = min( 200, max( 5, self::int( $r, 'per_page', $per_default ) ) );
		$page = max( 1, self::int( $r, 'page', 1 ) );
		return array( $per, $page, ( $page - 1 ) * $per );
	}

	/** Rows in one of Mello's tables. */
	protected static function count( $table ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( $table ) ) );
	}
}
