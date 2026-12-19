<?php
/**
 * The order, in the admin and in the customer account.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Shows each order's documents: their state, their number, their network
 * status and their PDF, for the shop manager and for the customer.
 */
final class Order_Screen {

	/** Who may see and act on an order's documents. */
	private const CAPABILITY = 'edit_shop_orders';

	/** Customer download query argument. */
	private const DOWNLOAD_ARG = 'mmanager-wc-pdf';

	/**
	 * How long a customer download link works. It is made each time the
	 * order page shows it, behind WooCommerce's own checks on that page: an
	 * hour covers the click, and a link copied elsewhere soon stops working.
	 */
	private const LINK_TTL = HOUR_IN_SECONDS;

	/** How long the network status read from m'Manager is kept. */
	private const STATUS_TTL = 10 * MINUTE_IN_SECONDS;

	/** Set for a minute after m'Manager failed to answer a status read. */
	private const STATUS_DOWN = 'mmanager_wc_tx_down';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'meta_box' ), 30 );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save_siren' ), 30 );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save_payment' ), 50 );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'send_after_save' ), 60 );
		add_action( 'admin_post_mmanager_wc_retry', array( self::class, 'retry' ) );
		add_action( 'admin_post_mmanager_wc_send', array( self::class, 'send' ) );
		add_action( 'admin_post_mmanager_wc_pdf', array( self::class, 'admin_pdf' ) );

		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'customer_links' ) );
		add_action( 'template_redirect', array( self::class, 'customer_pdf' ) );
	}

	/**
	 * Adds the box to the order screen, with or without HPOS.
	 */
	public static function meta_box(): void {
		add_meta_box(
			'mmanager-wc',
			__( 'm\'Manager', 'mmanager-for-woocommerce' ),
			array( self::class, 'render' ),
			wc_get_page_screen_id( 'shop-order' ),
			'side',
			'high'
		);
	}

	/**
	 * The box.
	 *
	 * @param \WP_Post|WC_Order $post_or_order Order, or its post without HPOS.
	 */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$rows    = Queue::of_order( $order->get_id() );
		$invoice = Queue::invoice_of( $order->get_id() );
		$siren   = (string) $order->get_meta( Mapper::SIREN_META );
		$pending = array_filter( $rows, static fn ( array $row ): bool => Queue::STATE_PENDING === $row['state'] );

		wp_nonce_field( 'mmanager_wc_order', 'mmanager_wc_order_nonce' );
		?>
		<p>
			<label for="mmanager-wc-siren"><strong><?php esc_html_e( 'Buyer SIREN or SIRET', 'mmanager-for-woocommerce' ); ?></strong></label><br>
			<?php if ( null === $invoice ) : ?>
				<input type="text" id="mmanager-wc-siren" name="mmanager_wc_siren" value="<?php echo esc_attr( $siren ); ?>" inputmode="numeric" style="width:100%">
				<span class="description"><?php esc_html_e( 'Empty for a consumer.', 'mmanager-for-woocommerce' ); ?></span>
			<?php else : ?>
				<?php echo '' !== $siren ? esc_html( $siren ) : esc_html__( 'None: consumer', 'mmanager-for-woocommerce' ); ?>
			<?php endif; ?>
		</p>

		<?php if ( ! $rows ) : ?>
			<p>
				<?php esc_html_e( 'The invoice will be issued once the order is paid or completed.', 'mmanager-for-woocommerce' ); ?>
			</p>
			<?php
			return;
		endif;
		?>

		<ul class="mmanager-wc-documents">
			<?php foreach ( $rows as $row ) : ?>
				<li style="margin-bottom:.8em">
					<strong><?php echo esc_html( self::kind_label( (string) $row['kind'] ) ); ?></strong>
					<?php if ( Queue::STATE_DONE === $row['state'] ) : ?>
						<?php echo esc_html( (string) $row['mm_number'] ); ?>
						<?php if ( Queue::KIND_PAYMENT !== $row['kind'] && $row['mm_id'] ) : ?>
							— <a href="<?php echo esc_url( self::admin_pdf_url( (int) $row['id'] ) ); ?>"><?php esc_html_e( 'PDF', 'mmanager-for-woocommerce' ); ?></a>
						<?php endif; ?>
						<?php if ( Queue::KIND_PAYMENT === $row['kind'] ) : ?>
							<?php esc_html_e( 'recorded', 'mmanager-for-woocommerce' ); ?>
						<?php endif; ?>
						<?php if ( Queue::KIND_INVOICE === $row['kind'] ) : ?>
							<br><span class="description"><?php echo esc_html( self::network_status( (string) $row['mm_id'] ) ); ?></span>
						<?php endif; ?>
					<?php elseif ( Queue::STATE_PENDING === $row['state'] ) : ?>
						<?php esc_html_e( 'waiting to be sent', 'mmanager-for-woocommerce' ); ?>
						<?php if ( $row['last_error'] ) : ?>
							<br><span class="description"><?php echo esc_html( (string) $row['last_error'] ); ?></span>
						<?php endif; ?>
					<?php else : ?>
						<span style="color:#b32d2e"><?php esc_html_e( 'in error', 'mmanager-for-woocommerce' ); ?></span>
						<br><span class="description"><?php echo esc_html( (string) $row['last_error'] ); ?></span>
						<br><a class="button button-small" href="<?php echo esc_url( self::retry_url( (int) $row['id'] ) ); ?>"><?php esc_html_e( 'Retry', 'mmanager-for-woocommerce' ); ?></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>

		<?php if ( $pending ) : ?>
			<p><a class="button" href="<?php echo esc_url( self::send_url( $order->get_id() ) ); ?>"><?php esc_html_e( 'Send now', 'mmanager-for-woocommerce' ); ?></a></p>
		<?php endif; ?>

		<?php if ( null !== $invoice && Payments::held( $order ) ) : ?>
			<div class="notice notice-info inline"><p>
				<?php esc_html_e( 'No payment was sent to m\'Manager: WooCommerce marked the order paid when it was completed, but neither the payment gateway nor you stated that the money arrived. Tick the box below once it has, then update the order.', 'mmanager-for-woocommerce' ); ?>
			</p></div>
			<p>
				<label><input type="checkbox" name="mmanager_wc_paid" value="1"> <?php esc_html_e( 'Payment received', 'mmanager-for-woocommerce' ); ?></label>
				<select name="mmanager_wc_paid_method" aria-label="<?php esc_attr_e( 'Payment means', 'mmanager-for-woocommerce' ); ?>">
					<option value=""><?php esc_html_e( 'Means not stated', 'mmanager-for-woocommerce' ); ?></option>
					<?php foreach ( self::payment_means() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Payments::method( $order ), $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		<?php endif; ?>

		<?php
		$cent = self::rounding( $order, $invoice );
		if ( null !== $cent ) :
			?>
			<div class="notice notice-warning inline"><p>
				<?php
				printf(
					/* translators: 1: invoice total, 2: order total. */
					esc_html__( 'The invoice totals %1$s including VAT and the order %2$s: m\'Manager rounds the VAT once per rate, WooCommerce line by line. The payment recorded is the amount the customer paid.', 'mmanager-for-woocommerce' ),
					wp_kses_post( $cent['invoice'] ),
					wp_kses_post( $cent['order'] )
				);
				?>
			</p></div>
			<?php
		endif;
		?>

		<?php if ( null !== $invoice && $order->has_status( 'cancelled' ) ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'The order was cancelled after its invoice. Nothing was sent to m\'Manager: an issued invoice is not cancelled. Refund the order to issue its credit note.', 'mmanager-for-woocommerce' ); ?>
			</p></div>
		<?php endif; ?>

		<?php if ( self::buyer_changed( $order, $invoice ) ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'The buyer (name, address or identifiers) changed after the invoice. The invoice keeps the buyer it was issued to: to change it, issue a credit note and a new invoice in m\'Manager.', 'mmanager-for-woocommerce' ); ?>
			</p></div>
		<?php endif; ?>

		<?php
		$drift = self::drift( $order, $invoice );
		if ( null !== $drift ) :
			?>
			<div class="notice notice-warning inline"><p>
				<?php
				printf(
					/* translators: 1: amount invoiced, 2: current order amount. */
					esc_html__( 'The order changed after its invoice: %1$s excl. VAT invoiced, %2$s now. An issued invoice cannot be modified: refund the difference, or record it in m\'Manager.', 'mmanager-for-woocommerce' ),
					wp_kses_post( $drift['billed'] ),
					wp_kses_post( $drift['now'] )
				);
				?>
			</p></div>
			<?php
		endif;
	}

	/**
	 * Saves the SIREN typed in the box, before WooCommerce saves the order and
	 * possibly moves it to the invoicing status.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save_siren( $order_id ): void {
		if ( ! isset( $_POST['mmanager_wc_order_nonce'], $_POST['mmanager_wc_siren'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['mmanager_wc_order_nonce'] ) ), 'mmanager_wc_order' )
			|| ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || null !== Queue::invoice_of( $order->get_id() ) ) {
			return;
		}

		$input = sanitize_text_field( wp_unslash( $_POST['mmanager_wc_siren'] ) );
		$siren = Siren::normalize( $input );

		if ( '' !== $input && '' === $siren ) {
			\WC_Admin_Meta_Boxes::add_error( __( 'm\'Manager: the SIREN or SIRET is not valid and was not saved.', 'mmanager-for-woocommerce' ) );

			return;
		}

		if ( '' === $siren ) {
			$order->delete_meta_data( Mapper::SIREN_META );
		} else {
			$order->update_meta_data( Mapper::SIREN_META, $siren );
		}
		$order->save();
	}

	/**
	 * Records the payment the shop manager states, after WooCommerce saved the
	 * order and its status.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save_payment( $order_id ): void {
		if ( ! isset( $_POST['mmanager_wc_order_nonce'], $_POST['mmanager_wc_paid'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['mmanager_wc_order_nonce'] ) ), 'mmanager_wc_order' )
			|| ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! Payments::held( $order ) ) {
			return;
		}

		$method = sanitize_key( wp_unslash( $_POST['mmanager_wc_paid_method'] ?? '' ) );
		Documents::guard(
			static function () use ( $order, $method ): void {
				Payments::received( $order, $method );
				Documents::payment( $order );
			}
		);
	}

	/**
	 * The means a shop manager may state, labelled.
	 *
	 * @return array<string,string>
	 */
	private static function payment_means(): array {
		return array(
			'virement'    => __( 'Bank transfer', 'mmanager-for-woocommerce' ),
			'cheque'      => __( 'Cheque', 'mmanager-for-woocommerce' ),
			'especes'     => __( 'Cash', 'mmanager-for-woocommerce' ),
			'carte'       => __( 'Card', 'mmanager-for-woocommerce' ),
			'prelevement' => __( 'Direct debit', 'mmanager-for-woocommerce' ),
		);
	}

	/**
	 * The invoice and order totals, when rounding sets them apart.
	 *
	 * @param WC_Order                 $order   Order.
	 * @param array<string,mixed>|null $invoice Invoice document.
	 * @return array{invoice:string, order:string}|null
	 */
	private static function rounding( WC_Order $order, ?array $invoice ): ?array {
		$sent = null !== $invoice ? json_decode( (string) $invoice['payload'], true ) : null;

		if ( null === $invoice || Queue::STATE_DONE !== $invoice['state'] || ! is_array( $sent ) ) {
			return null;
		}

		$billed = Mapper::gross_total( $sent );
		$paid   = round( (float) $order->get_total(), 2 );

		// More than a few cents is not rounding: the order changed (see drift).
		$gap = abs( $billed - $paid );
		if ( $gap < 0.005 || $gap > 0.05 ) {
			return null;
		}

		return array(
			'invoice' => wc_price( $billed, array( 'currency' => $order->get_currency() ) ),
			'order'   => wc_price( $paid, array( 'currency' => $order->get_currency() ) ),
		);
	}

	/**
	 * Whether the buyer differs from the one the issued invoice went to.
	 *
	 * @param WC_Order                 $order   Order.
	 * @param array<string,mixed>|null $invoice Invoice document.
	 */
	private static function buyer_changed( WC_Order $order, ?array $invoice ): bool {
		$sent = null !== $invoice ? json_decode( (string) $invoice['payload'], true ) : null;

		if ( null === $invoice || Queue::STATE_DONE !== $invoice['state'] || ! is_array( $sent['buyer'] ?? null ) ) {
			return false;
		}

		try {
			$now = Mapper::invoice( $order )['buyer'];
		} catch ( Mapping_Exception $e ) {
			return false;
		}

		$keys = array( 'name', 'siren', 'siret', 'vatNumber', 'kind', 'countryCode', 'addressLine', 'city', 'postalCode' );
		foreach ( $keys as $key ) {
			if ( (string) ( $sent['buyer'][ $key ] ?? '' ) !== (string) ( $now[ $key ] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sends the order's documents right after a save: the shop manager who
	 * just completed the order sees its invoice number on the next screen.
	 *
	 * @param int $order_id Order id.
	 */
	public static function send_after_save( $order_id ): void {
		if ( current_user_can( self::CAPABILITY ) ) {
			Documents::guard( static fn () => Queue::process( 10, (int) $order_id ) );
		}
	}

	/**
	 * Puts a document in error back in the queue and sends it.
	 */
	public static function retry(): void {
		$id = isset( $_GET['document'] ) ? absint( $_GET['document'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce names this id and is checked right below.
		self::check( 'mmanager_wc_retry_' . $id );

		$row = Queue::get( $id );
		if ( null !== $row && Queue::retry( $id ) ) {
			Documents::guard( static fn () => Queue::process( 10, (int) $row['order_id'] ) );
		}

		self::back();
	}

	/**
	 * Sends the order's waiting documents now.
	 */
	public static function send(): void {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce names this id and is checked right below.
		self::check( 'mmanager_wc_send_' . $order_id );

		Documents::guard( static fn () => Queue::process( 10, $order_id ) );

		self::back();
	}

	/**
	 * Streams a document's PDF to the shop manager.
	 */
	public static function admin_pdf(): void {
		$id = isset( $_GET['document'] ) ? absint( $_GET['document'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce names this id and is checked right below.
		self::check( 'mmanager_wc_pdf_' . $id );

		self::stream( Queue::get( $id ) );
	}

	/**
	 * Links to the invoice and credit notes, under the order details the
	 * customer sees (account and order received page).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function customer_links( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$documents = array_filter(
			Queue::of_order( $order->get_id() ),
			static fn ( array $row ): bool => Queue::KIND_PAYMENT !== $row['kind'] && Queue::STATE_DONE === $row['state'] && $row['mm_id']
		);

		if ( ! $documents ) {
			return;
		}
		?>
		<section class="woocommerce-mmanager-documents">
			<h2><?php esc_html_e( 'Invoices', 'mmanager-for-woocommerce' ); ?></h2>
			<ul>
				<?php foreach ( $documents as $row ) : ?>
					<li>
						<a href="<?php echo esc_url( self::customer_pdf_url( $order, (int) $row['id'] ) ); ?>">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: document type, 2: document number. */
									__( '%1$s %2$s (PDF)', 'mmanager-for-woocommerce' ),
									Queue::KIND_CREDIT_NOTE === $row['kind'] ? __( 'Credit note', 'mmanager-for-woocommerce' ) : __( 'Invoice', 'mmanager-for-woocommerce' ),
									(string) $row['mm_number']
								)
							);
							?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Streams a document's PDF to its customer.
	 *
	 * The link is signed for this document and this order, and expires: it
	 * proves the order page showed it a moment ago, which WooCommerce only
	 * does for the customer. An order tied to an account also needs that
	 * account to be logged in.
	 */
	public static function customer_pdf(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A download link shown to the customer; its signature is the proof.
		if ( ! isset( $_GET[ self::DOWNLOAD_ARG ], $_GET['expires'], $_GET['signature'] ) ) {
			return;
		}

		$row       = Queue::get( absint( $_GET[ self::DOWNLOAD_ARG ] ) );
		$expires   = absint( $_GET['expires'] );
		$signature = sanitize_text_field( wp_unslash( $_GET['signature'] ) );
		// phpcs:enable

		$order = null !== $row ? wc_get_order( (int) $row['order_id'] ) : null;

		$allowed = $order instanceof WC_Order
			&& Queue::KIND_PAYMENT !== $row['kind']
			&& $expires >= time()
			&& '' !== $order->get_order_key()
			&& hash_equals( self::signature( $order, (int) $row['id'], $expires ), $signature )
			&& ( 0 === $order->get_customer_id() || get_current_user_id() === $order->get_customer_id() || current_user_can( self::CAPABILITY ) );

		if ( ! $allowed ) {
			wp_die( esc_html__( 'This document is not available.', 'mmanager-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		self::stream( $row );
	}

	/**
	 * A document type, for the shop manager.
	 *
	 * @param string $kind Document kind.
	 */
	public static function kind_label( string $kind ): string {
		return match ( $kind ) {
			Queue::KIND_INVOICE     => __( 'Invoice', 'mmanager-for-woocommerce' ),
			Queue::KIND_CREDIT_NOTE => __( 'Credit note', 'mmanager-for-woocommerce' ),
			Queue::KIND_PAYMENT     => __( 'Payment', 'mmanager-for-woocommerce' ),
			default                 => $kind,
		};
	}

	/**
	 * Link that retries a document.
	 *
	 * @param int $id Document id.
	 */
	public static function retry_url( int $id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mmanager_wc_retry&document=' . $id ), 'mmanager_wc_retry_' . $id );
	}

	/**
	 * Link that sends an order's waiting documents.
	 *
	 * @param int $order_id Order id.
	 */
	private static function send_url( int $order_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mmanager_wc_send&order=' . $order_id ), 'mmanager_wc_send_' . $order_id );
	}

	/**
	 * Link to a document's PDF, for the shop manager.
	 *
	 * @param int $id Document id.
	 */
	private static function admin_pdf_url( int $id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mmanager_wc_pdf&document=' . $id ), 'mmanager_wc_pdf_' . $id );
	}

	/**
	 * Link to a document's PDF, for the customer.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $id    Document id.
	 */
	private static function customer_pdf_url( WC_Order $order, int $id ): string {
		$expires = time() + self::LINK_TTL;

		return add_query_arg(
			array(
				self::DOWNLOAD_ARG => $id,
				'expires'          => $expires,
				'signature'        => self::signature( $order, $id, $expires ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Signature of a customer download link.
	 *
	 * Keyed with the site's salts and bound to the order key: it cannot be
	 * made from outside, and a new order key revokes every link.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $id      Document id.
	 * @param int      $expires Expiry (Unix time).
	 */
	private static function signature( WC_Order $order, int $id, int $expires ): string {
		return hash_hmac( 'sha256', $id . '|' . $expires . '|' . $order->get_id() . '|' . $order->get_order_key(), wp_salt( 'auth' ) );
	}

	/**
	 * The network status of an invoice, in words.
	 *
	 * Read from m'Manager and kept a few minutes: the order screen must not
	 * call the API on every display.
	 *
	 * @param string $mm_id m'Manager invoice id.
	 */
	private static function network_status( string $mm_id ): string {
		$cache = 'mmanager_wc_tx_' . md5( $mm_id );
		$state = get_transient( $cache );

		if ( ! is_array( $state ) ) {
			// After a failed read, m'Manager is left alone for a minute: an
			// outage must not slow down every order screen.
			$client = get_transient( self::STATUS_DOWN ) ? null : Client::from_settings();
			$read   = null !== $client ? $client->transmission( $mm_id ) : null;

			if ( null === $read ) {
				if ( null !== $client ) {
					set_transient( self::STATUS_DOWN, 1, MINUTE_IN_SECONDS );
				}

				return __( 'Network status unavailable for now.', 'mmanager-for-woocommerce' );
			}

			// Only what is shown below is kept.
			$state = array(
				'invoice'      => array( 'buyerIsConsumer' => ! empty( $read['invoice']['buyerIsConsumer'] ) ),
				'transmission' => is_array( $read['transmission'] ?? null )
					? array_intersect_key( $read['transmission'], array_flip( array( 'inFlightLabel', 'status', 'reasonLabel', 'lastError', 'sentAt' ) ) )
					: null,
			);
			set_transient( $cache, $state, self::STATUS_TTL );
		}

		if ( ! empty( $state['invoice']['buyerIsConsumer'] ) ) {
			return __( 'Consumer: not filed on the network, the sale goes into e-reporting.', 'mmanager-for-woocommerce' );
		}

		$transmission = is_array( $state['transmission'] ?? null ) ? $state['transmission'] : null;
		if ( null === $transmission ) {
			return __( 'Not filed on the network yet.', 'mmanager-for-woocommerce' );
		}

		// Texts written by m'Manager, shown as they come but never at any length.
		$text = static fn ( string $field ): string => isset( $transmission[ $field ] ) && is_string( $transmission[ $field ] ) ? mb_substr( trim( $transmission[ $field ] ), 0, 300 ) : '';

		if ( '' !== $text( 'inFlightLabel' ) ) {
			/* translators: %s: network status as given by m'Manager. */
			return sprintf( __( 'Network: %s', 'mmanager-for-woocommerce' ), $text( 'inFlightLabel' ) );
		}

		if ( '' !== $text( 'status' ) ) {
			$status = '' !== $text( 'reasonLabel' ) ? $text( 'status' ) . ' — ' . $text( 'reasonLabel' ) : $text( 'status' );
			/* translators: %s: network status as given by m'Manager. */
			return sprintf( __( 'Network: %s', 'mmanager-for-woocommerce' ), $status );
		}

		if ( '' !== $text( 'lastError' ) ) {
			/* translators: %s: why m'Manager has not filed the invoice yet. */
			return sprintf( __( 'Not filed on the network yet: %s', 'mmanager-for-woocommerce' ), $text( 'lastError' ) );
		}

		if ( empty( $transmission['sentAt'] ) ) {
			return __( 'Waiting to be filed on the network.', 'mmanager-for-woocommerce' );
		}

		return __( 'Filed on the network.', 'mmanager-for-woocommerce' );
	}

	/**
	 * Has the order changed since it was invoiced?
	 *
	 * An issued invoice cannot be modified. If the order's lines, prices or
	 * fees are edited afterwards, WooCommerce tells nobody: the difference is
	 * shown here, with amounts. Refunds do not count, they have their credit
	 * notes.
	 *
	 * @param WC_Order                 $order   Order.
	 * @param array<string,mixed>|null $invoice Invoice document.
	 * @return array{billed:string, now:string}|null
	 */
	private static function drift( WC_Order $order, ?array $invoice ): ?array {
		$sent = null !== $invoice ? json_decode( (string) $invoice['payload'], true ) : null;

		if ( null === $invoice || Queue::STATE_DONE !== $invoice['state'] || ! is_array( $sent ) ) {
			return null;
		}

		try {
			$now = Mapper::net_total( Mapper::invoice( $order ) );
		} catch ( Mapping_Exception $e ) {
			return null;
		}

		$billed = Mapper::net_total( $sent );
		if ( abs( $billed - $now ) < 0.005 ) {
			return null;
		}

		return array(
			'billed' => wc_price( $billed, array( 'currency' => $order->get_currency() ) ),
			'now'    => wc_price( $now, array( 'currency' => $order->get_currency() ) ),
		);
	}

	/**
	 * Sends a PDF, or a 404 when it cannot be had.
	 *
	 * @param array<string,mixed>|null $row Document.
	 */
	private static function stream( ?array $row ): void {
		$client = Client::from_settings();
		$pdf    = null !== $row && $row['mm_id'] && null !== $client ? $client->pdf( (string) $row['mm_id'] ) : null;

		if ( null === $pdf ) {
			wp_die( esc_html__( 'The PDF is not available right now. Please try again in a moment.', 'mmanager-for-woocommerce' ), '', array( 'response' => 404 ) );
		}

		$name = sanitize_file_name( (string) $row['mm_number'] );

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . ( '' !== $name ? $name : 'invoice' ) . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Content-Type-Options: nosniff' );

		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF bytes from the m'Manager archive, not HTML.
		exit;
	}

	/**
	 * Checks the nonce and the capability of an admin action.
	 *
	 * @param string $action Nonce action.
	 */
	private static function check( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'mmanager-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to where the shop manager came from.
	 */
	private static function back(): void {
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : Admin_Page::url() );
		exit;
	}
}
