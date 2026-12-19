<?php
/**
 * Shop manager email about an m'Manager outage (HTML).
 *
 * Override by copying it to yourtheme/woocommerce/emails/mmanager-wc-outage.php.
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

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email hook.

if ( 'backlog' === $kind ) :
	?>
	<p>
	<?php
	printf(
		/* translators: 1: number of documents, 2: date and time. */
		esc_html( _n( '%1$d document of the shop is waiting to be sent to m\'Manager, since %2$s.', '%1$d documents of the shop are waiting to be sent to m\'Manager, the oldest since %2$s.', $count, 'mmanager-for-woocommerce' ) ),
		(int) $count,
		esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $since ) )
	);
	?>
	</p>
	<?php if ( '' !== $reason ) : ?>
		<p><?php esc_html_e( 'Last answer:', 'mmanager-for-woocommerce' ); ?> <?php echo esc_html( $reason ); ?></p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Nothing is lost. The plugin keeps trying, every few minutes at first and then every six hours, for as long as it takes. Each document keeps its reference: it will never be invoiced twice. A second email will follow once everything has left.', 'mmanager-for-woocommerce' ); ?></p>
	<p><?php esc_html_e( 'If WP-Cron no longer runs on the site, the queue does not either: that is what to restart.', 'mmanager-for-woocommerce' ); ?></p>
	<?php
else :
	?>
	<p><?php esc_html_e( 'The documents that were waiting to be sent to m\'Manager have left.', 'mmanager-for-woocommerce' ); ?></p>
	<?php if ( $errors > 0 ) : ?>
		<p>
		<?php
		/* translators: %d: number of documents in error. */
		echo esc_html( sprintf( _n( '%d document is in error and waits for a decision in the plugin settings.', '%d documents are in error and wait for a decision in the plugin settings.', $errors, 'mmanager-for-woocommerce' ), $errors ) );
		?>
		</p>
	<?php endif; ?>
	<?php
endif;
?>
<p><a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open the m\'Manager settings', 'mmanager-for-woocommerce' ); ?></a></p>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own email hook.
