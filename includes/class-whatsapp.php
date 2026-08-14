<?php
/**
 * WhatsApp deep-link + drafted-message builder.
 *
 * Sending is SEMI-automated by design: WordPress cannot send WhatsApp without a
 * paid, approval-gated API. This produces a one-tap wa.me link with a pre-filled
 * nudge so staff send with one tap, then mark the reminder "Sent". A real
 * WhatsApp Business API can hook `econur_reminder_due` later. (spec §7.1)
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WhatsApp helper.
 */
class Econur_CRM_WhatsApp {

	/**
	 * Normalise a Bangladeshi number to international (8801XXXXXXXXX) digits.
	 *
	 * @param string $phone Raw phone.
	 * @return string Digits only, or '' if empty.
	 */
	public function normalize_phone( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '880' ) ) {
			return $digits;
		}
		if ( 0 === strpos( $digits, '0' ) ) {
			return '88' . $digits; // 01XXXXXXXXX -> 8801XXXXXXXXX.
		}
		if ( 0 === strpos( $digits, '1' ) && 10 === strlen( $digits ) ) {
			return '880' . $digits; // 1XXXXXXXXX -> 8801XXXXXXXXX.
		}
		return $digits;
	}

	/**
	 * The drafted nudge message for a reminder row.
	 *
	 * @param object $row Reminder row.
	 * @return string
	 */
	public function message_for( $row ) {
		$name    = ! empty( $row->customer_name ) ? $row->customer_name : __( 'there', 'econur-crm' );
		$product = $row->product_id ? get_the_title( $row->product_id ) : '';

		if ( 'special_date' === $row->reminder_type ) {
			$message = sprintf(
				/* translators: %s: customer name. */
				__( 'Hi %s! A special day is coming up 🎁 — here is a little treat from Econur. Reply here to order with cash on delivery.', 'econur-crm' ),
				$name
			);
		} else {
			$message = sprintf(
				/* translators: 1: customer name, 2: product name. */
				__( 'Hi %1$s! Running low on your %2$s? We can deliver a fresh bar with cash on delivery — just reply here and we will sort it out. 🌿', 'econur-crm' ),
				$name,
				$product ? $product : __( 'Econur soap', 'econur-crm' )
			);
		}

		return apply_filters( 'econur_reminder_message', $message, $row );
	}

	/**
	 * The wa.me deep link with the drafted message pre-filled.
	 *
	 * @param object $row Reminder row.
	 * @return string URL, or '' if no valid phone.
	 */
	public function link_for( $row ) {
		$phone = $this->normalize_phone( $row->customer_phone );
		if ( '' === $phone ) {
			return '';
		}
		return 'https://wa.me/' . $phone . '?text=' . rawurlencode( $this->message_for( $row ) );
	}
}
