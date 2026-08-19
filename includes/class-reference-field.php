<?php
/**
 * Checkout "Reference" field — captures who told the customer about Econur.
 *
 * This lives in the plugin rather than the theme on purpose: a referral source
 * is CRM attribution data, and this plugin owns all CRM data so it survives a
 * theme redesign (see the plugin header). The theme only styles it.
 *
 * The live checkout is the WooCommerce *block* checkout, so the field is
 * registered through the Additional Checkout Fields API (Woo 8.9+) — the only
 * supported way to add a field there. `woocommerce_checkout_fields` is ignored
 * by the block checkout entirely. A classic-checkout fallback is registered
 * only when the checkout page has no checkout block, so the two paths can never
 * both render and produce a duplicate field.
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers, stores and surfaces the checkout reference field.
 */
class Econur_CRM_Reference_Field {

	/** Additional Checkout Fields API id (namespaced, required by the API). */
	const FIELD_ID = 'econur/reference';

	/** Meta key the block API writes to (group prefix + field id). */
	const BLOCK_META_KEY = '_wc_other/econur/reference';

	/** Meta key the classic-checkout fallback writes to. */
	const CLASSIC_META_KEY = '_econur_reference';

	/** Maximum stored length. */
	const MAX_LENGTH = 100;

	/**
	 * Register hooks.
	 */
	public function hooks() {
		add_action( 'woocommerce_init', array( $this, 'register_field' ) );
		add_filter( 'woocommerce_sanitize_additional_field', array( $this, 'sanitize_block_value' ), 10, 2 );

		// Classic-checkout fallback (only used if the checkout page has no block).
		add_filter( 'woocommerce_checkout_fields', array( $this, 'add_classic_field' ), 30 );
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_classic_field' ) );

		// Surface it wherever staff read an order.
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_order' ) );
		add_filter( 'woocommerce_email_order_meta_fields', array( $this, 'add_to_emails' ), 10, 3 );
	}

	/**
	 * Field label — single source of truth so every surface agrees.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Who told you about us?', 'econur-crm' );
	}

	/**
	 * Register the field with the block checkout.
	 *
	 * Guarded: the API throws if a field id is already taken or malformed, and a
	 * fatal here would take down the whole checkout.
	 */
	public function register_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'            => self::FIELD_ID,
					'label'         => self::label(),
					'optionalLabel' => __( 'Who told you about us? (optional)', 'econur-crm' ),
					'location'      => 'order',
					'type'          => 'text',
					'required'      => false,
					'attributes'    => array(
						'autocomplete' => 'off',
						'placeholder'  => __( 'Name of the person or page that referred you', 'econur-crm' ),
						'maxLength'    => self::MAX_LENGTH,
					),
				)
			);
		} catch ( Exception $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Econur CRM: reference field registration failed — ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * Clamp and clean the submitted value (block checkout).
	 *
	 * @param mixed  $value     Raw submitted value.
	 * @param string $field_key Field id being sanitized.
	 * @return mixed
	 */
	public function sanitize_block_value( $value, $field_key ) {
		if ( self::FIELD_ID !== $field_key ) {
			return $value;
		}
		return self::clean( $value );
	}

	/**
	 * Whether the checkout page renders the checkout block.
	 *
	 * @return bool
	 */
	private function checkout_is_block_based() {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Utils\BlocksUtils' ) && ! class_exists( 'WC_Blocks_Utils' ) ) {
			return false;
		}
		$page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
		if ( $page_id <= 0 ) {
			return false;
		}
		if ( class_exists( 'WC_Blocks_Utils' ) ) {
			$blocks = WC_Blocks_Utils::get_blocks_from_page( 'woocommerce/checkout', $page_id );
			return ! empty( $blocks );
		}
		return false;
	}

	/**
	 * Classic-checkout fallback field.
	 *
	 * @param array $fields Checkout fields.
	 * @return array
	 */
	public function add_classic_field( $fields ) {
		if ( $this->checkout_is_block_based() ) {
			return $fields; // Block checkout already renders it — do not double up.
		}

		$fields['order'][ self::CLASSIC_META_KEY ] = array(
			'type'        => 'text',
			'label'       => self::label(),
			'placeholder' => __( 'Name of the person or page that referred you', 'econur-crm' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 120,
			'maxlength'   => self::MAX_LENGTH,
		);

		return $fields;
	}

	/**
	 * Persist the classic-checkout value.
	 *
	 * Nonce verification is handled by WooCommerce before this hook fires.
	 *
	 * @param int $order_id Order id.
	 */
	public function save_classic_field( $order_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce upstream.
		if ( empty( $_POST[ self::CLASSIC_META_KEY ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$value = self::clean( wp_unslash( $_POST[ self::CLASSIC_META_KEY ] ) );
		if ( '' === $value ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( self::CLASSIC_META_KEY, $value );
		$order->save();
	}

	/**
	 * Read the reference off an order, whichever checkout wrote it.
	 *
	 * @param WC_Order|int $order Order or id.
	 * @return string Empty string when not supplied.
	 */
	public static function get( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order instanceof WC_Order ) {
			return '';
		}

		$value = (string) $order->get_meta( self::BLOCK_META_KEY );
		if ( '' === trim( $value ) ) {
			$value = (string) $order->get_meta( self::CLASSIC_META_KEY );
		}
		return trim( $value );
	}

	/**
	 * Show the reference on the admin order screen.
	 *
	 * @param WC_Order $order Order being edited.
	 */
	public function render_admin_order( $order ) {
		$value = self::get( $order );
		if ( '' === $value ) {
			return;
		}
		echo '<p><strong>' . esc_html( self::label() ) . '</strong><br>' . esc_html( $value ) . '</p>';
	}

	/**
	 * Include the reference in order emails.
	 *
	 * @param array    $fields Existing meta fields.
	 * @param bool     $sent_to_admin Whether this is the admin email.
	 * @param WC_Order $order  Order.
	 * @return array
	 */
	public function add_to_emails( $fields, $sent_to_admin, $order ) {
		if ( ! $sent_to_admin ) {
			return $fields; // Staff-facing only; the customer already knows who referred them.
		}
		$value = self::get( $order );
		if ( '' === $value ) {
			return $fields;
		}
		$fields['econur_reference'] = array(
			'label' => self::label(),
			'value' => $value,
		);
		return $fields;
	}

	/**
	 * Trim, strip and clamp a submitted value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean( $value ) {
		$value = sanitize_text_field( (string) $value );
		if ( function_exists( 'mb_substr' ) ) {
			return trim( mb_substr( $value, 0, self::MAX_LENGTH ) );
		}
		return trim( substr( $value, 0, self::MAX_LENGTH ) );
	}
}
