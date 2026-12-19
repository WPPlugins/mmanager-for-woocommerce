<?php
/**
 * Shop manager email about an m'Manager outage (plain text).
 *
 * Override by copying it to yourtheme/woocommerce/emails/plain/mmanager-wc-outage.php.
 *
 * @package Mmanager\WooCommerce
 *
 * @var string   $kind               backlog or recovered.
 * @var int      $count              Documents waiting (backlog).
 * @var int      $since              Creation time of the oldest one (backlog).
 * @var string   $reason             Last answer for it (backlog).
 * @var int      $errors             Documents in error (recovered).
 * @var string   $settings_url       The plugin's settings screen.
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

if ( 'backlog' === $kind ) {
	echo esc_html(
		sprintf(
			/* translators: 1: number of documents, 2: date and time. */
			_n( '%1$d document of the shop is waiting to be sent to m\'Manager, since %2$s.', '%1$d documents of the shop are waiting to be sent to m\'Manager, the oldest since %2$s.', $count, 'mmanager-for-woocommerce' ),
			$count,
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $since )
		)
	) . "\n\n";

	if ( '' !== $reason ) {
		echo esc_html( __( 'Last answer:', 'mmanager-for-woocommerce' ) . ' ' . $reason ) . "\n\n";
	}

	echo esc_html__( 'Nothing is lost. The plugin keeps trying, every few minutes at first and then every six hours, for as long as it takes. Each document keeps its reference: it will never be invoiced twice. A second email will follow once everything has left.', 'mmanager-for-woocommerce' ) . "\n\n";
	echo esc_html__( 'If WP-Cron no longer runs on the site, the queue does not either: that is what to restart.', 'mmanager-for-woocommerce' ) . "\n\n";
} else {
	echo esc_html__( 'The documents that were waiting to be sent to m\'Manager have left.', 'mmanager-for-woocommerce' ) . "\n\n";

	if ( $errors > 0 ) {
		/* translators: %d: number of documents in error. */
		echo esc_html( sprintf( _n( '%d document is in error and waits for a decision in the plugin settings.', '%d documents are in error and wait for a decision in the plugin settings.', $errors, 'mmanager-for-woocommerce' ), $errors ) ) . "\n\n";
	}
}

echo esc_url( $settings_url ) . "\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email hook.
