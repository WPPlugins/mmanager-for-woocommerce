<?php
/**
 * Customer email with the m'Manager invoice or credit note (HTML).
 *
 * Override by copying it to yourtheme/woocommerce/emails/mmanager-wc-invoice.php.
 *
 * @package Mmanager\WooCommerce
 *
 * @var WC_Order $order
 * @var string   $document_number
 * @var bool     $is_credit_note
 * @var string   $email_heading
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email hook.
?>

<p>
<?php
/* translators: %s: customer first name. */
printf( esc_html__( 'Hello %s,', 'mmanager-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) );
?>
</p>
<p>
<?php
if ( $is_credit_note ) {
	/* translators: 1: credit note number, 2: order number. */
	printf( esc_html__( 'Please find attached credit note %1$s for your order %2$s.', 'mmanager-for-woocommerce' ), esc_html( $document_number ), esc_html( $order->get_order_number() ) );
} else {
	/* translators: 1: invoice number, 2: order number. */
	printf( esc_html__( 'Please find attached invoice %1$s for your order %2$s.', 'mmanager-for-woocommerce' ), esc_html( $document_number ), esc_html( $order->get_order_number() ) );
}
?>
</p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email hook.
