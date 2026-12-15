<?php
namespace MelloDesk\Store\Adapters;

use MelloDesk\Db;

defined( 'ABSPATH' ) || exit;

/** Digital goods: what the customer can download, how many times, and until when. */
class Downloads {

	public static function for_order( \WC_Order $o ) {
		global $wpdb;
		$out = array();
		if ( ! $o->has_downloadable_item() ) {
			return $out;
		}
		$perms = $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, download_id, downloads_remaining, access_expires, download_count FROM %i WHERE order_id = %d', $wpdb->prefix . 'woocommerce_downloadable_product_permissions', $o->get_id() ) );
		$names = array();
		foreach ( $o->get_downloadable_items() as $d ) {
			$names[ $d['download_id'] ] = array( 'product' => $d['product_name'], 'file' => $d['download_name'], 'url' => $d['download_url'] );
		}
		foreach ( $perms as $p ) {
			$n       = $names[ $p->download_id ] ?? array( 'product' => get_the_title( $p->product_id ), 'file' => '', 'url' => '' );
			$expired = $p->access_expires && strtotime( $p->access_expires ) < time();
			$out[]   = array(
				'product'   => $n['product'],
				'file'      => $n['file'],
				'url'       => $n['url'],
				'used'      => (int) $p->download_count,
				'remaining' => $p->downloads_remaining === '' ? 'unlimited' : (string) $p->downloads_remaining,
				'expires'   => $p->access_expires ? substr( $p->access_expires, 0, 10 ) : 'never',
				'expired'   => (bool) $expired,
				'paid'      => $o->is_download_permitted(),
			);
		}
		if ( ! $perms && ! $o->is_download_permitted() ) {
			$out[] = array( 'product' => '', 'file' => '', 'url' => '', 'used' => 0, 'remaining' => '0', 'expires' => '', 'expired' => false, 'paid' => false, 'note' => 'Downloads unlock when the order is paid (status Processing or Completed).' );
		}
		return $out;
	}


}
