<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

class Plugin {

	public static function boot() {
		Install::maybe_upgrade();
		Queue::hooks();
		Publicly::hooks();
		Rest::hooks();
		Crm\Woo::hooks();
		Support\Portal::hooks();
		Support\Docs::hooks();
		Knowledge\Index::hooks();
		Log::hooks();
		SiteHealth::hooks();
		Support\Form::hooks();
		Support\Widget::hooks();
		Support\Notify::hooks();
		Mail\OAuth::hooks();
		add_action( 'mellodesk_mailbox_fetch', function () {
			try {
				Mail\Mailbox::fetch();
			} catch ( \Throwable $e ) { // fetch() recorded it for the health check and the diagnostic log
			}
		} );
		Store\SelfService::hooks();
		Privacy::hooks();
		if ( is_admin() ) {
			Admin\Menu::hooks();
		}
		add_action( 'user_register', array( 'MelloDesk\\Crm\\Contacts', 'from_wp_user' ) );
	}

	/** May the current person use this part of the plugin? 'manage' = settings, 'support' = inbox & customers. */
	public static function can( $area = 'manage' ) {
		if ( current_user_can( 'mellodesk_manage' ) || current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( $area === 'any' ) {
			$area = 'support';
		}
		return current_user_can( 'mellodesk_' . $area );
	}
}
