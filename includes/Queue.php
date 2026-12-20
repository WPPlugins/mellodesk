<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/**
 * Background work through Action Scheduler (the same queue WooCommerce uses).
 * Every job is small: one AI answer, one import chunk, one hourly sweep.
 */
class Queue {

	const GROUP = 'mellodesk';

	public static function hooks() {
		add_action( 'mellodesk_tick', array( __CLASS__, 'tick' ) );
		add_action( 'mellodesk_hourly', array( __CLASS__, 'hourly' ) );
		add_action( 'mellodesk_import', array( 'MelloDesk\\Crm\\Import', 'run' ) );
		add_action( 'mellodesk_woo_backfill', array( 'MelloDesk\\Crm\\Woo', 'backfill' ) );
		add_action( 'mellodesk_setup_roundtrip', array( 'MelloDesk\\Setup', 'roundtrip_job' ), 10, 2 );
		add_action( Support\MessageSearch::JOB, array( 'MelloDesk\\Support\\MessageSearch', 'build_index' ) );
		add_action( 'init', array( __CLASS__, 'ensure_recurring' ), 20 );
	}

	/** Every minute: wake snoozed conversations, end chats whose visitor left. */
	public static function tick() {
		Support\Desk::wake_snoozed();
		Support\Chat::sweep();
		Crm\Woo::maybe_backfill();
		Mail\Mailbox::tick();
	}

	public static function hourly() {
		Support\Desk::close_pending();
		Mail\Health::hourly();
		Crm\Import::cleanup();
		Support\MessageSearch::ensure_index(); // a site whose index could not be made yet tries again (once a day)
	}

	public static function now( $hook, array $args = array() ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			return as_enqueue_async_action( $hook, $args, self::GROUP );
		}
		return wp_schedule_single_event( time(), $hook, $args );
	}

	public static function later( $seconds, $hook, array $args = array() ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return as_schedule_single_action( time() + max( 1, (int) $seconds ), $hook, $args, self::GROUP );
		}
		return wp_schedule_single_event( time() + max( 1, (int) $seconds ), $hook, $args );
	}

	public static function pending( $hook, array $args = array() ) {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return as_has_scheduled_action( $hook, $args, self::GROUP );
		}
		return (bool) wp_next_scheduled( $hook, $args );
	}

	/** Run our jobs that are due now (most $limit), for "Run now" and the server cron address. Returns how many ran. */
	public static function run_due( $context, $limit = 25 ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) ) {
			return 0;
		}
		self::schedule_recurring(); // a site whose jobs were lost gets them back here
		$ids = as_get_scheduled_actions(
			array(
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => gmdate( 'Y-m-d H:i:s' ),
				'date_compare' => '<=',
				'per_page'     => $limit,
			),
			'ids'
		);
		foreach ( $ids as $id ) {
			\ActionScheduler::runner()->process_action( (int) $id, $context );
		}
		return count( $ids );
	}

	/**
	 * Secret address a server cron job (or an online cron service) calls every minute, for sites
	 * where WP-Cron is off or the site has too few visitors to run it (MEL-124).
	 */
	public static function cron_url() {
		return rest_url( 'mellodesk/v1/cron/' . Db::sign( 'cron', 24 ) );
	}

	/** The line to paste into cPanel / hPanel / any Linux crontab. */
	public static function cron_command() {
		return '* * * * * wget -q -O /dev/null "' . self::cron_url() . '" >/dev/null 2>&1';
	}

	public static function ensure_recurring() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		// Checked at most every 10 minutes, so normal page loads stay fast.
		if ( get_transient( 'mellodesk_recurring_ok' ) ) {
			return;
		}
		self::schedule_recurring();
		set_transient( 'mellodesk_recurring_ok', 1, 10 * MINUTE_IN_SECONDS );
	}

	public static function schedule_recurring() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'mellodesk_tick', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, 60, 'mellodesk_tick', array(), self::GROUP );
		}
		if ( ! as_has_scheduled_action( 'mellodesk_hourly', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + 300, HOUR_IN_SECONDS, 'mellodesk_hourly', array(), self::GROUP );
		}
	}

	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'mellodesk_tick', array(), self::GROUP );
			as_unschedule_all_actions( 'mellodesk_hourly', array(), self::GROUP );
		}
		delete_transient( 'mellodesk_recurring_ok' );
	}
}
