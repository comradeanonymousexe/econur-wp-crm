<?php
/**
 * Plugin Name:       Econur CRM
 * Plugin URI:        https://salesfind.org
 * Description:        Order-driven repurchase & special-date reminder engine plus a unified (by-phone) customer view for Econur. Theme-independent by design: this plugin owns all CRM data and cron jobs so the business logic survives a future theme redesign. (Master Prompt §5, §7)
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Salesfind Marketing & IT
 * Author URI:        https://salesfind.org
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       econur-crm
 * Domain Path:       /languages
 * WC requires at least: 8.0
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

/* -----------------------------------------------------------------------------
 * Constants
 * -------------------------------------------------------------------------- */
define( 'ECONUR_CRM_VERSION', '0.1.0' );
define( 'ECONUR_CRM_DB_VERSION', '1.0.0' );
define( 'ECONUR_CRM_FILE', __FILE__ );
define( 'ECONUR_CRM_PATH', plugin_dir_path( __FILE__ ) );
define( 'ECONUR_CRM_URL', plugin_dir_url( __FILE__ ) );
define( 'ECONUR_CRM_CRON_HOOK', 'econur_crm_daily_cron' );

/* -----------------------------------------------------------------------------
 * Activation — create/upgrade the reminders table and schedule the daily cron.
 *
 * NOTE: Customers are intentionally NOT stored in a table. A "customer" is
 * derived at query time by unifying WooCommerce orders/users on billing phone,
 * so guest and logged-in orders collapse into one view. (spec §7.1)
 * -------------------------------------------------------------------------- */
function econur_crm_activate() {
	require_once ECONUR_CRM_PATH . 'includes/class-econur-crm-activator.php';
	Econur_CRM_Activator::activate();
}
register_activation_hook( __FILE__, 'econur_crm_activate' );

/**
 * Deactivation — unschedule cron only. The reminders table is preserved for
 * data safety; teardown is gated behind uninstall.php exclusively.
 */
function econur_crm_deactivate() {
	require_once ECONUR_CRM_PATH . 'includes/class-econur-crm-deactivator.php';
	Econur_CRM_Deactivator::deactivate();
}
register_deactivation_hook( __FILE__, 'econur_crm_deactivate' );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 * Must run before WooCommerce initialises.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Boot the plugin once all plugins are loaded (so WooCommerce is guaranteed
 * available). The feature classes — reminder generation, cron, admin screens,
 * value-ladder rules — are wired up in the dedicated CRM build phase. The
 * guarded require below keeps the plugin load-safe until then.
 */
function econur_crm_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>' .
					esc_html__( 'Econur CRM requires WooCommerce to be installed and active.', 'econur-crm' ) .
					'</p></div>';
			}
		);
		return;
	}

	$loader = ECONUR_CRM_PATH . 'includes/class-econur-crm.php';
	if ( file_exists( $loader ) ) {
		require_once $loader;
		Econur_CRM::instance();
	}
}
add_action( 'plugins_loaded', 'econur_crm_bootstrap' );
