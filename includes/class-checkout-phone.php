<?php
/**
 * Makes the checkout phone number mandatory and validates it as a Bangladeshi
 * mobile number.
 *
 * This lives in the plugin because the CRM depends on it, not because it is
 * presentation: customers are unified by billing phone and every WhatsApp
 * reminder link is built from it. An order without a usable phone produces
 * reminder rows no crew member can act on.
 *
 * The site runs the WooCommerce BLOCK checkout, where `woocommerce_checkout_fields`
 * has no effect. Phone visibility there is driven by the `woocommerce_checkout_phone_field`
 * option ('hidden' | 'optional' | 'required'), read by
 * CartCheckoutUtils::get_phone_field_visibility(). Filtering the option at read
 * time is the supported lever and cannot drift if someone toggles the setting.
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enforces a required, valid phone number at checkout.
 */
class Econur_CRM_Checkout_Phone {

	/** Bangladeshi mobile: 01[3-9] + 8 digits. */
	const BD_MOBILE_PATTERN = '/^01[3-9]\d{8}$/';

	/**
	 * Register hooks.
	 */
	public function hooks() {
		// Block checkout: force the phone field to "required" whenever Woo reads it.
		add_filter( 'pre_option_woocommerce_checkout_phone_field', array( $this, 'force_required' ) );

		// Block checkout validation (Store API). Phone lives in the address group.
		add_action( 'woocommerce_blocks_validate_location_address_fields', array( $this, 'validate_block_address' ), 10, 2 );

		// Classic checkout, if the page is ever switched back to the shortcode.
		add_filter( 'woocommerce_billing_fields', array( $this, 'require_classic_phone' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic' ), 10, 2 );
	}

	/**
	 * Force the phone field visibility option to "required".
	 *
	 * Returning a non-false value from `pre_option_*` short-circuits the option
	 * read entirely. Remove this filter to hand control back to
	 * WooCommerce → Settings → Checkout.
	 *
	 * @return string
	 */
	public function force_required() {
		return 'required';
	}

	/**
	 * Normalise a submitted number to bare digits for validation.
	 *
	 * Accepts the shapes customers actually type: +8801..., 8801..., 01...,
	 * with spaces or dashes.
	 *
	 * @param string $phone Raw input.
	 * @return string Local-format digits (01XXXXXXXXX), or '' if unusable.
	 */
	public static function normalize( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '880' ) ) {
			$digits = '0' . substr( $digits, 3 );
		} elseif ( 0 === strpos( $digits, '1' ) && 10 === strlen( $digits ) ) {
			$digits = '0' . $digits;
		}
		return $digits;
	}

	/**
	 * Whether a number is a valid Bangladeshi mobile.
	 *
	 * @param string $phone Raw input.
	 * @return bool
	 */
	public static function is_valid( $phone ) {
		return (bool) preg_match( self::BD_MOBILE_PATTERN, self::normalize( $phone ) );
	}

	/**
	 * The customer-facing error message.
	 *
	 * @return string
	 */
	private function error_message() {
		return __( 'Please enter a valid Bangladeshi mobile number, e.g. 01712345678. We use it to confirm your order and arrange delivery.', 'econur-crm' );
	}

	/**
	 * Validate the phone on the block checkout (Store API).
	 *
	 * @param WP_Error $errors Error collector.
	 * @param array    $fields Submitted address fields.
	 */
	public function validate_block_address( $errors, $fields ) {
		if ( ! $errors instanceof WP_Error ) {
			return;
		}
		// Only validate when a phone was submitted for this address group; Woo
		// raises its own "required" error when it is missing entirely.
		if ( ! isset( $fields['phone'] ) || '' === trim( (string) $fields['phone'] ) ) {
			return;
		}
		if ( ! self::is_valid( $fields['phone'] ) ) {
			$errors->add( 'phone', $this->error_message() );
		}
	}

	/**
	 * Mark the phone required on the classic checkout.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public function require_classic_phone( $fields ) {
		if ( isset( $fields['billing_phone'] ) ) {
			$fields['billing_phone']['required'] = true;
		}
		return $fields;
	}

	/**
	 * Validate the phone on the classic checkout.
	 *
	 * @param array    $data   Posted data.
	 * @param WP_Error $errors Error collector.
	 */
	public function validate_classic( $data, $errors ) {
		if ( ! $errors instanceof WP_Error ) {
			return;
		}
		$phone = isset( $data['billing_phone'] ) ? $data['billing_phone'] : '';
		if ( '' === trim( (string) $phone ) ) {
			return; // Woo raises its own required-field error.
		}
		if ( ! self::is_valid( $phone ) ) {
			$errors->add( 'billing_phone', $this->error_message() );
		}
	}
}
