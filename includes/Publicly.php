<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/** Public links inside emails: ?mellodesk=csat (one-click rating). Plain query args, signed with an HMAC. */
class Publicly {

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'route' ), 1 );
	}

	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification -- every link is signed with an HMAC instead.
		if ( empty( $_GET['mellodesk'] ) ) {
			return;
		}
		if ( sanitize_key( wp_unslash( $_GET['mellodesk'] ) ) === 'csat' ) {
			Support\Desk::csat_page( absint( wp_unslash( $_GET['t'] ?? 0 ) ), sanitize_text_field( wp_unslash( $_GET['k'] ?? '' ) ), sanitize_key( wp_unslash( $_GET['r'] ?? '' ) ) );
		}
		// phpcs:enable
	}

	public static function page( $title, $body ) {
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title></head>'
			. '<body style="margin:0;background:#f4f2ef;font:16px/1.6 -apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1f2937"><div style="max-width:480px;margin:10vh auto;background:#fff;padding:32px;border-radius:10px">'
			. '<h1 style="margin-top:0;font-size:22px">' . esc_html( $title ) . '</h1>' . wp_kses( $body, Support\Portal::allowed_html() )
			. '<p style="margin-top:24px"><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( get_bloginfo( 'name' ) ) . '</a></p></div></body></html>';
		exit;
	}
}
