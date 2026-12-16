<?php
namespace MelloDesk\Api;

use MelloDesk\Db;
use MelloDesk\Queue;
use MelloDesk\Settings;
use MelloDesk\Crm\Contacts as C;
use MelloDesk\Crm\Import;
use MelloDesk\Crm\Woo;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/** Customers (CRM-lite): list, profile, notes, tags, custom properties, orders, conversations, import; tags admin. */
class CustomersApi extends Base {

	public static function routes() {
		self::route( 'GET', '/customers', array( __CLASS__, 'index' ), 'support' );
		self::route( 'POST', '/customers', array( __CLASS__, 'create' ), 'support' );
		self::route( 'POST', '/customers/bulk', array( __CLASS__, 'bulk' ), 'support' );
		self::route( 'GET', '/customers/(?P<id>\d+)', array( __CLASS__, 'show' ), 'support' );
		self::route( 'PUT', '/customers/(?P<id>\d+)', array( __CLASS__, 'update' ), 'support' );
		self::route( 'DELETE', '/customers/(?P<id>\d+)', array( __CLASS__, 'destroy' ), 'manage' );
		self::route( 'POST', '/customers/(?P<id>\d+)/note', array( __CLASS__, 'note' ), 'support' );
		self::route( 'GET', '/customers/export', array( __CLASS__, 'export' ), 'manage' );

		self::route( 'POST', '/imports', array( __CLASS__, 'import_upload' ), 'manage' );
		self::route( 'GET', '/imports', array( __CLASS__, 'import_list' ), 'manage' );
		self::route( 'GET', '/imports/(?P<id>\d+)', array( __CLASS__, 'import_show' ), 'manage' );
		self::route( 'POST', '/imports/(?P<id>\d+)/start', array( __CLASS__, 'import_start' ), 'manage' );

		self::route( 'GET', '/tags', array( __CLASS__, 'tags' ), 'support' );
		self::route( 'POST', '/tags', array( __CLASS__, 'tag_save' ), 'manage' );
		self::route( 'PUT', '/tags/(?P<id>\d+)', array( __CLASS__, 'tag_save' ), 'manage' );
		self::route( 'DELETE', '/tags/(?P<id>\d+)', array( __CLASS__, 'tag_delete' ), 'manage' );
	}

	public static function out( $c, $full = false ) {
		$o = array(
			'id'            => (int) $c->id,
			'email'         => $c->email,
			'first_name'    => (string) $c->first_name,
			'last_name'     => (string) $c->last_name,
			'name'          => trim( $c->first_name . ' ' . $c->last_name ),
			'company'       => (string) $c->company,
			'avatar'        => \MelloDesk\Avatars::url( $c->email, 64, true ),
			'blocked'       => $c->status === 'blocked',
			'vip'           => (bool) $c->vip || ( (float) Settings::get( 'vip_spent', 500 ) > 0 && (float) $c->total_spent >= (float) Settings::get( 'vip_spent', 500 ) ),
			'orders'        => (int) $c->orders_count,
			'spent'         => (float) $c->total_spent,
			'spent_label'   => Woo::money( $c->total_spent ),
			'conversations' => (int) $c->conversations_count,
			'happiness'     => $c->happiness === null ? null : (int) $c->happiness,
			'last_seen'     => self::iso( $c->last_seen_at ),
			'last_order'    => self::iso( $c->last_order_at ),
			'created_at'    => self::iso( $c->created_at ),
			'source'        => $c->source,
		);
		if ( $full ) {
			foreach ( array_keys( C::FIELDS ) as $f ) {
				$o[ $f ] = (string) $c->$f;
			}
			$o['custom']     = (object) Db::unjson( $c->custom_fields );
			$o['wp_user_id'] = $c->wp_user_id ? (int) $c->wp_user_id : null;
			$o['tags']       = C::tags_of( $c->id );
		}
		return $o;
	}

	/**
	 * Customer list filters: one fixed condition. Each filter is switched off by an empty value, so no
	 * SQL text is built from variables. Values come from where_args(), in order (contacts alias "c").
	 */
	const LIST_WHERE = "(%s = '' OR c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR c.company LIKE %s OR c.phone LIKE %s OR CONCAT(c.first_name,' ',c.last_name) LIKE %s)
		AND (%s = '' OR EXISTS (SELECT 1 FROM %i x JOIN %i g ON g.id = x.tag_id WHERE x.contact_id = c.id AND g.name = %s))
		AND (%s <> 'buyers' OR c.orders_count > 0)
		AND (%s <> 'vip' OR c.vip = 1 OR c.total_spent >= %f)
		AND (%s <> 'open' OR EXISTS (SELECT 1 FROM %i t WHERE t.contact_id = c.id AND t.status IN ('open','pending')))
		AND (%s <> 'unhappy' OR c.happiness = 1)
		AND (%s <> 'blocked' OR c.status = 'blocked')";

