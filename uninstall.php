<?php
/**
 * Runs when the plugin is deleted from Plugins → Delete (not on deactivate).
 *
 * By default MelloDesk keeps its data (conversations, customers, articles, settings, the Support
 * agent role), so deleting and installing the plugin again to "fix" something never loses anything.
 * Only when the owner turned on Settings → Tools → "Delete all MelloDesk data when the plugin is
 * deleted" (setting `delete_data_on_uninstall`) is everything removed: tables, options, roles, user
 * settings and private files. Background jobs are always removed, because their code is gone.
 * On a multisite network each site decides for itself.
 *
 * @package MelloDesk
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Load the bundled Action Scheduler when no other plugin did (it supports running from uninstall.php).
$mellodesk_own_as = ! class_exists( 'ActionScheduler', false );
if ( $mellodesk_own_as && file_exists( __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
}

// Closures, not named functions: nothing global is declared, and the file can run more than once (tests).

/** Did the owner of the current site ask for all data to go with the plugin? */
$mellodesk_deletes_data = function () {
	$settings = get_option( 'mellodesk_settings' );
	return is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );
};

/** Remove every Mello job, and drop Action Scheduler's tables only when nothing else uses them. */
$mellodesk_remove_jobs = function ( $own_as ) {
	global $wpdb;
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'mellodesk' );
		foreach ( array( 'mellodesk_tick', 'mellodesk_hourly', 'mellodesk_event', 'mellodesk_import', 'mellodesk_woo_backfill', 'mellodesk_mailbox_fetch' ) as $mellodesk_hook ) {
			as_unschedule_all_actions( $mellodesk_hook );
		}
	}
	wp_clear_scheduled_hook( 'action_scheduler_run_queue', array( 'WP Cron' ) );
	$mellodesk_as_actions = $wpdb->prefix . 'actionscheduler_actions';
	if ( $own_as && ! class_exists( 'WooCommerce', false ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $mellodesk_as_actions ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes the plugin's own data once.
		// Other plugins' jobs must survive: keep the tables while any other active plugin has loaded Action
		// Scheduler (WooCommerce or another), or any other job is waiting in them.
		// (If another plugin uses Action Scheduler later, it creates the tables again.)
		$mellodesk_others = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE hook NOT LIKE %s AND hook NOT LIKE %s', $mellodesk_as_actions, $wpdb->esc_like( 'mellodesk_' ) . '%', $wpdb->esc_like( 'action_scheduler' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes the plugin's own data once.
		if ( ! $mellodesk_others ) {
			foreach ( array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs' ) as $mellodesk_as_table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $mellodesk_as_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall: removes the plugin's own data once.
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'action_scheduler' ) . '%', $wpdb->esc_like( 'schema-ActionScheduler' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes the plugin's own data once.
		}
	}
};

/** Every table, option, role, flag and private file of the current site. */
$mellodesk_remove_data = function () {
	global $wpdb;
	// Tables.
	$mellodesk_tables = array( 'contacts', 'tags', 'contact_tags', 'ticket_tags', 'activities', 'tickets', 'ticket_messages', 'kb_categories', 'kb_articles', 'kb_chunks', 'macros', 'notifications', 'imports' );
	foreach ( $mellodesk_tables as $mellodesk_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mellodesk_' . $mellodesk_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall: removes the plugin's own data once.
	}

	// Options and transients (every key starts with mellodesk_), one by one through delete_option() so a
	// persistent object cache (Redis, Memcached) forgets them too and a later install starts clean.
	$mellodesk_options = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'mellodesk_' ) . '%', $wpdb->esc_like( '_transient_mellodesk_' ) . '%', $wpdb->esc_like( '_transient_timeout_mellodesk_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes the plugin's own data once.
	foreach ( $mellodesk_options as $mellodesk_option ) {
		delete_option( $mellodesk_option );
	}

	// The "inline image" flag on media uploaded from the reply editor.
	delete_metadata( 'post', 0, '_mellodesk_inline', '', true );

	// Role and capabilities: from single users that were given them in Settings → Team (first, while the
	// role still exists), then from the roles.
	foreach ( array( 'administrator', 'shop_manager' ) as $mellodesk_role_name ) {
		$mellodesk_role = get_role( $mellodesk_role_name );
		if ( $mellodesk_role ) {
			$mellodesk_role->remove_cap( 'mellodesk_manage' );
			$mellodesk_role->remove_cap( 'mellodesk_support' );
		}
	}
	$mellodesk_users = get_users(
		array(
			'fields'     => 'ID',
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- runs once, when the plugin is deleted.
				array(
					'key'     => $wpdb->get_blog_prefix() . 'capabilities',
					'value'   => 'mellodesk_',
					'compare' => 'LIKE',
				),
			),
		)
	);
	foreach ( $mellodesk_users as $mellodesk_user_id ) {
		$mellodesk_user = new WP_User( (int) $mellodesk_user_id );
		$mellodesk_user->remove_cap( 'mellodesk_manage' );
		$mellodesk_user->remove_cap( 'mellodesk_support' );
		$mellodesk_user->remove_role( 'mellodesk_support_agent' );
		if ( ! $mellodesk_user->roles ) {
			$mellodesk_user->set_role( get_option( 'default_role', 'subscriber' ) ); // a person added as "Support agent" keeps a normal account
		}
	}
	remove_role( 'mellodesk_support_agent' );

	// Order flag "already counted in the customer's totals" (classic orders and HPOS order tables).
	delete_metadata( 'post', 0, '_mellodesk_counted', '', true );
	$mellodesk_hpos_meta = $wpdb->prefix . 'wc_orders_meta';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $mellodesk_hpos_meta ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes the plugin's own data once.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $mellodesk_hpos_meta, '_mellodesk_counted' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes the plugin's own data once.
	}

	// The plugin's folder in uploads: files sent in conversations and CSV imports (uploads/mellodesk/imports).
	$mellodesk_uploads = wp_upload_dir( null, false );
	foreach ( array( 'mellodesk' ) as $mellodesk_dir_name ) {
		$mellodesk_dir = trailingslashit( $mellodesk_uploads['basedir'] ) . $mellodesk_dir_name;
		if ( ! is_dir( $mellodesk_dir ) ) {
			continue;
		}
		$mellodesk_files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $mellodesk_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $mellodesk_files as $mellodesk_file ) {
			$mellodesk_file->isDir() ? rmdir( $mellodesk_file->getPathname() ) : wp_delete_file( $mellodesk_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- uninstall: removes the plugin's own folder in uploads.
		}
		rmdir( $mellodesk_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- uninstall: removes the plugin's own folder in uploads.
	}
};

$mellodesk_all_deleted = true;
foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $mellodesk_site ) {
	if ( $mellodesk_site ) {
		switch_to_blog( $mellodesk_site );
	}
	$mellodesk_remove_jobs( $mellodesk_own_as );
	if ( $mellodesk_deletes_data() ) {
		$mellodesk_remove_data();
	} else {
		$mellodesk_all_deleted = false;
	}
	if ( $mellodesk_site ) {
		restore_current_blog();
	}
}

// Per-user settings belong to the whole network: removed only when every site deleted its data.
if ( $mellodesk_all_deleted ) {
	foreach ( array( 'mellodesk_seen', 'mellodesk_status', 'mellodesk_email_notes', 'mellodesk_signature', 'mellodesk_fullscreen', 'mellodesk_setup_seen' ) as $mellodesk_meta ) {
		delete_metadata( 'user', 0, $mellodesk_meta, '', true );
	}
}
