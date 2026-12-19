<?php
/**
 * Telling the shop manager about an m'Manager outage.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Two emails per outage, never one per document: the first once documents
 * have been waiting for an hour, the second once they are all gone.
 *
 * The episode starts with the first email, and ends when every document
 * pending at that moment has left the queue, sent or rejected. Orders placed
 * in between do not hold back the second email.
 */
final class Outage {

	/** Start of the current episode (Unix time), 0 when there is none. */
	public const OPTION = 'mmanager_wc_outage_since';

	/**
	 * Sends whichever email is due, at the end of a queue run.
	 *
	 * @param string|null $cause Why nothing can be sent, when the queue could
	 *                           not even try; the last answer otherwise.
	 */
	public static function alert( ?string $cause = null ): void {
		$since = (int) get_option( self::OPTION, 0 );

		if ( 0 === $since ) {
			$oldest = Queue::oldest_pending_document();
			if ( null === $oldest || strtotime( $oldest['created_at'] . ' UTC' ) > time() - Queue::ALERT_AFTER ) {
				return;
			}

			$email = self::email( Outage_Email::BACKLOG );
			if ( null !== $email && $email->send_backlog( Queue::pending_on_network(), (int) strtotime( $oldest['created_at'] . ' UTC' ), $cause ?? (string) $oldest['last_error'] ) ) {
				update_option( self::OPTION, time(), false );
			}

			return;
		}

		if ( Queue::pending_before( $since ) > 0 ) {
			return;
		}

		$email = self::email( Outage_Email::RECOVERED );
		if ( null === $email || $email->send_recovered( Queue::counts()[ Queue::STATE_ERROR ] ?? 0 ) ) {
			// A shop manager who turned the second email off still gets the
			// next outage reported.
			delete_option( self::OPTION );
		}
	}

	/**
	 * One of the two emails, if WooCommerce has it turned on.
	 *
	 * @param string $kind Outage_Email::BACKLOG or Outage_Email::RECOVERED.
	 */
	private static function email( string $kind ): ?Outage_Email {
		$class = Outage_Email::BACKLOG === $kind ? Outage_Backlog_Email::class : Outage_Recovered_Email::class;

		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( $email instanceof $class ) {
				return $email->is_enabled() ? $email : null;
			}
		}

		return null;
	}
}
