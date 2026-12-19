<?php
/**
 * Plugin bootstrap.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress and WooCommerce.
 *
 * A thin plugin: the store records its invoiced orders, refunds and payments;
 * m'Manager does the rest (telling businesses from consumers, Factur-X, filing
 * on the network, e-reporting, the directory), and the plugin brings back the
 * status and the PDF of each document.
 */
final class Plugin {

	/** Schema version of the queue table. */
	private const DB_VERSION = '2';

	/** Interval of the queue run. */
	private const INTERVAL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Where the SIREN typed at checkout is kept: on the order by the classic
	 * checkout, on the order and the customer by the block checkout, on the
	 * customer by the classic checkout to prefill the next order.
	 */
	private const ORDER_SIREN_METAS    = array( Mapper::SIREN_META, '_wc_other/mmanager-wc/siren' );
	private const CUSTOMER_SIREN_METAS = array( 'billing_mmanager_siren', '_wc_other/mmanager-wc/siren' );

	/**
	 * Starts the plugin once WooCommerce is loaded.
	 */
	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		Payments::register();
		Documents::register();
		Checkout::register();
		Order_Screen::register();

		if ( is_admin() ) {
			Admin_Page::register();
			add_action( 'admin_init', array( self::class, 'privacy_policy' ) );
		}

