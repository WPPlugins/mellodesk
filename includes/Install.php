<?php
namespace MelloDesk;

defined( 'ABSPATH' ) || exit;

/** Tables, roles and defaults. Safe to run again (dbDelta only adds what is missing). */
class Install {

	public static function activate() {
		self::tables();
		Support\MessageSearch::ensure_index(); // FULLTEXT on message text: not in tables(), so dbDelta never builds it inside a page load
		self::roles();
		Settings::defaults();
		self::number_tickets();
		update_option( 'mellodesk_db_version', MELLODESK_DB_VERSION );
		if ( self::schema_ok() ) {
			update_option( 'mellodesk_schema_ok', MELLODESK_DB_VERSION );
		}
		if ( ! get_option( 'mellodesk_secret' ) ) {
			add_option( 'mellodesk_secret', wp_generate_password( 64, true, true ), '', false );
		}
		if ( ! get_option( 'mellodesk_installed_at' ) ) {
			add_option( 'mellodesk_installed_at', time() );
		}
		if ( ! get_option( 'mellodesk_starter' ) ) {
			add_option( 'mellodesk_starter', time() );
			self::starter_content();
		}
		if ( ! get_option( 'mellodesk_support_page_tried' ) ) {
			add_option( 'mellodesk_support_page_tried', time() );
			Support\Form::maybe_create_page(); // only when the site has no support page of its own
		}
		update_option( 'mellodesk_flush_rewrite', 1 );
		delete_transient( 'mellodesk_recurring_ok' );
		delete_option( Knowledge\Index::OPTION ); // new tables or chunk format: the next search re-reads everything
	}

	/** Support tickets and chats are numbered separately (#1, #2… each). Gives numbers to any that have none. */
	public static function number_tickets() {
		global $wpdb;
		$t = Db::t( 'tickets' );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET is_chat = 1 WHERE channel = 'chat' AND is_chat = 0", $t ) );
		foreach ( array( 0, 1 ) as $chat ) {
			$max = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(number) FROM %i WHERE is_chat = %d', $t, $chat ) );
			$wpdb->query( $wpdb->prepare( 'SET @n := %d', $max ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET number = (@n := @n + 1) WHERE is_chat = %d AND number IS NULL ORDER BY id', $t, $chat ) );
		}
	}

	public static function deactivate() {
		Queue::unschedule_all();
		// Our copy of Action Scheduler leaves with us, together with the "every minute" schedule it adds.
		// Clear its WP-Cron event so cron does not try to reschedule it; another plugin that uses
		// Action Scheduler (WooCommerce) adds it back on its next load.
		wp_clear_scheduled_hook( 'action_scheduler_run_queue', array( 'WP Cron' ) );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'mellodesk_version' ) !== MELLODESK_VERSION ) {
			update_option( 'mellodesk_version', MELLODESK_VERSION );
			update_option( 'mellodesk_flush_rewrite', 1 ); // a new version may change addresses (e.g. 1.1.0: /support is a page, not an endpoint)
		}
		if ( get_option( 'mellodesk_db_version' ) !== MELLODESK_DB_VERSION ) {
			self::activate();
			return;
		}
		// An upload that replaces the plugin can run part of the upgrade with old cached code
		// (opcache), leaving the version number set but new tables missing. Check, at most every 10 minutes.
		if ( get_option( 'mellodesk_schema_ok' ) !== MELLODESK_DB_VERSION && ! get_transient( 'mellodesk_schema_check' ) ) {
			set_transient( 'mellodesk_schema_check', 1, 10 * MINUTE_IN_SECONDS );
			self::activate();
		}
	}

