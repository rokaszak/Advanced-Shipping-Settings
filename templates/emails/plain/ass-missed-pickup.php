<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$greeting_with_name    = $email->get_option( 'greeting_with_name', 'Hi %s,' );
$greeting_without_name = $email->get_option( 'greeting_without_name', 'Hi,' );
$missed_line           = $email->get_option( 'missed_line', \ASS\Email_Missed_Pickup::default_missed_line() );
$thanks_line           = $email->get_option( 'thanks_line', 'Thanks!' );
$missed_date           = isset( $missed_date ) ? (string) $missed_date : '';
$stop_line             = trim( (string) $email->get_option( 'stop_line', \ASS\Email_Missed_Pickup::default_stop_line() ) );

echo '= ' . esc_html( $email_heading ) . " =\n\n";

if ( ! empty( $order->get_billing_first_name() ) ) {
	echo esc_html( \ASS\Email_Ready_For_Pickup_Texts::format( (string) $greeting_with_name, $order->get_billing_first_name() ) ) . "\n\n";
} else {
	echo esc_html( $greeting_without_name ) . "\n\n";
}

if ( '' !== trim( (string) $missed_line ) ) {
	echo esc_html( \ASS\Email_Ready_For_Pickup_Texts::format( (string) $missed_line, $order->get_order_number(), $missed_date ) ) . "\n\n";
}

if ( '' !== $stop_line ) {
	echo esc_html( $stop_line ) . "\n\n";
}

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );

do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

if ( $additional_content ) {
	echo "\n" . wp_strip_all_tags( wpautop( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n" . esc_html( $thanks_line ) . "\n\n";

echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

echo esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
