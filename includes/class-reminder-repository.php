<?php
/**
 * Data-access layer for the {$wpdb->prefix}econur_reminders table.
 * All SQL for the CRM's one custom table lives here. (spec §7.1)
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reminder repository.
 */
class Econur_CRM_Reminder_Repository {

	/** @var string Fully-qualified table name. */
	private $table;

	public function __construct() {
		global $wpdb;
		$this->table = $wpdb->prefix . 'econur_reminders';
	}

	/**
	 * @return string
	 */
	public function table() {
		return $this->table;
	}

	/**
	 * Insert a reminder row.
	 *
	 * @param array $data Column => value.
	 * @return int Insert ID.
	 */
	public function insert( array $data ) {
		global $wpdb;
		$data = wp_parse_args(
			$data,
			array(
				'order_id'         => 0,
				'order_item_id'    => 0,
				'customer_name'    => '',
				'customer_phone'   => '',
				'product_id'       => 0,
				'variation_weight' => '',
				'purchase_date'    => null,
				'reminder_type'    => 'custom',
				'due_date'         => null,
				'status'           => 'pending',
				'whatsapp_link'    => '',
				'created_at'       => current_time( 'mysql' ),
				'notified_at'      => null,
				'sent_at'          => null,
			)
		);
		$wpdb->insert( $this->table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a reminder by id.
	 *
	 * @param int   $id   Row id.
	 * @param array $data Column => value.
	 * @return int|false
	 */
	public function update( $id, array $data ) {
		global $wpdb;
		return $wpdb->update( $this->table, $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Set status, stamping sent_at when marking as sent.
	 *
	 * @param int    $id     Row id.
	 * @param string $status pending|sent|dismissed.
	 * @return int|false
	 */
	public function set_status( $id, $status ) {
		$data = array( 'status' => $status );
		if ( 'sent' === $status ) {
			$data['sent_at'] = current_time( 'mysql' );
		}

		$result = $this->update( $id, $data );

		/**
		 * Fires after a reminder is closed (sent or dismissed).
		 *
		 * Special-date reminders use this to roll themselves to next year, which
		 * is what makes them genuinely annual rather than one-shot.
		 *
		 * @param int    $id     Reminder row id.
		 * @param string $status New status.
		 */
		if ( in_array( $status, array( 'sent', 'dismissed' ), true ) ) {
			do_action( 'econur_reminder_closed', (int) $id, $status );
		}

		return $result;
	}

	/**
	 * @param int $id Row id.
	 * @return object|null
	 */
	public function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d", (int) $id ) );
	}

	/**
	 * Idempotency guard: has a reminder of this type already been generated for
	 * this order line item?
	 *
	 * @param int    $order_item_id Order item id.
	 * @param string $reminder_type Type.
	 * @return bool
	 */
	public function exists_for_item( $order_item_id, $reminder_type ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE order_item_id = %d AND reminder_type = %s", (int) $order_item_id, $reminder_type ) );
		return $count > 0;
	}

	/**
	 * Find an existing annual special-date reminder for a phone.
	 *
	 * @param string $phone Customer phone.
	 * @return object|null
	 */
	public function find_special_date( $phone ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE customer_phone = %s AND reminder_type = 'special_date' LIMIT 1", $phone ) );
	}

	/**
	 * Stamp the moment the integration hook fired, so it never fires twice for
	 * the same reminder no matter how often the cron runs.
	 *
	 * @param int $id Row id.
	 * @return int|false
	 */
	public function mark_notified( $id ) {
		return $this->update( $id, array( 'notified_at' => current_time( 'mysql' ) ) );
	}

	/**
	 * Flexible query.
	 *
	 * @param array $args status|type|due_on|due_before|due_after|phone|not_notified|limit|offset.
	 * @return array
	 */
	public function query( array $args = array() ) {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'reminder_type = %s';
			$params[] = $args['type'];
		}
		if ( ! empty( $args['due_on'] ) ) {
			$where[]  = 'due_date = %s';
			$params[] = $args['due_on'];
		}
		if ( ! empty( $args['due_before'] ) ) {
			$where[]  = 'due_date <= %s';
			$params[] = $args['due_before'];
		}
		if ( ! empty( $args['due_after'] ) ) {
			$where[]  = 'due_date > %s';
			$params[] = $args['due_after'];
		}
		if ( ! empty( $args['phone'] ) ) {
			$where[]  = 'customer_phone = %s';
			$params[] = $args['phone'];
		}
		// Rows the integration hook has not fired for yet (no parameter — a bare SQL predicate).
		if ( ! empty( $args['not_notified'] ) ) {
			$where[] = 'notified_at IS NULL';
		}

		$limit = isset( $args['limit'] ) ? (int) $args['limit'] : 100;
		$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$sql = "SELECT * FROM {$this->table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY due_date ASC LIMIT %d OFFSET %d';
		$params[] = $limit;
		$params[] = $offset;
		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		// phpcs:enable
	}

	/**
	 * Count rows for a status/type.
	 *
	 * @param array $args status|type|due_on|due_before|due_after.
	 * @return int
	 */
	public function count( array $args = array() ) {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'reminder_type = %s';
			$params[] = $args['type'];
		}
		if ( ! empty( $args['due_on'] ) ) {
			$where[]  = 'due_date = %s';
			$params[] = $args['due_on'];
		}
		if ( ! empty( $args['due_before'] ) ) {
			$where[]  = 'due_date <= %s';
			$params[] = $args['due_before'];
		}
		if ( ! empty( $args['due_after'] ) ) {
			$where[]  = 'due_date > %s';
			$params[] = $args['due_after'];
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$sql = 'SELECT COUNT(*) FROM ' . $this->table . ' WHERE ' . implode( ' AND ', $where );
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params );
		}
		return (int) $wpdb->get_var( $sql );
		// phpcs:enable
	}
}
