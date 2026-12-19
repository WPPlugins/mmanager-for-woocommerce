<?php
/**
 * Queue of the documents to send to m'Manager.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The queue lives in its own table and is always read fresh: a cached state would send a document twice.

/**
 * Nothing is sent to m'Manager while a customer pays: the document is recorded
 * here, and a queue run (Action Scheduler, or a shop manager on the order
 * screen) sends it. An unavailable API never blocks a sale, and nothing is lost.
 *
 * Each document carries a unique external reference (wc:{store}:order:{id}…),
 * the idempotency key on the m'Manager side: a retry, even after a cut at the
 * worst moment, returns the invoice already issued instead of a second one.
 */
final class Queue {

	public const KIND_INVOICE     = 'invoice';
	public const KIND_CREDIT_NOTE = 'credit_note';
	public const KIND_PAYMENT     = 'payment';

	/** To send, or to send again when due. */
	public const STATE_PENDING = 'pending';
	/** Issued or recorded in m'Manager. */
	public const STATE_DONE = 'done';
	/** Rejected: someone must fix the order or the settings, or decide. */
	public const STATE_ERROR = 'error';

	/** Action Scheduler hooks and group. */
	public const HOOK     = 'mmanager_wc_process_queue';
	public const HOOK_NOW = 'mmanager_wc_send_now';
	public const GROUP    = 'mmanager-wc';

	/**
	 * A document still waiting after this long gets the shop manager told. The
	 * queue keeps retrying regardless: the email is for the person.
	 */
	public const ALERT_AFTER = HOUR_IN_SECONDS;

	/** Longest wait between two attempts. */
	private const MAX_DELAY = 6 * HOUR_IN_SECONDS;

	/**
	 * Whether m'Manager could not be reached during the current run.
	 *
	 * @var bool
	 */
	private static bool $unreachable = false;

