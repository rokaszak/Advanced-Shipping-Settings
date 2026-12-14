<?php
namespace ASS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Email_Missed_Pickup extends \WC_Email {

	public function __construct() {
		$this->id             = 'ass_missed_pickup';
		$this->customer_email = true;
		$this->title          = __( 'Not picked up', 'advanced-shipping-settings' );
		$this->description    = __( 'Sent to the customer when an order was not picked up on its reservation date and was put on hold automatically.', 'advanced-shipping-settings' );
		$this->template_html  = 'emails/ass-missed-pickup.php';
		$this->template_plain = 'emails/plain/ass-missed-pickup.php';
		$this->template_base  = ASS_PATH . 'templates/';
		$this->placeholders   = [
			'{order_number}'        => '',
			'{order_date}'          => '',
			'{customer_first_name}' => '',
			'{customer_last_name}'  => '',
			'{pickup_date}'         => '',
		];

		parent::__construct();
	}

	public function init_form_fields() {
		parent::init_form_fields();
		$this->form_fields = array_merge(
			$this->form_fields,
			[
				'greeting_with_name'    => [
					'title'       => __( 'Greeting (with name)', 'advanced-shipping-settings' ),
					'type'        => 'text',
					'description' => __( 'Used when the customer has a first name. Use %s as placeholder for the first name.', 'advanced-shipping-settings' ),
					'default'     => Pickup_Helper::default_text( 'Hi %s,', 'Sveiki, %s,' ),
					'desc_tip'    => true,
				],
				'greeting_without_name' => [
					'title'       => __( 'Greeting (without name)', 'advanced-shipping-settings' ),
					'type'        => 'text',
					'description' => __( 'Used when the customer has no first name.', 'advanced-shipping-settings' ),
					'default'     => Pickup_Helper::default_text( 'Hi,', 'Sveiki,' ),
					'desc_tip'    => true,
				],
				'missed_line'           => [
					'title'       => __( 'Not picked up line', 'advanced-shipping-settings' ),
					'type'        => 'text',
					'description' => __( 'Use %1$s for order number, %2$s for the reservation date.', 'advanced-shipping-settings' ),
					'default'     => self::default_missed_line(),
					'desc_tip'    => true,
				],
				'order_reminder_line'   => [
					'title'       => __( 'Order reminder line', 'advanced-shipping-settings' ),
					'type'        => 'text',
					'description' => __( 'Shown before the order details table (when email improvements are enabled).', 'advanced-shipping-settings' ),
					'default'     => Pickup_Helper::default_text( "Here's a reminder of what you've ordered:", 'Primename, ką užsisakėte:' ),
					'desc_tip'    => true,
				],
				'thanks_line'           => [
					'title'       => __( 'Thanks line', 'advanced-shipping-settings' ),
					'type'        => 'text',
					'description' => __( 'Shown at the end of the plain-text email.', 'advanced-shipping-settings' ),
					'default'     => Pickup_Helper::default_text( 'Thanks!', 'Ačiū!' ),
					'desc_tip'    => true,
				],
			]
		);
	}

	public static function default_missed_line(): string {
		return Pickup_Helper::default_text(
			'Your order #%1$s was not picked up on its reservation date (%2$s), so it has been put on hold.',
			'Jūsų užsakymas #%1$s nebuvo atsiimtas rezervacijos dieną (%2$s), todėl jis sustabdytas.'
		);
	}

	public function get_default_subject() {
		return Pickup_Helper::default_text( 'Your {site_title} order #{order_number} was not picked up', 'Užsakymas #{order_number} neatsiimtas' );
	}

	public function get_default_heading() {
		return Pickup_Helper::default_text( 'Order #{order_number} was not picked up', 'Užsakymas neatsiimtas' );
	}

	public function get_default_additional_content() {
		return '';
	}

	public function trigger( $order_id = null, $order = null ) {
		$this->setup_locale();

		if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! is_a( $order, 'WC_Order' ) ) {
			$this->restore_locale();
			return;
		}

		$this->object    = $order;
		$this->recipient = $this->object->get_billing_email();

		$this->placeholders['{order_number}']        = $this->object->get_order_number();
		$this->placeholders['{order_date}']          = wc_format_datetime( $this->object->get_date_created() );
		$this->placeholders['{customer_first_name}'] = $this->object->get_billing_first_name();
		$this->placeholders['{customer_last_name}']  = $this->object->get_billing_last_name();
		$this->placeholders['{pickup_date}']         = Pickup_Helper::get_pickup_date( $this->object );

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$this->restore_locale();
	}

	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			$this->get_template_args(),
			'advanced-shipping-settings/',
			$this->template_base
		);
	}

	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			$this->get_template_args( true ),
			'advanced-shipping-settings/',
			$this->template_base
		);
	}

	protected function get_template_args( $plain_text = false ) {
		$is_preview = (bool) apply_filters( 'woocommerce_is_email_preview', false );
		$is_order   = is_a( $this->object, 'WC_Order' );

		if ( ! $is_preview && $is_order ) {
			$rules = Missed_Pickup::saved_rules( $this->object );
			if ( '' === $rules ) {
				$rules = Missed_Pickup::order_rules( $this->object );
			}
			$date = Pickup_Helper::get_pickup_date( $this->object );
		} else {
			$rules = Pickup_Helper::default_text( 'The missed pickup rules of the pickup location are shown here.', 'Čia rodomos atsiėmimo vietos neatsiėmimo taisyklės.' );
			$date  = wp_date( 'Y-m-d' );
		}

		return [
			'order'              => $this->object,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
			'missed_rules'       => $rules,
			'missed_date'        => $date,
		];
	}
}
