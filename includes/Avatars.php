<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/**
 * Profile pictures. Gravatar (gravatar.com) is only asked when the site owner turns on
 * "Show Gravatar photos" in Settings. Otherwise no address is sent anywhere and the screens show initials.
 */
class Avatars {

	public static function on() {
		return (bool) Settings::get( 'gravatar', 0 ) && get_option( 'show_avatars', 1 );
	}

	/** $who: a user ID or an email address. '' when photos are off. */
	public static function url( $who, $size = 64, $customer = false ) {
		if ( ! self::on() || ! $who ) {
			return '';
		}
		$args = array( 'size' => (int) $size );
		if ( $customer ) {
			$args['default'] = '404';
		}
		return (string) get_avatar_url( $who, $args );
	}
}
