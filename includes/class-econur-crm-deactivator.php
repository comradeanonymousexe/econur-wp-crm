<?php
/**
 * Fired on plugin deactivation: clears the scheduled cron. All CRM data is
 * preserved — table teardown happens only via uninstall.php.
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deactivator.
 */
class Econur_CRM_Deactivator {

	/**
	 * Unschedule the daily reminder cron.
	 */
	public static function deactivate() {
		$timestamp = wp_next_scheduled( ECONUR_CRM_CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, ECONUR_CRM_CRON_HOOK );
		}
		wp_clear_scheduled_hook( ECONUR_CRM_CRON_HOOK );
	}
}
