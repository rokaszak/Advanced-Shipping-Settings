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
$order_reminder_line   = $email->get_option( 'order_reminder_line' );
$missed_rules          = isset( $missed_rules ) ? (string) $missed_rules : '';
$missed_date           = isset( $missed_date ) ? (string) $missed_date : '';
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
<?php if ( '' !== trim( (string) $missed_line ) ) : ?>
	<p><?php echo esc_html( \ASS\Email_Ready_For_Pickup_Texts::format( (string) $missed_line, $order->get_order_number(), $missed_date ) ); ?></p>
<?php endif; ?>
<?php if ( '' !== trim( $missed_rules ) ) : ?>
	<?php echo \ASS\Missed_Pickup::rules_html( $missed_rules ); ?>
<?php endif; ?>
<?php if ( $email_improvements_enabled && '' !== trim( (string) $order_reminder_line ) ) : ?>
	<p><?php echo esc_html( $order_reminder_line ); ?></p>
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