	/**
	 * The table name.
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'mmanager_wc_documents';
	}

	/**
	 * Creates or upgrades the table.
	 */
	public static function install_schema(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(16) NOT NULL,
				order_id bigint(20) unsigned NOT NULL,
				object_id bigint(20) unsigned NOT NULL,
				external_reference varchar(120) NOT NULL,
				payload mediumtext NULL,
				state varchar(16) NOT NULL,
				attempts int(10) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				last_status smallint(5) unsigned NULL,
				last_error text NULL,
				mm_id char(36) NULL,
				mm_number varchar(40) NULL,
				emailed_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY external_reference (external_reference),
				KEY order_kind (order_id,kind),
				KEY due (state,next_attempt_at)
			) " . $wpdb->get_charset_collate() . ';'
		);
	}

	/**
	 * Drops the table.
	 */
	public static function drop_schema(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall.
	}

	/**
	 * Records a document to send. No effect if its reference is already
	 * recorded: a hook fired twice does not create two documents.
	 *
	 * @param string                   $kind      Document kind.
	 * @param int                      $order_id  Order id.
	 * @param int                      $object_id Order, refund or payment id.
	 * @param string                   $reference External reference.
	 * @param array<string,mixed>|null $payload   Request, or null if it could not be built.
	 * @param string|null              $error     Why it could not be built.
	 * @return bool Whether a new document was recorded.
	 */
	public static function enqueue( string $kind, int $order_id, int $object_id, string $reference, ?array $payload, ?string $error = null ): bool {
		global $wpdb;

		$now = self::now();

		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i
					(kind, order_id, object_id, external_reference, payload, state, attempts, next_attempt_at, last_error, created_at, updated_at)
				 VALUES (%s, %d, %d, %s, %s, %s, 0, %s, %s, %s, %s)',
				self::table(),
				$kind,
				$order_id,
				$object_id,
				$reference,
				null !== $payload ? self::encode( $payload ) : '',
				null === $error ? self::STATE_PENDING : self::STATE_ERROR,
				$now,
				(string) $error,
				$now,
				$now
			)
		);

		if ( $inserted && null === $error ) {
			self::schedule_soon();
		}

		return (bool) $inserted;
	}

	/**
	 * One document.
	 *
	 * @param int $id Document id.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The invoice of an order, if recorded.
	 *
	 * @param int $order_id Order id.
	 * @return array<string,mixed>|null
	 */
	public static function invoice_of( int $order_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d AND kind = %s', self::table(), $order_id, self::KIND_INVOICE ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Removes the buyer from the requests kept with an order's issued documents.
	 *
	 * @param int $order_id Order id.
	 */
	public static function forget_buyer( int $order_id ): void {
		foreach ( self::of_order( $order_id ) as $row ) {
			$request = json_decode( (string) $row['payload'], true );

			if ( self::STATE_DONE === $row['state'] && is_array( $request ) && isset( $request['buyer'] ) ) {
				unset( $request['buyer'] );
				self::update( (int) $row['id'], array( 'payload' => self::encode( $request ) ) );
			}
		}
	}

	/**
	 * Whether the documents table exists on the current site.
	 */
	public static function table_exists(): bool {
		global $wpdb;

		return self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
	}

	/**
	 * The store identifier of the latest recorded document, if any.
	 */
	public static function recorded_store_id(): ?string {
		global $wpdb;

		$reference = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT external_reference FROM %i ORDER BY id DESC LIMIT 1', self::table() ) );

		return 1 === preg_match( '/^wc:([A-Za-z0-9._-]{1,40}):/', $reference, $match ) ? $match[1] : null;
	}

	/**
	 * What credit notes may still take back from the order's invoice.
	 *
	 * The invoice total as m'Manager computes it, less the credit notes
	 * already recorded. Null when the invoice request is not known.
	 *
	 * @param int    $order_id  Order id.
	 * @param string $reference Reference of the credit note being built, left out.
	 */
	public static function credit_room( int $order_id, string $reference ): ?float {
		$room = null;

		foreach ( self::of_order( $order_id ) as $row ) {
			$request = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $request ) ) {
				continue;
			}
			if ( self::KIND_INVOICE === $row['kind'] ) {
				$room = ( $room ?? 0.0 ) + Mapper::gross_total( $request );
			} elseif ( self::KIND_CREDIT_NOTE === $row['kind'] && self::STATE_ERROR !== $row['state'] && $reference !== $row['external_reference'] ) {
				$room = ( $room ?? 0.0 ) - Mapper::gross_total( $request );
			}
		}

		return null === $room ? null : round( $room, 2 );
	}

	/**
	 * The documents of an order, in the order they were recorded.
	 *
	 * @param int $order_id Order id.
	 * @return list<array<string,mixed>>
	 */
	public static function of_order( int $order_id ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id', self::table(), $order_id ), ARRAY_A );
	}

	/**
	 * How many documents in each state.
	 *
	 * @return array<string,int>
	 */
	public static function counts(): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT state, COUNT(*) AS n FROM %i GROUP BY state', self::table() ), ARRAY_A );

		return array_map( 'intval', array_column( is_array( $rows ) ? $rows : array(), 'n', 'state' ) );
	}

	/**
	 * Creation date (UTC) of the oldest pending document, or null.
	 */
	public static function oldest_pending(): ?string {
		global $wpdb;

		$date = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i WHERE state = %s', self::table(), self::STATE_PENDING ) );

		return $date ? (string) $date : null;
	}

	/**
	 * The oldest pending document: its creation date (UTC) and last error.
	 *
	 * @return array{created_at:string, last_error:?string}|null
	 */
	public static function oldest_pending_document(): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT d.created_at, d.last_error FROM %i d WHERE d.state = %s AND ( d.kind = %s OR EXISTS ( SELECT 1 FROM %i i WHERE i.order_id = d.order_id AND i.kind = %s AND i.state <> %s ) ) ORDER BY d.created_at, d.id LIMIT 1', self::table(), self::STATE_PENDING, self::KIND_INVOICE, self::table(), self::KIND_INVOICE, self::STATE_ERROR ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Pending documents recorded at or before a time.
	 *
	 * @param int $time Unix time.
	 */
	public static function pending_before( int $time ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i d WHERE d.state = %s AND d.created_at <= %s AND ( d.kind = %s OR EXISTS ( SELECT 1 FROM %i i WHERE i.order_id = d.order_id AND i.kind = %s AND i.state <> %s ) )', self::table(), self::STATE_PENDING, gmdate( 'Y-m-d H:i:s', $time ), self::KIND_INVOICE, self::table(), self::KIND_INVOICE, self::STATE_ERROR )
		);
	}

	/**
	 * Pending documents that wait on m'Manager, not on a person.
	 *
	 * A credit note or a payment held by an invoice that is in error, or was
	 * never recorded, waits for someone to fix that invoice: it says nothing of
	 * an outage. The same condition is used by the two queries below.
	 */
	public static function pending_on_network(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i d WHERE d.state = %s AND ( d.kind = %s OR EXISTS ( SELECT 1 FROM %i i WHERE i.order_id = d.order_id AND i.kind = %s AND i.state <> %s ) )', self::table(), self::STATE_PENDING, self::KIND_INVOICE, self::table(), self::KIND_INVOICE, self::STATE_ERROR )
		);
	}

	/**
	 * The latest documents in error.
	 *
	 * @param int $limit How many.
	 * @return list<array<string,mixed>>
	 */
	public static function errors( int $limit = 20 ): array {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE state = %s ORDER BY updated_at DESC LIMIT %d', self::table(), self::STATE_ERROR, $limit ), ARRAY_A );
	}

	/**
	 * Puts a document in error back in the queue, for an immediate attempt.
	 *
	 * A document whose request could not be built is rebuilt from the order as
	 * it stands now: the shop manager has fixed it, which is why they retry.
	 *
	 * @param int $id Document id.
	 */
	public static function retry( int $id ): bool {
		global $wpdb;

		$row = self::get( $id );
		if ( null === $row || self::STATE_ERROR !== $row['state'] ) {
			return false;
		}

		// A document in error was never issued: it is built again from the
		// order as it stands, which the shop manager has usually just fixed.
		// The attempts are kept, so that the send looks the reference up
		// first: the refused call may have been a lost success.
		try {
			$payload = self::encode( Documents::build( (string) $row['kind'], (int) $row['order_id'], (int) $row['object_id'] ) );
		} catch ( Mapping_Exception $e ) {
			self::fail( $id, 0, $e->getMessage() );

			return false;
		}

		$data = array(
			'state'           => self::STATE_PENDING,
			'attempts'        => max( 1, (int) $row['attempts'] ),
			'payload'         => $payload,
			'next_attempt_at' => self::now(),
			'updated_at'      => self::now(),
		);

		$updated = $wpdb->update( self::table(), $data, array( 'id' => $id ) );
		self::schedule_soon();

		return (bool) $updated;
	}

	/**
	 * Puts every document in error back in the queue.
	 */
	public static function retry_all(): int {
		$count = 0;
		foreach ( self::errors( 500 ) as $row ) {
			$count += self::retry( (int) $row['id'] ) ? 1 : 0;
		}

		return $count;
	}

	/**
	 * Asks Action Scheduler for a run as soon as possible.
	 *
	 * A hook of its own: a unique action under the recurring run's hook would
	 * be refused while that one waits for its next turn, minutes away.
	 */
	public static function schedule_soon(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_NOW, array(), self::GROUP, true );
		}
	}

	/**
	 * Runs the queue.
	 *
	 * One run at a time for the whole site: Action Scheduler and a shop manager
	 * on an order screen must not send the same document at the same time. The
	 * server would return the same invoice to both, but the second response
	 * would overwrite the state of the first one here.
	 *
	 * @param int      $limit      Most documents to send.
	 * @param int|null $only_order Only the documents of this order.
	 * @return array{sent:int, failed:int, skipped:bool}
	 */
	public static function process( int $limit = 25, ?int $only_order = null ): array {
		global $wpdb;

		$client = Client::from_settings();
		// Named after the database too: two sites on one MySQL server may
		// share a table prefix.
		$lock = 'mmanager_wc_' . md5( DB_NAME . '|' . $wpdb->prefix );

		// Nothing can leave: the shop manager hears of it like of an outage,
		// not by finding invoices missing weeks later.
		if ( null === $client && null === $only_order ) {
			Outage::alert( Admin_Page::unusable_reason() );
		}

		if ( null === $client || 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return array(
				'sent'    => 0,
				'failed'  => 0,
				'skipped' => true,
			);
		}

		$sent              = 0;
		$failed            = 0;
		$reached           = false;
		self::$unreachable = false;

		try {
			update_option( Settings::LAST_RUN, time(), false );

			if ( null === $only_order && self::back_online( $client ) ) {
				self::wake();
			}

			// Invoices first: a credit note or a payment waits for its invoice.
			// The rest in the order the documents were recorded, which is the
			// order of events: a customer pays before being refunded, and a
			// credit note sent before the payment would get the full payment
			// rejected as exceeding the amount due.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE state = %s AND next_attempt_at <= %s AND ( %d = 0 OR order_id = %d )
					 ORDER BY (kind = %s) DESC, id LIMIT %d',
					self::table(),
					self::STATE_PENDING,
					self::now(),
					(int) $only_order,
					(int) $only_order,
					self::KIND_INVOICE,
					$limit
				),
				ARRAY_A
			);

			foreach ( $rows as $row ) {
				$result  = self::send( $client, $row );
				$reached = $reached || true === $result;
				self::tally( $result, $sent, $failed );

				// m'Manager cannot be reached: the rest of the run would wait
				// twenty seconds a document for the same answer.
				if ( self::$unreachable ) {
					break;
				}

				if ( self::KIND_INVOICE !== $row['kind'] ) {
					continue;
				}

				// The invoice just went out: its credit notes and payment, held
				// back while waiting for it, follow in the same run.
				$invoice = self::invoice_of( (int) $row['order_id'] );
				if ( null === $invoice || self::STATE_DONE !== $invoice['state'] ) {
					continue;
				}

				$followers = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT * FROM %i WHERE order_id = %d AND state = %s AND kind <> %s ORDER BY id',
						self::table(),
						(int) $row['order_id'],
						self::STATE_PENDING,
						self::KIND_INVOICE
					),
					ARRAY_A
				);

				foreach ( $followers as $follower ) {
					self::tally( self::send( $client, $follower ), $sent, $failed );
					if ( self::$unreachable ) {
						break 2;
					}
				}
			}

			// More are due than one run takes: the next follows right away
			// rather than in five minutes.
			if ( ! self::$unreachable && count( $rows ) >= $limit ) {
				self::schedule_soon();
			}

			// m'Manager answers again: the documents put off by the outage go
			// out on the next run instead of waiting out a delay of up to six
			// hours.
			if ( $reached && self::wake() ) {
				self::schedule_soon();
			}

			Documents::email_pending( $client, $only_order );

			if ( null === $only_order ) {
				Outage::alert();
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return array(
			'sent'    => $sent,
			'failed'  => $failed,
			'skipped' => false,
		);
	}

	/**
	 * Whether m'Manager answers again while documents wait out an outage.
	 *
	 * Only asked when nothing is due: a due document is a probe of its own.
	 * One light read per run, so the documents leave within minutes of the
	 * return of m'Manager rather than at their next attempt, up to six hours
	 * later. Documents held back by a 402 are left out: m'Manager answering
	 * says nothing about the subscription being reopened.
	 *
	 * @param Client $client m'Manager client.
	 */
	private static function back_online( Client $client ): bool {
		global $wpdb;

		$waiting = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT external_reference, next_attempt_at FROM %i
				 WHERE state = %s AND attempts > 0 AND ( last_status IS NULL OR last_status IN (408, 429, 502, 503, 504) )
				 ORDER BY next_attempt_at LIMIT 1',
				self::table(),
				self::STATE_PENDING
			),
			ARRAY_A
		);

		if ( ! $waiting || $waiting[0]['next_attempt_at'] <= self::now() ) {
			return false;
		}

		$status = $client->send( 'GET', '/api/invoices/by-reference?externalReference=' . rawurlencode( (string) $waiting[0]['external_reference'] ) )['status'];

		return 200 === $status || 404 === $status;
	}

	/**
	 * Makes every document put off by an outage due now.
	 *
	 * Only those put off by the network or a gateway: a document the server
	 * itself refused with a 500, or a 402 (subscription), keeps its delay,
	 * or it would go out every five minutes for as long as it fails.
	 *
	 * @return bool Whether there was any.
	 */
	private static function wake(): bool {
		global $wpdb;

		return (bool) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET next_attempt_at = %s
				  WHERE state = %s AND attempts > 0 AND next_attempt_at > %s
				    AND ( last_status IS NULL OR last_status IN (408, 429, 502, 503, 504) )',
				self::table(),
				self::now(),
				self::STATE_PENDING,
				self::now()
			)
		);
	}

	/**
	 * Takes a document out of the queue, in error, with the reason.
	 *
	 * Never one already issued: a run may have sent it between the moment
	 * it was read and now.
	 *
	 * @param int    $id      Document id.
	 * @param string $message Why.
	 * @return bool Whether it was stopped.
	 */
	public static function stop( int $id, string $message ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, last_status = NULL, last_error = %s, updated_at = %s WHERE id = %d AND state <> %s',
				self::table(),
				self::STATE_ERROR,
				mb_substr( $message, 0, 2000 ),
				self::now(),
				$id,
				self::STATE_DONE
			)
		);
	}

	/**
	 * Marks a document as emailed to the customer, or as never to be.
	 *
	 * @param int $id Document id.
	 */
	public static function mark_emailed( int $id ): void {
		global $wpdb;

		$wpdb->update( self::table(), array( 'emailed_at' => self::now() ), array( 'id' => $id ) );
	}

	/**
	 * Sends one document.
	 *
	 * @param Client              $client m'Manager client.
	 * @param array<string,mixed> $row    Document as read before the run.
	 * @return bool|null True if sent, false otherwise, null if it no longer had to be.
	 */
	private static function send( Client $client, array $row ): ?bool {
		$id = (int) $row['id'];

		// Read again: a document already sent with its invoice earlier in this
		// run must not go out a second time on the strength of an older read.
		$row = self::get( $id );
		if ( null === $row || self::STATE_PENDING !== $row['state'] ) {
			return null;
		}

		$payload = json_decode( (string) $row['payload'], true );
		if ( ! is_array( $payload ) ) {
			self::fail( $id, 0, __( 'The stored request is unreadable.', 'mmanager-for-woocommerce' ) );

			return false;
		}

		$invoice = null;
		if ( self::KIND_INVOICE !== $row['kind'] ) {
			$invoice = self::invoice_of( (int) $row['order_id'] );

			if ( null === $invoice || self::STATE_DONE !== $invoice['state'] || ! Client::is_id( (string) $invoice['mm_id'] ) ) {
				// Not a failure: the invoice has not gone out yet. Wait without
				// counting an attempt.
				self::postpone( $id, (int) $row['attempts'], __( 'Waiting for the order\'s invoice.', 'mmanager-for-woocommerce' ), false );

				return false;
			}

			// A credit note issued before a payment still on its way would get
			// that payment refused: m'Manager takes no payment beyond what is
			// left due on an invoice a credit note has reduced.
			if ( self::KIND_CREDIT_NOTE === $row['kind'] && self::payment_waiting( (int) $row['order_id'], $id ) ) {
				self::postpone( $id, (int) $row['attempts'], __( 'Waiting for the order\'s payment.', 'mmanager-for-woocommerce' ), false );

				return false;
			}
		}

		if ( self::KIND_PAYMENT === $row['kind'] ) {
			return self::handle( $id, (int) $row['attempts'], $client->send( 'POST', '/api/invoices/' . $invoice['mm_id'] . '/payment', self::encode( $payload ) ), false );
		}

		// Never tried yet: the order may have been cancelled or deleted while
		// its invoice waited (an outage, a key not entered yet). A refunded
		// order was a sale, and keeps its invoice.
		if ( self::KIND_INVOICE === $row['kind'] && 0 === (int) $row['attempts'] ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( ! $order instanceof \WC_Order || ( ! $order->is_paid() && ! $order->has_status( 'refunded' ) ) ) {
				self::fail( $id, 0, __( 'The order is no longer paid, or no longer exists: nothing was issued.', 'mmanager-for-woocommerce' ) );

				return null;
			}
		}

		if ( (int) $row['attempts'] > 0 ) {
			$existing = $client->find( (string) $row['external_reference'] );
			if ( null !== $existing ) {
				// The previous attempt went through but its response was lost.
				return self::adopt( $id, $existing, $payload );
			}
		}

		// The invoice carries the day it is issued, not the day of the order:
		// sent again three days later, it takes today's date, or the
		// chronology of the numbering series would reject it.
		$today                = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Paris' ) ) )->format( 'Y-m-d' );
		$payload['issueDate'] = $today;
		$payload['dueDate']   = $today;

		// The establishment follows the current setting, not the one in force
		// when the order entered the queue.
		if ( '' !== Settings::establishment() ) {
			$payload['establishment'] = Settings::establishment();
		} else {
			unset( $payload['establishment'] );
		}

		if ( self::KIND_CREDIT_NOTE === $row['kind'] ) {
			$payload['correctedInvoices'] = array( (string) $invoice['mm_number'] );
		}

		// The request is stored as sent: a replay must be byte for byte the same.
		$body = self::encode( $payload );
		self::update( $id, array( 'payload' => $body ) );

		$response = $client->send( 'POST', '/api/invoices', $body );

		// The reference was already issued with another request (the order
		// changed in between): the document exists, it is the one m'Manager
		// holds. The difference is shown on the order screen.
		if ( 409 === (int) $response['status'] ) {
			$existing = $client->find( (string) $row['external_reference'] );
			if ( null !== $existing ) {
				return self::adopt( $id, $existing, $payload );
			}

			// The document exists but could not be read just now: looked up
			// again on the next attempt, never left in error as unsent.
			self::postpone( $id, (int) $row['attempts'], __( 'm\'Manager already holds a document under this reference. It will be looked up on the next attempt.', 'mmanager-for-woocommerce' ), true, 409 );

			return false;
		}

		return self::handle( $id, (int) $row['attempts'], $response );
	}

	/**
	 * Takes the document m'Manager holds under the reference as this one.
	 *
	 * Only when it says the same amount: a reference comes back after a
	 * database restore or on a copy of the site, given to another order, and
	 * that order must not take a document issued to another customer.
	 *
	 * @param int                 $id       Document id.
	 * @param array<string,mixed> $existing What m'Manager holds (Client::find()).
	 * @param array<string,mixed> $payload  The request of this document.
	 */
	private static function adopt( int $id, array $existing, array $payload ): bool {
		$held = $existing['grandTotal'];

		if ( null !== $held && abs( abs( $held ) - Mapper::gross_total( $payload ) ) > 0.02 ) {
			self::fail(
				$id,
				409,
				sprintf(
					/* translators: 1: document number in m'Manager, 2: its amount, 3: amount of this document. */
					__( 'The reference of this document already belongs to %1$s in m\'Manager, for %2$s instead of %3$s: probably another order, after a database restore or on a copy of the site. Nothing was issued. Check the store identifier.', 'mmanager-for-woocommerce' ),
					$existing['number'],
					wc_format_decimal( abs( $held ), 2 ),
					wc_format_decimal( Mapper::gross_total( $payload ), 2 )
				)
			);

			return false;
		}

		self::done( $id, $existing['id'], $existing['number'], 200 );

		return true;
	}

	/**
	 * Whether a payment of the order, recorded before this document, waits.
	 *
	 * @param int $order_id Order id.
	 * @param int $id       Document id.
	 */
	private static function payment_waiting( int $order_id, int $id ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE order_id = %d AND kind = %s AND state = %s AND id < %d LIMIT 1',
				self::table(),
				$order_id,
				self::KIND_PAYMENT,
				self::STATE_PENDING,
				$id
			)
		);
	}

	/**
	 * Records the outcome of a call.
	 *
	 * @param int                 $id       Document id.
	 * @param int                 $attempts Attempts so far.
	 * @param array<string,mixed> $response Client response.
	 * @param bool                $document Whether the call issues a document, which must come back with its id and number.
	 */
	private static function handle( int $id, int $attempts, array $response, bool $document = true ): bool {
		$status = (int) $response['status'];
		$body   = is_array( $response['body'] ) ? $response['body'] : array();

		if ( 200 === $status && ! $document ) {
			// Recorded, or recorded before: m'Manager says which. Any other
			// 200 (a proxy, a maintenance page) proves nothing.
			if ( true === ( $body['replayed'] ?? null ) || isset( $body['outstanding'] ) ) {
				self::done( $id, null, null, $status );

				return true;
			}

			self::postpone( $id, $attempts, __( 'm\'Manager answered without recording the payment. It will be sent again.', 'mmanager-for-woocommerce' ), true, $status );

			return false;
		}

		if ( 200 === $status ) {
			$mm_id  = $body['id'] ?? null;
			$number = $body['number'] ?? null;

			// A 200 without the document (a proxy or maintenance page answering
			// for m'Manager) proves nothing was issued: try again later, when
			// the reference will tell whether it was.
			if ( ! is_string( $mm_id ) || ! Client::is_id( $mm_id ) || ! is_string( $number ) || '' === $number ) {
				self::postpone( $id, $attempts, __( 'm\'Manager answered without the document. It will be looked up on the next attempt.', 'mmanager-for-woocommerce' ), true, $status );

				return false;
			}

			self::done( $id, $mm_id, $number, $status );

			return true;
		}

		$message = self::message( $response );

		// Transient: network, timeout, rate limit, server. Retry with a growing delay.
		if ( 0 === $status || 408 === $status || 429 === $status || $status >= 500 ) {
			self::$unreachable = self::$unreachable || 0 === $status;

			$after = (int) ( $response['headers']['retry-after'] ?? 0 );
			self::postpone( $id, $attempts, $message, true, $status, $after > 0 ? min( $after, self::MAX_DELAY ) : null );

			return false;
		}

		// Issuing is closed on the m'Manager side (subscription, identity): it
		// reopens without the store changing anything.
		if ( 402 === $status ) {
			self::postpone( $id, $attempts, $message, true, $status, self::MAX_DELAY );

			return false;
		}

		// 400, 401, 403, 404, 409, 422: nothing changes without a person.
		self::fail( $id, $status, $message );

		return false;
	}

	/**
	 * Counts a result.
	 *
	 * @param bool|null $result Send result.
	 * @param int       $sent   Sent so far.
	 * @param int       $failed Failed so far.
	 */
	private static function tally( ?bool $result, int &$sent, int &$failed ): void {
		if ( true === $result ) {
			++$sent;
		} elseif ( false === $result ) {
			++$failed;
		}
	}

	/**
	 * Marks a document as issued.
	 *
	 * @param int         $id     Document id.
	 * @param string|null $mm_id  m'Manager id.
	 * @param string|null $number Document number.
	 * @param int         $status HTTP status.
	 */
	private static function done( int $id, ?string $mm_id, ?string $number, int $status ): void {
		$data = array(
			'state'       => self::STATE_DONE,
			'last_status' => $status,
			'last_error'  => null,
		);

		if ( null !== $mm_id && Client::is_id( $mm_id ) ) {
			$data['mm_id'] = $mm_id;
		}
		if ( null !== $number ) {
			$data['mm_number'] = mb_substr( $number, 0, 40 );
		}

		self::update( $id, $data );
	}

	/**
	 * Delays the next attempt.
	 *
	 * @param int      $id       Document id.
	 * @param int      $attempts Attempts so far.
	 * @param string   $message  Why.
	 * @param bool     $counts   Whether this was an attempt.
	 * @param int      $status   HTTP status, 0 without response.
	 * @param int|null $delay    Seconds, or the default backoff.
	 */
	private static function postpone( int $id, int $attempts, string $message, bool $counts, int $status = 0, ?int $delay = null ): void {
		$attempts += $counts ? 1 : 0;

		// 1, 2, 4… minutes, then every six hours for as long as it takes. No
		// ceiling: an outage, however long, must not leave a sale whose invoice
		// someone has to remember to send again.
		$delay ??= $counts ? min( self::MAX_DELAY, MINUTE_IN_SECONDS * ( 2 ** max( 0, $attempts - 1 ) ) ) : 5 * MINUTE_IN_SECONDS;

		self::update(
			$id,
			array(
				'attempts'        => $attempts,
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
				'last_status'     => $status ? $status : null,
				'last_error'      => mb_substr( $message, 0, 2000 ),
			)
		);
	}

	/**
	 * Marks a document as rejected.
	 *
	 * @param int    $id      Document id.
	 * @param int    $status  HTTP status, 0 without response.
	 * @param string $message Why.
	 */
	private static function fail( int $id, int $status, string $message ): void {
		self::update(
			$id,
			array(
				'state'       => self::STATE_ERROR,
				'last_status' => $status ? $status : null,
				'last_error'  => mb_substr( $message, 0, 2000 ),
			)
		);
	}

	/**
	 * Updates a document and its modification date.
	 *
	 * @param int                 $id   Document id.
	 * @param array<string,mixed> $data Columns.
	 */
	private static function update( int $id, array $data ): void {
		global $wpdb;

		$wpdb->update( self::table(), $data + array( 'updated_at' => self::now() ), array( 'id' => $id ) );
	}

	/**
	 * What the API said, in plain words: its message, the compliance
	 * violations one by one, or else the status.
	 *
	 * @param array<string,mixed> $response Client response.
	 */
	private static function message( array $response ): string {
		if ( 0 === (int) $response['status'] ) {
			/* translators: %s: network error. */
			return sprintf( __( 'm\'Manager is unreachable: %s', 'mmanager-for-woocommerce' ), $response['error'] ? $response['error'] : __( 'no response', 'mmanager-for-woocommerce' ) );
		}

		$body  = is_array( $response['body'] ) ? $response['body'] : array();
		$parts = array();

		if ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
			$parts[] = $body['error'];
		}

		$violations = $body['compliance']['violations'] ?? null;
		foreach ( is_array( $violations ) ? $violations : array() as $violation ) {
			if ( is_array( $violation ) ) {
				$rule    = is_string( $violation['rule'] ?? null ) ? $violation['rule'] : '';
				$text    = is_string( $violation['message'] ?? null ) ? $violation['message'] : '';
				$parts[] = trim( $rule . ' ' . $text );
			}
		}

		if ( isset( $body['number'] ) && is_string( $body['number'] ) && 409 === (int) $response['status'] ) {
			/* translators: %s: number of the document already issued. */
			$parts[] = sprintf( __( 'Document already issued under this reference: %s.', 'mmanager-for-woocommerce' ), $body['number'] );
		}

		// Shown in the admin: an answer of any size must not fill the screen.
		$parts = array_map( static fn ( string $part ): string => mb_substr( $part, 0, 300 ), array_filter( $parts ) );

		/* translators: %d: HTTP status. */
		return $parts ? implode( ' — ', $parts ) : sprintf( __( 'HTTP %d response from m\'Manager.', 'mmanager-for-woocommerce' ), (int) $response['status'] );
	}

	/**
	 * The JSON of a request, with its amounts as short as possible.
	 *
	 * json_encode writes floats according to serialize_precision, which many
	 * hosts leave at 17: 19.12 then goes out as 19.120000000000001, and
	 * m'Manager rejects a price with more than six decimals. The host's PHP
	 * setting must not decide what goes on an invoice, so each float is
	 * written here as its shortest exact form, whatever that setting says.
	 *
	 * @param array<string,mixed> $payload Request.
	 */
	public static function encode( array $payload ): string {
		$mark    = 'mmanager-wc-float-' . bin2hex( random_bytes( 8 ) ) . '-';
		$numbers = array();

		array_walk_recursive(
			$payload,
			static function ( &$value ) use ( $mark, &$numbers ): void {
				if ( is_float( $value ) && is_finite( $value ) ) {
					$token             = '"' . $mark . count( $numbers ) . '"';
					$numbers[ $token ] = self::shortest_float( $value );
					$value             = substr( $token, 1, -1 );
				}
			}
		);

		$json = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );

		return strtr( $json, $numbers );
	}

	/**
	 * The shortest decimal form that reads back as the same float, written as
	 * PHP does with serialize_precision -1: plain decimals from 1e-4 up to
	 * 1e17, exponent outside, and always a fraction (20.0, not 20). %F and %H
	 * ignore the locale.
	 *
	 * @param float $value Finite float.
	 */
	private static function shortest_float( float $value ): string {
		if ( 0.0 === $value ) {
			return fdiv( 1, $value ) < 0 ? '-0.0' : '0.0';
		}

		$magnitude = abs( $value );
		if ( $magnitude < 1e-4 || $magnitude >= 1e17 ) {
			for ( $digits = 1; $digits <= 17; $digits++ ) {
				$text = sprintf( '%.' . $digits . 'H', $value );
				if ( (float) $text === $value ) {
					break;
				}
			}
			$text = strtolower( $text );

			return str_contains( $text, '.' ) ? $text : preg_replace( '/e/', '.0e', $text, 1 );
		}

		for ( $decimals = 0; $decimals <= 24; $decimals++ ) {
			$text = sprintf( '%.' . $decimals . 'F', $value );
			if ( (float) $text === $value ) {
				break;
			}
		}

		return str_contains( $text, '.' ) ? $text : $text . '.0';
	}

	/**
	 * Current UTC time, as stored.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
