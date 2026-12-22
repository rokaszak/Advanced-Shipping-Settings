<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$email_improvements_enabled = class_exists( 'Automattic\WooCommerce\Utilities\FeaturesUtil' )
	&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'email_improvements' );

do_action( 'woocommerce_email_header', $email_heading, $email );

$greeting_with_name    = $email->get_option( 'greeting_with_name', __( 'Hi %s,', 'advanced-shipping-settings' ) );
$greeting_without_name = $email->get_option( 'greeting_without_name', __( 'Hi,', 'advanced-shipping-settings' ) );
$ready_line            = $email->get_option( 'ready_line', \ASS\Email_Ready_For_Pickup_Texts::default_ready_line() );
$pickup_code_hint      = trim( (string) $email->get_option( 'pickup_code_hint', \ASS\Email_Ready_For_Pickup_Texts::default_code_hint() ) );
$font                  = defined( 'AIROMI_EMAIL_FONT' ) ? AIROMI_EMAIL_FONT : 'Helvetica,Arial,sans-serif';
$pickup_point_line     = $email->get_option( 'pickup_point_line' );
$pickup_code           = isset( $pickup_code ) ? (string) $pickup_code : '';
$pickup_qr_url         = isset( $pickup_qr_url ) ? (string) $pickup_qr_url : '';
$pickup_point          = isset( $pickup_point ) ? (string) $pickup_point : '';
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
<p><?php echo esc_html( \ASS\Email_Ready_For_Pickup_Texts::format( (string) $ready_line, $order->get_order_number() ) ); ?></p>
<?php if ( '' !== $pickup_point && '' !== trim( (string) $pickup_point_line ) ) : ?>
	<p><strong><?php echo esc_html( \ASS\Email_Ready_For_Pickup_Texts::format( (string) $pickup_point_line, $pickup_point ) ); ?></strong></p>
<?php endif; ?>
<?php if ( '' !== $pickup_code ) : ?>
	<?php if ( '' !== $pickup_code_hint ) : ?>
		<?php echo \ASS\Email_Shipping_Card::notice( $pickup_code_hint ); ?>
	<?php endif; ?>
	<table border="0" cellpadding="0" cellspacing="0" width="100%" role="presentation" style="margin: 0 0 28px 0;">
		<tr>
			<td align="center" style="padding: 0; text-align: center;">
				<p style="margin: 0 0 16px 0; padding-left: 8px; font-family: <?php echo esc_attr( $font ); ?>; font-size: 40px; line-height: 44px; font-weight: 700; letter-spacing: 8px; color: #121212; text-align: center;"><?php echo esc_html( $pickup_code ); ?></p>
				<?php if ( '' !== $pickup_qr_url ) : ?>
					<img src="<?php echo esc_url( $pickup_qr_url ); ?>" width="180" height="180" alt="<?php echo esc_attr( $pickup_code ); ?>" style="display: block; width: 180px; height: 180px; margin: 0 auto; border: 0; outline: none;">
				<?php endif; ?>
			</td>
		</tr>
	</table>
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
