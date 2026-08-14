<?php
/**
 * Daily cron: flag reminders that come due today and fire the integration hook.
 *
 * The cron does NOT send anything (WordPress can't send WhatsApp natively) — it
 * surfaces due reminders in the admin worklist and fires `econur_reminder_due`
 * so a real WhatsApp Business API integration can be wired in later without
 * touching this core logic. (spec §7.1)
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cron handler.
 */
class Econur_CRM_Cron {

	/** @var Econur_CRM_Reminder_Repository */
	private $repo;

	public function __construct( $repo ) {
		$this->repo = $repo;
		add_action( ECONUR_CRM_CRON_HOOK, array( $this, 'run' ) );
	}

	/**
	 * Fire `econur_reminder_due` for each pending reminder due today.
	 */
	public function run() {
		$today = current_time( 'Y-m-d' );
		$due   = $this->repo->query(
			array(
				'status' => 'pending',
				'due_on' => $today,
				'limit'  => 500,
			)
		);

		foreach ( $due as $row ) {
			/**
			 * Fires once per reminder on the day it becomes due. A paid WhatsApp
			 * Business API integration can hook this to auto-send. (upgrade path)
			 *
			 * @param object $row Reminder row.
			 */
			do_action( 'econur_reminder_due', $row );
		}
	}
}
