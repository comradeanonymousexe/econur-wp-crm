<?php
/**
 * Unified-by-phone customer list (WP_List_Table). (spec §7.2)
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Customers table.
 */
class Econur_CRM_Customers_Table extends WP_List_Table {

	/** @var Econur_CRM_Customers */
	private $customers;

	public function __construct( $customers ) {
		parent::__construct(
			array(
				'singular' => 'customer',
				'plural'   => 'customers',
				'ajax'     => false,
			)
		);
		$this->customers = $customers;
	}

	public function get_columns() {
		return array(
			'name'    => __( 'Name', 'econur-crm' ),
			'phone'   => __( 'Phone', 'econur-crm' ),
			'orders'  => __( 'Orders', 'econur-crm' ),
			'ltv'     => __( 'Lifetime value', 'econur-crm' ),
			'special' => __( 'Special date', 'econur-crm' ),
			'last'    => __( 'Last purchase', 'econur-crm' ),
		);
	}

	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->customers->get_customers();
	}

	public function column_name( $item ) {
		return esc_html( $item['name'] ? $item['name'] : '—' );
	}

	public function column_phone( $item ) {
		return esc_html( $item['phone'] );
	}

	public function column_orders( $item ) {
		return (int) $item['orders'];
	}

	public function column_ltv( $item ) {
		return wp_kses_post( wc_price( $item['ltv'] ) );
	}

	public function column_special( $item ) {
		if ( empty( $item['special_date'] ) ) {
			return '—';
		}
		$label = $item['special_label'] ? ' <span class="description">(' . esc_html( $item['special_label'] ) . ')</span>' : '';
		return esc_html( $item['special_date'] ) . $label;
	}

	public function column_last( $item ) {
		if ( empty( $item['last_date'] ) ) {
			return '—';
		}
		$product = $item['last_product'] ? '<br><span class="description">' . esc_html( $item['last_product'] ) . '</span>' : '';
		return esc_html( $item['last_date'] ) . $product;
	}

	public function no_items() {
		esc_html_e( 'No customers yet.', 'econur-crm' );
	}
}
