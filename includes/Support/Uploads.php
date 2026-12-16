<?php
namespace MelloDesk\Support;

defined( 'ABSPATH' ) || exit;

/** Attachments on conversations. Stored under uploads/mellodesk/<random>/ so links cannot be guessed. */
class Uploads {

	const PUBLIC_TYPES = array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv', 'zip' => 'application/zip', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xls' => 'application/vnd.ms-excel', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet', 'rtf' => 'application/rtf', 'log' => 'text/plain', 'json' => 'application/json', 'heic' => 'image/heic', 'heif' => 'image/heif' );
	const PUBLIC_MAX   = 5242880; // 5 MB
	const MAX_FILES    = 3;

	/** Files from a public request (widget, portal). */
	public static function from_request( \WP_REST_Request $r ) {
		return self::take( $r->get_file_params(), true );
	}

	/** Files from a plain form post ($_FILES), same rules as the widget. */
	public static function from_files( array $files ) {
		return self::take( $files, true );
	}

	/** Files a teammate attached. */
	public static function from_admin( \WP_REST_Request $r ) {
		return self::take( $r->get_file_params(), false );
	}

	private static function take( array $files, $public ) {
		$list = array();
		foreach ( $files as $f ) {
			if ( is_array( $f['name'] ?? null ) ) {
				foreach ( array_keys( $f['name'] ) as $i ) {
					$list[] = array( 'name' => $f['name'][ $i ], 'type' => $f['type'][ $i ], 'tmp_name' => $f['tmp_name'][ $i ], 'error' => $f['error'][ $i ], 'size' => $f['size'][ $i ] );
				}
			} elseif ( isset( $f['name'] ) ) {
				$list[] = $f;
			}
		}
		$out = array();
		foreach ( array_slice( $list, 0, $public ? self::MAX_FILES : 10 ) as $f ) {
			if ( (int) $f['error'] !== UPLOAD_ERR_OK || ! $f['size'] ) {
				continue;
			}
			if ( $public && $f['size'] > self::PUBLIC_MAX ) {
				throw new \RuntimeException( 'Files can be up to 5 MB.' );
			}
			$saved = self::store( $f, $public ? self::PUBLIC_TYPES : null );
			if ( $saved ) {
				$out[] = $saved;
			}
		}
		return $out;
	}

	/** What customers may send by email: pictures, documents, archives, logs, short videos. Never code or programs. */
	const EMAIL_TYPES = array(
		'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'heic' => 'image/heic', 'bmp' => 'image/bmp',
		'pdf' => 'application/pdf', 'txt|log' => 'text/plain', 'csv' => 'text/csv', 'json' => 'application/json',
		'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'odt' => 'application/vnd.oasis.opendocument.text', 'rtf' => 'application/rtf',
		'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed', 'gz|gzip' => 'application/gzip',
		'mp4|m4v' => 'video/mp4', 'mov|qt' => 'video/quicktime', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg|oga' => 'audio/ogg',
	);
	const EMAIL_MAX_FILE  = 20971520; // 20 MB each
	const EMAIL_MAX_TOTAL = 31457280; // 30 MB per email
	const EMAIL_MAX_FILES = 10;

	/**
	 * Save files that came inside an email. [ {name, type, data} ] → [ {name, url, size, type} ].
	 * Files we will not keep (too big, a program, a script) are listed in $skipped so the team knows.
	 */
	public static function from_email( array $files, array &$skipped = array() ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$out   = array();
		$total = 0;
		foreach ( $files as $f ) {
			$name = sanitize_file_name( (string) ( $f['name'] ?? 'attachment' ) ) ?: 'attachment';
			$data = (string) ( $f['data'] ?? '' );
			$size = strlen( $data );
			if ( ! $size ) {
				continue;
			}
			if ( count( $out ) >= self::EMAIL_MAX_FILES ) {
				$skipped[] = $name . ' (too many files)';
				continue;
			}
			if ( $size > self::EMAIL_MAX_FILE || $total + $size > self::EMAIL_MAX_TOTAL ) {
				$skipped[] = $name . ' (' . size_format( $size ) . ', too big)';
				continue;
			}
			$check = wp_check_filetype( $name, self::EMAIL_TYPES );
			if ( ! $check['ext'] ) {
				// HTML, scripts, programs and other unknown types are never written to the site.
				$skipped[] = $name . ' (this type of file is not accepted)';
				continue;
			}
			$saved = null;
			$tmp   = wp_tempnam( $name );
			file_put_contents( $tmp, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temp file from wp_tempnam(), handed straight to wp_handle_sideload().
			try {
				$saved = self::store( array( 'name' => $name, 'type' => $check['type'], 'tmp_name' => $tmp, 'error' => 0, 'size' => $size ), self::EMAIL_TYPES, true );
			} catch ( \RuntimeException $e ) {
				$saved = null;
			}
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			if ( ! $saved ) {
				// The contents do not match the name (e.g. a script renamed to .pdf): refused.
				$skipped[] = $name . ' (the file does not look like a ' . strtoupper( $check['ext'] ) . ')';
				continue;
			}
			$out[] = $saved;
			$total += $size;
		}
		return $out;
	}

	/** Text formats WordPress often refuses because it reads them as plain text: safe to keep as normal files. */
	const TEXTLIKE = array( 'json', 'csv', 'txt', 'log' );

	public static function store( array $file, $mimes = null, $sideload = false ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$dir    = 'mellodesk/' . strtolower( wp_generate_password( 20, false ) );
		$filter = function ( $u ) use ( $dir ) {
			$u['subdir'] = '/' . $dir;
			$u['path']   = $u['basedir'] . '/' . $dir;
			$u['url']    = $u['baseurl'] . '/' . $dir;
			return $u;
		};
		add_filter( 'upload_dir', $filter );
		$args = array( 'test_form' => false, 'test_type' => true );
		if ( $mimes ) {
			$args['mimes'] = $mimes;
		}
		$textlike = function ( $data, $f, $filename, $m ) {
			$ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
			if ( empty( $data['ext'] ) && in_array( $ext, self::TEXTLIKE, true ) && is_readable( $f ) && preg_match( '#^(text/|application/json$)#', (string) mime_content_type( $f ) ) ) {
				$data = array( 'ext' => $ext, 'type' => wp_check_filetype( 'x.' . $ext, self::EMAIL_TYPES )['type'], 'proper_filename' => false );
			}
			return $data;
		};
		add_filter( 'wp_check_filetype_and_ext', $textlike, 10, 4 );
		$res = $sideload ? wp_handle_sideload( $file, $args ) : wp_handle_upload( $file, $args );
		remove_filter( 'wp_check_filetype_and_ext', $textlike, 10 );
		remove_filter( 'upload_dir', $filter );
		if ( empty( $res['url'] ) ) {
			throw new \RuntimeException( 'Could not upload ' . sanitize_file_name( $file['name'] ) . ': ' . ( $res['error'] ?? 'unknown error' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text message for a REST error or log, never printed as HTML.
		}
		return array( 'name' => sanitize_file_name( $file['name'] ), 'url' => $res['url'], 'size' => (int) $file['size'], 'type' => $res['type'] );
	}
}
