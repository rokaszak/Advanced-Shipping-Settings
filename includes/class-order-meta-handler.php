<?php
namespace ASS;

use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Save ship_by_date and deliver_by_date to order meta (HPOS compatible).
 */
class Order_Meta_Handler {

	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'woocommerce_checkout_create_order', [ $this, 'save_shipping_date_meta' ], 10, 2 );
		add_action( 'woocommerce_order_status_processing', [ $this, 'refresh_dates_on_late_payment' ], 1, 3 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'refresh_dates_on_late_payment' ], 1, 3 );
	}

	public function refresh_dates_on_late_payment( $order_id, $order = null, $transition = [] ): void {
		try {
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order_id );
			}
			$from = is_array( $transition ) ? (string) ( $transition['from'] ?? '' ) : '';
			if ( ! $order instanceof WC_Order || '' === $from ) {
				return;
			}
			$payable = (array) apply_filters( 'woocommerce_valid_order_statuses_for_payment', [ 'pending', 'failed' ], $order );
			if ( ! in_array( $from, $payable, true ) || 'asap' !== Pickup_Helper::rule_type( $order ) ) {
				return;
			}
			$rule = Pickup_Helper::get_rule( Pickup_Helper::get_method_id( $order ) );
			$tags = Pickup_Helper::order_tag_ids( $order );
			if ( null === $rule || 'asap' !== ( $rule['type'] ?? '' ) || null === $tags ) {
				return;
			}
			$dates   = Date_Calculator::instance()->calculate_dates_with_priority( $rule, Settings_Manager::instance()->get_holiday_dates(), $tags );
			$new     = (string) ( $dates['ship_by_date'] ?? '' );
			$old     = (string) $order->get_meta( 'ship_by_date' );
			$deliver = (string) ( $dates['deliver_by_date'] ?? '' );
			if ( '' === $new || '' === $deliver || ( '' !== $old && $new <= $old ) ) {
				return;
			}
			$old_deliver = (string) $order->get_meta( 'deliver_by_date' );
			$order->update_meta_data( 'ship_by_date', $new );
			$order->update_meta_data( 'deliver_by_date', $deliver );
			$order->save_meta_data();
			$order->add_order_note( sprintf( 'Apmokėta vėliau, pristatymo datos perskaičiuotos: išsiuntimas %1$s, numatomas pristatymas %2$s (buvo %3$s).', $new, $deliver, '' !== $old_deliver ? $old_deliver : '-' ) );
		} catch ( \Throwable $error ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Date refresh on payment failed for order ' . $order_id . ': ' . $error->getMessage(), [ 'source' => 'advanced-shipping-settings' ] );
			}
		}
	}

	/**
	 * Save shipping date meta to order.
	 */
	public function save_shipping_date_meta( WC_Order $order, array $data ): void {
		// Get shipping rate and rule from session/packages (order doesn't have shipping methods yet)
		$shipping_data = ass_get_current_shipping_rate_and_rule();
		if ( ! $shipping_data ) {
			return;
		}

		$rule = $shipping_data['rule'];

		if ( in_array( $rule['type'] ?? '', [ 'asap', 'by_date' ], true ) ) {
			$order->update_meta_data( Pickup_Helper::META_RULE_TYPE, $rule['type'] );
		}

		if ( 'asap' === $rule['type'] ) {
			// Calculate both dates server-side (no user input, fully secure)
			$holidays = Settings_Manager::instance()->get_holiday_dates();

			// Collect cart products tags
			$products_tags = [];
			$packages = WC()->shipping()->get_packages();
			foreach ( $packages as $package ) {
				foreach ( $package['contents'] as $item ) {
					$product = $item['data'];
					$products_tags[] = $product->get_tag_ids();
				}
			}

			$dates = Date_Calculator::instance()->calculate_dates_with_priority( $rule, $holidays, $products_tags );
			
			if ( ! empty( $dates['ship_by_date'] ) ) {
				$order->update_meta_data( 'ship_by_date', $dates['ship_by_date'] );
			}
			if ( ! empty( $dates['deliver_by_date'] ) ) {
				$order->update_meta_data( 'deliver_by_date', $dates['deliver_by_date'] );
			}
		} elseif ( 'by_date' === $rule['type'] ) {
			// User selects deliver_by_date, ship_by_date equals deliver_by_date
			if ( ! empty( $_POST['deliver_by_date'] ) ) {
				$deliver_by_date = sanitize_text_field( wp_unslash( $_POST['deliver_by_date'] ) );
				$order->update_meta_data( 'deliver_by_date', $deliver_by_date );
				// For reservation-based methods, ship_by_date equals deliver_by_date
				$order->update_meta_data( 'ship_by_date', $deliver_by_date );

				$pickup_time = Pickup_Helper::rule_time_window( $rule, $deliver_by_date );
				if ( '' !== $pickup_time ) {
					$order->update_meta_data( Pickup_Helper::META_TIME, $pickup_time );
				}
			}
		}
	}
}

