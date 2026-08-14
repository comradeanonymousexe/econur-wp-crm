<?php
/**
 * Unified-by-phone customer view.
 *
 * A "customer" is NOT a table — it's derived by aggregating WooCommerce orders
 * on billing phone, so guest and logged-in orders collapse into one record.
 * (spec §7.1)
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Customer aggregation.
 */
class Econur_CRM_Customers {

	/**
	 * Aggregate customers from recent orders, keyed by normalised phone.
	 *
	 * @param int $order_scan How many recent orders to scan.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_customers( $order_scan = 500 ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'limit'   => $order_scan,
				'status'  => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-pending' ),
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		$map = array();
		foreach ( $orders as $order ) {
			$raw_phone = $order->get_billing_phone();
			$key       = preg_replace( '/\D+/', '', $raw_phone );
			if ( '' === $key ) {
				continue;
			}

			if ( ! isset( $map[ $key ] ) ) {
				$map[ $key ] = array(
					'phone'        => $raw_phone,
					'name'         => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'orders'       => 0,
					'ltv'          => 0.0,
					'last_date'    => '',
					'last_product' => '',
					'user_id'      => $order->get_user_id(),
				);
			}

			$map[ $key ]['orders']++;
			$map[ $key ]['ltv'] += (float) $order->get_total();

			$created = $order->get_date_created();
			$date    = $created ? $created->date( 'Y-m-d' ) : '';
			if ( $date && ( '' === $map[ $key ]['last_date'] || $date > $map[ $key ]['last_date'] ) ) {
				$map[ $key ]['last_date'] = $date;
				$items                    = $order->get_items();
				$first                    = $items ? reset( $items ) : null;
				$map[ $key ]['last_product'] = $first ? $first->get_name() : '';
			}
		}

		// Attach the special date from the linked user account, if any.
		foreach ( $map as $key => $c ) {
			$map[ $key ]['special_date']  = $c['user_id'] ? get_user_meta( $c['user_id'], 'econur_special_date', true ) : '';
			$map[ $key ]['special_label'] = $c['user_id'] ? get_user_meta( $c['user_id'], 'econur_special_date_label', true ) : '';
		}

		return array_values( $map );
	}

	/**
	 * Is this phone a repeat customer (2+ orders)?
	 *
	 * @param string $phone Phone.
	 * @return bool
	 */
	public function is_repeat( $phone ) {
		$key = preg_replace( '/\D+/', '', (string) $phone );
		foreach ( $this->get_customers() as $c ) {
			if ( preg_replace( '/\D+/', '', $c['phone'] ) === $key ) {
				return $c['orders'] > 1;
			}
		}
		return false;
	}
}
