<?php
namespace MelloDesk;

use MelloDesk\Mail\Health;
use MelloDesk\Mail\Mailer;
use MelloDesk\Support\Router;

defined( 'ABSPATH' ) || exit;

/**
 * MelloDesk in Tools → Site Health (tests + an Info section) and the "Copy system info" text
 * that an owner pastes into a support request. Checks reuse what Quick setup already measures
 * (`Setup::jobs()`, `Setup::memory()`, `Mail\Health::status()`, `Crypt::problems()`), so both
 * screens always agree. Nothing here ever shows a password, key, token or message text.
 */
class SiteHealth {

	const TESTS = array( 'jobs', 'mailbox', 'sending', 'secrets', 'public_api', 'memory' );

	public static function hooks() {
		add_filter( 'site_status_tests', array( __CLASS__, 'register' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug_information' ) );
	}

	public static function register( $tests ) {
		foreach ( self::TESTS as $id ) {
			$tests['direct'][ 'mellodesk_' . $id ] = array(
				'label' => 'MelloDesk',
				'test'  => function () use ( $id ) {
					return self::site_health_result( $id );
				},
			);
		}
		return $tests;
	}

	/** One test in the shape Site Health wants (HTML description, link to the MelloDesk screen). */
	public static function site_health_result( $id ) {
		$r = self::check( $id );
		return array(
			'label'       => $r['label'],
			'status'      => $r['status'],
			'badge'       => array( 'label' => 'MelloDesk', 'color' => $r['status'] === 'good' ? 'blue' : 'orange' ),
			'description' => '<p>' . esc_html( $r['text'] ) . '</p>',
			'actions'     => $r['status'] === 'good' || ! $r['screen'] ? '' : '<p><a href="' . esc_url( admin_url( 'admin.php?page=mellodesk#' . $r['screen'] ) ) . '">' . esc_html( $r['action'] ) . '</a></p>',
			'test'        => 'mellodesk_' . $id,
		);
	}

	/**
	 * One check: status good / recommended / critical, a label that says the outcome, a plain text
	 * with the fix, and the MelloDesk screen that fixes it.
	 *
	 * @return array{status:string, label:string, text:string, screen:string, action:string}
	 */
	public static function check( $id ) {
		switch ( $id ) {
			case 'jobs':
				$jobs = Setup::jobs();
				return $jobs['status'] === 'ok'
					? self::result( 'good', __( 'MelloDesk background jobs run on time', 'mellodesk' ), $jobs['text'] )
					: self::result( 'critical', __( 'MelloDesk background jobs are late', 'mellodesk' ), $jobs['problem'] . ' ' . __( 'Until then new email is not fetched and snoozed conversations do not come back.', 'mellodesk' ), '/settings/tools', __( 'Set up a server cron job', 'mellodesk' ) );

			case 'mailbox':
				$h      = Health::status();
				$reads  = in_array( $h['mode'], array( 'imap', 'oauth' ), true );
				if ( ! $reads && ! $h['last_mail'] ) {
					return self::result( 'recommended', __( 'No support mailbox is connected to MelloDesk', 'mellodesk' ), __( 'Customer emails only become conversations once your support mailbox (Gmail, Outlook or any IMAP mailbox) is connected.', 'mellodesk' ), '/settings/mailbox', __( 'Connect a mailbox', 'mellodesk' ) );
				}
				if ( $reads && $h['error'] && $h['error_since'] && $h['error_since'] < time() - 15 * MINUTE_IN_SECONDS ) {
					/* translators: 1: how long, e.g. "2 hours", 2: the mail server's error */
					return self::result( 'critical', __( 'MelloDesk cannot read the support mailbox', 'mellodesk' ), sprintf( __( 'For %1$s the mailbox answered: %2$s. Customer emails are not arriving.', 'mellodesk' ), human_time_diff( $h['error_since'] ), $h['error'] ), '/settings/mailbox', __( 'Open mailbox settings', 'mellodesk' ) );
				}
				if ( ! $reads ) {
					/* translators: %s: how long ago */
					return self::result( 'good', __( 'MelloDesk receives customer email', 'mellodesk' ), sprintf( __( 'Email arrives through your email service; the last one %s ago.', 'mellodesk' ), human_time_diff( (int) $h['last_mail'] ) ) );
				}
				/* translators: %s: how long ago */
				return self::result( 'good', __( 'MelloDesk reads the support mailbox', 'mellodesk' ), $h['last_check'] ? sprintf( __( 'Last checked %s ago.', 'mellodesk' ), human_time_diff( (int) $h['last_check'] ) ) : __( 'The first check runs within a minute.', 'mellodesk' ) );

			case 'sending':
				$h = Health::status();
				if ( ! empty( $h['last_send']['stuck'] ) ) {
					/* translators: %s: the sending service's error */
					return self::result( 'critical', __( 'MelloDesk replies are not reaching customers', 'mellodesk' ), sprintf( __( 'The last replies could not be sent: %s', 'mellodesk' ), $h['last_send']['error'] ), '/settings/mailbox', __( 'Check how email is sent', 'mellodesk' ) );
				}
				if ( $h['driver'] === 'wp_mail' ) {
					return self::result( 'recommended', __( 'MelloDesk sends replies with WordPress default mail', 'mellodesk' ), __( 'Many hosts send WordPress mail to spam or block it. Connect your mailbox, SMTP or an email service so replies reach customers.', 'mellodesk' ), '/settings/mailbox', __( 'Choose how email is sent', 'mellodesk' ) );
				}
				return self::result( 'good', __( 'MelloDesk replies go out', 'mellodesk' ), sprintf( /* translators: %s: sending service */ __( 'Replies are sent through %s.', 'mellodesk' ), Mailer::DRIVERS[ $h['driver'] ] ?? $h['driver'] ) );

			case 'secrets':
				$lost = Crypt::problems();
				if ( $lost ) {
					return self::result( 'critical', __( 'Some MelloDesk passwords can no longer be read', 'mellodesk' ), implode( ' ', array_map( function ( $p ) {
						return $p['title'] . ' ' . $p['fix'];
					}, $lost ) ), $lost[0]['to'], __( 'Enter them again', 'mellodesk' ) );
				}
				if ( ! Crypt::working() ) {
					return self::result( 'recommended', __( 'MelloDesk cannot encrypt saved passwords', 'mellodesk' ), __( 'The OpenSSL PHP extension is missing, so mailbox passwords and API keys are stored without encryption. Ask your host to turn on OpenSSL.', 'mellodesk' ) );
				}
				return self::result( 'good', __( 'MelloDesk saved passwords are encrypted and readable', 'mellodesk' ), __( 'Passwords and keys are stored encrypted with your site keys.', 'mellodesk' ) );

			case 'public_api':
				return self::public_api_blocked()
					? self::result( 'critical', __( 'The MelloDesk help widget and support form are blocked', 'mellodesk' ), __( 'A plugin or setting turns off the WordPress REST API for visitors who are not logged in. The help widget, live chat and the support form need it. Allow the "mellodesk/v1" routes in that plugin\'s settings.', 'mellodesk' ) )
					: self::result( 'good', __( 'Visitors can reach the MelloDesk help widget and support form', 'mellodesk' ), __( 'The REST API answers visitors who are not logged in.', 'mellodesk' ) );

			case 'memory':
				$m = Setup::memory();
				return $m['tight']
					/* translators: 1: MB used, 2: MB allowed */
					? self::result( 'recommended', __( 'Your site is close to its PHP memory limit', 'mellodesk' ), sprintf( __( 'This page used %1$d MB of the %2$d MB allowed before MelloDesk did any work, so sending a form or a reply can fail. Ask your host to raise the limit to 256 MB.', 'mellodesk' ), $m['used'], $m['limit'] ) )
					: self::result( 'good', __( 'There is enough PHP memory for MelloDesk', 'mellodesk' ), $m['limit']
						/* translators: 1: MB used, 2: MB allowed */
						? sprintf( __( 'This page used %1$d MB of the %2$d MB allowed.', 'mellodesk' ), $m['used'], $m['limit'] )
						: __( 'Your site has no PHP memory limit.', 'mellodesk' ) );
		}
		return self::result( 'good', '', '' );
	}

	private static function result( $status, $label, $text, $screen = '', $action = '' ) {
		return array( 'status' => $status, 'label' => $label, 'text' => $text, 'screen' => $screen, 'action' => $action );
	}

	/** Would a logged-out visitor's REST request be refused (a "disable REST API" plugin or filter)? */
	public static function public_api_blocked() {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$error = apply_filters( 'rest_authentication_errors', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, asked the way the REST server asks it.
		wp_set_current_user( $user );
		return is_wp_error( $error );
	}

	/** Facts that help support, never secrets: one list for Site Health → Info and for Copy system info. */
	public static function facts() {
		global $wpdb;
		$h      = Health::status();
		$ai     = Ai\Ai::provider();
		Knowledge\Index::sync(); // the index catches up lazily; show what the next search will use
		$kb     = Knowledge\Index::status();
		$log    = Log::entries();
		$counts = array();
		foreach ( array( 'tickets' => 'conversations', 'contacts' => 'customers', 'kb_articles' => 'articles' ) as $table => $word ) {
			$counts[] = number_format_i18n( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( $table ) ) ) ) . ' ' . $word;
		}
		$jobs = Setup::jobs();
		$mem  = Setup::memory();
		$out  = array(
			'version'    => array( 'Version', MELLODESK_VERSION ),
			'db_version' => array( 'Database version', get_option( 'mellodesk_db_version' ) . ( get_option( 'mellodesk_schema_ok' ) === MELLODESK_DB_VERSION ? '' : ' (tables not checked yet)' ) ),
			'mailbox'    => array( 'Mailbox', $h['mode'] . ( $h['account']['host'] ?? '' ? ' (' . $h['account']['host'] . ')' : '' ) . ( isset( $h['account']['provider'] ) ? ' (' . $h['account']['provider'] . ')' : '' ) ),
			'last_check' => array( 'Mailbox last checked', $h['last_check'] ? human_time_diff( (int) $h['last_check'] ) . ' ago' : 'never' ),
			'mail_error' => array( 'Mailbox error', $h['error'] !== '' ? Log::redact( $h['error'] ) : 'none' ),
			'sending'    => array( 'Sending', $h['driver'] . ( $h['last_send'] ? ', last send ' . ( $h['last_send']['ok'] ? 'ok' : 'failed: ' . Log::redact( $h['last_send']['error'] ) ) : '' ) ),
			'jobs'       => array( 'Background jobs', $jobs['status'] === 'ok' ? 'on time' : 'late' ),
			'cron'       => array( 'WP-Cron', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'off (server cron needed)' : 'on' ),
			'ai'         => array( 'AI', $ai ? $ai->label() . ( Ai\Ai::ready() ? '' : ', no key' ) : 'off' ),
			'knowledge'  => array( 'Knowledge index', ( $kb['article']['docs'] ?? 0 ) . ' articles, ' . ( $kb['macro']['docs'] ?? 0 ) . ' saved replies, ' . array_sum( array_column( $kb, 'chunks' ) ) . ' pieces' ),
			'widget'     => array( 'Help widget', Settings::get( 'widget_enabled', 1 ) ? 'on' . ( Settings::get( 'widget_chat', 1 ) ? ', chat on' : '' ) : 'off' ),
			'hours'      => array( 'Office hours', Settings::get( 'hours_enabled', 0 ) ? 'on (' . wp_timezone_string() . ')' : 'off' ),
			'routing'    => array( 'Assignment', (string) Settings::get( 'routing', 'off' ) . ', ' . count( Router::team() ) . ' in the team' ),
			'auto_reply' => array( 'Auto reply', Settings::get( 'auto_reply', 1 ) ? 'on' : 'off' ),
			'woo'        => array( 'WooCommerce', self::woo() ),
			'data'       => array( 'Data', implode( ', ', $counts ) ),
			'encryption' => array( 'Encryption', Crypt::working() ? ( Crypt::problems() ? 'unreadable: ' . implode( ', ', array_column( Crypt::problems(), 'key' ) ) : 'ok' ) : 'OpenSSL missing' ),
			'memory'     => array( 'PHP memory', $mem['limit'] ? $mem['used'] . ' of ' . $mem['limit'] . ' MB' : $mem['used'] . ' MB, no limit' ),
			'log'        => array( 'Problem log', $log ? count( $log ) . ' entries, newest ' . human_time_diff( $log[0]['at'] ) . ' ago' : 'empty' ),
		);
		return $out;
	}

	private static function woo() {
		if ( ! defined( 'WC_VERSION' ) ) {
			return 'not active';
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return WC_VERSION . ( $hpos ? ', HPOS on' : ', HPOS off' ) . ( Settings::get( 'woo_sync', 1 ) ? ', order sync on' : ', order sync off' );
	}

	public static function debug_information( $info ) {
		$fields = array();
		foreach ( self::facts() as $key => $f ) {
			$fields[ $key ] = array( 'label' => $f[0], 'value' => $f[1] );
		}
		$info['mellodesk'] = array( 'label' => 'MelloDesk', 'fields' => $fields );
		return $info;
	}

	/** "Copy system info": WordPress basics, MelloDesk facts, the checks and the newest problems, as plain text. */
	public static function text() {
		global $wpdb, $wp_version;
		$theme   = wp_get_theme();
		$plugins = array();
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$data      = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
			$plugins[] = ( $data['Name'] ?: dirname( $file ) ) . ( $data['Version'] ? ' ' . $data['Version'] : '' );
		}
		$lines = array(
			'### MelloDesk system info (' . gmdate( 'Y-m-d H:i' ) . ' UTC)',
			'',
			'WordPress: ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' ) . ', language ' . get_locale(),
			'PHP: ' . PHP_VERSION . ', memory limit ' . ini_get( 'memory_limit' ) . ', max execution ' . ini_get( 'max_execution_time' ) . ' s',
			'Database: ' . $wpdb->db_server_info(),
			'Server: ' . ( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ?? '' ) ) ?: 'unknown' ),
			'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'Active plugins (' . count( $plugins ) . '): ' . implode( ', ', $plugins ),
			'',
		);
		foreach ( self::facts() as $f ) {
			$lines[] = $f[0] . ': ' . $f[1];
		}
		$lines[] = '';
		$lines[] = 'Checks:';
		foreach ( self::TESTS as $id ) {
			$r       = self::check( $id );
			$lines[] = '- ' . $r['status'] . ': ' . $r['label'];
		}
		$log     = Log::text( 50 );
		$lines[] = '';
		$lines[] = 'Problem log (newest first):';
		$lines[] = $log !== '' ? $log : 'empty';
		return implode( "\n", $lines );
	}
}
