<?php
/**
 * Customer email with the m'Manager invoice or credit note (plain text).
 *
 * Override by copying it to yourtheme/woocommerce/emails/plain/mmanager-wc-invoice.php.
 *
 * @package Mmanager\WooCommerce
 *
 * @var WC_Order $order
 * @var string   $document_number
 * @var bool     $is_credit_note
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

/* translators: %s: customer first name. */
echo esc_html( sprintf( __( 'Hello %s,', 'mmanager-for-woocommerce' ), $order->get_billing_first_name() ) ) . "\n\n";

echo esc_html(
	$is_credit_note
		/* translators: 1: credit note number, 2: order number. */
		? sprintf( __( 'Please find attached credit note %1$s for your order %2$s.', 'mmanager-for-woocommerce' ), $document_number, $order->get_order_number() )
		/* translators: 1: invoice number, 2: order number. */
		: sprintf( __( 'Please find attached invoice %1$s for your order %2$s.', 'mmanager-for-woocommerce' ), $document_number, $order->get_order_number() )
) . "\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email hook.
