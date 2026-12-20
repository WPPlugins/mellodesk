<?php
namespace MelloDesk;

use MelloDesk\Crm\Contacts;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress privacy tools (Tools → Export / Erase Personal Data) and the suggested privacy policy text.
 * Export: the customer profile, every conversation with its messages, and file names.
 * Erase: the customer profile, their conversations, messages and the files they sent.
 */
class Privacy {

	const PER_PAGE = 20;

	public static function hooks() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['mellodesk'] = array(
			'exporter_friendly_name' => 'Mello Desk',
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['mellodesk'] = array(
			'eraser_friendly_name' => 'Mello Desk',
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>When you contact us by email, through the contact form or the chat on this site, we keep your name, email address, your messages and any files you send, so our team can answer you and see earlier conversations. If you are logged in or have ordered from us, your orders are shown to our team next to your messages.</p>'
			. '<p>If you rate one of our replies, we keep the rating and your comment. The chat stores a small key in your browser (local storage) so the conversation continues when you move to another page.</p>'
			. '<p>Your messages are stored in this site\'s database and the files you send in this site\'s uploads folder. Emails we send you go through the email service this site uses. If this site shows Gravatar photos, a hash of your email address is sent to gravatar.com to load your picture. If our team uses AI to help write, summarize or translate replies, the text of your conversation, your name and your orders (without email addresses) are sent to the AI service we chose (Anthropic or OpenAI) only when a team member asks for it; a person on our team always reads the reply before it is sent. You can ask us for a copy of this data or ask us to erase it.</p>';
		wp_add_privacy_policy_content( 'Mello Desk', wp_kses_post( $text ) );
	}

	/** Tickets for an email, a page at a time. */
	private static function tickets( $email, $page ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id LIMIT %d OFFSET %d', Db::t( 'tickets' ), $email, self::PER_PAGE, ( max( 1, (int) $page ) - 1 ) * self::PER_PAGE ) );
	}

	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		$items = array();
		if ( (int) $page === 1 ) {
			$c = Contacts::by_email( $email );
			if ( $c ) {
				$data = array();
				foreach ( array( 'email' => 'Email', 'first_name' => 'First name', 'last_name' => 'Last name', 'phone' => 'Phone', 'company' => 'Company', 'city' => 'City', 'country' => 'Country', 'created_at' => 'Customer since' ) as $k => $label ) {
					if ( (string) ( $c->$k ?? '' ) !== '' ) {
						$data[] = array( 'name' => $label, 'value' => (string) $c->$k );
					}
				}
				$items[] = array( 'group_id' => 'mellodesk-customer', 'group_label' => 'Support profile', 'item_id' => 'mellodesk-customer-' . (int) $c->id, 'data' => $data );
			}
		}
		$tickets = self::tickets( $email, $page );
		foreach ( $tickets as $t ) {
			$msgs = $wpdb->get_results( $wpdb->prepare( "SELECT kind, body, format, attachments, created_at FROM %i WHERE ticket_id = %d AND kind IN ('customer','reply') ORDER BY id", Db::t( 'ticket_messages' ), $t->id ) );
			$data = array(
				array( 'name' => 'Subject', 'value' => (string) $t->subject ),
				array( 'name' => 'Started', 'value' => (string) $t->created_at ),
				array( 'name' => 'Status', 'value' => (string) $t->status ),
			);
			if ( $t->csat ) {
				$data[] = array( 'name' => 'Your rating', 'value' => trim( $t->csat . ' ' . (string) $t->csat_comment ) );
			}
			foreach ( $msgs as $m ) {
				$files = array_map( function ( $f ) {
					return (string) ( $f['name'] ?? '' );
				}, (array) Db::unjson( $m->attachments ) );
				$text  = $m->format === 'html' ? wp_strip_all_tags( $m->body ) : $m->body;
				$data[] = array(
					'name'  => ( $m->kind === 'customer' ? 'You wrote' : 'We replied' ) . ' (' . $m->created_at . ')',
					'value' => $text . ( $files ? "\nFiles: " . implode( ', ', array_filter( $files ) ) : '' ),
				);
			}
			$items[] = array( 'group_id' => 'mellodesk-conversations', 'group_label' => 'Support conversations', 'item_id' => 'mellodesk-ticket-' . (int) $t->id, 'data' => $data );
		}
		return array( 'data' => $items, 'done' => count( $tickets ) < self::PER_PAGE );
	}

	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$email   = strtolower( trim( (string) $email ) );
		$removed = false;
		// Always the first page: what was erased is gone, so the next batch moves up.
		$tickets = self::tickets( $email, 1 );
		foreach ( $tickets as $t ) {
			self::delete_ticket( (int) $t->id );
			$removed = true;
		}
		$done = count( $tickets ) < self::PER_PAGE;
		if ( $done ) {
			$c = Contacts::by_email( $email );
			if ( $c ) {
				Contacts::delete( array( (int) $c->id ) );
				$removed = true;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $done,
		);
	}

	/** A conversation, its messages, tags, notifications and the files in it. */
	public static function delete_ticket( $id ) {
		global $wpdb;
		$up    = wp_upload_dir( null, false );
		$base  = trailingslashit( $up['baseurl'] ) . 'mellodesk/';
		$files = $wpdb->get_col( $wpdb->prepare( 'SELECT attachments FROM %i WHERE ticket_id = %d AND attachments IS NOT NULL', Db::t( 'ticket_messages' ), $id ) );
		foreach ( $files as $json ) {
			foreach ( (array) Db::unjson( $json ) as $f ) {
				$path = null;
				if ( ! empty( $f['url'] ) && strpos( (string) $f['url'], $base ) === 0 ) {
					$rel = substr( (string) $f['url'], strlen( $base ) );
					if ( preg_match( '#^[a-z0-9]{20}/[^/]+$#', $rel ) ) {
						$path = trailingslashit( $up['basedir'] ) . 'mellodesk/' . $rel;
					}
				}
				if ( $path && is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
		$wpdb->delete( Db::t( 'ticket_messages' ), array( 'ticket_id' => (int) $id ) );
		$wpdb->delete( Db::t( 'ticket_tags' ), array( 'ticket_id' => (int) $id ) );
		$wpdb->delete( Db::t( 'notifications' ), array( 'ticket_id' => (int) $id ) );
		$wpdb->delete( Db::t( 'tickets' ), array( 'id' => (int) $id ) );
	}
}
