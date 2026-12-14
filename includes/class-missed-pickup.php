<?php
namespace ASS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Missed_Pickup {

	const META_FLAG  = 'pickup_missed';
	const META_RULES = 'pickup_missed_rules';
	const CRON_HOOK  = 'ass_missed_pickup_check';
	const LOCK       = 'ass_missed_pickup_lock';
	const START_HOUR = 8;
	const BATCH      = 50;
	const EMAIL_KEY  = 'ASS_Email_Missed_Pickup';
	const RULES_KEY  = 'missed_rules';

	private static $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'schedule' ] );
		add_action( self::CRON_HOOK, [ $this, 'run' ] );
		add_filter( 'woocommerce_email_classes', [ $this, 'register_email_class' ] );
		add_action( 'woocommerce_before_order_object_save', [ $this, 'guard_ready_status' ], 10, 1 );
		add_action( 'woocommerce_order_status_changed', [ $this, 'clear_flag' ], 10, 4 );
		add_action( 'woocommerce_email_order_meta', [ $this, 'email_rules' ], 20, 4 );
	}

	public static function is_missed( \WC_Order $order ): bool {
		return 'on-hold' === $order->get_status() && '' !== (string) $order->get_meta( self::META_FLAG );
	}

	public static function saved_rules( \WC_Order $order ): string {
		return trim( (string) $order->get_meta( self::META_RULES ) );
	}

	public static function rules_for( string $method_id, int $instance_id ): string {
		if ( '' === $method_id || $instance_id <= 0 ) {
			return '';
		}
		$settings = get_option( 'woocommerce_' . $method_id . '_' . $instance_id . '_settings', [] );
		return is_array( $settings ) && isset( $settings[ self::RULES_KEY ] ) && is_scalar( $settings[ self::RULES_KEY ] ) ? trim( (string) $settings[ self::RULES_KEY ] ) : '';
	}

	public static function order_rules( \WC_Order $order ): string {
		if ( ! Pickup_Helper::uses_own_pickup( $order ) ) {
			return '';
		}
		$item = Pickup_Helper::get_shipping_item( $order );
		return $item ? self::rules_for( (string) $item->get_method_id(), (int) $item->get_instance_id() ) : '';
	}

	public static function rules_html( string $rules ): string {
		return wp_kses_post( wpautop( make_clickable( wptexturize( $rules ) ) ) );
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	public function run(): void {
		if ( ! function_exists( 'wc_get_orders' ) || (int) wp_date( 'G' ) < self::START_HOUR ) {
			return;
		}

		$ids = wc_get_orders(
			[
				'type'    => 'shop_order',
				'status'  => [ Pickup_Helper::STATUS_READY ],
				'limit'   => -1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'return'  => 'ids',
			]
		);

		$this->check_orders( is_array( $ids ) ? $ids : [], self::BATCH );
	}

	public function check_orders( array $ids, int $limit = 0, string $checked_by = '' ): ?array {
		if ( get_transient( self::LOCK ) ) {
			return null;
		}

		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );

		$result = [
			'held'    => [],
			'skipped' => [],
		];

		try {
			$today = wp_date( 'Y-m-d' );
			foreach ( $ids as $id ) {
				if ( $limit > 0 && count( $result['held'] ) >= $limit ) {
					break;
				}
				$id     = absint( $id );
				$number = (string) $id;
				try {
					$order = wc_get_order( $id );
					if ( ! $order instanceof \WC_Order ) {
						$result['skipped'][] = [
							'number' => $number,
							'reason' => __( 'order not found', 'advanced-shipping-settings' ),
						];
						continue;
					}
					$number = (string) $order->get_order_number();
					$reason = $this->hold( $order, $today, $checked_by );
					if ( '' === $reason ) {
						$result['held'][] = $number;
					} else {
						$result['skipped'][] = [
							'number' => $number,
							'reason' => $reason,
						];
					}
				} catch ( \Throwable $error ) {
					$this->log( 'Missed pickup hold failed for order ' . $id . ': ' . $error->getMessage() );
					$result['skipped'][] = [
						'number' => $number,
						'reason' => __( 'unexpected error', 'advanced-shipping-settings' ),
					];
				}
			}
		} finally {
			delete_transient( self::LOCK );
		}

		return $result;
	}

	private function hold( \WC_Order $order, string $today, string $checked_by ): string {
		if ( 'shop_order' !== $order->get_type() || Pickup_Helper::STATUS_READY !== $order->get_status() ) {
			return sprintf( __( 'not ready for pickup (status "%s")', 'advanced-shipping-settings' ), Pickup_Helper::status_label( $order->get_status() ) );
		}
		if ( ! Pickup_Helper::uses_own_pickup( $order ) || ! Pickup_Helper::is_reservation_order( $order ) ) {
			return __( 'not a reservation at one of your pickup locations', 'advanced-shipping-settings' );
		}

		$date = Pickup_Helper::get_pickup_date( $order );
		if ( '' === $date ) {
			return __( 'no reservation date', 'advanced-shipping-settings' );
		}
		if ( $date >= $today ) {
			return sprintf( __( 'reservation date %s has not passed yet', 'advanced-shipping-settings' ), $date );
		}

		$rules = self::order_rules( $order );
		if ( '' === $rules ) {
			return __( 'the pickup location has no missed pickup rules text', 'advanced-shipping-settings' );
		}

		$note = sprintf( __( 'Not picked up on the reservation date (%s). Put on hold automatically.', 'advanced-shipping-settings' ), $date );
		if ( '' !== $checked_by ) {
			$note .= ' ' . sprintf( __( 'Checked manually by %s.', 'advanced-shipping-settings' ), $checked_by );
		}

		$order->update_meta_data( self::META_FLAG, (string) time() );
		$order->update_meta_data( self::META_RULES, $rules );
		$order->update_status( 'on-hold', $note );

		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof \WC_Order || ! self::is_missed( $order ) ) {
			return __( 'the status could not be changed', 'advanced-shipping-settings' );
		}

		$this->send_email( $order );

		return '';
	}

	private function send_email( \WC_Order $order ): void {
		try {
			$emails = WC()->mailer()->get_emails();
			if ( isset( $emails[ self::EMAIL_KEY ] ) ) {
				$emails[ self::EMAIL_KEY ]->trigger( $order->get_id(), $order );
			}
		} catch ( \Throwable $error ) {
			$this->log( 'Missed pickup email failed for order ' . $order->get_id() . ': ' . $error->getMessage() );
		}
	}

	public function register_email_class( $emails ) {
		if ( ! is_array( $emails ) || ! class_exists( '\WC_Email' ) ) {
			return $emails;
		}
		if ( ! class_exists( __NAMESPACE__ . '\Email_Missed_Pickup' ) ) {
			$path = ASS_PATH . 'includes/emails/class-email-missed-pickup.php';
			if ( ! file_exists( $path ) ) {
				return $emails;
			}
			require_once $path;
		}
		$emails[ self::EMAIL_KEY ] = new Email_Missed_Pickup();
		return $emails;
	}

	public function guard_ready_status( $order ): void {
		if ( ! $order instanceof \WC_Order || ! $order->get_id() ) {
			return;
		}
		$changes = $order->get_changes();
		if ( ! isset( $changes['status'] ) || Pickup_Helper::STATUS_READY !== $changes['status'] ) {
			return;
		}
		if ( '' === (string) $order->get_meta( self::META_FLAG ) ) {
			return;
		}

		$order->set_status( 'on-hold', false );
		$order->add_order_note( __( 'Refused to mark ready for pickup: this order was not picked up on its reservation date. Reschedule the pickup first.', 'advanced-shipping-settings' ) );
	}

	public function clear_flag( $order_id, $from, $to, $order = null ): void {
		if ( 'on-hold' !== $from || 'on-hold' === $to ) {
			return;
		}
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( absint( $order_id ) );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! $order->meta_exists( self::META_FLAG ) && ! $order->meta_exists( self::META_RULES ) ) {
			return;
		}

		$order->delete_meta_data( self::META_FLAG );
		$order->delete_meta_data( self::META_RULES );
		$order->save();
	}

	public function email_rules( $order, $sent_to_admin, $plain_text, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || ! is_object( $email ) || ! isset( $email->id ) ) {
			return;
		}
		if ( ! in_array( (string) $email->id, [ 'customer_processing_order', 'ass_ready_for_pickup' ], true ) ) {
			return;
		}

		$rules = self::order_rules( $order );
		if ( '' === $rules ) {
			return;
		}

		if ( $plain_text ) {
			echo "\n" . wp_strip_all_tags( $rules ) . "\n";
			return;
		}

		echo '<div class="ass-missed-rules" style="margin: 16px 0 0;">' . self::rules_html( $rules ) . '</div>';
	}

	private function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, [ 'source' => 'advanced-shipping-settings' ] );
		}
	}
}
