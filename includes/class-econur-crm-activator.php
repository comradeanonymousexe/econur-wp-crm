<?php
/**
 * Fired on plugin activation: creates the reminders table via dbDelta and
 * schedules the daily reminder cron.
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activator.
 */
class Econur_CRM_Activator {

	/**
	 * Run all activation tasks.
	 */
	public static function activate() {
		self::create_reminders_table();
		self::schedule_cron();
		update_option( 'econur_crm_db_version', ECONUR_CRM_DB_VERSION );
	}

	/**
	 * Create {$wpdb->prefix}econur_reminders — the sole custom table (spec §7.1).
	 *
	 * Columns mirror the client's exact reminder spec. Customer identity lives
	 * on `customer_phone` (indexed) rather than a customers table. `due_date`
	 * and `status` are indexed because the daily cron and the admin worklist
	 * filter on them constantly. The (order_item_id, reminder_type) key lets
	 * reminder generation stay idempotent across repeated status transitions.
	 *
	 * dbDelta is whitespace/format-sensitive (two spaces before PRIMARY KEY,
	 * one column per line, lower-cased types). Do not "tidy" the SQL below.
	 */
	public static function create_reminders_table() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'econur_reminders';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  customer_name varchar(191) NOT NULL DEFAULT '',
  customer_phone varchar(32) NOT NULL DEFAULT '',
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  variation_weight varchar(20) NOT NULL DEFAULT '',
  purchase_date date DEFAULT NULL,
  reminder_type varchar(20) NOT NULL DEFAULT 'custom',
  due_date date DEFAULT NULL,
  status varchar(12) NOT NULL DEFAULT 'pending',
  whatsapp_link text NULL,
  created_at datetime DEFAULT NULL,
  notified_at datetime DEFAULT NULL,
  sent_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY customer_phone (customer_phone),
  KEY due_date (due_date),
  KEY status (status),
  KEY order_id (order_id),
  KEY status_due (status,due_date),
  KEY order_item_type (order_item_id,reminder_type)
) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Schedule the once-daily cron that flags due reminders and fires the
	 * `econur_reminder_due` integration hook documented in BUILD_NOTES.md.
	 */
	public static function schedule_cron() {
		if ( ! wp_next_scheduled( ECONUR_CRM_CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', ECONUR_CRM_CRON_HOOK );
		}
	}
}
