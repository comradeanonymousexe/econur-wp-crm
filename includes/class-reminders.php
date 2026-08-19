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
		add_action( 'econur_reminder_closed', array( $this, 'on_reminder_closed' ), 10, 2 );
	}

	/**
	 * How many days before the special date the reminder should surface.
	 *
	 * @return int
	 */
	public function special_date_lead_days() {
		return (int) apply_filters( 'econur_special_date_lead_days', 1 );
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

		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$phone = $order->get_billing_phone();
		if ( '' === $phone ) {
			$phone = $order->get_shipping_phone(); // Block checkout collects phone on the shipping address.
		}

		// No phone means no reachable customer: the wa.me link would be empty and
		// the row would sit in the worklist forever with nothing a crew can do.
		// Checkout requires a phone (see Econur_CRM_Checkout_Phone), so this only
		// catches admin-created or imported orders.
		if ( '' === trim( (string) $phone ) ) {
			return;
		}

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

		// 1. Variation attributes are the authoritative source (e.g. "50 gm").
		if ( is_callable( array( $item, 'get_variation_id' ) ) && $item->get_variation_id() ) {
			$variation = wc_get_product( $item->get_variation_id() );
			if ( $variation ) {
				foreach ( (array) $variation->get_attributes() as $val ) {
					$candidates[] = $val;
				}
			}
		}

		/*
		 * 2. Line-item meta, but ONLY from keys that actually name a size. The
		 * previous version scanned every meta value with a loose regex, so any
		 * unrelated numeric meta ending in "g" (a gift note, a coupon code, a
		 * third-party plugin's field) could be misread as a weight and silently
		 * assign the wrong repurchase offsets.
		 */
		$size_keys = apply_filters(
			'econur_weight_meta_keys',
			array( 'size', 'weight', 'pa_size', 'pa_weight' )
		);
		$size_keys = array_map( 'strtolower', (array) $size_keys );

		foreach ( $item->get_meta_data() as $meta ) {
			if ( ! isset( $meta->key, $meta->value ) || ! is_scalar( $meta->value ) ) {
				continue;
			}
			$key = strtolower( ltrim( (string) $meta->key, '_' ) );
			if ( in_array( $key, $size_keys, true ) ) {
				$candidates[] = $meta->value;
			}
		}

		// Anchored: the value must be ONLY a number plus a gram unit, so "50 gm"
		// matches but "Order 500g of something" does not.
		foreach ( $candidates as $val ) {
			if ( preg_match( '/^\s*(\d+)\s*g(?:m|ms|ram|rams)?\s*$/i', (string) $val, $m ) ) {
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

		// Editing the date re-opens the reminder and clears the notified stamp, so
		// the corrected date fires again rather than being suppressed as "already sent".
		$data['status']      = 'pending';
		$data['notified_at'] = null;
		$data['sent_at']     = null;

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
	 * Re-arm a special-date reminder for next year once a crew member closes it.
	 *
	 * This is what makes the reminder genuinely ANNUAL. Previously it was marked
	 * sent and never seen again, despite being documented as recurring.
	 *
	 * Repurchase reminders are deliberately NOT re-armed: they belong to one past
	 * purchase, and the customer's next order generates its own.
	 *
	 * @param int    $id     Reminder id that was just closed.
	 * @param string $status sent|dismissed.
	 */
	public function on_reminder_closed( $id, $status ) {
		$row = $this->repo->get( $id );
		if ( ! $row || 'special_date' !== $row->reminder_type ) {
			return;
		}

		$next = $this->next_annual_date( $row->due_date, true );
		if ( $next === $row->due_date ) {
			return; // Could not parse — leave it closed rather than loop on the same day.
		}

		$this->repo->update(
			$id,
			array(
				'due_date'    => $next,
				'status'      => 'pending',
				'notified_at' => null,
				'sent_at'     => null,
			)
		);
	}

	/**
	 * The next occurrence of a MM-DD, offset back by the lead time so the crew is
	 * nudged BEFORE the day itself rather than on it.
	 *
	 * @param string $date        Y-m-d (the special date, or a previous due date).
	 * @param bool   $force_next  Force next year, used when re-arming a closed row.
	 * @return string Y-m-d.
	 */
	private function next_annual_date( $date, $force_next = false ) {
		$ts = strtotime( (string) $date );
		if ( ! $ts ) {
			return (string) $date;
		}

		$lead  = $this->special_date_lead_days();
		$today = strtotime( current_time( 'Y-m-d' ) );

		/*
		 * When re-arming we are given the previous DUE date (already lead-adjusted),
		 * so step forward a year from it directly. Otherwise we are given the raw
		 * special date and must find its next occurrence.
		 */
		$year = $force_next
			? (int) gmdate( 'Y', $ts ) + 1
			: (int) current_time( 'Y' );

		$md  = gmdate( 'm-d', $ts );
		$due = $this->apply_lead( $year . '-' . $md, $force_next ? 0 : $lead );

		if ( ! $force_next && strtotime( $due ) < $today ) {
			$due = $this->apply_lead( ( $year + 1 ) . '-' . $md, $lead );
		}

		return $due;
	}

	/**
	 * Shift a Y-m-d date back by N days (handles month/year boundaries).
	 *
	 * @param string $date Y-m-d.
	 * @param int    $days Days to subtract.
	 * @return string Y-m-d.
	 */
	private function apply_lead( $date, $days ) {
		if ( $days <= 0 ) {
			return $date;
		}
		$ts = strtotime( $date . ' -' . (int) $days . ' days' );
		return $ts ? gmdate( 'Y-m-d', $ts ) : $date;
	}
}
