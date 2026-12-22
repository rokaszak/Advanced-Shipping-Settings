<?php
namespace ASS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Email_Shipping_Card {

	const TYPE_OWN     = 'own';
	const TYPE_BUS     = 'bus';
	const TYPE_VENIPAK = 'venipak';
	const TYPE_OMNIVA  = 'omniva';

	const VENIPAK_METHOD = 'shopup_venipak_shipping_pickup_method';
	const OMNIVA_METHOD  = 'omnivalt';
	const FONT           = "Helvetica,Arial,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif";

	private static $instance = null;
	private $in_email        = false;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'woocommerce_email_header', [ $this, 'start_email' ], 0, 2 );
		add_action( 'woocommerce_email_footer', [ $this, 'end_email' ], 99 );
		add_action( 'woocommerce_email_before_order_table', [ $this, 'render' ], 5, 4 );
		add_action( 'woocommerce_email_after_order_table', [ $this, 'render_after' ], 5, 4 );
		add_filter( 'woocommerce_order_needs_shipping_address', [ $this, 'hide_shipping_address' ], 20, 3 );
	}

	public function start_email( $email_heading = '', $email = null ): void {
		$this->in_email = true;
		$this->remove_carrier_blocks();
	}

	public function end_email(): void {
		$this->in_email = false;
	}

	private function remove_carrier_blocks(): void {
		$targets = [
			'woocommerce_email_before_order_table' => [ [ '', 'email_instructions' ], [ '', 'add_venipak_shipping_tracking_number' ] ],
			'woocommerce_email_after_order_table'  => [ [ '', 'add_venipak_shipping_selected_pickup_info' ], [ 'OmnivaLt_Order', 'show_selected_terminal' ], [ 'OmnivaLt_Order', 'show_tracking_link' ] ],
			'woocommerce_email_customer_details'   => [ [ 'WC_MP_Shipping_Helper', 'email' ] ],
		];

		foreach ( $targets as $hook => $callbacks ) {
			global $wp_filter;
			if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( (array) $wp_filter[ $hook ]->callbacks as $priority => $registered ) {
				foreach ( (array) $registered as $entry ) {
					$function = $entry['function'] ?? null;
					if ( ! is_array( $function ) || 2 !== count( $function ) ) {
						continue;
					}
					$class  = is_object( $function[0] ) ? get_class( $function[0] ) : (string) $function[0];
					$method = (string) $function[1];
					foreach ( $callbacks as $target ) {
						if ( 0 === strcasecmp( $method, $target[1] ) && ( '' === $target[0] || 0 === strcasecmp( ltrim( $class, '\\' ), $target[0] ) ) ) {
							remove_action( $hook, $function, $priority );
						}
					}
				}
			}
		}
	}

	public static function type_for( \WC_Order $order ): string {
		$method_id = Pickup_Helper::get_method_id( $order );
		if ( '' === $method_id ) {
			return '';
		}
		if ( Pickup_Helper::uses_own_pickup( $order ) ) {
			return self::TYPE_OWN;
		}
		if ( 0 === strpos( $method_id, 'multiparcels_' . Bus_Stations::CARRIER ) ) {
			return self::TYPE_BUS;
		}
		if ( self::VENIPAK_METHOD === $method_id ) {
			return self::TYPE_VENIPAK;
		}
		if ( self::OMNIVA_METHOD === $method_id ) {
			return self::TYPE_OMNIVA;
		}
		return '';
	}

	public function hide_shipping_address( $needs_address, $hide = [], $order = null ) {
		if ( $this->in_email && $order instanceof \WC_Order && '' !== self::type_for( $order ) ) {
			return false;
		}
		return $needs_address;
	}

	private static function venipak_points( string $country ): array {
		$key    = 'ass_venipak_points_' . strtolower( $country );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$points   = [];
		$response = wp_remote_get( 'https://go.venipak.lt/ws/get_pickup_points?country=' . rawurlencode( $country ), [ 'timeout' => 8 ] );
		$rows     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$points[ (string) $row['id'] ] = [
					'name'    => trim( (string) ( $row['display_name'] ?? $row['name'] ?? '' ) ),
					'address' => trim( (string) ( $row['address'] ?? '' ) ),
					'city'    => trim( (string) ( $row['city'] ?? '' ) ),
				];
			}
		}

		set_transient( $key, $points, $points ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $points;
	}

	private static function join_parts( array $parts ): string {
		return implode( ', ', array_values( array_unique( array_filter( array_map( 'trim', $parts ), 'strlen' ) ) ) );
	}

	private static function contains( string $haystack, string $needle ): bool {
		if ( '' === $needle ) {
			return false;
		}
		return false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $haystack, $needle ) : stripos( $haystack, $needle ) );
	}

	private static function without_repeats( string $details, string $title ): string {
		if ( '' === $details || '' === $title ) {
			return $details;
		}
		$parts = array_filter(
			array_map( 'trim', explode( ',', $details ) ),
			static function ( string $part ) use ( $title ): bool {
				return '' !== $part && ! self::contains( $title, $part );
			}
		);
		return implode( ', ', $parts );
	}

	private static function place( \WC_Order $order, string $type ): array {
		$place = [ 'title' => '', 'details' => '', 'details_html' => '' ];

		if ( self::TYPE_OWN === $type ) {
			$item               = Pickup_Helper::get_shipping_item( $order );
			$place['title']     = Pickup_Helper::get_pickup_point( $order );
			$settings           = $item ? get_option( 'woocommerce_' . $item->get_method_id() . '_' . $item->get_instance_id() . '_settings', [] ) : [];
			$description        = is_array( $settings ) && isset( $settings['description'] ) && is_scalar( $settings['description'] ) ? trim( (string) $settings['description'] ) : '';
			$place['details']   = wp_strip_all_tags( $description );
			$place['details_html'] = '' !== $description ? wp_kses_post( make_clickable( wptexturize( $description ) ) ) : '';
			return $place;
		}

		if ( self::TYPE_BUS === $type ) {
			$identifier     = trim( (string) $order->get_meta( Bus_Stations::META_IDENTIFIER ) );
			$stations       = Bus_Stations::all_stations();
			$station        = '' !== $identifier && isset( $stations[ $identifier ] ) ? $stations[ $identifier ] : null;
			$place['title'] = Pickup_Helper::get_pickup_point( $order );
			if ( $station ) {
				$place['details'] = self::join_parts( [ $station['address'] ?? '', $station['city'] ?? '' ] );
			}
			return $place;
		}

		if ( self::TYPE_VENIPAK === $type ) {
			$raw   = $order->get_meta( 'venipak_pickup_point' );
			$point = null;
			if ( is_string( $raw ) && '' !== $raw && ! is_numeric( $raw ) ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) ) {
					$point = [
						'name'    => trim( (string) ( $decoded['display_name'] ?? $decoded['name'] ?? '' ) ),
						'address' => trim( (string) ( $decoded['address'] ?? '' ) ),
						'city'    => trim( (string) ( $decoded['city'] ?? '' ) ),
					];
				}
			} elseif ( is_numeric( $raw ) ) {
				$country = (string) ( $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country() );
				$points  = self::venipak_points( '' !== $country ? $country : 'LT' );
				$point   = $points[ (string) $raw ] ?? null;
			}
			if ( $point ) {
				$place['title']   = $point['name'];
				$place['details'] = self::join_parts( [ $point['address'], $point['city'] ] );
			}
			return $place;
		}

		if ( self::TYPE_OMNIVA === $type ) {
			$terminal = trim( (string) $order->get_meta( '_omnivalt_terminal_id' ) );
			if ( '' !== $terminal && class_exists( '\OmnivaLt_Terminals' ) ) {
				try {
					$place['title'] = trim( (string) \OmnivaLt_Terminals::get_terminal_name( $terminal ) );
				} catch ( \Throwable $error ) {
					$place['title'] = '';
				}
			}
			return $place;
		}

		return $place;
	}

	private static function tracking( \WC_Order $order, string $type ): array {
		if ( self::TYPE_BUS === $type ) {
			$code = trim( (string) $order->get_meta( 'multiparcels_tracking_code' ) );
			return [ 'code' => $code, 'url' => '' !== $code ? trim( (string) $order->get_meta( 'multiparcels_tracking_link' ) ) : '' ];
		}

		if ( self::TYPE_VENIPAK === $type ) {
			$gls = trim( (string) $order->get_meta( 'venipak_gls' ) );
			if ( '' !== $gls ) {
				return [ 'code' => $gls, 'url' => '' ];
			}
			$data = json_decode( (string) $order->get_meta( 'venipak_shipping_order_data' ), true );
			$pack = is_array( $data ) && ! empty( $data['pack_numbers'] ) && is_array( $data['pack_numbers'] ) ? trim( (string) reset( $data['pack_numbers'] ) ) : '';
			if ( '' === $pack ) {
				$pack = trim( (string) $order->get_meta( 'venipak_shipping_tracking' ) );
			}
			return [ 'code' => $pack, 'url' => '' !== $pack ? 'https://venipak.lt/tracking/track/' . rawurlencode( $pack ) . '/' : '' ];
		}

		if ( self::TYPE_OMNIVA === $type ) {
			$raw     = $order->get_meta( '_omnivalt_barcode' );
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			$code    = is_array( $decoded ) ? trim( (string) reset( $decoded ) ) : trim( (string) $raw );
			return [ 'code' => $code, 'url' => '' !== $code ? 'https://mano.omniva.lt/track/' . rawurlencode( $code ) : '' ];
		}

		return [ 'code' => '', 'url' => '' ];
	}

	private static function email_id( $email ): string {
		return is_object( $email ) && isset( $email->id ) ? (string) $email->id : '';
	}

	private static function display_phone( string $phone ): string {
		return function_exists( 'airomi_email_format_phone' ) ? (string) airomi_email_format_phone( $phone ) : $phone;
	}

	private static function recipient( \WC_Order $order, string $type, string $email_id ): ?array {
		if ( in_array( $email_id, [ 'ass_missed_pickup', 'customer_refunded_order' ], true ) || ( self::TYPE_OWN === $type && 'customer_completed_order' === $email_id ) ) {
			return null;
		}
		$name  = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		$phone = trim( (string) $order->get_shipping_phone() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		if ( '' === $phone ) {
			$phone = trim( (string) $order->get_billing_phone() );
		}
		if ( '' === $name && '' === $phone ) {
			return null;
		}
		$notes = [
			self::TYPE_OWN     => Pickup_Helper::default_text( 'We send the pickup code to this number by SMS. When collecting the order you may be asked to show a valid ID: an identity card, a passport or a driving licence.', 'Į šį numerį siunčiame SMS su atsiėmimo kodu. Atsiimant užsakymą gali būti paprašyta pateikti galiojantį asmens dokumentą: asmens tapatybės kortelę, pasą arba vairuotojo pažymėjimą.' ),
			self::TYPE_BUS     => Pickup_Helper::default_text( 'You will get an SMS at this number when the parcel arrives at the station. When collecting the parcel you may be asked to show a valid ID: an identity card, a passport or a driving licence.', 'Į šį numerį gausite SMS, kai siunta atvyks į stotį. Atsiimant siuntą gali būti paprašyta pateikti galiojantį asmens dokumentą: asmens tapatybės kortelę, pasą arba vairuotojo pažymėjimą.' ),
			self::TYPE_VENIPAK => Pickup_Helper::default_text( 'You will get an SMS with the pickup code at this number when the parcel arrives at the parcel locker.', 'Į šį numerį gausite SMS su atsiėmimo kodu, kai siunta atvyks į paštomatą.' ),
			self::TYPE_OMNIVA  => Pickup_Helper::default_text( 'You will get an SMS with the pickup code at this number when the parcel arrives at the parcel locker.', 'Į šį numerį gausite SMS su atsiėmimo kodu, kai siunta atvyks į paštomatą.' ),
		];
		return [
			'label' => self::TYPE_OWN === $type ? Pickup_Helper::default_text( 'Collected by', 'Atsiims' ) : Pickup_Helper::default_text( 'Parcel collected by', 'Siuntą atsiims' ),
			'name'  => $name,
			'phone' => '' !== $phone ? self::display_phone( $phone ) : '',
			'note'  => $notes[ $type ] ?? '',
		];
	}

	public static function notice( string $text ): string {
		return '<p style="margin:0 0 20px 0;color:#f34434;">' . esc_html( $text ) . '</p>';
	}

	public static function processing_notice(): string {
		return Pickup_Helper::default_text(
			'Please come to collect the order only after you get an SMS or email saying that your order is ready.',
			'Prašome atvykti atsiimti užsakymo tik gavus pranešimą SMS žinute ar el. paštu, kad Jūsų užsakymas jau paruoštas.'
		);
	}

	private static function after_products( array $data ): bool {
		return self::TYPE_OWN === $data['type'] && 'customer_completed_order' === $data['email_id'];
	}

	public static function data( \WC_Order $order, $email = null ): ?array {
		$type = self::type_for( $order );
		if ( '' === $type ) {
			return null;
		}
		$email_id = self::email_id( $email );
		$missed   = 'ass_missed_pickup' === $email_id;

		$item      = Pickup_Helper::get_shipping_item( $order );
		$method_id = Pickup_Helper::get_method_id( $order );
		$date      = Pickup_Helper::get_pickup_date( $order );
		$day       = '' !== $date ? Pickup_Helper::day_name( $date ) : '';
		$time      = Pickup_Helper::get_pickup_time_display( $order );
		$settings  = Settings_Manager::instance();
		$method    = Pickup_Helper::method_display_name( $method_id, $item ? (string) $item->get_name() : '' );
		$place     = self::place( $order, $type );

		$place['details'] = self::without_repeats( $place['details'], $place['title'] );
		if ( self::TYPE_OWN === $type && in_array( $email_id, [ 'customer_completed_order', 'customer_failed_order' ], true ) ) {
			$place['details']      = '';
			$place['details_html'] = '';
		}
		if ( 'customer_failed_order' === $email_id ) {
			$place['details_html'] = '';
			if ( 'by_date' !== Pickup_Helper::rule_type( $order ) ) {
				$date = '';
				$day  = '';
				$time = '';
			}
		}
		$date_label = self::TYPE_OWN === $type ? Pickup_Helper::default_text( 'Pickup date', 'Atsiėmimo data' ) : Pickup_Helper::default_text( 'Estimated delivery date', 'Numatoma pristatymo data' );
		if ( $missed ) {
			$date_label = Pickup_Helper::default_text( 'Missed pickup date', 'Buvusi atsiėmimo data' );
		}

		return [
			'type'          => $type,
			'email_id'      => $email_id,
			'date_raw'      => $date,
			'recipient'     => self::recipient( $order, $type, $email_id ),
			'logo'          => Pickup_Helper::method_logo_url( $method_id ),
			'method'        => $method,
			'place'         => $place,
			'date_label'    => $date_label,
			'date'          => str_replace( [ '–', '—' ], '-', self::join_parts( [ $date, $day, $time ] ) ),
			'terms_text'    => $settings->should_show_delivery_disclaimer() ? trim( (string) $settings->get_delivery_disclaimer_text() ) : '',
			'terms_url'     => $settings->should_show_delivery_disclaimer() ? trim( (string) $settings->get_delivery_disclaimer_url() ) : '',
			'tracking'      => 'customer_failed_order' === $email_id ? [ 'code' => '', 'url' => '' ] : self::tracking( $order, $type ),
			'rules'         => Missed_Pickup::rules_for_email( $order, $email ),
		];
	}

	private static function text_style( int $size, int $line, string $color = '#121212', int $weight = 400 ): string {
		return 'margin:0;font-family:' . self::FONT . ';font-size:' . $size . 'px;line-height:' . $line . 'px;font-weight:' . $weight . ';color:' . $color . ';';
	}

	private static function field( string $label, string $value_html ): string {
		return '<p style="' . esc_attr( self::text_style( 13, 18, '#898a8c' ) ) . '">' . esc_html( $label ) . '</p>'
			. '<div style="' . esc_attr( self::text_style( 15, 22 ) ) . '">' . $value_html . '</div>';
	}

	private static function tight( string $html ): string {
		return (string) preg_replace( '#<p(\s[^>]*)?>#i', '<p style="margin:0 0 10px 0;">', $html );
	}

	private static function box( string $inner, int $bottom ): string {
		return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#f7f7f7" style="background-color:#f7f7f7;border-radius:16px;margin:0 0 ' . $bottom . 'px 0;">'
			. '<tr><td class="ass-box" style="padding:20px 24px;">' . $inner . '</td></tr></table>';
	}

	public function render_after( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		$this->render( $order, $sent_to_admin, $plain_text, $email, true );
	}

	public function render( $order, $sent_to_admin = false, $plain_text = false, $email = null, $after = false ): void {
		if ( ! $order instanceof \WC_Order || 'customer_refunded_order' === self::email_id( $email ) ) {
			return;
		}
		if ( 'customer_failed_order' === self::email_id( $email ) && ! ( $order->needs_payment() && Pickup_Helper::can_pay_again( $order ) ) ) {
			return;
		}

		try {
			$data = self::data( $order, $email );
		} catch ( \Throwable $error ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Email shipping card failed for order ' . $order->get_id() . ': ' . $error->getMessage(), [ 'source' => 'advanced-shipping-settings' ] );
			}
			return;
		}

		if ( null === $data || self::after_products( $data ) !== (bool) $after ) {
			return;
		}

		if ( $plain_text ) {
			echo $this->plain( $data );
			return;
		}

		echo $this->html( $data );
	}

	private function plain( array $data ): string {
		$lines = [ 'Pristatymas: ' . $data['method'] ];
		$place = self::join_parts( [ $data['place']['title'], '' === $data['place']['details_html'] ? $data['place']['details'] : '' ] );
		if ( '' !== $place ) {
			$lines[] = 'Atsiėmimo vieta: ' . $place;
		}
		if ( '' !== $data['date'] ) {
			$lines[] = $data['date_label'] . ': ' . $data['date'];
		}
		if ( '' !== $data['tracking']['code'] ) {
			$lines[] = 'Siuntos numeris: ' . $data['tracking']['code'];
			if ( '' !== $data['tracking']['url'] ) {
				$lines[] = 'Siuntos sekimas: ' . $data['tracking']['url'];
			}
		}
		if ( $data['recipient'] ) {
			$lines[] = $data['recipient']['label'] . ': ' . trim( $data['recipient']['name'] . ' ' . $data['recipient']['phone'] );
			if ( '' !== $data['recipient']['note'] ) {
				$lines[] = $data['recipient']['note'];
			}
		}
		$important = trim( self::join_parts( [ $data['place']['details_html'] ? wp_strip_all_tags( $data['place']['details_html'] ) : '' ] ) . "\n" . wp_strip_all_tags( $data['rules'] ) );
		if ( '' !== $important ) {
			$lines[] = '';
			$lines[] = self::important_title( $data ) . ':';
			$lines[] = $important;
		}
		$notice = '';
		if ( self::TYPE_OWN === $data['type'] && 'customer_processing_order' === $data['email_id'] ) {
			$notice = "\n" . self::processing_notice() . "\n";
		}
		return $notice . "\n" . implode( "\n", $lines ) . "\n\n";
	}

	private function html( array $data ): string {
		$place     = $data['place'];
		$location  = self::join_parts( [ $place['title'], '' === $place['details_html'] ? $place['details'] : '' ] );
		$logo_cell = '' !== $data['logo']
			? '<img src="' . esc_url( $data['logo'] ) . '" width="100" height="40" alt="' . esc_attr( $data['method'] ) . '" style="display:block;border:0;width:100px;height:40px;margin:0;object-fit:contain;object-position:left center;">'
			: '<p style="' . esc_attr( self::text_style( 15, 22 ) ) . '">' . esc_html( $data['method'] ) . '</p>';

		$head = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"><tr>'
			. '<td width="116" valign="middle" style="width:116px;padding:0 16px 0 0;">' . $logo_cell . '</td>'
			. '<td valign="middle" style="padding:0;"><p style="' . esc_attr( self::text_style( 15, 22 ) ) . '">' . esc_html( '' !== $location ? $location : $data['method'] ) . '</p></td>'
			. '</tr></table>';

		$cells = [];
		if ( '' !== $data['date'] ) {
			$value = esc_html( $data['date'] );
			if ( '' !== $data['terms_text'] && '' !== $data['terms_url'] ) {
				$value .= '<br><a href="' . esc_url( $data['terms_url'] ) . '" style="' . esc_attr( self::text_style( 13, 18, '#898a8c' ) ) . 'text-decoration:underline;">' . esc_html( $data['terms_text'] ) . '</a>';
			}
			$cells[] = self::field( $data['date_label'], $value );
		}
		if ( '' !== $data['tracking']['code'] ) {
			$cells[] = self::field( 'Siuntos numeris', esc_html( $data['tracking']['code'] ) );
		}

		$details = '';
		$divider = '<div style="height:1px;line-height:1px;font-size:0;background-color:#dcdcdd;margin:16px 0;">&nbsp;</div>';
		if ( $cells ) {
			$details = $divider
				. '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"><tr>';
			if ( 1 === count( $cells ) ) {
				$details .= '<td valign="top" style="padding:0;">' . $cells[0] . '</td>';
			} else {
				$details .= '<td class="ass-ship-col" width="50%" valign="top" style="width:50%;padding:0 16px 0 0;">' . $cells[0] . '</td>';
				$details .= '<td class="ass-ship-col" width="50%" valign="top" style="width:50%;padding:0;">' . $cells[1] . '</td>';
			}
			$details .= '</tr></table>';
			if ( '' !== $data['tracking']['code'] && '' !== $data['tracking']['url'] ) {
				$url      = esc_url( $data['tracking']['url'] );
				$details .= '<div style="padding-top:12px;">' . self::field( 'Siuntos sekimas', '<a href="' . $url . '" style="color:#d53065;text-decoration:underline;word-break:break-all;">' . esc_html( $data['tracking']['url'] ) . '</a>' ) . '</div>';
			}
		}

		if ( $data['recipient'] ) {
			$recipient = $data['recipient'];
			$value     = '' !== $recipient['name'] ? '<div>' . esc_html( $recipient['name'] ) . '</div>' : '';
			if ( '' !== $recipient['phone'] ) {
				$dial   = (string) preg_replace( '/[^\d+]+/', '', $recipient['phone'] );
				$value .= '<div><a href="' . esc_url( 'tel:' . $dial ) . '" style="color:#121212;text-decoration:none;white-space:nowrap;">' . esc_html( $recipient['phone'] ) . '</a></div>';
			}
			if ( '' !== $recipient['note'] ) {
				$value .= '<p style="' . esc_attr( self::text_style( 13, 18, '#898a8c' ) ) . 'padding-top:4px;">' . esc_html( $recipient['note'] ) . '</p>';
			}
			$details .= $divider . self::field( $recipient['label'], $value );
		}

		$important = '';
		if ( '' !== $place['details_html'] ) {
			$important .= '<div style="' . esc_attr( self::text_style( 14, 20, '#333333' ) ) . '">' . self::tight( wpautop( $place['details_html'] ) ) . '</div>';
		}
		if ( '' !== $data['rules'] ) {
			$important .= '<div style="' . esc_attr( self::text_style( 14, 20, '#333333' ) ) . '">' . self::tight( Missed_Pickup::rules_html( $data['rules'] ) ) . '</div>';
		}

		$notice = '';
		if ( self::TYPE_OWN === $data['type'] && 'customer_processing_order' === $data['email_id'] ) {
			$notice = self::notice( self::processing_notice() );
		}

		$card = $notice . self::box( $head . $details, '' !== $important ? 12 : 28 );
		if ( self::after_products( $data ) ) {
			$card = '<div style="height:28px;line-height:28px;font-size:0;">&nbsp;</div>' . $card;
		}
		if ( '' === $important ) {
			return $card;
		}

		return $card . self::box( '<p style="' . esc_attr( self::text_style( 16, 22, '#121212', 700 ) ) . 'margin-bottom:10px;">' . esc_html( self::important_title( $data ) ) . '</p>' . $important, 28 );
	}

	private static function important_title( array $data ): string {
		return 'ass_missed_pickup' === $data['email_id']
			? Pickup_Helper::default_text( 'A reminder of the pickup rules', 'Primename, kokios buvo atsiėmimo taisyklės' )
			: Pickup_Helper::default_text( 'Good to know when collecting', 'Svarbu žinoti atsiimant' );
	}
}
