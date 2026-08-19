<?php
/**
 * Reminders worklist (WP_List_Table). Filterable by bucket + type, with a
 * one-tap WhatsApp deep link and Mark-Sent / Dismiss row actions. (spec §7.2)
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
 * Reminders table.
 */
class Econur_CRM_Reminders_Table extends WP_List_Table {

	/** @var Econur_CRM_Reminder_Repository */
	private $repo;

	/** @var Econur_CRM_WhatsApp */
	private $wa;

	public function __construct( $repo, $wa ) {
		parent::__construct(
			array(
				'singular' => 'reminder',
				'plural'   => 'reminders',
				'ajax'     => false,
			)
		);
		$this->repo = $repo;
		$this->wa   = $wa;
	}

	/**
	 * @return array
	 */
	public function get_columns() {
		return array(
			'customer' => __( 'Customer', 'econur-crm' ),
			'product'  => __( 'Product', 'econur-crm' ),
			'type'     => __( 'Type', 'econur-crm' ),
			'created'  => __( 'Created', 'econur-crm' ),
			'due_date' => __( 'Due', 'econur-crm' ),
			'status'   => __( 'Status', 'econur-crm' ),
			'actions'  => __( 'Send', 'econur-crm' ),
		);
	}

	/**
	 * Current bucket from the query string.
	 *
	 * @return string
	 */
	private function current_bucket() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		return isset( $_GET['bucket'] ) ? sanitize_key( wp_unslash( $_GET['bucket'] ) ) : 'open';
	}

	/**
	 * Load rows for the active bucket.
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array() );

		$today = current_time( 'Y-m-d' );
		$args  = array( 'limit' => 300 );

		switch ( $this->current_bucket() ) {
			case 'overdue':
				$args['status']     = 'pending';
				$args['due_before'] = gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) );
				break;
			case 'upcoming':
				$args['status']    = 'pending';
				$args['due_after'] = $today;
				break;
			case 'sent':
				$args['status'] = 'sent';
				break;
			case 'due_today':
				$args['status'] = 'pending';
				$args['due_on'] = $today;
				break;
			case 'open':
			default:
				/*
				 * The crew worklist: everything that has come due and has not been
				 * closed, however long ago it landed. A reminder never falls off this
				 * list on its own — only Mark Sent / Dismiss removes it.
				 */
				$args['status']     = 'pending';
				$args['due_before'] = $today; // Inclusive of today (SQL uses <=).
				break;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['rtype'] ) ) {
			$args['type'] = sanitize_key( wp_unslash( $_GET['rtype'] ) );
		}

		$this->items = $this->repo->query( $args );
	}

	public function column_customer( $item ) {
		return esc_html( $item->customer_name ? $item->customer_name : '—' ) .
			'<br><span class="description">' . esc_html( $item->customer_phone ) . '</span>';
	}

	public function column_product( $item ) {
		$name   = $item->product_id ? get_the_title( $item->product_id ) : '—';
		$weight = $item->variation_weight ? ' (' . esc_html( $item->variation_weight ) . ')' : '';
		return esc_html( $name ) . $weight;
	}

	public function column_type( $item ) {
		$labels = array(
			'repurchase_1' => __( 'Repurchase #1', 'econur-crm' ),
			'repurchase_2' => __( 'Repurchase #2', 'econur-crm' ),
			'special_date' => __( 'Special date', 'econur-crm' ),
			'custom'       => __( 'Custom', 'econur-crm' ),
		);
		return isset( $labels[ $item->reminder_type ] ) ? esc_html( $labels[ $item->reminder_type ] ) : esc_html( $item->reminder_type );
	}

	/**
	 * When the reminder was generated, plus how long it has been waiting. Lets a
	 * crew member tell a fresh reminder from one that has been sitting for weeks.
	 *
	 * @param object $item Reminder row.
	 * @return string
	 */
	public function column_created( $item ) {
		if ( empty( $item->created_at ) ) {
			return '—';
		}

		$date = esc_html( gmdate( 'Y-m-d', strtotime( $item->created_at ) ) );
		$age  = $this->days_between( $item->created_at, current_time( 'mysql' ) );

		if ( $age < 1 ) {
			return $date . '<br><span class="description">' . esc_html__( 'today', 'econur-crm' ) . '</span>';
		}

		return $date . '<br><span class="description">' . sprintf(
			/* translators: %d: number of days. */
			esc_html( _n( '%d day ago', '%d days ago', $age, 'econur-crm' ) ),
			(int) $age
		) . '</span>';
	}

	public function column_due_date( $item ) {
		$today = current_time( 'Y-m-d' );
		$class = '';
		$note  = '';

		if ( 'pending' === $item->status && $item->due_date ) {
			if ( $item->due_date < $today ) {
				$class = 'econ-due-overdue';
				$late  = $this->days_between( $item->due_date, $today );
				$note  = '<br><span class="econ-due-overdue">' . sprintf(
					/* translators: %d: number of days a reminder is late. */
					esc_html( _n( 'overdue by %d day', 'overdue by %d days', $late, 'econur-crm' ) ),
					(int) $late
				) . '</span>';
			} elseif ( $item->due_date === $today ) {
				$class = 'econ-due-today';
				$note  = '<br><span class="description">' . esc_html__( 'due today', 'econur-crm' ) . '</span>';
			}
		}

		return '<span class="' . esc_attr( $class ) . '">' . esc_html( $item->due_date ) . '</span>' . $note;
	}

	/**
	 * Whole days between two date/datetime strings (never negative).
	 *
	 * @param string $from Earlier date.
	 * @param string $to   Later date.
	 * @return int
	 */
	private function days_between( $from, $to ) {
		$a = strtotime( (string) $from );
		$b = strtotime( (string) $to );
		if ( ! $a || ! $b || $b <= $a ) {
			return 0;
		}
		return (int) floor( ( $b - $a ) / DAY_IN_SECONDS );
	}

	public function column_status( $item ) {
		return '<span class="econ-status econ-status--' . esc_attr( $item->status ) . '">' . esc_html( ucfirst( $item->status ) ) . '</span>';
	}

	public function column_actions( $item ) {
		$out    = '';
		$link   = $item->whatsapp_link ? $item->whatsapp_link : $this->wa->link_for( $item );
		$bucket = $this->current_bucket();

		if ( $link ) {
			$out .= '<a class="button button-primary" target="_blank" rel="noopener noreferrer" href="' . esc_url( $link ) . '">' . esc_html__( 'WhatsApp', 'econur-crm' ) . '</a> ';
		}
		if ( 'sent' !== $item->status ) {
			$base    = 'admin.php?page=econur-crm-reminders&bucket=' . $bucket . '&id=' . (int) $item->id;
			$sent    = wp_nonce_url( admin_url( $base . '&action=mark_sent' ), 'econur_reminder_' . $item->id );
			$dismiss = wp_nonce_url( admin_url( $base . '&action=dismiss' ), 'econur_reminder_' . $item->id );
			$out    .= '<a class="button" href="' . esc_url( $sent ) . '">' . esc_html__( 'Mark sent', 'econur-crm' ) . '</a> ';
			$out    .= '<a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'econur-crm' ) . '</a>';
		}
		return $out;
	}

	public function no_items() {
		esc_html_e( 'No reminders in this view.', 'econur-crm' );
	}
}
