<?php
namespace MelloDesk;

use MelloDesk\Mail\Health;
use MelloDesk\Mail\Mailbox;
use MelloDesk\Mail\Mailer;
use MelloDesk\Support\Desk;
use MelloDesk\Support\Docs;
use MelloDesk\Support\Form;
use MelloDesk\Support\Inbox;
use MelloDesk\Support\Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * Quick setup: what support needs to work, checked live. Each item is ok, issue (something broke,
 * with the reason), todo (not set up yet) or skipped (an optional item the owner does not want).
 */
class Setup {

	const SKIPPED  = 'mellodesk_setup_skipped';
	const SENDTEST = 'mellodesk_setup_sendtest';
	const E2E      = 'mellodesk_setup_e2e';

	/** Every item, in the order shown. */
	public static function items() {
		$items = array_merge( self::essential(), self::optional() );
		$skip  = (array) get_option( self::SKIPPED, array() );
		foreach ( $items as &$it ) {
			if ( $it['group'] === 'optional' && $it['status'] === 'todo' && in_array( $it['key'], $skip, true ) ) {
				$it['status'] = 'skipped';
			}
		}
		return $items;
	}

	public static function summary( ?array $items = null ) {
		$items = $items ?? self::items();
		$out   = array( 'total' => count( $items ), 'done' => 0, 'issues' => 0, 'essential_left' => 0 );
		foreach ( $items as $it ) {
			if ( in_array( $it['status'], array( 'ok', 'skipped' ), true ) ) {
				$out['done']++;
			}
			if ( $it['status'] === 'issue' ) {
				$out['issues']++;
			}
			if ( $it['group'] === 'essential' && $it['status'] !== 'ok' ) {
				$out['essential_left']++;
			}
		}
		return $out;
	}

	/** Cheap numbers for the menu dot, cached for a minute. */
	public static function badge() {
		$c = get_transient( 'mellodesk_setup_badge' );
		if ( ! is_array( $c ) ) {
			$c = self::summary();
			set_transient( 'mellodesk_setup_badge', $c, MINUTE_IN_SECONDS );
		}
		return $c;
	}

	public static function flush() {
		delete_transient( 'mellodesk_setup_badge' );
	}

	private static function item( $key, $group, $status, $title, $text, $action = null, array $extra = array() ) {
		return array_merge( array( 'key' => $key, 'group' => $group, 'status' => $status, 'title' => $title, 'text' => $text, 'problem' => '', 'action' => $action ), $extra );
	}

	/* ---------- Must have ---------- */

