<?php
namespace ASS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Missed_Pickup_Admin {

	const NONCE      = 'ass_missed_pickup';
	const CAPABILITY = 'edit_shop_orders';
	const MAX_CHECK  = 200;

	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_ass_missed_options', [ $this, 'ajax_options' ] );
		add_action( 'wp_ajax_ass_missed_reschedule', [ $this, 'ajax_reschedule' ] );
		add_action( 'wp_ajax_ass_missed_check', [ $this, 'ajax_check' ] );
	}

	private function verify_request(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'advanced-shipping-settings' ) ], 403 );
		}
	}

	private function verify(): \WC_Order {
		$this->verify_request();

		$order = wc_get_order( isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0 );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			wp_send_json_error( [ 'message' => __( 'Order not found.', 'advanced-shipping-settings' ) ] );
		}
		if ( ! Missed_Pickup::is_missed( $order ) ) {
			wp_send_json_error( [ 'message' => __( 'This order is not a missed pickup any more. Reload the page.', 'advanced-shipping-settings' ) ] );
		}

		return $order;
	}

	private static function product_tags( \WC_Order $order ): array {
		$tags = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( $product instanceof \WC_Product ) {
				$tags[] = $product->get_tag_ids();
			}
		}
		return $tags;
	}

	private static function date_label( array $date_info ): string {
		$date = (string) $date_info['date'];
		$text = Pickup_Helper::date_info_label( $date_info );
		$day  = Pickup_Helper::day_name( $date );
		$head = '' !== $day ? $date . ' · ' . $day : $date;
		return 0 === strpos( $text, $date ) ? $head . substr( $text, strlen( $date ) ) : $head . ' · ' . $text;
	}

	private static function zones(): array {
		$zone_ids   = array_keys( \WC_Shipping_Zones::get_zones() );
		$zone_ids[] = 0;
		return array_map(
			static function ( $zone_id ) {
				return new \WC_Shipping_Zone( (int) $zone_id );
			},
			$zone_ids
		);
	}

	public static function locations_for( \WC_Order $order ): array {
		$own           = Pickup_Helper::own_locations();
		$products_tags = self::product_tags( $order );
		$locations     = [];

		foreach ( self::zones() as $zone ) {
			foreach ( (array) $zone->get_shipping_methods( true ) as $method ) {
				if ( ! $method instanceof \WC_Shipping_Method ) {
					continue;
				}
				$method_id   = (string) $method->id;
				$instance_id = (int) $method->instance_id;
				if ( ! array_key_exists( $method_id, $own ) || $instance_id <= 0 ) {
					continue;
				}

				$rule = Pickup_Helper::get_rule( $method_id );
				if ( null === $rule || 'by_date' !== ( $rule['type'] ?? '' ) ) {
					continue;
				}

				$dates = [];
				foreach ( Checkout_Handler::available_dates_for_tags( $rule, $products_tags, true ) as $date_info ) {
					$label = self::date_label( $date_info );
					if ( ! Shipping_Filter::instance()->is_date_visible( $date_info ) ) {
						$label .= ' · Įprasta rezervacija uždaryta';
					}
					$dates[ (string) $date_info['date'] ] = $label;
				}

				$title = trim( (string) $method->get_title() );
				$key   = $method_id . ':' . $instance_id;

				$locations[ $key ] = [
					'key'         => $key,
					'method_id'   => $method_id,
					'instance_id' => $instance_id,
					'title'       => '' !== $title ? $title : (string) $own[ $method_id ],
					'label'       => Pickup_Helper::method_display_name( $method_id, '' !== $title ? $title : (string) $own[ $method_id ] ),
					'rule'        => $rule,
					'dates'       => $dates,
				];
			}
		}

		return $locations;
	}

	public function ajax_check(): void {
		$this->verify_request();

		$raw = isset( $_POST['order_ids'] ) ? wp_unslash( $_POST['order_ids'] ) : [];
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $raw ) ) ) ), 0, self::MAX_CHECK );
		if ( ! $ids ) {
			wp_send_json_error( [ 'message' => __( 'Select at least one order first.', 'advanced-shipping-settings' ) ] );
		}

		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 300 );
		}

		$user   = wp_get_current_user();
		$name   = $user && $user->exists() ? trim( (string) $user->display_name ) : '';
		$name   = '' !== $name ? $name : ( $user && $user->exists() ? (string) $user->user_login : '-' );
		$result = Missed_Pickup::instance()->check_orders( $ids, 0, $name );
		if ( null === $result ) {
			wp_send_json_error( [ 'message' => __( 'A check is already running. Try again in a minute.', 'advanced-shipping-settings' ) ] );
		}

		wp_send_json_success( $result );
	}

	public function ajax_options(): void {
		$order     = $this->verify();
		$item      = Pickup_Helper::get_shipping_item( $order );
		$current   = $item ? (string) $item->get_method_id() . ':' . (int) $item->get_instance_id() : '';
		$locations = [];

		foreach ( self::locations_for( $order ) as $location ) {
			$dates = [];
			foreach ( $location['dates'] as $date => $label ) {
				$dates[] = [
					'date'  => (string) $date,
					'label' => (string) $label,
				];
			}
			$locations[] = [
				'key'   => $location['key'],
				'label' => $location['label'],
				'dates' => $dates,
			];
		}

		wp_send_json_success(
			[
				'number'      => (string) $order->get_order_number(),
				'current'     => $current,
				'currentDate' => Pickup_Helper::get_pickup_date( $order ),
				'locations'   => $locations,
			]
		);
	}

	public function ajax_reschedule(): void {
		$order     = $this->verify();
		$key       = isset( $_POST['location'] ) ? sanitize_text_field( wp_unslash( $_POST['location'] ) ) : '';
		$date      = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
		$locations = self::locations_for( $order );
		$location  = $locations[ $key ] ?? null;

		if ( null === $location ) {
			wp_send_json_error( [ 'message' => __( 'Choose a pickup location.', 'advanced-shipping-settings' ) ] );
		}
		if ( '' === $date || ! isset( $location['dates'][ $date ] ) ) {
			wp_send_json_error( [ 'message' => __( 'This date is not available for the chosen location. Reload and try again.', 'advanced-shipping-settings' ) ] );
		}

		$item = Pickup_Helper::get_shipping_item( $order );
		if ( ! $item ) {
			wp_send_json_error( [ 'message' => __( 'The order has no shipping method.', 'advanced-shipping-settings' ) ] );
		}

		$old_location = (string) $item->get_name();
		$old_date     = Pickup_Helper::get_pickup_date( $order );
		$time         = Pickup_Helper::rule_time_window( $location['rule'], $date );

		try {
			if ( function_exists( 'WC' ) ) {
				WC()->payment_gateways();
			}

			$item->set_method_id( $location['method_id'] );
			$item->set_instance_id( $location['instance_id'] );
			$item->set_method_title( $location['title'] );

			$order->update_meta_data( 'deliver_by_date', $date );
			$order->update_meta_data( 'ship_by_date', $date );
			$order->update_meta_data( Pickup_Helper::META_RULE_TYPE, 'by_date' );
			if ( '' !== $time ) {
				$order->update_meta_data( Pickup_Helper::META_TIME, $time );
			} else {
				$order->delete_meta_data( Pickup_Helper::META_TIME );
			}
			$order->save();

			$note = sprintf(
				__( 'Pickup rescheduled from %1$s (%2$s) to %3$s (%4$s).', 'advanced-shipping-settings' ),
				'' !== $old_location ? $old_location : '-',
				'' !== $old_date ? $old_date : '-',
				$location['title'],
				$date
			);
			$order->update_status( 'processing', $note, true );
		} catch ( \Throwable $error ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Missed pickup reschedule failed for order ' . $order->get_id() . ': ' . $error->getMessage(), [ 'source' => 'advanced-shipping-settings' ] );
			}
			wp_send_json_error( [ 'message' => __( 'The order could not be rescheduled.', 'advanced-shipping-settings' ) ] );
		}

		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof \WC_Order || 'processing' !== $order->get_status() ) {
			wp_send_json_error( [ 'message' => __( 'The dates were saved, but the status could not be changed to processing.', 'advanced-shipping-settings' ) ] );
		}

		wp_send_json_success( [ 'status' => $order->get_status() ] );
	}
}
