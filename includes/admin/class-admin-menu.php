<?php
/**
 * Admin: the "Econur CRM" menu and its screens — Dashboard, Reminders,
 * Customers, Orders, and Offer Rules. (spec §7.2)
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ECONUR_CRM_PATH . 'includes/admin/class-reminders-table.php';
require_once ECONUR_CRM_PATH . 'includes/admin/class-customers-table.php';

/**
 * Admin menu + screens.
 */
class Econur_CRM_Admin_Menu {

	private $repo;
	private $customers;
	private $wa;
	private $ladder;

	public function __construct( $repo, $customers, $wa, $ladder ) {
		$this->repo      = $repo;
		$this->customers = $customers;
		$this->wa        = $wa;
		$this->ladder    = $ladder;

		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Register the top-level menu + submenus.
	 */
	public function menu() {
		$cap = 'manage_woocommerce';
		add_menu_page( __( 'Econur CRM', 'econur-crm' ), __( 'Econur CRM', 'econur-crm' ), $cap, 'econur-crm', array( $this, 'render_dashboard' ), 'dashicons-heart', 56 );
		add_submenu_page( 'econur-crm', __( 'Dashboard', 'econur-crm' ), __( 'Dashboard', 'econur-crm' ), $cap, 'econur-crm', array( $this, 'render_dashboard' ) );
		add_submenu_page( 'econur-crm', __( 'Reminders', 'econur-crm' ), __( 'Reminders', 'econur-crm' ), $cap, 'econur-crm-reminders', array( $this, 'render_reminders' ) );
		add_submenu_page( 'econur-crm', __( 'Customers', 'econur-crm' ), __( 'Customers', 'econur-crm' ), $cap, 'econur-crm-customers', array( $this, 'render_customers' ) );
		add_submenu_page( 'econur-crm', __( 'Orders', 'econur-crm' ), __( 'Orders', 'econur-crm' ), $cap, 'econur-crm-orders', array( $this, 'render_orders' ) );
		add_submenu_page( 'econur-crm', __( 'Offer Rules', 'econur-crm' ), __( 'Offer Rules', 'econur-crm' ), $cap, 'econur-crm-rules', array( $this, 'render_rules' ) );
	}

	/**
	 * Enqueue admin styles, and Chart.js on the dashboard if the vendor file exists.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function assets( $hook ) {
		if ( false === strpos( $hook, 'econur-crm' ) ) {
			return;
		}
		wp_enqueue_style( 'econur-crm-admin', ECONUR_CRM_URL . 'assets/admin/css/admin.css', array(), ECONUR_CRM_VERSION );

		$chart = ECONUR_CRM_PATH . 'assets/admin/js/chart.min.js';
		if ( 'toplevel_page_econur-crm' === $hook && file_exists( $chart ) ) {
			wp_enqueue_script( 'econur-crm-chart', ECONUR_CRM_URL . 'assets/admin/js/chart.min.js', array(), '4.4.0', true );
			wp_enqueue_script( 'econur-crm-dashboard', ECONUR_CRM_URL . 'assets/admin/js/dashboard.js', array( 'econur-crm-chart' ), ECONUR_CRM_VERSION, true );
			wp_localize_script( 'econur-crm-dashboard', 'econurCrmStats', $this->dashboard_stats() );
		}
	}

	/**
	 * Register the offer-rules option.
	 */
	public function register_settings() {
		register_setting( 'econur_crm_rules', 'econur_offer_rules', array( 'sanitize_callback' => 'sanitize_textarea_field' ) );
	}

	/**
	 * Process Mark-Sent / Dismiss row actions (nonce-protected).
	 */
	public function handle_actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce checked below.
		if ( empty( $_GET['page'] ) || 'econur-crm-reminders' !== $_GET['page'] ) {
			return;
		}
		if ( empty( $_GET['action'] ) || empty( $_GET['id'] ) ) {
			return;
		}
		$id = (int) $_GET['id'];
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'econur_reminder_' . $id ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['action'] ) );
		$bucket = isset( $_GET['bucket'] ) ? sanitize_key( wp_unslash( $_GET['bucket'] ) ) : 'due_today';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'mark_sent' === $action ) {
			$this->repo->set_status( $id, 'sent' );
		} elseif ( 'dismiss' === $action ) {
			$this->repo->set_status( $id, 'dismissed' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=econur-crm-reminders&bucket=' . $bucket . '&updated=1' ) );
		exit;
	}

	/* -------------------------------------------------------------------------
	 * Dashboard
	 * ---------------------------------------------------------------------- */

	/**
	 * Aggregate order stats (bounded scan of recent orders).
	 *
	 * @return array
	 */
	private function dashboard_stats() {
		$out = array(
			'totalOrders'  => 0,
			'collected'    => 0.0,
			'pending'      => 0.0,
			'collectedFmt' => '',
			'pendingFmt'   => '',
			'repeatRate'   => 0,
			'byProduct'    => array(),
			'byWeight'     => array(),
			'bestWeight'   => '—',
		);
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $out;
		}

		$orders = wc_get_orders(
			array(
				'limit'   => 500,
				'status'  => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$by_product = array();
		$by_weight  = array();
		$phones     = array();

		foreach ( $orders as $order ) {
			$out['totalOrders']++;
			$total = (float) $order->get_total();
			if ( $order->has_status( 'completed' ) ) {
				$out['collected'] += $total;
			} else {
				$out['pending'] += $total;
			}

			$phone = preg_replace( '/\D+/', '', $order->get_billing_phone() );
			if ( $phone ) {
				$phones[ $phone ] = isset( $phones[ $phone ] ) ? $phones[ $phone ] + 1 : 1;
			}

			foreach ( $order->get_items() as $item ) {
				$name                = $item->get_name();
				$qty                 = $item->get_quantity();
				$by_product[ $name ] = isset( $by_product[ $name ] ) ? $by_product[ $name ] + $qty : $qty;

				foreach ( $item->get_meta_data() as $meta ) {
					if ( isset( $meta->value ) && is_scalar( $meta->value ) && preg_match( '/(\d+)\s*g/i', (string) $meta->value, $m ) ) {
						$w                = $m[1] . 'gm';
						$by_weight[ $w ]  = isset( $by_weight[ $w ] ) ? $by_weight[ $w ] + $qty : $qty;
						break;
					}
				}
			}
		}

		arsort( $by_product );
		arsort( $by_weight );

		$repeat = 0;
		foreach ( $phones as $count ) {
			if ( $count > 1 ) {
				$repeat++;
			}
		}

		$out['repeatRate']   = $phones ? (int) round( ( $repeat / count( $phones ) ) * 100 ) : 0;
		$out['byProduct']    = array_slice( $by_product, 0, 6, true );
		$out['byWeight']     = $by_weight;
		$out['bestWeight']   = $by_weight ? (string) array_key_first( $by_weight ) : '—';
		$out['collectedFmt'] = wp_strip_all_tags( wc_price( $out['collected'] ) );
		$out['pendingFmt']   = wp_strip_all_tags( wc_price( $out['pending'] ) );

		return $out;
	}

	/**
	 * Render the dashboard.
	 */
	public function render_dashboard() {
		$stats = $this->dashboard_stats();
		$today = current_time( 'Y-m-d' );
		$due_today = $this->repo->count( array( 'status' => 'pending', 'due_on' => $today ) );
		$overdue   = $this->repo->count( array( 'status' => 'pending', 'due_before' => gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) ) ) );
		$upcoming  = $this->repo->count( array( 'status' => 'pending', 'due_after' => $today ) );
		$sent      = $this->repo->count( array( 'status' => 'sent' ) );
		$has_chart = file_exists( ECONUR_CRM_PATH . 'assets/admin/js/chart.min.js' );
		?>
		<div class="wrap econ-crm">
			<h1><?php esc_html_e( 'Econur CRM', 'econur-crm' ); ?></h1>

			<div class="econ-crm-cards">
				<div class="econ-crm-card"><span class="econ-crm-card__label"><?php esc_html_e( 'Total orders', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $stats['totalOrders'] ); ?></span></div>
				<div class="econ-crm-card"><span class="econ-crm-card__label"><?php esc_html_e( 'COD collected', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $stats['collectedFmt'] ); ?></span></div>
				<div class="econ-crm-card"><span class="econ-crm-card__label"><?php esc_html_e( 'Pending delivery', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $stats['pendingFmt'] ); ?></span></div>
				<div class="econ-crm-card"><span class="econ-crm-card__label"><?php esc_html_e( 'Repeat-purchase rate', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $stats['repeatRate'] ); ?>%</span></div>
				<div class="econ-crm-card"><span class="econ-crm-card__label"><?php esc_html_e( 'Best-selling size', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $stats['bestWeight'] ); ?></span></div>
			</div>

			<h2><?php esc_html_e( 'Reminders', 'econur-crm' ); ?></h2>
			<div class="econ-crm-cards">
				<a class="econ-crm-card econ-crm-card--link" href="<?php echo esc_url( admin_url( 'admin.php?page=econur-crm-reminders&bucket=due_today' ) ); ?>"><span class="econ-crm-card__label"><?php esc_html_e( 'Due today', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $due_today ); ?></span></a>
				<a class="econ-crm-card econ-crm-card--link" href="<?php echo esc_url( admin_url( 'admin.php?page=econur-crm-reminders&bucket=overdue' ) ); ?>"><span class="econ-crm-card__label"><?php esc_html_e( 'Overdue', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $overdue ); ?></span></a>
				<a class="econ-crm-card econ-crm-card--link" href="<?php echo esc_url( admin_url( 'admin.php?page=econur-crm-reminders&bucket=upcoming' ) ); ?>"><span class="econ-crm-card__label"><?php esc_html_e( 'Upcoming', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $upcoming ); ?></span></a>
				<a class="econ-crm-card econ-crm-card--link" href="<?php echo esc_url( admin_url( 'admin.php?page=econur-crm-reminders&bucket=sent' ) ); ?>"><span class="econ-crm-card__label"><?php esc_html_e( 'Sent', 'econur-crm' ); ?></span><span class="econ-crm-card__value"><?php echo esc_html( $sent ); ?></span></a>
			</div>

			<?php if ( $has_chart ) : ?>
				<div class="econ-crm-charts">
					<div class="econ-crm-chartbox"><h2><?php esc_html_e( 'Orders by product', 'econur-crm' ); ?></h2><canvas id="econ-chart-product" height="220"></canvas></div>
					<div class="econ-crm-chartbox"><h2><?php esc_html_e( 'Orders by size', 'econur-crm' ); ?></h2><canvas id="econ-chart-weight" height="220"></canvas></div>
				</div>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'Optional: drop chart.min.js into econur-crm/assets/admin/js/ to enable the charts (see the README there). The numbers above work without it.', 'econur-crm' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/* -------------------------------------------------------------------------
	 * Reminders
	 * ---------------------------------------------------------------------- */

	/**
	 * Render the reminders worklist with bucket tabs.
	 */
	public function render_reminders() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bucket  = isset( $_GET['bucket'] ) ? sanitize_key( wp_unslash( $_GET['bucket'] ) ) : 'due_today';
		$buckets = array(
			'due_today' => __( 'Due today', 'econur-crm' ),
			'overdue'   => __( 'Overdue', 'econur-crm' ),
			'upcoming'  => __( 'Upcoming', 'econur-crm' ),
			'sent'      => __( 'Sent', 'econur-crm' ),
		);
		$table = new Econur_CRM_Reminders_Table( $this->repo, $this->wa );
		$table->prepare_items();
		?>
		<div class="wrap econ-crm">
			<h1><?php esc_html_e( 'Reminders', 'econur-crm' ); ?></h1>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<?php if ( isset( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Reminder updated.', 'econur-crm' ); ?></p></div>
			<?php endif; ?>

			<ul class="subsubsub">
				<?php
				$i = 0;
				foreach ( $buckets as $key => $label ) :
					$i++;
					$url = admin_url( 'admin.php?page=econur-crm-reminders&bucket=' . $key );
					printf(
						'<li>%s<a href="%s" class="%s">%s</a></li>',
						$i > 1 ? ' | ' : '',
						esc_url( $url ),
						$bucket === $key ? 'current' : '',
						esc_html( $label )
					);
				endforeach;
				?>
			</ul>

			<form method="get">
				<input type="hidden" name="page" value="econur-crm-reminders">
				<input type="hidden" name="bucket" value="<?php echo esc_attr( $bucket ); ?>">
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/* -------------------------------------------------------------------------
	 * Customers
	 * ---------------------------------------------------------------------- */

	/**
	 * Render the unified-by-phone customers list.
	 */
	public function render_customers() {
		$table = new Econur_CRM_Customers_Table( $this->customers );
		$table->prepare_items();
		?>
		<div class="wrap econ-crm">
			<h1><?php esc_html_e( 'Customers', 'econur-crm' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Guest and logged-in orders are unified by phone number.', 'econur-crm' ); ?></p>
			<form method="get">
				<input type="hidden" name="page" value="econur-crm-customers">
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/* -------------------------------------------------------------------------
	 * Orders (WooCommerce orders enriched with CRM context)
	 * ---------------------------------------------------------------------- */

	/**
	 * Render a lightweight orders list flagged with repeat-customer context.
	 */
	public function render_orders() {
		$orders = function_exists( 'wc_get_orders' ) ? wc_get_orders(
			array(
				'limit'   => 40,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		) : array();

		// Precompute the order-count per phone ONCE, so we don't re-scan every
		// order for each row (that was O(orders^2) and could time out).
		$cust_index = array();
		foreach ( $this->customers->get_customers() as $econ_c ) {
			$cust_index[ preg_replace( '/\D+/', '', $econ_c['phone'] ) ] = (int) $econ_c['orders'];
		}
		?>
		<div class="wrap econ-crm">
			<h1><?php esc_html_e( 'Orders', 'econur-crm' ); ?></h1>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Order', 'econur-crm' ); ?></th>
						<th><?php esc_html_e( 'Customer', 'econur-crm' ); ?></th>
						<th><?php esc_html_e( 'Total', 'econur-crm' ); ?></th>
						<th><?php esc_html_e( 'Status', 'econur-crm' ); ?></th>
						<th><?php esc_html_e( 'CRM', 'econur-crm' ); ?></th>
						<th><?php esc_html_e( 'Reminders', 'econur-crm' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $orders ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No orders yet.', 'econur-crm' ); ?></td></tr>
					<?php else : ?>
						<?php
						foreach ( $orders as $order ) :
							$phone     = $order->get_billing_phone();
							$key       = preg_replace( '/\D+/', '', $phone );
							$is_repeat = isset( $cust_index[ $key ] ) && $cust_index[ $key ] > 1;
							$reminders = $this->repo->query( array( 'phone' => $key, 'limit' => 50 ) );
							?>
							<tr>
								<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></td>
								<td><?php echo esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ); ?><br><span class="description"><?php echo esc_html( $phone ); ?></span></td>
								<td><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
								<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
								<td><?php echo $is_repeat ? '<span class="econ-status econ-status--repeat">' . esc_html__( 'Repeat', 'econur-crm' ) . '</span>' : '<span class="description">' . esc_html__( 'New', 'econur-crm' ) . '</span>'; ?></td>
								<td><?php echo esc_html( count( $reminders ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/* -------------------------------------------------------------------------
	 * Offer Rules (value ladder)
	 * ---------------------------------------------------------------------- */

	/**
	 * Render the offer-rules settings screen.
	 */
	public function render_rules() {
		?>
		<div class="wrap econ-crm">
			<h1><?php esc_html_e( 'Offer Rules', 'econur-crm' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Rules-based "recommended next product" for logged-in returning customers, shown on their My Account dashboard. One rule per line:', 'econur-crm' ); ?><br>
				<code>category_slug | min_days_since_last_order | recommend_product_id | badge</code><br>
				<?php esc_html_e( 'Use "any" for category to match every customer. Example:', 'econur-crm' ); ?>
				<code>face-care | 30 | 128 | 10% off</code>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'econur_crm_rules' ); ?>
				<textarea name="econur_offer_rules" rows="8" class="large-text code"><?php echo esc_textarea( get_option( 'econur_offer_rules', '' ) ); ?></textarea>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
