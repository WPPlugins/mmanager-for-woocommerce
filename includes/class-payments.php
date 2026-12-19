<?php
/**
 * Which payments are real.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether an order's payment was actually received.
 *
 * WooCommerce sets the paid date from the status, not from the money: an
 * order moved to "Completed" gets one even if its bank transfer never came
 * (WC_Order::maybe_set_date_paid). In m'Manager a payment enters a chained
 * register and is declared to the tax authority; it is only undone by a
 * reasoned reversal. So a payment only goes out when it is vouched for:
 *
 * - by the payment gateway, which called payment_complete();
 * - by the shop manager, who moved the order to "Processing" (the money of a
 *   transfer or a cheque has arrived) or ticked "Payment received";
 * - for cash on delivery, by the order reaching "Completed": WooCommerce
 *   itself makes that the paid status of this gateway.
 *
 * The decision is taken when the status changes, the only moment it can be
 * told, and kept on the order.
 */
final class Payments {

	/** Order meta: how the payment was vouched for, or why it is held. */
	public const META = '_mmanager_wc_payment';

	/** Order meta: the payment means the shop manager gave, if any. */
	public const METHOD_META = '_mmanager_wc_payment_method';

	/** Order meta: when the shop manager stated the payment (Unix time). */
	public const DATE_META = '_mmanager_wc_payment_date';

	public const BY_GATEWAY  = 'gateway';
	public const BY_MANAGER  = 'manager';
	public const BY_DELIVERY = 'delivery';
	public const HELD        = 'held';

	/**
	 * Payment means of the gateways whose means is certain, in m'Manager's
	 * words. Any other gateway sends no means rather than a guess.
	 */
	private const GATEWAY_METHODS = array(
		'bacs'                         => 'virement',
		'cheque'                       => 'cheque',
		'stripe'                       => 'carte',
		'stripe_cc'                    => 'carte',
		'woocommerce_payments'         => 'carte',
		'ppcp-credit-card-gateway'     => 'carte',
		'ppcp-card-button-gateway'     => 'carte',
		'square_credit_card'           => 'carte',
		'braintree_credit_card'        => 'carte',
		'mollie_wc_gateway_creditcard' => 'carte',
		'payplug'                      => 'carte',
	);

	/** The means a shop manager may state, in m'Manager's words. */
	public const METHODS = array( 'virement', 'cheque', 'especes', 'carte', 'prelevement' );

	/**
	 * Orders inside payment_complete() in this request.
	 *
	 * @var array<int,true>
	 */
	private static array $completing = array();

	/**
	 * Orders whose status a person changed in this request.
	 *
	 * @var array<int,true>
	 */
	private static array $by_hand = array();

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_pre_payment_complete', array( self::class, 'completing' ) );
		add_action( 'woocommerce_order_edit_status', array( self::class, 'by_hand' ) );
		// Before Documents, which reads the decision at priority 20.
		add_action( 'woocommerce_order_status_changed', array( self::class, 'decide' ), 10, 4 );
	}

	/**
	 * A gateway confirms the payment.
	 *
	 * @param int $order_id Order id.
	 */
	public static function completing( $order_id ): void {
		self::$completing[ (int) $order_id ] = true;
	}

	/**
	 * A person changes the status (order screen, bulk action, REST API).
	 *
	 * @param int $order_id Order id.
	 */
	public static function by_hand( $order_id ): void {
		self::$by_hand[ (int) $order_id ] = true;
	}

	/**
	 * Takes the decision when the order enters a paid status.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Previous status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public static function decide( $order_id, $from, $to, $order ): void {
		if ( ! $order instanceof WC_Order || ! in_array( $to, wc_get_is_paid_statuses(), true ) || self::vouched( $order ) ) {
			return;
		}

		$id  = $order->get_id();
		$how = self::HELD;

		if ( isset( self::$completing[ $id ] ) ) {
			$how = self::BY_GATEWAY;
		} elseif ( 'processing' === $to && isset( self::$by_hand[ $id ] ) ) {
			$how = self::BY_MANAGER;
		} elseif ( 'completed' === $to && 'cod' === $order->get_payment_method() ) {
			$how = self::BY_DELIVERY;
		}

		self::record( $order, $how );
	}

	/**
	 * The shop manager states that the money arrived.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $method One of self::METHODS, or empty.
	 */
	public static function received( WC_Order $order, string $method ): void {
		if ( in_array( $method, self::METHODS, true ) ) {
			$order->update_meta_data( self::METHOD_META, $method );
		}
		$order->update_meta_data( self::DATE_META, time() );
		self::record( $order, self::BY_MANAGER );
	}

	/**
	 * When the money arrived, as far as the store knows (Unix time), or null.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function date( WC_Order $order ): ?int {
		$stated = (int) $order->get_meta( self::DATE_META );
		if ( $stated > 0 ) {
			return $stated;
		}

		$paid = $order->get_date_paid();

		return null !== $paid ? $paid->getTimestamp() : null;
	}

	/**
	 * Whether the payment of the order was vouched for.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function vouched( WC_Order $order ): bool {
		return in_array( $order->get_meta( self::META ), array( self::BY_GATEWAY, self::BY_MANAGER, self::BY_DELIVERY ), true );
	}

	/**
	 * Whether the payment is held back: the order is paid for WooCommerce, but
	 * nobody vouched for the money.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function held( WC_Order $order ): bool {
		return self::HELD === $order->get_meta( self::META ) && $order->is_paid();
	}

	/**
	 * The payment means, in m'Manager's words, or null when it is not known.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function method( WC_Order $order ): ?string {
		$stated = (string) $order->get_meta( self::METHOD_META );
		if ( in_array( $stated, self::METHODS, true ) ) {
			return $stated;
		}

		/**
		 * Filters the payment means of known gateways, by gateway id.
		 *
		 * @param array<string,string> $methods m'Manager means by gateway id:
		 *                                      virement, cheque, especes, carte, prelevement.
		 */
		$methods = (array) apply_filters( 'mmanager_wc_gateway_methods', self::GATEWAY_METHODS );
		$method  = (string) ( $methods[ $order->get_payment_method() ] ?? '' );

		return in_array( $method, self::METHODS, true ) ? $method : null;
	}

	/**
	 * Stores the decision on the order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $how   Decision.
	 */
	private static function record( WC_Order $order, string $how ): void {
		$order->update_meta_data( self::META, $how );
		$order->save_meta_data();
	}
}
