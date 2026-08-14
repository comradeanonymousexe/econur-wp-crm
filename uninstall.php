<?php
/**
 * Uninstall — the ONLY place CRM data is torn down (deactivation preserves it).
 *
 * @package Econur_CRM
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$table = $wpdb->prefix . 'econur_reminders';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

delete_option( 'econur_crm_db_version' );
delete_option( 'econur_offer_rules' );

wp_clear_scheduled_hook( 'econur_crm_daily_cron' );
