<?php
namespace MelloDesk\Api;

use MelloDesk\Setup;
use MelloDesk\Support\Form;

defined( 'ABSPATH' ) || exit;

/** Quick setup checklist and the support form builder. */
class SetupApi extends Base {

	public static function routes() {
		self::route( 'GET', '/setup', array( __CLASS__, 'show' ), 'manage' );
		self::route( 'POST', '/setup/test', array( __CLASS__, 'test' ), 'manage' );
		self::route( 'POST', '/setup/skip', array( __CLASS__, 'skip' ), 'manage' );
		self::route( 'GET', '/form', array( __CLASS__, 'form' ), 'manage' );
		self::route( 'PUT', '/form', array( __CLASS__, 'form_save' ), 'manage' );
		self::route( 'POST', '/form/reset', array( __CLASS__, 'form_reset' ), 'manage' );
		self::route( 'POST', '/form/page', array( __CLASS__, 'page' ), 'manage' );
	}

	public static function show() {
		Setup::flush();
		$items = Setup::items();
		update_user_meta( get_current_user_id(), 'mellodesk_setup_seen', time() );
		return array( 'items' => $items, 'summary' => Setup::summary( $items ) );
	}

	/** Address for test emails: the person running the test (never the support address itself). */
	private static function tester() {
		$to      = strtolower( wp_get_current_user()->user_email );
		$support = strtolower( (string) \MelloDesk\Settings::get( 'support_from_email' ) );
		if ( $to === $support && strpos( $to, '@' ) ) {
			[ $user, $domain ] = explode( '@', $to, 2 );
			$to                = $user . '+mellotest@' . $domain;
		}
		return $to;
	}

	public static function test( \WP_REST_Request $r ) {
		$id = self::str( $r, 'id' );
		if ( $id === 'send' ) {
			$res = Setup::send_test( self::tester() );
			$res['message'] = $res['ok'] ? 'Test email sent to ' . self::tester() . '. Check that inbox (and the spam folder).' : 'The test email failed: ' . $res['error'];
		} elseif ( $id === 'roundtrip' ) {
			Setup::roundtrip_start( self::tester() );
			$res = array( 'ok' => null, 'running' => true, 'to' => self::tester(), 'message' => 'The test is running in the background. It takes up to a minute.' );
		} else {
			return self::fail( 'Unknown test.' );
		}
		return $res + self::show();
	}

	public static function skip( \WP_REST_Request $r ) {
		Setup::skip( self::str( $r, 'key' ), ! $r->has_param( 'undo' ) || ! self::bool( $r, 'undo' ) );
		return self::show();
	}

	public static function form() {
		return array( 'form' => Form::get(), 'page' => Form::page_status(), 'types' => array_map( function ( $t ) {
			return $t[0];
		}, Form::TYPES ), 'single' => Form::SINGLE, 'locked' => Form::LOCKED, 'woo' => class_exists( 'WooCommerce' ) );
	}

	public static function form_save( \WP_REST_Request $r ) {
		$in = $r->get_param( 'form' );
		if ( ! is_array( $in ) ) {
			return self::fail( 'Nothing to save.' );
		}
		Form::save( $in );
		return self::form() + array( 'message' => 'Support form saved.' );
	}

	public static function form_reset() {
		delete_option( Form::OPTION );
		return self::form() + array( 'message' => 'The form is back to the starting version.' );
	}

	public static function page( \WP_REST_Request $r ) {
		$page = Form::setup_page( self::str( $r, 'mode' ), self::int( $r, 'page_id' ), self::str( $r, 'slug' ) );
		return self::form() + array( 'page' => $page, 'message' => 'The support page is ready: ' . $page['url'] );
	}
}
