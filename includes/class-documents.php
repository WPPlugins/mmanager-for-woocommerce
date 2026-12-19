<?php
/**
 * Order events that make documents.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

use WC_Order;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to WooCommerce and records the documents to send.
 *
 * - The order first reaches a paid status (Processing or Completed): its
 *   invoice, then its payment if vouched for (see Payments), then the credit
 *   notes of any refund made before. "Refunded", "Cancelled", "Failed" and
 *   "On hold" never issue anything.
 * - A refund is made on an invoiced order: its credit note.
 *
 * Nothing here may break an order: a failure is logged and the document stays
 * in the queue, with its reason, to be dealt with.
 */
final class Documents {

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 20, 2 );
		add_action( 'woocommerce_refund_deleted', array( self::class, 'on_refund_deleted' ), 20, 2 );
		add_action( Queue::HOOK, array( self::class, 'run_queue' ) );
		add_action( Queue::HOOK_NOW, array( self::class, 'run_queue' ) );
	}

	/**
	 * Action Scheduler run.
	 */
	public static function run_queue(): void {
		self::guard( static fn () => Queue::process() );
	}

	/**
	 * An order changes status.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Previous status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		self::guard(
			static function () use ( $order, $to ): void {
				// The first paid status issues the invoice (Processing, or
				// Completed when the order skipped it); a later one may bring
				// the payment, once vouched for.
				if ( ! in_array( $to, wc_get_is_paid_statuses(), true ) ) {
					return;
				}

				if ( null === Queue::invoice_of( $order->get_id() ) ) {
					// Paid before the plugin was installed: invoiced some
					// other way, or not at all, but not by it. WooCommerce
					// leaves no payment date on some orders marked paid by
					// hand: those are paid now.
					$paid = $order->get_date_paid();
					if ( null !== $paid && $paid->getTimestamp() < Settings::since() ) {
						return;
					}
					self::invoice( $order );
				} else {
					self::payment( $order );
				}
			}
		);
	}

	/**
	 * A refund is made.
	 *
	 * Before the invoice, nothing is sent: the refund will follow the invoice
	 * when the order reaches the invoicing status.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public static function on_refunded( $order_id, $refund_id ): void {
		self::guard(
			static function () use ( $order_id, $refund_id ): void {
				$order  = wc_get_order( (int) $order_id );
				$refund = wc_get_order( (int) $refund_id );

				if ( $order instanceof WC_Order && $refund instanceof WC_Order_Refund && null !== Queue::invoice_of( $order->get_id() ) ) {
					self::credit_note( $order, $refund );
				}
			}
		);
	}

	/**
	 * A refund is deleted.
	 *
	 * An issued credit note cannot be withdrawn: the order says so. One still
	 * waiting is stopped, and left in error for someone to look at, since a
	 * previous attempt may have gone through without its response.
	 *
	 * @param int $refund_id Refund id.
	 * @param int $order_id  Order id.
	 */
	public static function on_refund_deleted( $refund_id, $order_id ): void {
		self::guard(
			static function () use ( $refund_id, $order_id ): void {
				$reference = Mapper::refund_reference( (int) $refund_id );
				$order     = wc_get_order( (int) $order_id );

				foreach ( Queue::of_order( (int) $order_id ) as $row ) {
					if ( $row['external_reference'] !== $reference ) {
						continue;
					}

					if ( Queue::STATE_DONE === $row['state'] || ! Queue::stop( (int) $row['id'], __( 'The refund was deleted in WooCommerce. Check in m\'Manager that no credit note was issued for it.', 'mmanager-for-woocommerce' ) ) ) {
						$row     = Queue::get( (int) $row['id'] ) ?? $row;
						$message = sprintf(
							/* translators: %s: credit note number. */
							__( 'This refund was deleted, but its m\'Manager credit note %s is issued and stays: cancel it in m\'Manager if needed.', 'mmanager-for-woocommerce' ),
							esc_html( (string) $row['mm_number'] )
						);
					} else {
						$message = __( 'The deleted refund\'s credit note will not be sent to m\'Manager.', 'mmanager-for-woocommerce' );
					}

					if ( $order instanceof WC_Order ) {
						$order->add_order_note( $message );
					}
				}
			}
		);
	}

	/**
	 * Records the invoice of an order, its payment and earlier refunds.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function invoice( WC_Order $order ): void {
		if ( null !== Queue::invoice_of( $order->get_id() ) ) {
			return;
		}

		self::record( Queue::KIND_INVOICE, $order->get_id(), $order->get_id(), Mapper::order_reference( $order->get_id() ), static fn (): array => Mapper::invoice( $order ) );

		self::payment( $order );

		// WooCommerce lists refunds newest first; credit notes go in the order of events.
		foreach ( array_reverse( $order->get_refunds() ) as $refund ) {
			self::credit_note( $order, $refund );
		}
	}

	/**
	 * Rebuilds the request of a document, from the order as it stands now.
	 *
	 * @param string $kind      Document kind.
	 * @param int    $order_id  Order id.
	 * @param int    $object_id Order or refund id.
	 * @return array<string,mixed>
	 * @throws Mapping_Exception When the order, the refund or the payment is gone.
	 */
	public static function build( string $kind, int $order_id, int $object_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			throw new Mapping_Exception( __( 'The order no longer exists.', 'mmanager-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
		}

		if ( Queue::KIND_INVOICE === $kind ) {
			return Mapper::invoice( $order );
		}

		if ( Queue::KIND_CREDIT_NOTE === $kind ) {
			$refund = wc_get_order( $object_id );
			if ( ! $refund instanceof WC_Order_Refund ) {
				throw new Mapping_Exception( __( 'The refund no longer exists.', 'mmanager-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
			}

			return Mapper::credit_note( $order, $refund );
		}

		$payment = Mapper::payment( $order );
		if ( null === $payment ) {
			throw new Mapping_Exception( __( 'The order is not paid.', 'mmanager-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
		}

		return $payment;
	}

	/**
	 * Records the payment of an order, once the money is vouched for.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function payment( WC_Order $order ): void {
		$payload = Mapper::payment( $order );

		if ( null !== $payload ) {
			Queue::enqueue( Queue::KIND_PAYMENT, $order->get_id(), $order->get_id(), Mapper::payment_reference( $order->get_id() ), $payload );
		}
	}

	/**
	 * Records the credit note of a refund.
	 *
	 * @param WC_Order        $order  Order.
	 * @param WC_Order_Refund $refund Refund.
	 */
	private static function credit_note( WC_Order $order, WC_Order_Refund $refund ): void {
		// A refund of nothing (items put back in stock only) credits nothing.
		if ( abs( (float) $refund->get_amount() ) < 0.005 ) {
			return;
		}

		self::record( Queue::KIND_CREDIT_NOTE, $order->get_id(), $refund->get_id(), Mapper::refund_reference( $refund->get_id() ), static fn (): array => Mapper::credit_note( $order, $refund ) );
	}

	/**
	 * Records a document, or its reason for not being sendable.
	 *
	 * @param string                          $kind      Document kind.
	 * @param int                             $order_id  Order id.
	 * @param int                             $object_id Order or refund id.
	 * @param string                          $reference External reference.
	 * @param callable(): array<string,mixed> $build  Request builder.
	 */
	private static function record( string $kind, int $order_id, int $object_id, string $reference, callable $build ): void {
		try {
			Queue::enqueue( $kind, $order_id, $object_id, $reference, $build() );
		} catch ( Mapping_Exception $e ) {
			Queue::enqueue( $kind, $order_id, $object_id, $reference, null, $e->getMessage() );
		}
	}

	/**
	 * Emails the issued documents to their customer, once.
	 *
	 * Only documents issued in the last two days: switching the email on must
	 * not send last year's invoices.
	 *
	 * @param Client   $client     m'Manager client.
	 * @param int|null $only_order Only the documents of this order.
	 */
	public static function email_pending( Client $client, ?int $only_order ): void {
		$mailer = WC()->mailer();
		$email  = $mailer->emails['Mmanager_WC_Invoice_Email'] ?? null;

		if ( ! $email instanceof Invoice_Email || ! $email->is_enabled() ) {
			return;
		}

		global $wpdb;

		// Newest first: a document whose PDF cannot be read stays unsent until
		// it leaves the two-day window, and ten of them must not hold back
		// every invoice issued after them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue's own table, read fresh: a cached state would email a document twice.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				  WHERE state = %s AND emailed_at IS NULL AND mm_id IS NOT NULL AND kind IN (%s, %s)
				    AND updated_at >= %s AND ( %d = 0 OR order_id = %d )
				  ORDER BY id DESC LIMIT 10',
				Queue::table(),
				Queue::STATE_DONE,
				Queue::KIND_INVOICE,
				Queue::KIND_CREDIT_NOTE,
				gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
				(int) $only_order,
				(int) $only_order
			),
			ARRAY_A
		);

		if ( array() === $rows ) {
			return;
		}

		if ( ! Invoice_Email::can_attach() ) {
			wc_get_logger()->warning( 'Invoice emails skipped: WordPress cannot write files directly on this host, so the PDF cannot be attached.', array( 'source' => 'mmanager-for-woocommerce' ) );

			return;
		}

		// The customer receives an invoice before its credit note.
		foreach ( array_reverse( $rows ) as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );

			// No address, no email, now or later: the document is set aside
			// rather than kept in the ten read on every run, where it would
			// hold back those issued after it.
			if ( ! $order instanceof WC_Order || ! is_email( $order->get_billing_email() ) ) {
				Queue::mark_emailed( (int) $row['id'] );
				continue;
			}

			try {
				$pdf = $client->pdf( (string) $row['mm_id'] );

				if ( null !== $pdf && $email->send_document( $order, $row, $pdf ) ) {
					Queue::mark_emailed( (int) $row['id'] );
				}
			} catch ( \Throwable $e ) {
				// A mailer that throws on one document leaves the others to go.
				wc_get_logger()->error( sprintf( 'Invoice email for document %d failed: %s', (int) $row['id'], $e->getMessage() ), array( 'source' => 'mmanager-for-woocommerce' ) );
			}
		}
	}

	/**
	 * Runs work that must never break an order or a page.
	 *
	 * @param callable $work Work.
	 */
	public static function guard( callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			wc_get_logger()->error( $e->getMessage(), array( 'source' => 'mmanager-for-woocommerce' ) );
		}
	}
}