	private static function essential() {
		$health = Health::status();
		$out    = array();

		// 0. Saved passwords and keys that can no longer be read (MEL-149). Shown only when it happens.
		$lost = Crypt::problems();
		if ( $lost ) {
			$out[] = self::item( 'secrets', 'essential', 'issue', __( 'Saved passwords', 'mellodesk' ),
				__( 'Some passwords or keys saved in MelloDesk can no longer be read.', 'mellodesk' ),
				array( 'label' => __( 'Fix it', 'mellodesk' ), 'to' => $lost[0]['to'] ),
				array( 'problem' => implode( ' ', array_map( function ( $p ) {
					return $p['title'] . ' ' . $p['fix'];
				}, $lost ) ) ) );
		}

		// 1. Who replies come from.
		$from = (string) Settings::get( 'support_from_email' );
		$name = trim( (string) Settings::get( 'support_from_name' ) );
		$bad  = ! is_email( $from ) || preg_match( '/@(localhost|example\.(com|org|net)|.*\.(test|local|invalid))$/i', $from );
		$out[] = self::item( 'sender', 'essential', $bad || $name === '' ? 'todo' : 'ok', 'Support email address',
			$bad ? 'Customers will see this address on every reply. Use a real address on your domain, like support@yourshop.com.' : 'Replies come from ' . $name . ' <' . $from . '>.',
			array( 'label' => 'Set the address', 'to' => '/settings/mailbox' ) );

		// 2. Sending.
		$test = get_option( self::SENDTEST );
		$ls   = $health['last_send'];
		if ( ! empty( $ls['stuck'] ) ) {
			$st = 'issue';
		} elseif ( ( $ls && $ls['ok'] ) || ( is_array( $test ) && ! empty( $test['ok'] ) ) || self::e2e_ok() ) {
			$st = 'ok';
		} elseif ( is_array( $test ) && empty( $test['ok'] ) ) {
			$st = 'issue';
		} else {
			$st = 'todo';
		}
		$problem = $st === 'issue' ? ( ! empty( $ls['stuck'] ) ? 'Replies are not reaching customers: ' . $ls['error'] : 'The test email failed: ' . ( $test['error'] ?? '' ) ) : '';
		$labels  = array( 'wp_mail' => 'WordPress mail', 'smtp' => 'SMTP', 'ses' => 'Amazon SES', 'sendgrid' => 'SendGrid', 'mailgun' => 'Mailgun', 'postmark' => 'Postmark', 'brevo' => 'Brevo', 'oauth' => 'your Google or Microsoft mailbox' );
		$via     = $labels[ $health['driver'] ] ?? $health['driver'];
		$out[]   = self::item( 'sending', 'essential', $st, 'Sending email',
			$st === 'ok' ? 'Replies go out through ' . $via . '.' . ( $health['bounced_7d'] ? ' ' . $health['bounced_7d'] . ' bounced in the last 7 days.' : '' ) : 'Send yourself a test email to be sure replies reach customers (now through ' . $via . ').',
			array( 'label' => 'Choose how email is sent', 'to' => '/settings/mailbox' ),
			array( 'problem' => $problem, 'test' => array( 'id' => 'send', 'label' => 'Send a test email' ) ) );

		// 3. Receiving.
		$mode = $health['mode'];
		if ( in_array( $mode, array( 'imap', 'oauth' ), true ) ) {
			$broken = $health['error'] && $health['error_since'] && $health['error_since'] < time() - 15 * MINUTE_IN_SECONDS;
			$st     = $broken ? 'issue' : ( $health['last_check'] ? 'ok' : 'todo' );
			$text   = 'Mello reads ' . ( $health['account']['email'] ?? 'your mailbox' ) . ( $health['last_check'] ? ', last checked ' . human_time_diff( (int) $health['last_check'] ) . ' ago.' : '. It has not been checked yet.' );
			$out[]  = self::item( 'receiving', 'essential', $st, 'Receiving email', $text, array( 'label' => 'Mailbox settings', 'to' => '/settings/mailbox' ), array( 'problem' => $broken ? 'Mello cannot read the mailbox: ' . $health['error'] : '' ) );
		} elseif ( $mode === 'webhook' && $health['last_mail'] ) {
			$out[] = self::item( 'receiving', 'essential', 'ok', 'Receiving email', 'Email arrives through your email service; the last one ' . human_time_diff( (int) $health['last_mail'] ) . ' ago.', array( 'label' => 'Mailbox settings', 'to' => '/settings/mailbox' ) );
		} else {
			$out[] = self::item( 'receiving', 'essential', 'todo', 'Receiving email', 'Connect your support mailbox (Gmail, Outlook or any IMAP mailbox), so customer emails become conversations.', array( 'label' => 'Connect a mailbox', 'to' => '/settings/mailbox' ) );
		}

		// 4. The support page.
		$page = Form::page_status();
		$out[] = self::item( 'page', 'essential', $page['ok'] ? 'ok' : 'todo', 'Support page with your form',
			$page['ok'] ? 'Customers open tickets at ' . $page['url'] . '.' : ( $page['candidates'] ? 'You already have a page called "' . $page['candidates'][0]['title'] . '". Choose where the support form goes.' : 'A page where customers open a ticket.' ),
			array( 'label' => $page['ok'] ? 'Edit the form' : 'Set up the page', 'to' => '/settings/forms' ),
			array( 'link' => $page['ok'] ? $page['url'] : '' ) );

		// 5. Background jobs.
		$jobs  = self::jobs();
		$out[] = self::item( 'jobs', 'essential', $jobs['status'], 'Background jobs', $jobs['text'], array( 'label' => 'See the jobs', 'to' => '/settings/tools' ), array( 'problem' => $jobs['problem'], 'cron' => $jobs['cron'] ?? null ) );

		// 6. Room to work: a heavy site can use nearly all its PHP memory before Mello does anything.
		$mem   = self::memory();
		$out[] = self::item( 'memory', 'essential', $mem['tight'] ? 'issue' : 'ok', 'PHP memory',
			'This page needed ' . $mem['used'] . ' MB of the ' . $mem['limit'] . ' MB your site allows.',
			null,
			array( 'problem' => $mem['tight'] ? 'Your site is close to its memory limit before Mello does any work, so sending a form or a reply can fail with "There has been a critical error". Ask your host to raise the PHP memory limit to 256 MB (WP_MEMORY_LIMIT in wp-config.php), or turn off plugins you do not use.' : '' ) );

		// 7. End to end (runs as a background job, so heavy sites do not run out of memory in the request).
		$e2e     = get_option( self::E2E );
		$running = is_array( $e2e ) && ! empty( $e2e['running'] );
		$stale   = $running && (int) $e2e['at'] < time() - 3 * MINUTE_IN_SECONDS;
		if ( $stale ) {
			$st = 'issue';
		} elseif ( $running ) {
			$st = 'todo';
		} else {
			$st = is_array( $e2e ) ? ( $e2e['ok'] ? 'ok' : 'issue' ) : 'todo';
		}
		$text = $running && ! $stale ? 'Running the test in the background. It takes up to a minute.' : ( $st === 'ok' ? 'A test ticket went through the form, the inbox and a reply ' . human_time_diff( (int) $e2e['at'] ) . ' ago.' : 'Mello sends a test ticket through your form, answers it, and checks that the reply email goes out.' );
		$out[] = self::item( 'roundtrip', 'essential', $st, 'Test the whole way', $text, null,
			array(
				'problem' => $stale ? 'The test did not start within 3 minutes, so background jobs are not running. See "Background jobs" above.' : ( $st === 'issue' ? (string) $e2e['error'] : '' ),
				'test'    => array( 'id' => 'roundtrip', 'label' => 'Run the test' ),
				'running' => $running && ! $stale,
				'steps'   => is_array( $e2e ) && ! $running ? ( $e2e['steps'] ?? array() ) : array(),
			) );
		return $out;
	}

