<?php
/**
 * Rules-based value ladder (NOT ML — scoped accordingly, spec §6).
 *
 * Marketing edits simple rules in the CRM admin; the account dashboard shows a
 * "recommended next product" for logged-in returning customers. Rules are stored
 * as one line each: "category_slug | min_days_since_last | recommend_product_id | badge".
 *
 * @package Econur_CRM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value-ladder engine.
 */
class Econur_CRM_Value_Ladder {

	const OPTION = 'econur_offer_rules';

	/**
	 * Set once the full offers list has rendered on this request, so the single
	 * "picked for you" card can stand down.
	 *
	 * @var bool
	 */
	private $offers_rendered = false;

	/**
	 * Register hooks.
	 */
	public function hooks() {
		// The theme exposes this on the My Account dashboard (spec §6).
		add_action( 'econur_account_recommendation', array( $this, 'render_account_recommendation' ) );
		// The profile page shows every offer the customer qualifies for.
		add_action( 'econur_account_offers', array( $this, 'render_account_offers' ) );
	}

	/**
	 * Parse the admin-editable rules option.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function get_rules() {
		$raw   = (string) get_option( self::OPTION, '' );
		$rules = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts   = array_map( 'trim', explode( '|', $line ) );
			$rules[] = array(
				'category' => isset( $parts[0] ) && '' !== $parts[0] ? $parts[0] : 'any',
				'min_days' => isset( $parts[1] ) ? (int) $parts[1] : 0,
				'product'  => isset( $parts[2] ) ? (int) $parts[2] : 0,
				'badge'    => isset( $parts[3] ) ? $parts[3] : '',
			);
		}
		return $rules;
	}

	/**
	 * Evaluate rules for a user; return the first matching recommendation.
	 *
	 * @param int $user_id User id.
	 * @return array{product:WC_Product,badge:string}|null
	 */
	public function recommend_for_user( $user_id ) {
		$all = $this->recommend_all_for_user( $user_id );
		return $all ? $all[0] : null;
	}

	/**
	 * Every offer a customer currently qualifies for, in rule order.
	 *
	 * The dashboard shows one; the profile page shows the lot. Duplicate products
	 * are collapsed so two rules pointing at the same bar don't read as two
	 * separate offers.
	 *
	 * @param int $user_id User id.
	 * @return array<int,array{product:WC_Product,badge:string}>
	 */
	public function recommend_all_for_user( $user_id ) {
		$rules = $this->get_rules();
		if ( empty( $rules ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => 5,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'status'      => array( 'wc-processing', 'wc-completed' ),
			)
		);
		if ( empty( $orders ) ) {
			return array();
		}

		$last = $orders[0];
		$days = 0;
		if ( $last->get_date_created() ) {
			$days = (int) floor( ( time() - $last->get_date_created()->getTimestamp() ) / DAY_IN_SECONDS );
		}

		$bought_cats = array();
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				$terms = get_the_terms( $item->get_product_id(), 'product_cat' );
				if ( $terms && ! is_wp_error( $terms ) ) {
					foreach ( $terms as $term ) {
						$bought_cats[ $term->slug ] = true;
					}
				}
			}
		}

		$matches = array();
		$seen    = array();
		foreach ( $rules as $rule ) {
			$cat_ok  = ( 'any' === $rule['category'] ) || isset( $bought_cats[ $rule['category'] ] );
			$days_ok = $days >= $rule['min_days'];
			if ( ! $cat_ok || ! $days_ok || ! $rule['product'] || isset( $seen[ $rule['product'] ] ) ) {
				continue;
			}
			$product = wc_get_product( $rule['product'] );
			if ( $product && $product->is_purchasable() ) {
				$seen[ $rule['product'] ] = true;
				$matches[]                = array(
					'product' => $product,
					'badge'   => $rule['badge'],
				);
			}
		}
		return $matches;
	}

	/**
	 * Render every qualifying offer on the profile page.
	 *
	 * @param int $user_id User id.
	 */
	public function render_account_offers( $user_id ) {
		$this->offers_rendered = true;

		$offers = $this->recommend_all_for_user( $user_id );
		if ( empty( $offers ) ) {
			return;
		}
		?>
		<section class="econ-profile__section econ-offers">
			<h2 class="econ-profile__heading"><?php esc_html_e( 'Offers for you', 'econur-crm' ); ?></h2>
			<ul class="econ-offers__list">
				<?php foreach ( $offers as $offer ) : ?>
					<?php $product = $offer['product']; ?>
					<li class="econ-offers__item">
						<a class="econ-offers__link" href="<?php echo esc_url( get_permalink( $product->get_id() ) ); ?>">
							<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail' ) ); ?>
							<span class="econ-offers__body">
								<?php if ( $offer['badge'] ) : ?>
									<span class="econ-offers__badge"><?php echo esc_html( $offer['badge'] ); ?></span>
								<?php endif; ?>
								<span class="econ-offers__name"><?php echo esc_html( $product->get_name() ); ?></span>
								<span class="econ-offers__price"><?php echo wp_kses_post( $product->get_price_html() ); ?></span>
							</span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Render the recommendation on the My Account dashboard.
	 *
	 * @param int $user_id User id.
	 */
	public function render_account_recommendation( $user_id ) {
		// The profile's full offers list has already covered this; don't say the
		// same thing twice on one page.
		if ( $this->offers_rendered ) {
			return;
		}
		$rec = $this->recommend_for_user( $user_id );
		if ( ! $rec ) {
			return;
		}
		$product = $rec['product'];
		?>
		<div class="econ-account-reco">
			<h3><?php esc_html_e( 'Picked for you', 'econur-crm' ); ?></h3>
			<a class="econ-account-reco__card" href="<?php echo esc_url( get_permalink( $product->get_id() ) ); ?>">
				<?php echo wp_kses_post( $product->get_image( 'thumbnail' ) ); ?>
				<span class="econ-account-reco__body">
					<span class="econ-account-reco__name"><?php echo esc_html( $product->get_name() ); ?></span>
					<?php if ( $rec['badge'] ) : ?>
						<span class="econ-account-reco__badge"><?php echo esc_html( $rec['badge'] ); ?></span>
					<?php endif; ?>
				</span>
			</a>
		</div>
		<?php
	}
}