	/** The newest tables and columns are there. */
	public static function schema_ok() {
		global $wpdb;
		foreach ( array( 'notifications' => 'link', 'macros' => 'category', 'tickets' => 'customer_user_id', 'ticket_messages' => 'cc', 'kb_chunks' => 'hash' ) as $table => $column ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', Db::t( $table ), $column ) ) ) {
				return false;
			}
		}
		return true;
	}

	public static function tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'mellodesk_';

		$sql = array();

		$sql[] = "CREATE TABLE {$p}contacts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			first_name varchar(100) NULL,
			last_name varchar(100) NULL,
			phone varchar(50) NULL,
			company varchar(150) NULL,
			job_title varchar(150) NULL,
			website varchar(190) NULL,
			city varchar(100) NULL,
			country varchar(100) NULL,
			status varchar(20) NOT NULL DEFAULT 'subscribed',
			source varchar(50) NULL,
			wp_user_id bigint(20) unsigned NULL,
			custom_fields longtext NULL,
			total_spent decimal(14,2) NOT NULL DEFAULT 0,
			orders_count int(10) unsigned NOT NULL DEFAULT 0,
			first_order_at datetime NULL,
			last_order_at datetime NULL,
			last_seen_at datetime NULL,
			conversations_count int(10) unsigned NOT NULL DEFAULT 0,
			happiness tinyint(3) NULL,
			vip tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY last_order_at (last_order_at),
			KEY wp_user_id (wp_user_id),
			KEY created_at (created_at)
		) $c;";

		$sql[] = "CREATE TABLE {$p}tags (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(100) NOT NULL,
			color varchar(20) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY name (name)
		) $c;";

		$sql[] = "CREATE TABLE {$p}contact_tags (
			contact_id bigint(20) unsigned NOT NULL,
			tag_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (contact_id,tag_id),
			KEY tag_id (tag_id)
		) $c;";

		$sql[] = "CREATE TABLE {$p}ticket_tags (
			ticket_id bigint(20) unsigned NOT NULL,
			tag_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (ticket_id,tag_id),
			KEY tag_id (tag_id)
		) $c;";

		$sql[] = "CREATE TABLE {$p}activities (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			contact_id bigint(20) unsigned NOT NULL,
			type varchar(30) NOT NULL,
			title varchar(255) NOT NULL,
			meta text NULL,
			user_id bigint(20) unsigned NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY contact_id (contact_id,created_at)
		) $c;";

		$sql[] = "CREATE TABLE {$p}tickets (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token varchar(32) NOT NULL,
			subject varchar(190) NOT NULL,
			email varchar(190) NOT NULL,
			name varchar(150) NULL,
			contact_id bigint(20) unsigned NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			priority varchar(10) NOT NULL DEFAULT 'normal',
			category varchar(30) NULL,
			mood varchar(10) NULL,
			channel varchar(20) NOT NULL DEFAULT 'email',
			order_ref varchar(100) NULL,
			cc text NULL,
			assignee_id bigint(20) unsigned NULL,
			custom_fields longtext NULL,
			preview varchar(255) NULL,
			last_by varchar(10) NULL,
			ai_state varchar(20) NULL,
			ai_note varchar(190) NULL,
			ai_replies tinyint(3) unsigned NOT NULL DEFAULT 0,
			summary text NULL,
			snoozed_until datetime NULL,
			snooze_unless_reply tinyint(1) NOT NULL DEFAULT 1,
			is_chat tinyint(1) NOT NULL DEFAULT 0,
			number int(10) unsigned NULL,
			chat_state varchar(10) NULL,
			visitor_seen_at datetime NULL,
			page_url varchar(255) NULL,
			identity varchar(10) NULL,
			first_response_due_at datetime NULL,
			due_at datetime NULL,
			first_responded_at datetime NULL,
			last_customer_at datetime NULL,
			last_reply_at datetime NULL,
			last_activity_at datetime NULL,
			closed_at datetime NULL,
			sla_alerted_at datetime NULL,
			merged_into bigint(20) unsigned NULL,
			customer_user_id bigint(20) unsigned NULL,
			csat varchar(10) NULL,
			csat_comment text NULL,
			csat_at datetime NULL,
			file_check varchar(20) NULL,
			ai_files text NULL,
			reopen_count smallint(5) unsigned NOT NULL DEFAULT 0,
			choice varchar(120) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY status (status),
			KEY customer_user_id (customer_user_id),
			KEY activity (status,last_activity_at),
			KEY last_activity_at (last_activity_at),
			UNIQUE KEY number (is_chat,number),
			KEY email (email),
			KEY contact_id (contact_id),
			KEY assignee_id (assignee_id),
			KEY channel (channel,chat_state)
		) $c;";

		$sql[] = "CREATE TABLE {$p}ticket_messages (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ticket_id bigint(20) unsigned NOT NULL,
			kind varchar(10) NOT NULL,
			body longtext NOT NULL,
			user_id bigint(20) unsigned NULL,
			confidence tinyint(3) unsigned NULL,
			sources text NULL,
			attachments text NULL,
			message_id varchar(250) NULL,
			delivery varchar(10) NULL,
			format varchar(8) NULL,
			cc text NULL,
			error varchar(255) NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY ticket_id (ticket_id),
			KEY message_id (message_id(190))
		) $c;";

		$sql[] = "CREATE TABLE {$p}kb_categories (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(150) NOT NULL,
			slug varchar(160) NOT NULL,
			description text NULL,
			sort int(10) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug)
		) $c;";

		$sql[] = "CREATE TABLE {$p}kb_articles (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(190) NOT NULL,
			slug varchar(200) NULL,
			body longtext NOT NULL,
			category_id bigint(20) unsigned NULL,
			status varchar(20) NOT NULL DEFAULT 'published',
			visibility varchar(10) NOT NULL DEFAULT 'public',
			used_count int(10) unsigned NOT NULL DEFAULT 0,
			views int(10) unsigned NOT NULL DEFAULT 0,
			helpful_yes int(10) unsigned NOT NULL DEFAULT 0,
			helpful_no int(10) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY slug (slug),
			KEY category_id (category_id)
		) $c;";

		// Knowledge index (MEL-22): help center articles and saved replies cut into pieces; see Knowledge\Index.
		$sql[] = "CREATE TABLE {$p}kb_chunks (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(20) NOT NULL,
			source_id bigint(20) unsigned NOT NULL,
			part smallint(5) unsigned NOT NULL DEFAULT 0,
			title varchar(250) NOT NULL DEFAULT '',
			heading varchar(250) NOT NULL DEFAULT '',
			body text NOT NULL,
			is_public tinyint(1) NOT NULL DEFAULT 0,
			hash char(32) NOT NULL DEFAULT '',
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY source (source,source_id)
		) $c;";

		$sql[] = "CREATE TABLE {$p}macros (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(150) NOT NULL,
			body text NOT NULL,
			format varchar(10) NOT NULL DEFAULT '',
			category varchar(60) NOT NULL DEFAULT '',
			used_count int(10) unsigned NOT NULL DEFAULT 0,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY category (category)
		) $c;";




		$sql[] = "CREATE TABLE {$p}notifications (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			ticket_id bigint(20) unsigned NULL,
			text varchar(255) NOT NULL,
			link varchar(120) NULL,
			read_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_unread (user_id,read_at)
		) $c;";

		$sql[] = "CREATE TABLE {$p}imports (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			file varchar(255) NOT NULL,
			mapping text NULL,
			list_id bigint(20) unsigned NULL,
			tag varchar(100) NULL,
			status_for_new varchar(20) NOT NULL DEFAULT 'subscribed',
			offset_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			rows_done int(10) unsigned NOT NULL DEFAULT 0,
			created int(10) unsigned NOT NULL DEFAULT 0,
			updated int(10) unsigned NOT NULL DEFAULT 0,
			skipped int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'queued',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) $c;";









		foreach ( $sql as $q ) {
			dbDelta( $q );
		}
	}

	/** 1.x had email marketing. 2.0 is support + CRM: drop those tables and map old ticket states. */
	public static function roles() {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array( 'mellodesk_manage', 'mellodesk_support' ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		$shop = get_role( 'shop_manager' );
		if ( $shop ) {
			$shop->add_cap( 'mellodesk_support' );
		}
		if ( ! get_role( 'mellodesk_support_agent' ) ) {
			add_role( 'mellodesk_support_agent', 'Support agent', array( 'read' => true, 'mellodesk_support' => true, 'upload_files' => true ) );
		}
	}

	/** Saved replies and a docs category with two draft articles. */
	private static function starter_content() {
		global $wpdb;
		$now = Db::now();
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( 'macros' ) ) ) ) {
			$m = Db::t( 'macros' );
			$wpdb->insert( $m, array( 'title' => 'Where is my order?', 'category' => 'Orders', 'format' => 'html', 'body' => '<p>Hi {{first_name}},</p><p>I checked order {{order}} for you: it is <strong>{{order_status}}</strong> right now.</p><p><a class="mellodesk-btn" href="{{tracking_link}}">Track my parcel</a></p><p>If it has not arrived in a few days, just reply here and I will chase it up.</p>' ) );
			$wpdb->insert( $m, array( 'title' => 'Ask for a photo of the damage', 'category' => 'Returns & damage', 'format' => 'html', 'body' => '<p>Hi {{first_name}},</p><p>I am so sorry it arrived like this. Could you send a photo of the item and the box? Then I can send a replacement or a refund right away.</p>' ) );
			$wpdb->insert( $m, array( 'title' => 'Refund is on the way', 'category' => 'Refunds', 'format' => 'html', 'body' => '<p>Hi {{first_name}},</p><p>Your refund of {{order_total}} for order {{order}} is on its way. Banks usually take 3–5 working days to show it.</p><p>Anything else I can help with?</p>' ) );
			$wpdb->insert( $m, array( 'title' => 'Ask for a screenshot', 'category' => 'General', 'body' => "Could you send a screenshot of what you see? It helps me find the problem faster." ) );
		}
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( 'kb_categories' ) ) ) ) {
			$wpdb->insert( Db::t( 'kb_categories' ), array( 'name' => 'Orders & shipping', 'slug' => 'orders-shipping', 'description' => 'Delivery times, tracking and returns.', 'created_at' => $now ) );
			$cat = (int) $wpdb->insert_id;
			if ( ! (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Db::t( 'kb_articles' ) ) ) ) {
				$wpdb->insert( Db::t( 'kb_articles' ), array(
					'title' => 'How long does shipping take?', 'slug' => 'how-long-does-shipping-take', 'category_id' => $cat,
					'body'  => "Edit this article with your real shipping times.\n\nExample: Orders ship within 1 business day. Delivery takes 3–5 business days inside the country. You get a tracking link by email when the order ships.",
					'status' => 'draft', 'created_at' => $now, 'updated_at' => $now,
				) );
				$wpdb->insert( Db::t( 'kb_articles' ), array(
					'title' => 'Refund policy', 'slug' => 'refund-policy', 'category_id' => $cat,
					'body'  => "Edit this article with your real policy.\n\nExample: You can ask for a full refund within 14 days of purchase. Refunds always go to a person on the team, who replies within one business day.",
					'status' => 'draft', 'created_at' => $now, 'updated_at' => $now,
				) );
			}
		}
	}
}