	const LIST_ORDER = "CASE WHEN %s = 'recent' THEN c.last_seen_at IS NULL ELSE 0 END,
		CASE WHEN %s = 'recent' THEN c.last_seen_at END DESC,
		CASE WHEN %s = 'spent' THEN c.total_spent END DESC,
		CASE WHEN %s = 'name' THEN c.first_name END ASC,
		CASE WHEN %s = 'name' THEN c.email END ASC,
		CASE WHEN %s = 'conversations' THEN c.conversations_count END DESC,
		c.id DESC";

	private static function where_args( \WP_REST_Request $r ) {
		global $wpdb;
		$s    = self::str( $r, 's' );
		$like = '%' . $wpdb->esc_like( $s ) . '%';
		$tag  = self::str( $r, 'tag' );
		$show = self::str( $r, 'show' );
		return array( $s, $like, $like, $like, $like, $like, $like, $tag, Db::t( 'contact_tags' ), Db::t( 'tags' ), $tag, $show, $show, max( 0.01, (float) Settings::get( 'vip_spent', 500 ) ), $show, Db::t( 'tickets' ), $show, $show );
	}

	public static function index( \WP_REST_Request $r ) {
		global $wpdb;
		list( $per, $page, $off ) = self::page_args( $r, 25 );
		$wa = self::where_args( $r );
		$t  = Db::t( 'contacts' );
		$sort  = self::str( $r, 'sort', 'recent' );
		$sort  = in_array( $sort, array( 'recent', 'newest', 'spent', 'name', 'conversations' ), true ) ? $sort : 'recent';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the SQL text is a fixed class constant (no input in it); every value goes through a placeholder.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i c WHERE ' . self::LIST_WHERE, array_merge( array( $t ), $wa ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the SQL text is a fixed class constant (no input in it); every value goes through a placeholder (the values are passed as one array).
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT c.* FROM %i c WHERE ' . self::LIST_WHERE . ' ORDER BY ' . self::LIST_ORDER . ' LIMIT %d OFFSET %d', array_merge( array( $t ), $wa, array_fill( 0, 6, $sort ), array( $per, $off ) ) ) );
		$tags  = array();
		if ( $rows ) {
			$ids = Db::ids( wp_list_pluck( $rows, 'id' ) );
			$ph  = Db::ph( $ids );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT x.contact_id, g.name FROM %i x JOIN %i g ON g.id = x.tag_id WHERE x.contact_id IN ($ph)", array_merge( array( Db::t( 'contact_tags' ), Db::t( 'tags' ) ), $ids ) ) ) as $tg ) {
				$tags[ (int) $tg->contact_id ][] = $tg->name;
			}
		}
		return array(
			'items' => array_map( function ( $c ) use ( $tags ) {
				return self::out( $c ) + array( 'tags' => $tags[ (int) $c->id ] ?? array() );
			}, $rows ),
			'total' => $total,
			'pages' => (int) ceil( $total / $per ),
			'page'  => $page,
		);
	}

	private static function data_from( \WP_REST_Request $r ) {
		$d = array();
		foreach ( array_keys( C::FIELDS ) as $f ) {
			if ( $r->get_param( $f ) !== null ) {
				$d[ $f ] = mb_substr( self::str( $r, $f ), 0, 150 );
			}
		}
		return $d;
	}

	private static function custom_from( \WP_REST_Request $r, array $current = array() ) {
		$in = $r->get_param( 'custom' );
		if ( ! is_array( $in ) ) {
			return null;
		}
		foreach ( (array) Settings::get( 'contact_fields', array() ) as $f ) {
			if ( array_key_exists( $f['key'], $in ) ) {
				$current[ $f['key'] ] = mb_substr( sanitize_text_field( (string) $in[ $f['key'] ] ), 0, 500 );
			}
		}
		return $current;
	}

	public static function create( \WP_REST_Request $r ) {
		$email = C::clean_email( self::str( $r, 'email' ) );
		if ( ! $email ) {
			return self::fail( 'Enter a valid email address.' );
		}
		if ( C::by_email( $email ) ) {
			return self::fail( 'A customer with this email already exists.' );
		}
		$id = C::upsert( array( 'email' => $email ) + self::data_from( $r ), 'subscribed', 'manual' );
		if ( $tags = (array) $r->get_param( 'tags' ) ) {
			C::add_tags( $id, array_map( 'sanitize_text_field', $tags ) );
		}
		if ( ( $cf = self::custom_from( $r ) ) !== null ) {
			C::update( $id, array( 'custom_fields' => Db::json( $cf ) ) );
		}
		return array( 'ok' => true, 'id' => $id, 'message' => 'Customer added.' );
	}

	public static function show( \WP_REST_Request $r ) {
		global $wpdb;
		$c = C::get( (int) $r['id'] );
		if ( ! $c ) {
			return self::fail( 'Customer not found.', 404 );
		}
		$convs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE (contact_id = %d OR email = %s) AND merged_into IS NULL ORDER BY id DESC LIMIT 50', Db::t( 'tickets' ), $c->id, $c->email ) );
		return array(
			'customer'      => self::out( $c, true ),
			'conversations' => array_map( array( InboxApi::class, 'out' ), $convs ),
			'orders'        => Woo::orders_for( $c->email, 10 ),
			'activity'      => array_map( function ( $a ) {
				return array( 'id' => (int) $a->id, 'type' => $a->type, 'title' => $a->title, 'at' => self::iso( $a->created_at ), 'by' => self::user_name( $a->user_id ), 'meta' => Db::unjson( $a->meta ) );
			}, C::activities( $c->id, 60 ) ),
			'wp_user'       => $c->wp_user_id ? get_edit_user_link( $c->wp_user_id ) : null,
		);
	}

	public static function update( \WP_REST_Request $r ) {
		$c = C::get( (int) $r['id'] );
		if ( ! $c ) {
			return self::fail( 'Customer not found.', 404 );
		}
		$data = self::data_from( $r );
		if ( $r->get_param( 'email' ) !== null ) {
			$email = C::clean_email( self::str( $r, 'email' ) );
			if ( ! $email ) {
				return self::fail( 'Enter a valid email address.' );
			}
			$other = C::by_email( $email );
			if ( $other && (int) $other->id !== (int) $c->id ) {
				return self::fail( 'Another customer already uses this email.' );
			}
			$data['email'] = $email;
		}
		if ( $r->get_param( 'blocked' ) !== null ) {
			$data['status'] = self::bool( $r, 'blocked' ) ? 'blocked' : 'subscribed';
			C::log( $c->id, 'system', self::bool( $r, 'blocked' ) ? 'Blocked: new messages go to Spam' : 'Unblocked' );
		}
		if ( $r->get_param( 'vip' ) !== null ) {
			$data['vip'] = self::bool( $r, 'vip' ) ? 1 : 0;
		}
		if ( ( $cf = self::custom_from( $r, Db::unjson( $c->custom_fields ) ) ) !== null ) {
			$data['custom_fields'] = Db::json( $cf );
		}
		if ( $data ) {
			C::update( $c->id, $data );
		}
		if ( is_array( $r->get_param( 'tags' ) ) ) {
			$want = array_map( 'sanitize_text_field', $r->get_param( 'tags' ) );
			$now  = C::tags_of( $c->id );
			C::remove_tags( $c->id, array_diff( $now, $want ) );
			C::add_tags( $c->id, array_diff( $want, $now ) );
		}
		return array( 'ok' => true, 'customer' => self::out( C::get( $c->id ), true ), 'message' => 'Saved.' );
	}

	public static function destroy( \WP_REST_Request $r ) {
		C::delete( array( (int) $r['id'] ) );
		return array( 'ok' => true, 'message' => 'Customer deleted. Their conversations stay in the inbox.' );
	}

	public static function bulk( \WP_REST_Request $r ) {
		$ids = self::ints( $r, 'ids' );
		$op  = self::str( $r, 'op' );
		$val = self::str( $r, 'value' );
		if ( ! $ids ) {
			return self::fail( 'Select at least one customer.' );
		}
		foreach ( $ids as $id ) {
			if ( $op === 'tag' && $val ) {
				C::add_tags( $id, array( $val ) );
			} elseif ( $op === 'untag' && $val ) {
				C::remove_tags( $id, array( $val ) );
			}
		}
		if ( $op === 'delete' ) {
			if ( ! \MelloDesk\Plugin::can( 'manage' ) ) {
				return self::fail( 'Only managers can delete customers.' );
			}
			C::delete( $ids );
		}
		return array( 'ok' => true, 'message' => 'Updated ' . count( $ids ) . ' customer' . ( count( $ids ) === 1 ? '' : 's' ) . '.' );
	}

	public static function note( \WP_REST_Request $r ) {
		$c    = C::get( (int) $r['id'] );
		$text = self::text( $r, 'text' );
		if ( ! $c || trim( $text ) === '' ) {
			return self::fail( 'Write a note first.' );
		}
		C::log( $c->id, 'note', mb_substr( $text, 0, 250 ), array( 'text' => $text ) );
		return array( 'ok' => true, 'message' => 'Note added.' );
	}

	public static function export( \WP_REST_Request $r ) {
		global $wpdb;
		// Built in pages of 500 with one tag query per page: shops with thousands of customers stay well inside a 128 MB host.
		$cell = function ( $v ) {
			$v = (string) $v;
			if ( preg_match( '/^[=+\-@]/', $v ) ) {
				$v = "'" . $v; // no spreadsheet formulas
			}
			return '"' . str_replace( '"', '""', $v ) . '"';
		};
		$csv  = implode( ',', array_map( $cell, array( 'email', 'first_name', 'last_name', 'phone', 'company', 'city', 'country', 'orders', 'total_spent', 'conversations', 'tags', 'created_at' ) ) ) . "\n";
		$args = self::where_args( $r );
		$last = 0;
		$done = 0;
		while ( $done < 50000 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the SQL text is a fixed class constant (no input in it); every value goes through a placeholder.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT c.id, c.email, c.first_name, c.last_name, c.phone, c.company, c.city, c.country, c.orders_count, c.total_spent, c.conversations_count, c.created_at FROM %i c WHERE c.id > %d AND ' . self::LIST_WHERE . ' ORDER BY c.id LIMIT 500', array_merge( array( Db::t( 'contacts' ), $last ), $args ) ) );
			if ( ! $rows ) {
				break;
			}
			$ids  = Db::ids( wp_list_pluck( $rows, 'id' ) );
			$ph   = Db::ph( $ids );
			$tags = array();
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $ph is only "%d,%d…" placeholders.
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ct.contact_id, t.name FROM %i ct JOIN %i t ON t.id = ct.tag_id WHERE ct.contact_id IN ($ph) ORDER BY t.name", array_merge( array( Db::t( 'contact_tags' ), Db::t( 'tags' ) ), $ids ) ) ) as $t ) {
				$tags[ (int) $t->contact_id ][] = $t->name;
			}
			foreach ( $rows as $c ) {
				$csv .= implode( ',', array_map( $cell, array( $c->email, $c->first_name, $c->last_name, $c->phone, $c->company, $c->city, $c->country, $c->orders_count, $c->total_spent, $c->conversations_count, implode( ', ', $tags[ (int) $c->id ] ?? array() ), $c->created_at ) ) ) . "\n";
			}
			$done += count( $rows );
			$last  = (int) end( $rows )->id;
			unset( $rows, $tags );
		}
		return array( 'filename' => 'customers-' . gmdate( 'Y-m-d' ) . '.csv', 'csv' => $csv );
	}

	/* ---------- import ---------- */

	public static function import_upload( \WP_REST_Request $r ) {
		$files = $r->get_file_params();
		$f     = $files['file'] ?? null;
		if ( ! $f || empty( $f['tmp_name'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return self::fail( 'Choose a CSV file.' );
		}
		if ( ! preg_match( '/\.(csv|txt)$/', strtolower( (string) $f['name'] ) ) ) {
			return self::fail( 'The file must be a .csv file.' );
		}
		// Saved with WordPress's own upload handler into the private imports folder, under a random name.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$dir = Import::dir();
		$to  = function ( $u ) use ( $dir ) {
			$u['path']   = $dir;
			$u['subdir'] = '';
			return $u;
		};
		$f['name'] = wp_generate_password( 20, false ) . '.csv';
		add_filter( 'upload_dir', $to );
		$res = wp_handle_upload( $f, array( 'test_form' => false, 'mimes' => array( 'csv' => 'text/csv', 'txt' => 'text/plain' ) ) );
		remove_filter( 'upload_dir', $to );
		if ( empty( $res['file'] ) ) {
			return self::fail( 'Could not save the file: ' . ( $res['error'] ?? 'check that wp-content/uploads is writable.' ) );
		}
		$dest = $res['file'];
		$hdr = Import::header( $dest );
		if ( ! $hdr ) {
			wp_delete_file( $dest );
			return self::fail( 'The file could not be read. Use a UTF-8 CSV with a header row.' );
		}
		$id = Db::insert( 'imports', array( 'file' => $dest, 'status' => 'mapping', 'created_at' => Db::now() ) );
		return array( 'id' => $id ) + self::import_preview( $dest, $hdr );
	}

	private static function import_preview( $path, $hdr ) {
		$sample = array();
		$rows   = 0;
		$h      = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads the first lines of the uploaded CSV for the column preview.
		if ( $h ) {
			fgetcsv( $h );
			while ( ( $row = fgetcsv( $h ) ) !== false ) {
				if ( count( $sample ) < 3 ) {
					$sample[] = $row;
				}
				if ( ++$rows > 200000 ) {
					break;
				}
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the CSV opened above.
		}
		$fields = array( '' => 'Skip this column', 'email' => 'Email', 'tags' => 'Tags (comma separated)' ) + C::FIELDS;
		return array( 'header' => $hdr, 'guess' => array_values( Import::guess( $hdr ) ), 'sample' => $sample, 'rows' => $rows, 'fields' => self::opts( $fields ) );
	}

	public static function import_start( \WP_REST_Request $r ) {
		$id  = (int) $r['id'];
		$imp = Db::row( 'imports', $id );
		if ( ! $imp ) {
			return self::fail( 'Import not found.', 404 );
		}
		$map     = array();
		$allowed = array_merge( array( 'email', 'tags' ), array_keys( C::FIELDS ) );
		foreach ( (array) $r->get_param( 'map' ) as $i => $f ) {
			$map[ (int) $i ] = in_array( $f, $allowed, true ) ? $f : '';
		}
		if ( ! in_array( 'email', $map, true ) ) {
			return self::fail( 'Pick which column has the email address.' );
		}
		Db::update( 'imports', $id, array( 'mapping' => Db::json( $map ), 'tag' => self::str( $r, 'tag' ) ?: null, 'status' => 'queued' ) );
		Queue::now( 'mellodesk_import', array( $id ) );
		return array( 'ok' => true, 'message' => 'Import started. It runs in the background.' );
	}

	private static function import_out( $imp ) {
		return array(
			'id' => (int) $imp->id, 'status' => $imp->status, 'rows_done' => (int) $imp->rows_done, 'created' => (int) $imp->created,
			'updated' => (int) $imp->updated, 'skipped' => (int) $imp->skipped, 'at' => self::iso( $imp->created_at ), 'tag' => $imp->tag,
		);
	}

	public static function import_show( \WP_REST_Request $r ) {
		$imp = Db::row( 'imports', (int) $r['id'] );
		if ( ! $imp ) {
			return self::fail( 'Import not found.', 404 );
		}
		$o = self::import_out( $imp );
		if ( $imp->status === 'mapping' && is_readable( $imp->file ) ) {
			$o += self::import_preview( $imp->file, Import::header( $imp->file ) );
		}
		return $o;
	}

	public static function import_list() {
		global $wpdb;
		return array_map( array( __CLASS__, 'import_out' ), $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status <> 'mapping' ORDER BY id DESC LIMIT 10", Db::t( 'imports' ) ) ) );
	}

	/* ---------- tags ---------- */

	public static function tags() {
		return array_map( function ( $t ) {
			return array( 'id' => (int) $t->id, 'name' => $t->name, 'color' => $t->color, 'people' => (int) $t->people, 'conversations' => (int) $t->conversations );
		}, C::all_tags() );
	}

	public static function tag_save( \WP_REST_Request $r ) {
		global $wpdb;
		$id   = (int) ( $r['id'] ?? 0 );
		$name = trim( self::str( $r, 'name' ) );
		if ( $name === '' ) {
			return self::fail( 'Type a tag name.' );
		}
		$same = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s', Db::t( 'tags' ), $name ) );
		if ( $same && (int) $same !== $id ) {
			return self::fail( 'That tag already exists.' );
		}
		$data = array( 'name' => $name, 'color' => sanitize_hex_color( self::str( $r, 'color' ) ) ?: null );
		if ( $id ) {
			Db::update( 'tags', $id, $data );
		} else {
			$id = Db::insert( 'tags', $data );
		}
		return array( 'id' => $id, 'message' => 'Tag saved.' );
	}

	public static function tag_delete( \WP_REST_Request $r ) {
		global $wpdb;
		$id = (int) $r['id'];
		$wpdb->delete( Db::t( 'tags' ), array( 'id' => $id ) );
		$wpdb->delete( Db::t( 'contact_tags' ), array( 'tag_id' => $id ) );
		$wpdb->delete( Db::t( 'ticket_tags' ), array( 'tag_id' => $id ) );
		return array( 'ok' => true, 'message' => 'Tag deleted everywhere.' );
	}
}