		add_action( 'init', array( self::class, 'init' ) );
		add_filter( 'woocommerce_email_classes', array( self::class, 'emails' ) );
		add_filter( 'woocommerce_prepare_email_for_preview', array( self::class, 'preview_email' ) );
		add_filter( 'woocommerce_privacy_export_order_personal_data_meta', array( self::class, 'privacy_meta' ) );
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', array( self::class, 'privacy_erase_meta' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( self::class, 'privacy_erase_documents' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'privacy_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'privacy_erasers' ) );
	}


	/**
	 * The buyer's SIREN or SIRET in the personal data export of an order.
	 *
	 * @param array<string,string> $meta Meta key => label.
	 * @return array<string,string>
	 */
	public static function privacy_meta( $meta ): array {
		return (array) $meta + array_fill_keys( self::ORDER_SIREN_METAS, __( 'SIREN or SIRET', 'mmanager-for-woocommerce' ) );
	}

	/**
	 * The buyer's SIREN or SIRET erased with the order's personal data, when
	 * WooCommerce is set to erase it. The invoice issued in m'Manager keeps it,
	 * as the legal retention period requires.
	 *
	 * @param array<string,string> $meta Meta key => data type.
	 * @return array<string,string>
	 */
	public static function privacy_erase_meta( $meta ): array {
		// A type WordPress does not know anonymises to nothing, and WooCommerce
		// then deletes the meta, instead of writing "[deleted]" in its place.
		return (array) $meta + array_fill_keys( self::ORDER_SIREN_METAS, 'mmanager_wc_siren' );
	}

	/**
	 * The buyer's details leave the copies of the requests kept with the
	 * issued documents. Those still waiting keep theirs: they have yet to be
	 * issued, and an invoice must name its buyer.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function privacy_erase_documents( $order ): void {
		if ( $order instanceof \WC_Order ) {
			Queue::forget_buyer( $order->get_id() );
		}
	}

	/**
	 * The exporter of the SIREN kept on a customer.
	 *
	 * @param array<string,array<string,mixed>> $exporters Exporters.
	 * @return array<string,array<string,mixed>>
	 */
	public static function privacy_exporters( $exporters ): array {
		$exporters['mmanager-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'm\'Manager for WooCommerce', 'mmanager-for-woocommerce' ),
			'callback'               => array( self::class, 'privacy_export_customer' ),
		);

		return (array) $exporters;
	}

	/**
	 * The eraser of the SIREN kept on a customer.
	 *
	 * @param array<string,array<string,mixed>> $erasers Erasers.
	 * @return array<string,array<string,mixed>>
	 */
	public static function privacy_erasers( $erasers ): array {
		$erasers['mmanager-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'm\'Manager for WooCommerce', 'mmanager-for-woocommerce' ),
			'callback'             => array( self::class, 'privacy_erase_customer' ),
		);

		return (array) $erasers;
	}

	/**
	 * Exports the SIREN kept on the customer with this address.
	 *
	 * @param string $email Email address.
	 * @return array{data:list<array<string,mixed>>, done:bool}
	 */
	public static function privacy_export_customer( $email ): array {
		$user = get_user_by( 'email', (string) $email );
		$data = array();
		$id   = $user instanceof \WP_User ? $user->ID : 0;

		foreach ( $id > 0 ? self::CUSTOMER_SIREN_METAS : array() as $key ) {
			$value = (string) get_user_meta( $id, $key, true );
			if ( '' !== $value ) {
				$data[] = array(
					'name'  => __( 'SIREN or SIRET', 'mmanager-for-woocommerce' ),
					'value' => $value,
				);
			}
		}

		return array(
			'data' => $data ? array(
				array(
					'group_id'    => 'woocommerce_customer',
					'group_label' => __( 'Customer data', 'mmanager-for-woocommerce' ),
					'item_id'     => 'user',
					'data'        => array_values( array_unique( $data, SORT_REGULAR ) ),
				),
			) : array(),
			'done' => true,
		);
	}

	/**
	 * Erases the SIREN kept on the customer with this address.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed:bool, items_retained:bool, messages:list<string>, done:bool}
	 */
	public static function privacy_erase_customer( $email ): array {
		$user    = get_user_by( 'email', (string) $email );
		$removed = false;

		if ( $user instanceof \WP_User && $user->ID > 0 ) {
			foreach ( self::CUSTOMER_SIREN_METAS as $key ) {
				$removed = delete_user_meta( $user->ID, $key ) || $removed;
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Suggested text for the store's privacy policy (Settings › Privacy).
	 */
	public static function privacy_policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text, to adapt to your store.', 'mmanager-for-woocommerce' ) . '</p>'
			. '<p>' . esc_html__( 'Our invoices are issued by m\'Manager, our invoicing service. When an order is paid or refunded, we send it your billing name, company, address and email, and, if you gave them, your SIREN or SIRET and VAT number, with the order lines, the amounts and the payment. m\'Manager keeps the invoices for the legal retention period. A business invoice is filed through e-invoicing; a sale to a consumer is declared to the tax authorities in totals (e-reporting), as the French reform requires.', 'mmanager-for-woocommerce' )
			. '</p><p>'
			. sprintf(
				/* translators: %s: link to the m'Manager privacy policy. */
				esc_html__( 'm\'Manager privacy policy: %s', 'mmanager-for-woocommerce' ),
				'<a href="https://mmanager.fr/confidentialite.html">https://mmanager.fr/confidentialite.html</a>'
			)
			. '</p>';

		wp_add_privacy_policy_content( __( 'm\'Manager for WooCommerce', 'mmanager-for-woocommerce' ), wp_kses_post( $text ) );
	}

	/**
	 * Table upgrade, recurring queue run.
	 */
	public static function init(): void {
		// An emptied store id would give every document the same "wc::"
		// references: draw a new one as on installation.
		if ( self::DB_VERSION !== get_option( Settings::DB_VERSION ) || '' === Settings::store_id() ) {
			self::upgrade();
		}

		// The schedule is checked where it can run, not on every page view.
		if ( ( is_admin() || wp_doing_cron() ) && function_exists( 'as_has_scheduled_action' )
			&& ! as_has_scheduled_action( Queue::HOOK, array(), Queue::GROUP ) ) {
			as_schedule_recurring_action( time(), self::INTERVAL, Queue::HOOK, array(), Queue::GROUP, true );
		}
	}

	/**
	 * Registers the customer email and the two outage emails.
	 *
	 * @param array<string,\WC_Email> $emails WooCommerce emails.
	 * @return array<string,\WC_Email>
	 */
	public static function emails( $emails ) {
		$emails['Mmanager_WC_Invoice_Email'] = new Invoice_Email();

		$emails['Mmanager_WC_Outage_Backlog_Email']   = new Outage_Backlog_Email();
		$emails['Mmanager_WC_Outage_Recovered_Email'] = new Outage_Recovered_Email();

		return $emails;
	}

	/**
	 * Gives the plugin's emails sample values in the WooCommerce preview.
	 *
	 * @param \WC_Email $email Email about to be previewed.
	 * @return \WC_Email
	 */
	public static function preview_email( $email ) {
		if ( $email instanceof Invoice_Email || $email instanceof Outage_Email ) {
			$email->prepare_preview();
		}

		return $email;
	}

	/**
	 * Activation: the table, right away.
	 */
	public static function activate(): void {
		self::upgrade();
	}

	/**
	 * Table, store identifier and starting date. An installation that already
	 * recorded documents keeps the identifier they carry and sends every
	 * order, as before.
	 */
	private static function upgrade(): void {
		Queue::install_schema();

		// The table could not be created (rights of the database user): the
		// version stays unwritten, so the next request tries again.
		if ( ! Queue::table_exists() ) {
			return;
		}

		$recorded = array_sum( Queue::counts() ) > 0;

		// An emptied option takes back the identifier its documents carry:
		// a new one would send them again under other references.
		if ( '' === (string) get_option( Settings::STORE_ID, '' ) ) {
			$store = Queue::recorded_store_id() ?? ( $recorded ? (string) get_current_blog_id() : strtolower( wp_generate_password( 8, false, false ) ) );
			update_option( Settings::STORE_ID, $store, false );
		}
		if ( false === get_option( Settings::SINCE ) ) {
			update_option( Settings::SINCE, $recorded ? 0 : time(), false );
		}

		// Read on every request: autoloaded.
		update_option( Settings::DB_VERSION, self::DB_VERSION, true );
	}

	/**
	 * Deactivation: the queue stops, on every site when the plugin is
	 * deactivated for the whole network; documents stay recorded for later.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		if ( ! $network_wide || ! is_multisite() ) {
			self::unschedule();

			return;
		}

		// switch_to_blog() exists on multisite only.
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site ) {
			switch_to_blog( (int) $site );
			self::unschedule();
			restore_current_blog();
		}
	}

	/**
	 * Removes this site's scheduled queue runs.
	 */
	private static function unschedule(): void {
		global $wpdb;

		// A site of the network where WooCommerce never ran has no Action
		// Scheduler tables: asking it would print database errors.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off check at deactivation.
		if ( $wpdb->prefix . 'actionscheduler_actions' !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'actionscheduler_actions' ) ) ) ) {
			return;
		}

		as_unschedule_all_actions( Queue::HOOK, array(), Queue::GROUP );
		as_unschedule_all_actions( Queue::HOOK_NOW, array(), Queue::GROUP );
	}
}
