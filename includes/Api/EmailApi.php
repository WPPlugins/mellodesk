<?php
namespace MelloDesk\Api;

use MelloDesk\Settings;
use MelloDesk\Mail\Layout;
use MelloDesk\Mail\Mailer;
use MelloDesk\Support\Rich;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/** Settings → Email design (the look of every email) and the saved-reply preview. */
class EmailApi extends Base {

	public static function routes() {
		self::route( 'GET', '/email-design', array( __CLASS__, 'show' ), 'manage' );
		self::route( 'POST', '/email-design/test', array( __CLASS__, 'test' ), 'manage' );
		self::route( 'POST', '/email-design/logo', array( __CLASS__, 'logo' ), 'manage' );
		self::route( 'POST', '/email-design/preview', array( __CLASS__, 'preview' ), 'support' );
		self::route( 'GET', '/saved-replies/variables', array( __CLASS__, 'variables' ), 'support' );
		self::route( 'POST', '/saved-replies/image', array( __CLASS__, 'image' ), 'support' );
	}

	public static function show() {
		$saved = Settings::get( 'email_design', array() );
		return array(
			'design'  => Layout::design(),
			'auto'    => Layout::auto(),
			'changed' => is_array( $saved ) && $saved ? array_keys( Layout::clean( $saved ) ) : array(),
			'social'  => Layout::SOCIAL,
			'woo'     => \MelloDesk\Crm\Woo::active(),
			'woo_url' => admin_url( 'admin.php?page=wc-settings&tab=email' ),
		);
	}

	/**
	 * The email as a customer would get it. body = editor HTML (a saved reply) filled with sample values;
	 * without body, a sample support reply. design = unsaved changes from the Email design tab.
	 */
	public static function preview( \WP_REST_Request $r ) {
		$design   = (array) ( $r->get_param( 'design' ) ?: array() );
		$audience = $r->get_param( 'audience' ) === 'team' ? 'team' : 'customer';
		$body     = $r->get_param( 'body' );
		$color    = array_merge( Layout::design(), Layout::clean( $design ) )['color'];
		if ( $body !== null ) {
			$html  = Rich::clean( (string) $body );
			$html  = Tickets::fill( $html, null, null, array(), true );
			$inner = '<div>' . Rich::email( $html, $color ) . '</div>';
			$text  = Rich::to_text( $html );
		} else {
			list( $inner, $text ) = $audience === 'team' ? Layout::team_sample( $color ) : Layout::sample( null, $color );
		}
		list( $html, $text ) = Layout::wrap( $inner, $text, $audience, array( 'design' => $design, 'subject' => $audience === 'team' ? 'You were assigned #1042' : 'Re: Where is my order? [Ticket #1042]' ) );
		return array( 'html' => $html, 'text' => $text );
	}

	/** Send the sample reply in the current (or unsaved) design. */
	public static function test( \WP_REST_Request $r ) {
		$to = sanitize_email( self::str( $r, 'to' ) ) ?: wp_get_current_user()->user_email;
		if ( ! is_email( $to ) ) {
			return self::fail( 'Type an email address to send the test to.' );
		}
		$p = self::preview( $r );
		Mailer::send( array(
			'to'        => $to,
			'from'      => Settings::get( 'support_from_email' ),
			'from_name' => Settings::get( 'support_from_name' ),
			'subject'   => 'Re: Where is my order? [Test from Mello]',
			'html'      => $p['html'],
			'text'      => $p['text'],
		), 'support' );
		return array( 'ok' => true, 'message' => 'Test email sent to ' . $to . '. Check the inbox (and the spam folder).' );
	}

	/** Upload a logo to the media library. */
	public static function logo( \WP_REST_Request $r ) {
		return self::upload( $r, 2, 'Email logo' );
	}

	/** A picture inside a saved reply. */
	public static function image( \WP_REST_Request $r ) {
		return self::upload( $r, 5, 'Image in a saved reply' );
	}

	private static function upload( \WP_REST_Request $r, $max_mb, $title ) {
		$f = $r->get_file_params()['file'] ?? null;
		if ( ! $f || ! empty( $f['error'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return self::fail( 'The picture did not arrive. Try again.' );
		}
		if ( $f['size'] > $max_mb * MB_IN_BYTES ) {
			return self::fail( 'Pictures can be up to ' . $max_mb . ' MB here.' );
		}
		$type = wp_check_filetype_and_ext( $f['tmp_name'], $f['name'] );
		if ( ! in_array( $type['type'], array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			return self::fail( 'Use a PNG or JPG picture. (Many mail apps do not show SVG.)' );
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return self::fail( 'You need permission to upload files to the Media Library.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$id = media_handle_sideload( array( 'name' => sanitize_file_name( $f['name'] ?: 'image.' . $type['ext'] ), 'tmp_name' => $f['tmp_name'], 'type' => $type['type'], 'size' => $f['size'] ), 0, $title );
		if ( is_wp_error( $id ) ) {
			return self::fail( $id->get_error_message() );
		}
		return array( 'ok' => true, 'url' => wp_get_attachment_url( $id ) );
	}

	public static function variables() {
		$out = array();
		foreach ( Tickets::variables() as $k => $v ) {
			$out[] = array( 'key' => $k, 'label' => $v[0], 'group' => $v[1], 'sample' => $v[2], 'empty' => $v[3] );
		}
		return $out;
	}
}
