<?php
namespace MelloDesk\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Line icons for support topics and the support page. Drawn for Mello (24×24, 1.75 stroke), so they
 * look the same in every browser and theme — no emoji. The same list lives in
 * app-src/src/lib/topicIcons.js for the form builder; tests/php/test_form.php checks they match.
 */
class Icons {

	/** Topic icons customers see. Key => [label, SVG inner markup]. */
	const TOPIC = array(
		'box'      => array( 'Order', '<path d="M3.5 7.5 12 3l8.5 4.5v9L12 21l-8.5-4.5z"/><path d="M3.5 7.5 12 12l8.5-4.5M12 12v9"/>' ),
		'truck'    => array( 'Delivery', '<path d="M2.5 6h11v10h-11zM13.5 9.5h4l3 3.5V16h-7"/><circle cx="6.5" cy="17.5" r="1.75"/><circle cx="17" cy="17.5" r="1.75"/>' ),
		'return'   => array( 'Return', '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>' ),
		'alert'    => array( 'Problem', '<path d="M12 3.5 21.5 20h-19z"/><path d="M12 10v4.5M12 17.25v.01"/>' ),
		'card'     => array( 'Payment', '<rect x="2.5" y="5" width="19" height="14" rx="2"/><path d="M2.5 10h19M6.5 15h4"/>' ),
		'chat'     => array( 'Message', '<path d="M20.5 12a8.5 8.5 0 0 1-12.3 7.6L3.5 21l1.4-4.6A8.5 8.5 0 1 1 20.5 12z"/>' ),
		'help'     => array( 'Question', '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.6M12 17v.01"/>' ),
		'tool'     => array( 'Setup', '<path d="M15 3.5a5 5 0 0 0-4.6 6.9L3.8 17a1.9 1.9 0 0 0 2.7 2.7l6.6-6.6A5 5 0 0 0 20.5 9L17.5 10l-2-2 1-3z"/>' ),
		'user'     => array( 'Account', '<circle cx="12" cy="8" r="4"/><path d="M4 20.5a8 8 0 0 1 16 0"/>' ),
		'lock'     => array( 'Login', '<rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5v-3a4 4 0 0 1 8 0v3"/>' ),
		'tag'      => array( 'Price', '<path d="M3 12.6V4.5A1.5 1.5 0 0 1 4.5 3h8.1l8.4 8.4a1.5 1.5 0 0 1 0 2.1l-7.5 7.5a1.5 1.5 0 0 1-2.1 0z"/><circle cx="8" cy="8" r="1.5"/>' ),
		'gift'     => array( 'Gift', '<rect x="3.5" y="8" width="17" height="4" rx="1"/><path d="M5 12v8.5h14V12M12 8v12.5M12 8H8.5a2.25 2.25 0 1 1 0-4.5C11 3.5 12 8 12 8zm0 0h3.5a2.25 2.25 0 1 0 0-4.5C13 3.5 12 8 12 8z"/>' ),
		'calendar' => array( 'Booking', '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>' ),
		'file'     => array( 'Document', '<path d="M14 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M14 3v5h5M8.5 13h7M8.5 17h5"/>' ),
		'star'     => array( 'Feedback', '<path d="m12 3.5 2.6 5.3 5.9.9-4.25 4.1 1 5.85L12 16.9l-5.25 2.75 1-5.85L3.5 9.7l5.9-.9z"/>' ),
		'mail'     => array( 'Email', '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 6.5 8.5 6.5 8.5-6.5"/>' ),
		'shield'   => array( 'Warranty', '<path d="M12 3 4.5 6v5.5c0 4.5 3.2 8 7.5 9.5 4.3-1.5 7.5-5 7.5-9.5V6z"/><path d="m8.75 12 2.25 2.25 4.25-4.5"/>' ),
		'download' => array( 'Download', '<path d="M12 3.5v12M7 10.5l5 5 5-5M4 20.5h16"/>' ),
	);

	/** Icons the page itself uses. */
	const UI = array(
		'search' => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.4-4.4"/>',
		'check'  => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
		'clip'   => '<path d="m20 11.5-8.2 8.2a5 5 0 0 1-7-7l8.6-8.6a3.4 3.4 0 0 1 4.8 4.8l-8.6 8.6a1.7 1.7 0 0 1-2.4-2.4l7.9-7.9"/>',
		'upload' => '<path d="M12 15.5V4M7 8.5l5-5 5 5M4 15v4.5A1.5 1.5 0 0 0 5.5 21h13a1.5 1.5 0 0 0 1.5-1.5V15"/>',
		'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'arrow'  => '<path d="M5 12h14M13 6l6 6-6 6"/>',
		'back'   => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
		'x'      => '<path d="M6 6l12 12M18 6 6 18"/>',
		'book'   => '<path d="M4 4.5A1.5 1.5 0 0 1 5.5 3H19v15H5.5A1.5 1.5 0 0 0 4 19.5z"/><path d="M4 19.5A1.5 1.5 0 0 0 5.5 21H19v-3"/>',
		'inbox'  => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5.5 5h13L21 13v5.5a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 18.5V13z"/>',
		'mail'   => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 6.5 8.5 6.5 8.5-6.5"/>',
	);

	/** Emoji saved by 1.1.0 betas => icon. */
	const FROM_EMOJI = array(
		'📦' => 'box', '🚚' => 'truck', '↩️' => 'return', '↩' => 'return', '⚠️' => 'alert', '⚠' => 'alert', '💳' => 'card',
		'💬' => 'chat', '❓' => 'help', '🔧' => 'tool', '👤' => 'user', '🔒' => 'lock', '🏷️' => 'tag', '🎁' => 'gift',
		'📅' => 'calendar', '📄' => 'file', '⭐' => 'star', '✉️' => 'mail', '🛡️' => 'shield',
	);

	/** A topic icon key, or '' — old emoji are turned into their icon. */
	public static function key( $value ) {
		$value = trim( (string) $value );
		if ( isset( self::TOPIC[ $value ] ) ) {
			return $value;
		}
		return self::FROM_EMOJI[ $value ] ?? '';
	}

	/** The <svg> for a topic or page icon ('' when unknown). Markup is fixed here, never user input. */
	public static function svg( $key, $class = 'mellodesk-ic' ) {
		$inner = isset( self::TOPIC[ $key ] ) ? self::TOPIC[ $key ][1] : ( self::UI[ $key ] ?? '' );
		if ( $inner === '' ) {
			return '';
		}
		return '<svg class="' . esc_attr( $class ) . '" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $inner . '</svg>';
	}

	/** wp_kses rules for the markup svg() makes. */
	public static function kses() {
		$common = array( 'd' => true, 'cx' => true, 'cy' => true, 'r' => true, 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true );
		return array(
			'svg'    => array( 'class' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true ),
			'path'   => $common,
			'circle' => $common,
			'rect'   => $common,
		);
	}
}
