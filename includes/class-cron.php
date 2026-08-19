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
	 * Fire `econur_reminder_due` for every pending reminder that has come due.
	 *
	 * Two deliberate properties:
	 *
	 * 1. `due_before` (not `due_on`) — WP-Cron is traffic-triggered and routinely
	 *    misses a day on a quiet site. Matching the exact date meant anything due
	 *    on a missed day was skipped FOREVER. Sweeping everything up to today makes
	 *    the job self-healing: a reminder stays in the worklist from the day it
	 *    comes due until a crew member closes it.
	 * 2. `not_notified` + `mark_notified()` — the hook fires exactly once per
	 *    reminder. Without it, re-running the cron on the same day would re-fire,
	 *    and a future auto-sender would message the same customer repeatedly.
	 *
	 * Closing a reminder is a human action (Mark Sent / Dismiss); the cron never
	 * closes anything.
	 */
	public function run() {
		$due = $this->repo->query(
			array(
				'status'       => 'pending',
				'due_before'   => current_time( 'Y-m-d' ),
				'not_notified' => true,
				'limit'        => 500,
			)
		);

		foreach ( $due as $row ) {
			/**
			 * Fires once, the first time a reminder is found due. A paid WhatsApp
			 * Business API integration can hook this to auto-send. (upgrade path)
			 *
			 * @param object $row Reminder row.
			 */
			do_action( 'econur_reminder_due', $row );

			$this->repo->mark_notified( $row->id );
		}
	}
}
