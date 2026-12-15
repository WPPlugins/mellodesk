<?php
namespace MelloDesk\Crm;

use MelloDesk\Db;

defined( 'ABSPATH' ) || exit;

/** Customers. Conversations, orders and notes point at a contact. */
class Contacts {

	/** True during imports and backfills. */
	public static $quiet = false;

	/** 'blocked' people's messages go straight to Spam. Older values (subscribed, transactional…) mean active. */
	const STATUSES = array(
		'subscribed'    => 'Active',
		'transactional' => 'Active',
		'unsubscribed'  => 'Active',
		'bounced'       => 'Active',
		'complained'    => 'Active',
		'blocked'       => 'Blocked',
	);

	const FIELDS = array(
		'first_name' => 'First name',
		'last_name'  => 'Last name',
		'phone'      => 'Phone',
		'company'    => 'Company',
		'job_title'  => 'Job title',
		'website'    => 'Website',
		'city'       => 'City',
		'country'    => 'Country',
	);

	public static function get( $id ) {
		return Db::row( 'contacts', $id );
	}

	public static function by_email( $email ) {
		global $wpdb;
		$email = self::clean_email( $email );
		if ( ! $email ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', Db::t( 'contacts' ), $email ) );
	}

	public static function clean_email( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return is_email( $email ) ? $email : '';
	}

	public static function name( $c ) {
		if ( ! $c ) {
			return '';
		}
		$n = trim( $c->first_name . ' ' . $c->last_name );
		return $n !== '' ? $n : $c->email;
	}

	/**
	 * Create or update a person by email. 
	 *
	 * @param array  $data   email + any of FIELDS + custom_fields(array) + wp_user_id
	 * @param string $status status for a NEW contact; for an existing one only 'subscribed' upgrades 'transactional'.
	 * @return int contact id, 0 when the email is not valid
	 */
	public static function upsert( array $data, $status = 'subscribed', $source = 'manual' ) {
		global $wpdb;
		$email = self::clean_email( $data['email'] ?? '' );
		if ( ! $email ) {
			return 0;
		}
		$row = array();
		foreach ( array_keys( self::FIELDS ) as $f ) {
			if ( isset( $data[ $f ] ) && trim( (string) $data[ $f ] ) !== '' ) {
				$row[ $f ] = mb_substr( sanitize_text_field( $data[ $f ] ), 0, 150 );
			}
		}
		if ( ! empty( $data['wp_user_id'] ) ) {
			$row['wp_user_id'] = (int) $data['wp_user_id'];
		}
		$existing = self::by_email( $email );
		if ( $existing ) {
			if ( ! empty( $data['custom_fields'] ) && is_array( $data['custom_fields'] ) ) {
				$row['custom_fields'] = Db::json( array_merge( Db::unjson( $existing->custom_fields ), $data['custom_fields'] ) );
			}
			if ( $row ) {
				$row['updated_at'] = Db::now();
				Db::update( 'contacts', $existing->id, $row );
			}
			return (int) $existing->id;
		}
		if ( ! isset( self::STATUSES[ $status ] ) ) {
			$status = 'subscribed';
		}
		$row = array_merge( $row, array(
			'email'         => $email,
			'status'        => $status,
			'source'        => mb_substr( (string) $source, 0, 50 ),
			'custom_fields' => ! empty( $data['custom_fields'] ) ? Db::json( $data['custom_fields'] ) : null,
			'created_at'    => Db::now(),
			'updated_at'    => Db::now(),
		) );
		$wpdb->insert( Db::t( 'contacts' ), $row );
		$id = (int) $wpdb->insert_id;
		if ( $id ) {
			self::log( $id, 'system', 'Added (' . $source . ')' );
			if ( ! self::$quiet ) {
				do_action( 'mellodesk_contact_created', $id );
			}
		}
		return $id;
	}

	public static function update( $id, array $data ) {
		$data['updated_at'] = Db::now();
		return Db::update( 'contacts', $id, $data );
	}

	public static function set_status( $id, $status, $why = '' ) {
		$c = self::get( $id );
		if ( ! $c || $c->status === $status || ! isset( self::STATUSES[ $status ] ) ) {
			return;
		}
		$data = array( 'status' => $status );
		self::update( $id, $data );
		self::log( $id, 'system', $why ?: 'Status changed to ' . self::STATUSES[ $status ] );
	}

	public static function delete( array $ids ) {
		global $wpdb;
		$ids = Db::ids( $ids );
		if ( ! $ids ) {
			return;
		}
		$ph = Db::ph( $ids );
		foreach ( array( 'contacts' => 'id', 'contact_tags' => 'contact_id', 'activities' => 'contact_id' ) as $t => $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE %i IN ($ph)", array_merge( array( Db::t( $t ), $col ), $ids ) ) );
		}
	}

	public static function log( $contact_id, $type, $title, array $meta = array(), $user_id = null ) {
		if ( ! $contact_id ) {
			return;
		}
		Db::insert( 'activities', array(
			'contact_id' => (int) $contact_id,
			'type'       => $type,
			'title'      => mb_substr( $title, 0, 250 ),
			'meta'       => $meta ? Db::json( $meta ) : null,
			'user_id'    => $user_id ?: ( get_current_user_id() ?: null ),
			'created_at' => Db::now(),
		) );
	}

	public static function activities( $contact_id, $limit = 100 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY id DESC LIMIT %d', Db::t( 'activities' ), $contact_id, $limit ) );
	}

	/* ---------- Tags ---------- */

	public static function tag_ids( array $names, $create = true ) {
		global $wpdb;
		$ids = array();
		foreach ( $names as $n ) {
			$n = mb_substr( trim( sanitize_text_field( $n ) ), 0, 100 );
			if ( $n === '' ) {
				continue;
			}
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s', Db::t( 'tags' ), $n ) );
			if ( ! $id && $create ) {
				$wpdb->insert( Db::t( 'tags' ), array( 'name' => $n ) );
				$id = (int) $wpdb->insert_id;
			}
			if ( $id ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/** @return int[] tag ids that were new for this person */
	public static function add_tags( $contact_id, array $names ) {
		global $wpdb;
		$new = array();
		foreach ( self::tag_ids( $names ) as $tid ) {
			$ok = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (contact_id, tag_id) VALUES (%d, %d)', Db::t( 'contact_tags' ), $contact_id, $tid ) );
			if ( $ok ) {
				$new[] = $tid;
			}
		}
		return $new;
	}

	public static function remove_tags( $contact_id, array $names ) {
		global $wpdb;
		$ids = self::tag_ids( $names, false );
		if ( $ids ) {
			$ids = Db::ids( $ids );
			$ph  = Db::ph( $ids );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE contact_id = %d AND tag_id IN ($ph)", array_merge( array( Db::t( 'contact_tags' ), $contact_id ), $ids ) ) );
		}
	}

	public static function tags_of( $contact_id ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT t.name FROM %i t JOIN %i ct ON ct.tag_id = t.id WHERE ct.contact_id = %d ORDER BY t.name', Db::t( 'tags' ), Db::t( 'contact_tags' ), $contact_id ) );
	}

	public static function has_tag( $contact_id, $name ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i t JOIN %i ct ON ct.tag_id = t.id WHERE ct.contact_id = %d AND t.name = %s', Db::t( 'tags' ), Db::t( 'contact_tags' ), $contact_id, $name ) );
	}

	public static function all_tags() {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT t.id, t.name, t.color, (SELECT COUNT(*) FROM %i ct WHERE ct.tag_id = t.id) AS people, (SELECT COUNT(*) FROM %i tt WHERE tt.tag_id = t.id) AS conversations FROM %i t ORDER BY t.name', Db::t( 'contact_tags' ), Db::t( 'ticket_tags' ), Db::t( 'tags' ) ) );
	}

	/** A conversation came in: keep the counters fresh. */
	public static function touch( $contact_id, $new_conversation = false ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_seen_at = %s, updated_at = %s, conversations_count = conversations_count + %d WHERE id = %d', Db::t( 'contacts' ), Db::now(), Db::now(), $new_conversation ? 1 : 0, $contact_id ) );
	}

	/** A new WordPress user becomes a contact, without marketing consent. */
	public static function from_wp_user( $user_id ) {
		$u = get_userdata( $user_id );
		if ( ! $u ) {
			return;
		}
		self::upsert( array(
			'email'      => $u->user_email,
			'first_name' => $u->first_name,
			'last_name'  => $u->last_name,
			'wp_user_id' => $user_id,
		), 'transactional', 'wordpress' );
	}

	/** Recalculate a person's order numbers from the store. */
	public static function set_order_stats( $contact_id, $total, $count, $first, $last ) {
		self::update( $contact_id, array(
			'total_spent'    => round( (float) $total, 2 ),
			'orders_count'   => (int) $count,
			'first_order_at' => $first ?: null,
			'last_order_at'  => $last ?: null,
		) );
	}
}
