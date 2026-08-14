<?php
/**
 * Reminder generation engine.
 *
 * On an order reaching processing/completed, creates two repurchase reminders
 * per line item based on the weight variant (spec §7.1):
 *   50gm  -> purchase +15d and +30d
 *   100gm -> purchase +20d and +50d
 * Offsets are a filterable config map, so unconfirmed real sizes are a one-line
 * change. On a customer's special date being saved, upserts an annual reminder.
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reminder engine.
 */
class Econur_CRM_Reminders {

	/** @var Econur_CRM_Reminder_Repository */
	private $repo;

	/** @var Econur_CRM_WhatsApp */
	private $wa;

	public function __construct( $repo, $wa ) {
		$this->repo = $repo;
		$this->wa   = $wa;
	}

	/**
	 * Register hooks (called from the loader).
	 */
	public function hooks() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_change' ), 10, 4 );
		add_action( 'econur_special_date_saved', array( $this, 'on_special_date_saved' ) );
	}

	/**
	 * weight => [offset_days_1, offset_days_2]. Filterable (spec §7.1, §10.2).
	 *
	 * @return array<string,int[]>
	 */
	public function offsets() {
		return apply_filters(
			'econur_reminder_offsets',
			array(
				'50gm'  => array( 15, 30 ),
				'100gm' => array( 20, 50 ),
			)
		);
	}

	/**
	 * Generate repurchase reminders when an order becomes processing/completed.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $old      Old status.
	 * @param string   $new      New status.
	 * @param WC_Order $order    Order object.
	 */
	public function on_status_change( $order_id, $old, $new, $order ) {
		if ( ! in_array( $new, array( 'processing', 'completed' ), true ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order ) {
			return;
		}

		$name          = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$phone         = $order->get_billing_phone();
		$created       = $order->get_date_created();
		$purchase_date = $created ? $created->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
		$offsets_map   = $this->offsets();
		$types         = array( 'repurchase_1', 'repurchase_2' );

		foreach ( $order->get_items() as $item_id => $item ) {
			$weight = $this->detect_weight( $item );
			if ( '' === $weight || ! isset( $offsets_map[ $weight ] ) ) {
				continue;
			}

			foreach ( $offsets_map[ $weight ] as $i => $days ) {
				$type = isset( $types[ $i ] ) ? $types[ $i ] : 'repurchase_' . ( $i + 1 );
				if ( $this->repo->exists_for_item( $item_id, $type ) ) {
					continue; // Idempotent across repeated status transitions.
				}

				$due = gmdate( 'Y-m-d', strtotime( $purchase_date . ' +' . (int) $days . ' days' ) );
				$id  = $this->repo->insert(
					array(
						'order_id'         => $order_id,
						'order_item_id'    => $item_id,
						'customer_name'    => $name,
						'customer_phone'   => $phone,
						'product_id'       => $item->get_product_id(),
						'variation_weight' => $weight,
						'purchase_date'    => $purchase_date,
						'reminder_type'    => $type,
						'due_date'         => $due,
						'status'           => 'pending',
					)
				);

				$row = $this->repo->get( $id );
				if ( $row ) {
					$this->repo->update( $id, array( 'whatsapp_link' => $this->wa->link_for( $row ) ) );
				}
			}
		}
	}

	/**
	 * Detect a weight token like "50gm" from a line item's variation attributes
	 * or item meta. Normalised to digits + "gm".
	 *
	 * @param WC_Order_Item_Product $item Order line item.
	 * @return string e.g. "50gm", or '' if none found.
	 */
	public function detect_weight( $item ) {
		$candidates = array();

		if ( is_callable( array( $item, 'get_variation_id' ) ) && $item->get_variation_id() ) {
			$variation = wc_get_product( $item->get_variation_id() );
			if ( $variation ) {
				foreach ( (array) $variation->get_attributes() as $val ) {
					$candidates[] = $val;
				}
			}
		}
		foreach ( $item->get_meta_data() as $meta ) {
			if ( isset( $meta->value ) && is_scalar( $meta->value ) ) {
				$candidates[] = $meta->value;
			}
		}

		foreach ( $candidates as $val ) {
			if ( preg_match( '/(\d+)\s*g(?:m|ram|rams)?\b/i', (string) $val, $m ) ) {
				return $m[1] . 'gm';
			}
		}
		return '';
	}

	/**
	 * Upsert an annual special-date reminder when a customer's date is saved.
	 *
	 * @param int $user_id User id.
	 */
	public function on_special_date_saved( $user_id ) {
		$date  = get_user_meta( $user_id, 'econur_special_date', true );
		$phone = get_user_meta( $user_id, 'econur_whatsapp_number', true );
		if ( ! $phone ) {
			$phone = get_user_meta( $user_id, 'billing_phone', true );
		}
		if ( ! $date || ! $phone ) {
			return;
		}

		$user = get_userdata( $user_id );
		$data = array(
			'customer_name'  => $user ? $user->display_name : '',
			'customer_phone' => $phone,
			'product_id'     => 0,
			'reminder_type'  => 'special_date',
			'due_date'       => $this->next_annual_date( $date ),
			'status'         => 'pending',
			'purchase_date'  => null,
		);

		$existing = $this->repo->find_special_date( $phone );
		if ( $existing ) {
			$this->repo->update( $existing->id, $data );
			$row_id = $existing->id;
		} else {
			$row_id = $this->repo->insert( $data );
		}

		$row = $this->repo->get( $row_id );
		if ( $row ) {
			$this->repo->update( $row_id, array( 'whatsapp_link' => $this->wa->link_for( $row ) ) );
		}
	}

	/**
	 * The next occurrence of a MM-DD from today (this year, or next if passed).
	 *
	 * @param string $date Y-m-d.
	 * @return string Y-m-d.
	 */
	private function next_annual_date( $date ) {
		$ts = strtotime( $date );
		if ( ! $ts ) {
			return $date;
		}
		$md        = gmdate( 'm-d', $ts );
		$year      = (int) current_time( 'Y' );
		$candidate = $year . '-' . $md;
		if ( strtotime( $candidate ) < strtotime( current_time( 'Y-m-d' ) ) ) {
			$candidate = ( $year + 1 ) . '-' . $md;
		}
		return $candidate;
	}
}