	/** Memory used so far by this request vs. the limit, in MB. Tight = less than 16 MB or 12% left. */
	public static function memory() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$used  = memory_get_usage();
		if ( $limit <= 0 ) {
			return array( 'used' => round( $used / 1048576 ), 'limit' => 0, 'tight' => false );
		}
		$left = $limit - $used;
		return array( 'used' => (int) round( $used / 1048576 ), 'limit' => (int) round( $limit / 1048576 ), 'tight' => $left < 16 * 1048576 || $left < $limit * 0.12 );
	}

	/** The whole-way test passed in the last 30 days (it sends a real reply). */
	private static function e2e_ok() {
		$e = get_option( self::E2E );
		return is_array( $e ) && ! empty( $e['ok'] ) && (int) $e['at'] > time() - 30 * DAY_IN_SECONDS;
	}

	/** Is Action Scheduler running our jobs? */
	public static function jobs() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array( 'status' => 'issue', 'text' => 'The job queue is missing.', 'problem' => 'Action Scheduler did not load.' );
		}
		$late = as_get_scheduled_actions( array( 'group' => Queue::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'date' => gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ), 'date_compare' => '<=', 'per_page' => 1 ), 'ids' );
		if ( $late ) {
			return array(
				'status'  => 'issue',
				'text'    => 'Jobs check the mailbox, wake snoozed conversations and close old ones.',
				'problem' => 'Jobs are waiting longer than 15 minutes. WordPress only runs them when someone visits the site, or WP-Cron is turned off here. Fix it once with a server cron job (steps below): it calls a secret address every minute.',
				'cron'    => array( 'url' => Queue::cron_url(), 'command' => Queue::cron_command() ),
			);
		}
		$done = as_get_scheduled_actions( array( 'hook' => 'mellodesk_tick', 'group' => Queue::GROUP, 'status' => \ActionScheduler_Store::STATUS_COMPLETE, 'per_page' => 1, 'orderby' => 'date', 'order' => 'DESC' ), 'ids' );
		return array( 'status' => 'ok', 'text' => $done ? 'Jobs run on time.' : 'Jobs are scheduled; the first ones run within a minute.', 'problem' => '' );
	}

	/* ---------- Good to have ---------- */

	private static function optional() {
		global $wpdb;
		$out   = array();
		$out[] = self::item( 'widget', 'optional', Settings::get( 'widget_enabled', 1 ) ? 'ok' : 'todo', 'Help widget on your site', 'A help button in the corner: search answers, send a message or chat.', array( 'label' => 'Widget settings', 'to' => '/settings/widget' ) );
		$out[] = self::item( 'hours', 'optional', Settings::get( 'hours_enabled', 0 ) ? 'ok' : 'todo', 'Office hours', 'Customers see when you are back, and auto replies say so (time zone: ' . wp_timezone_string() . ').', array( 'label' => 'Set office hours', 'to' => '/settings/hours' ) );
		$out[] = self::item( 'auto_reply', 'optional', Settings::get( 'auto_reply', 1 ) ? 'ok' : 'todo', 'Auto reply', 'Customers get a "we got your message" email right away.', array( 'label' => 'Auto reply', 'to' => '/settings/auto-reply' ) );
		$team  = count( Support\Router::team() );
		$out[] = self::item( 'team', 'optional', $team > 1 ? 'ok' : 'todo', 'Your team', $team > 1 ? $team . ' people answer support.' : 'Add teammates and choose who gets new conversations.', array( 'label' => 'Team', 'to' => '/settings/team' ) );
		$design = (array) Settings::get( 'email_design', array() );
		$branded = ! empty( $design['logo'] ) || (string) get_option( 'woocommerce_email_header_image', '' ) !== '';
		$out[] = self::item( 'email_design', 'optional', $branded ? 'ok' : 'todo', 'Logo on your emails', 'Your logo on replies makes them look trusted.', array( 'label' => 'Email design', 'to' => '/settings/email-design' ) );
		$docs  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'published' AND visibility = 'public'", $wpdb->prefix . 'mellodesk_kb_articles' ) );
		$out[] = self::item( 'docs', 'optional', $docs >= 3 ? 'ok' : 'todo', 'Help articles', $docs >= 3 ? $docs . ' public articles answer common questions.' : 'Write at least 3 answers to common questions; many customers then never need to write (' . $docs . ' so far).', array( 'label' => 'Write an article', 'to' => '/docs/new' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			$out[] = self::item( 'woo', 'optional', Settings::get( 'woo_sync', 1 ) ? 'ok' : 'todo', 'WooCommerce orders', 'Orders show next to each conversation and customers can track them.', array( 'label' => 'WooCommerce', 'to' => '/settings/woo' ) );
		}
		$pid   = (int) get_option( 'wp_page_for_privacy_policy', 0 );
		$text  = $pid ? (string) get_post_field( 'post_content', $pid ) : '';
		$out[] = self::item( 'privacy', 'optional', $pid && ( stripos( $text, 'chat' ) !== false && stripos( $text, 'support' ) !== false ) ? 'ok' : 'todo', 'Privacy policy', 'Mention support messages and chat in your privacy policy. WordPress has suggested text from Mello under Settings → Privacy.', array( 'label' => 'Open privacy settings', 'href' => admin_url( 'options-privacy.php' ) ) );
		return $out;
	}

	public static function skip( $key, $skip = true ) {
		$list = (array) get_option( self::SKIPPED, array() );
		$list = $skip ? array_values( array_unique( array_merge( $list, array( sanitize_key( $key ) ) ) ) ) : array_values( array_diff( $list, array( $key ) ) );
		update_option( self::SKIPPED, $list, false );
		self::flush();
	}

	/* ---------- Tests ---------- */

	/** Send a test email through the support channel to the person running the test. */
	public static function send_test( $to ) {
		try {
			Mailer::send( array(
				'to'        => $to,
				'from'      => Settings::get( 'support_from_email' ),
				'from_name' => Settings::get( 'support_from_name' ),
				'subject'   => 'Mello test email',
				'html'      => '<p>It works! Replies to your customers will look like this.</p>',
				'text'      => 'It works! Replies to your customers will look like this.',
				'layout'    => 'customer',
			), 'support' );
			$r = array( 'ok' => true, 'at' => time(), 'error' => '' );
		} catch ( \Throwable $e ) {
			Log::warning( 'setup', 'Test email failed: ' . $e->getMessage() );
			$r = array( 'ok' => false, 'at' => time(), 'error' => $e->getMessage() );
		}
		update_option( self::SENDTEST, $r, false );
		self::flush();
		return $r;
	}

	/** Queue the whole-way test; the result lands in the E2E option. */
	public static function roundtrip_start( $to ) {
		update_option( self::E2E, array( 'running' => 1, 'at' => time(), 'ok' => false, 'error' => '', 'steps' => array() ), false );
		self::flush();
		Queue::now( 'mellodesk_setup_roundtrip', array( (string) $to, get_current_user_id() ) );
	}

	/** The background job. */
	public static function roundtrip_job( $to, $user_id = 0 ) {
		if ( $user_id ) {
			wp_set_current_user( (int) $user_id );
		}
		return self::roundtrip( $to );
	}

	/**
	 * A ticket goes in through the form, gets a reply, and the reply email is checked.
	 * The test conversation is deleted afterwards.
	 */
	public static function roundtrip( $to ) {
		$steps = array();
		$ok    = false;
		$error = '';
		$tid   = 0;
		Desk::$quiet = true; // the test ticket assigns nobody, sends no auto reply and notifies nobody
		try {
			$r = Form::submit( array( 'email' => $to, 'name' => 'Mello test', 'subject' => 'Mello test ticket', 'message' => 'This is a test from Quick setup. It is deleted when the test ends.' ), array(), 'test' );
			$tid = (int) $r['ticket_id'];
			$t   = Tickets::get( $tid );
			$steps[] = array( 'label' => 'The form made a ticket', 'ok' => (bool) $t );
			if ( ! $t ) {
				throw new \RuntimeException( 'The form did not create a ticket.' );
			}
			$steps[] = array( 'label' => 'It is in the inbox', 'ok' => $t->status === 'open' );
			$uid = get_current_user_id();
			Desk::reply( $t, 'This is a test reply from Mello Quick setup. You can ignore it.', $uid, 'closed' );
			$m = Tickets::last_message( $tid, array( 'reply' ) );
			$sent = $m && in_array( $m->delivery, array( 'sent', 'queued' ), true );
			$steps[] = array( 'label' => 'The reply email went out', 'ok' => $sent );
			if ( ! $sent ) {
				throw new \RuntimeException( $m && $m->error ? 'The reply could not be sent: ' . $m->error : 'The reply could not be sent.' );
			}
			$ok = true;
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
			Log::warning( 'setup', 'Email round-trip test failed: ' . $error );
		}
		Desk::$quiet = false;
		if ( $tid ) {
			Privacy::delete_ticket( $tid );
		}
		$res = array( 'ok' => $ok, 'at' => time(), 'error' => $error, 'steps' => $steps );
		update_option( self::E2E, $res, false );
		self::flush();
		return $res;
	}
}
