<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$email_improvements_enabled = class_exists( 'Automattic\WooCommerce\Utilities\FeaturesUtil' )
	&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'email_improvements' );

do_action( 'woocommerce_email_header', $email_heading, $email );

$greeting_with_name    = $email->get_option( 'greeting_with_name', 'Hi %s,' );
$greeting_without_name = $email->get_option( 'greeting_without_name', 'Hi,' );
$missed_line           = $email->get_option( 'missed_line', \ASS\Email_Missed_Pickup::default_missed_line() );
$stop_line             = trim( (string) $email->get_option( 'stop_line', \ASS\Email_Missed_Pickup::default_stop_line() ) );
$missed_date           = isset( $missed_date ) ? (string) $missed_date : '';
$missed_text           = '' !== trim( (string) $missed_line ) ? \ASS\Email_Ready_For_Pickup_Texts::format( (string) $missed_line, $order->get_order_number(), $missed_date ) : '';
?>
<?php echo $email_improvements_enabled ? '<div class="email-introduction">' : ''; ?>
<p>
<?php
if ( ! empty( $order->get_billing_first_name() ) ) {
	echo esc_html( \ASS\Email_Ready_For_Pickup_Texts::format( (string) $greeting_with_name, $order->get_billing_first_name() ) );
} else {
	echo esc_html( $greeting_without_name );
}
?>
</p>
<?php if ( '' !== $missed_text ) : ?>
	<p><?php echo esc_html( $missed_text ); ?></p>
<?php endif; ?>
<?php if ( '' !== $stop_line ) : ?>
	<?php echo \ASS\Email_Shipping_Card::notice( $stop_line ); ?>
<?php endif; ?>
<?php echo $email_improvements_enabled ? '</div>' : ''; ?>

<?php
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email );

do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email );

if ( $additional_content ) {
	echo $email_improvements_enabled ? '<table border="0" cellpadding="0" cellspacing="0" width="100%" role="presentation"><tr><td class="email-additional-content">' : '';
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
	echo $email_improvements_enabled ? '</td></tr></table>' : '';
}

do_action( 'woocommerce_email_footer', $email );
