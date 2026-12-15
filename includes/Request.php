<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/** Values read from the request's server data, always unslashed and sanitized. */
class Request {

	/** A plain-text server value, e.g. HTTP_USER_AGENT. */
	public static function server( $key ) {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/** The visitor's IP address, or '' when it is not a valid address. */
	public static function ip() {
		$ip = self::server( 'REMOTE_ADDR' );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** The path and query of this request, e.g. /my-account/support/?x=1. */
	public static function uri() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return ( $uri !== '' && $uri[0] === '/' ) ? $uri : '/';
	}

	/** The full address of this page, built on the site's own host (never the Host header). */
	public static function current_url() {
		$home = wp_parse_url( home_url() );
		$base = ( is_ssl() ? 'https' : ( $home['scheme'] ?? 'http' ) ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
		return esc_url_raw( $base . self::uri() );
	}
}
