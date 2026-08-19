<?php
/**
 * Main plugin loader — requires the feature classes and wires their hooks.
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Econur CRM loader (singleton).
 */
final class Econur_CRM {

	/** @var Econur_CRM|null */
	private static $instance = null;

	/** @var Econur_CRM_Reminder_Repository */
	public $repo;

	/** @var Econur_CRM_WhatsApp */
	public $whatsapp;

	/** @var Econur_CRM_Reminders */
	public $reminders;

	/** @var Econur_CRM_Customers */
	public $customers;

	/** @var Econur_CRM_Value_Ladder */
	public $value_ladder;

	/** @var Econur_CRM_Reference_Field */
	public $reference_field;

	/** @var Econur_CRM_Checkout_Phone */
	public $checkout_phone;

	/**
	 * @return Econur_CRM
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	/**
	 * Load classes and register hooks.
	 */
	private function boot() {
		$dir = ECONUR_CRM_PATH . 'includes/';
		require_once $dir . 'class-reminder-repository.php';
		require_once $dir . 'class-whatsapp.php';
		require_once $dir . 'class-reminders.php';
		require_once $dir . 'class-customers.php';
		require_once $dir . 'class-cron.php';
		require_once $dir . 'class-value-ladder.php';
		require_once $dir . 'class-reference-field.php';
		require_once $dir . 'class-checkout-phone.php';

		$this->repo         = new Econur_CRM_Reminder_Repository();
		$this->whatsapp     = new Econur_CRM_WhatsApp();
		$this->reminders    = new Econur_CRM_Reminders( $this->repo, $this->whatsapp );
		$this->customers    = new Econur_CRM_Customers();
		$this->value_ladder = new Econur_CRM_Value_Ladder();

		$this->reference_field = new Econur_CRM_Reference_Field();
		$this->checkout_phone  = new Econur_CRM_Checkout_Phone();

		new Econur_CRM_Cron( $this->repo );
		$this->reminders->hooks();
		$this->value_ladder->hooks();
		$this->reference_field->hooks();
		$this->checkout_phone->hooks();

		// Enrich the WooCommerce orders list with a "repeat customer" column.
		add_action( 'admin_init', array( $this, 'maybe_upgrade_db' ) );

		if ( is_admin() ) {
			require_once $dir . 'admin/class-admin-menu.php';
			new Econur_CRM_Admin_Menu( $this->repo, $this->customers, $this->whatsapp, $this->value_ladder );
		}
	}

	/**
	 * Run dbDelta again if the stored DB version is behind (future migrations).
	 */
	public function maybe_upgrade_db() {
		if ( get_option( 'econur_crm_db_version' ) !== ECONUR_CRM_DB_VERSION ) {
			require_once ECONUR_CRM_PATH . 'includes/class-econur-crm-activator.php';
			Econur_CRM_Activator::create_reminders_table();
			update_option( 'econur_crm_db_version', ECONUR_CRM_DB_VERSION );
		}
	}
}

/**
 * Convenience accessor.
 *
 * @return Econur_CRM
 */
function econur_crm() {
	return Econur_CRM::instance();
}
