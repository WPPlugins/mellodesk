<?php
namespace MelloDesk\Crm;

use MelloDesk\Db;
use MelloDesk\Queue;

defined( 'ABSPATH' ) || exit;

/** CSV import in the background, 1,000 rows per job, so 100k-row files are fine. */
class Import {

	public static function dir() {
		$up  = wp_upload_dir();
		// uploads/mellodesk/imports: CSV files waiting to be imported, closed to the web. Each is deleted after its import.
		$dir = trailingslashit( $up['basedir'] ) . 'mellodesk/imports';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- blocks web access to the CSV files.
		}
		if ( ! file_exists( $dir . '/index.html' ) ) {
			file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- an empty page, so the folder is never listed.
		}
		return $dir;
	}

	/**
	 * CSV files are kept only while they are needed: an upload nobody finished mapping is removed after a
	 * day, together with any stray file in the folder. (The folder also refuses web access, but not every
	 * server reads .htaccess, so the files should not stay around.)
	 */
	public static function cleanup() {
		global $wpdb;
		$old = $wpdb->get_results( $wpdb->prepare( "SELECT id, file FROM %i WHERE status <> 'running' AND status <> 'queued' AND created_at < %s", Db::t( 'imports' ), Db::ago( DAY_IN_SECONDS ) ) );
		foreach ( $old as $imp ) {
			if ( $imp->file && is_file( $imp->file ) ) {
				wp_delete_file( $imp->file );
			}
			if ( $imp->file ) {
				Db::update( 'imports', $imp->id, array( 'file' => '' ) );
			}
		}
		$keep = array_flip( array_filter( (array) $wpdb->get_col( $wpdb->prepare( "SELECT file FROM %i WHERE status IN ('running','queued','mapping')", Db::t( 'imports' ) ) ) ) );
		foreach ( (array) glob( self::dir() . '/*.csv' ) as $f ) {
			if ( $f && ! isset( $keep[ $f ] ) && filemtime( $f ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $f );
			}
		}
	}

	/** Read the header row of a CSV. */
	public static function header( $path ) {
		$h = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads an uploaded CSV line by line (WP_Filesystem cannot stream a large file).
		if ( ! $h ) {
			return array();
		}
		$row = fgetcsv( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the CSV opened above.
		if ( ! $row ) {
			return array();
		}
		$row[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $row[0] ); // BOM
		return array_map( 'trim', $row );
	}

	/** Guess which column is what. */
	public static function guess( array $header ) {
		$map = array();
		foreach ( $header as $i => $h ) {
			$k = strtolower( preg_replace( '/[^a-z]/i', '', $h ) );
			$f = array(
				'email' => 'email', 'emailaddress' => 'email', 'mail' => 'email',
				'firstname' => 'first_name', 'first' => 'first_name', 'name' => 'first_name', 'givenname' => 'first_name',
				'lastname' => 'last_name', 'last' => 'last_name', 'surname' => 'last_name',
				'phone' => 'phone', 'mobile' => 'phone', 'company' => 'company', 'organization' => 'company',
				'city' => 'city', 'country' => 'country', 'tags' => 'tags',
			)[ $k ] ?? '';
			$map[ $i ] = $f;
		}
		return $map;
	}

	public static function run( $import_id ) {
		$imp = Db::row( 'imports', $import_id );
		if ( ! $imp || $imp->status === 'done' || ! is_readable( $imp->file ) ) {
			return;
		}
		$map = Db::unjson( $imp->mapping );
		$h   = fopen( $imp->file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads the uploaded CSV line by line (WP_Filesystem cannot stream a large file).
		if ( (int) $imp->offset_bytes === 0 ) {
			fgetcsv( $h ); // header
		} else {
			fseek( $h, (int) $imp->offset_bytes );
		}
		Contacts::$quiet = true;
		$created = $updated = $skipped = $rows = 0;
		while ( $rows < 1000 && ( $line = fgetcsv( $h ) ) !== false ) {
			$rows++;
			$data = array();
			$tags = array();
			foreach ( $map as $i => $field ) {
				$v = isset( $line[ $i ] ) ? trim( (string) $line[ $i ] ) : '';
				if ( $field === 'tags' ) {
					$tags = array_filter( array_map( 'trim', explode( ',', $v ) ) );
				} elseif ( $field ) {
					$data[ $field ] = $v;
				}
			}
			$exists = ! empty( $data['email'] ) && Contacts::by_email( $data['email'] );
			$id     = Contacts::upsert( $data, 'subscribed', 'import' );
			if ( ! $id ) {
				$skipped++;
				continue;
			}
			$exists ? $updated++ : $created++;
			if ( $imp->tag ) {
				$tags[] = $imp->tag;
			}
			if ( $tags ) {
				Contacts::add_tags( $id, $tags );
			}
		}
		Contacts::$quiet = false;
		$eof = feof( $h );
		$pos = ftell( $h );
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the CSV opened above.
		Db::update( 'imports', $imp->id, array(
			'offset_bytes' => $pos,
			'rows_done'    => $imp->rows_done + $rows,
			'created'      => $imp->created + $created,
			'updated'      => $imp->updated + $updated,
			'skipped'      => $imp->skipped + $skipped,
			'status'       => $eof || $rows < 1000 ? 'done' : 'running',
		) );
		if ( $eof || $rows < 1000 ) {
			wp_delete_file( $imp->file );
		} else {
			Queue::now( 'mellodesk_import', array( (int) $imp->id ) );
		}
	}
}
