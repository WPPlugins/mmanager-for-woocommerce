<?php
/**
 * Orders, refunds and payments as m'Manager requests.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

use WC_Abstract_Order;
use WC_Order;
use WC_Order_Item;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Turns what WooCommerce knows about an order into an issuing request.
 *
 * Nothing tax-related is computed here: each line carries the tax-excluded
 * amount and the rate WooCommerce applied, and m'Manager recomputes the totals
 * according to the standard. Coupons are already spread over the lines by
 * WooCommerce, so each line goes out at its discounted net price.
 *
 * What cannot be translated safely is not guessed: a line without a VAT rate,
 * an order in another currency. The mapper throws a Mapping_Exception and the
 * document waits, with the reason, for someone to decide.
 */
final class Mapper {

	/** Unit for an item: UN/ECE code C62. */
	private const UNIT = 'C62';

	/** The member states of the EU other than France. */
	private const EU_OUTSIDE_FRANCE = array(
		'AT',
		'BE',
		'BG',
		'CY',
		'CZ',
		'DE',
		'DK',
		'EE',
		'ES',
		'FI',
		'GR',
		'HR',
		'HU',
		'IE',
		'IT',
		'LT',
		'LU',
		'LV',
		'MT',
		'NL',
		'PL',
		'PT',
		'RO',
		'SE',
		'SI',
		'SK',
	);

	/** Order meta holding the buyer's SIREN or SIRET. */
	public const SIREN_META = '_mmanager_wc_siren';

	/**
	 * Meta keys where EU VAT plugins keep the buyer's VAT number.
	 *
	 * @var list<string>
	 */
	private const VAT_META = array( '_billing_vat_number', '_vat_number', 'vat_number', '_billing_eu_vat_number' );

	/**
	 * External reference of an order's invoice.
	 *
	 * @param int $order_id Order id.
	 */
	public static function order_reference( int $order_id ): string {
		return sprintf( 'wc:%s:order:%d', Settings::store_id(), $order_id );
	}

	/**
	 * External reference of a refund's credit note.
	 *
	 * @param int $refund_id Refund id.
	 */
	public static function refund_reference( int $refund_id ): string {
		return sprintf( 'wc:%s:refund:%d', Settings::store_id(), $refund_id );
	}

	/**
	 * External reference of an order's payment. WooCommerce records one payment
	 * per order, hence the order id.
	 *
	 * @param int $order_id Order id.
	 */
	public static function payment_reference( int $order_id ): string {
		return sprintf( 'wc:%s:payment:%d', Settings::store_id(), $order_id );
	}

	/**
	 * The invoice of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>
	 * @throws Mapping_Exception When the order cannot be invoiced as is.
	 */
	public static function invoice( WC_Order $order ): array {
		return self::in_site_locale(
			static function () use ( $order ): array {
				$rates       = self::rates( $order );
				$lines       = array();
				$adjustments = array();
				$items       = $order->get_items( array( 'line_item', 'fee', 'shipping' ) );

				foreach ( $items as $item ) {
					$total = round( (float) $item->get_total(), 2 );

					foreach ( self::split( $item, $rates, $total ) as $key => $net ) {
						// A negative fee is a discount granted on the whole order,
						// one allowance per rate it was taxed at.
						if ( 'fee' === $item->get_type() && $net < 0 ) {
							$adjustments[] = self::allowance( -$net, (float) $key, $item->get_name() );
							continue;
						}

						$lines[] = self::line( $item, (float) $key, max( 1, (int) $item->get_quantity() ), $net );
					}
				}

				// A free order (a 100 % coupon) is still a sale: it is invoiced at
				// zero, only an order without any line is not.
				if ( ! $lines ) {
					throw new Mapping_Exception( __( 'The order has no line to invoice.', 'mmanager-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
				}

				$request = self::common( $order, '380', self::order_reference( $order->get_id() ), $lines );
				if ( $adjustments ) {
					$request['adjustments'] = $adjustments;
				}

				return $request;
			}
		);
	}

	/**
	 * The credit note of a refund, partial or full, at the refunded amount.
	 *
	 * The refund's amount is what went back to the customer, and the credit
	 * note says exactly that, rate by rate:
	 *
	 * - refunded items keep their quantity and their refunded net and VAT;
	 * - an amount refunded beyond the items (a goodwill gesture, a refund typed
	 *   as a bare amount, "Refunded" set as the status) is spread over the
	 *   order's rates in proportion to what the customer paid at each;
	 * - an amount below the items (the shop manager lowered it) becomes a
	 *   document allowance, spread over the refunded items' rates.
	 *
	 * m'Manager computes one VAT per rate on the sum of the nets. When the
	 * store's own rounding gives another total for a rate, the net of that rate
	 * moves by the cent or two that makes both agree, if such a net exists.
	 *
	 * The corrected invoice is not set here: its number is only known once the
	 * invoice is issued, and the queue adds it when sending.
	 *
	 * @param WC_Order        $order  Refunded order.
	 * @param WC_Order_Refund $refund Refund.
	 * @return array<string,mixed>
	 * @throws Mapping_Exception When the refund cannot be credited as is.
	 */
	public static function credit_note( WC_Order $order, WC_Order_Refund $refund ): array {
		return self::in_site_locale(
			static function () use ( $order, $refund ): array {
				$rates       = self::rates( $order );
				$lines       = array();
				$adjustments = array();
				$target      = array();
				$originals   = array();
				$reason      = trim( wp_strip_all_tags( $refund->get_reason() ) );

				foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $original ) {
					$originals[ $original->get_id() ] = $original;
				}

				foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
					$total = round( abs( (float) $item->get_total() ), 2 );
					if ( $total <= 0 ) {
						continue;
					}

					$original = $originals[ (int) $item->get_meta( '_refunded_item_id' ) ] ?? null;
					$tax      = round( abs( (float) $item->get_total_tax() ), 2 );

					// A refund typed without its VAT (through the REST API, by
					// another plugin, or 0 in the tax field) carries no rate:
					// the refunded line's rate applies, and the amount typed is
					// what went back to the customer, VAT included.
					if ( $tax < 0.005 && null !== $original ) {
						$rate = self::rate_of( $original, $rates, $total );
						$net  = null === $rate ? $total : self::net_of( $total, $rate );
					} else {
						$rate = self::rate_of( $item, $rates, $total );
						$net  = $total;
					}

					if ( null === $rate ) {
						throw new Mapping_Exception( self::no_rate( $item->get_name() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
					}

					$key            = self::key( $rate );
					$lines[]        = self::line( $item, $rate, max( 1, abs( (int) $item->get_quantity() ) ), $net );
					$target[ $key ] = ( $target[ $key ] ?? 0.0 ) + ( $tax < 0.005 && null !== $original ? $total : $total + $tax );
				}

				// m'Manager computes the invoice VAT once per rate, and may
				// end a few cents below the order total; credit notes may not
				// exceed the invoice. A full refund then credits what the
				// invoice says, not what the store's rounding said.
				$amount = round( (float) $refund->get_amount(), 2 );
				$room   = Queue::credit_room( $order->get_id(), self::refund_reference( $refund->get_id() ) );
				if ( null !== $room && $amount > $room && $amount - $room <= 0.05 ) {
					$amount = $room;
				}

				$rest = round( $amount - array_sum( $target ), 2 );

				if ( $rest >= 0.01 ) {
					$label = '' !== $reason ? mb_substr( $reason, 0, 200 ) : __( 'Refund', 'mmanager-for-woocommerce' );
					foreach ( self::shares( $rest, self::paid_by_rate( $order, $rates ) ) as $key => $share ) {
						$lines[]        = self::bare_line( $label, (float) $key, self::net_of( $share, (float) $key ) );
						$target[ $key ] = ( $target[ $key ] ?? 0.0 ) + $share;
					}
				} elseif ( $rest <= -0.01 ) {
					$label = '' !== $reason ? $reason : __( 'Partial refund', 'mmanager-for-woocommerce' );
					foreach ( self::shares( -$rest, $target ) as $key => $share ) {
						$adjustments[]  = self::allowance( self::net_of( $share, (float) $key ), (float) $key, $label );
						$target[ $key ] = $target[ $key ] - $share;
					}
				}

				if ( ! $lines ) {
					throw new Mapping_Exception( __( 'The refund has no amount to credit.', 'mmanager-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
				}

				self::balance( $lines, $adjustments, $target );

				$request = self::common( $order, '381', self::refund_reference( $refund->get_id() ), $lines );
				if ( $adjustments ) {
					$request['adjustments'] = $adjustments;
				}

				return $request;
			}
		);
	}

	/**
	 * The payment of an order, once the money was vouched for (see Payments).
	 *
	 * Never a zero amount, never another currency than the euro.
	 *
	 * @param WC_Order $order Paid order.
	 * @return array<string,mixed>|null Null when there is no payment to send.
	 */
	public static function payment( WC_Order $order ): ?array {
		// What the customer owes once refunds are deducted: a payment vouched
		// for after a credit note (cash on delivery, a transfer received late)
		// is the amount left due, and m'Manager refuses more on an invoice a
		// credit note has reduced.
		$amount = round( (float) $order->get_total() - (float) $order->get_total_refunded(), 2 );
		$date   = Payments::date( $order );

		if ( $amount <= 0 || null === $date || 'EUR' !== strtoupper( $order->get_currency() ) || ! Payments::vouched( $order ) ) {
			return null;
		}

		$reference = trim( (string) $order->get_transaction_id() );
		$request   = array(
			'amount'            => $amount,
			'date'              => self::paris_date( $date ),
			'reference'         => mb_substr( '' !== $reference ? $reference : $order->get_order_number(), 0, 80 ),
			'externalReference' => self::payment_reference( $order->get_id() ),
		);

		// An unknown means is left out rather than guessed: m'Manager then
		// reports "not stated", which is true.
		$method = Payments::method( $order );
		if ( null !== $method ) {
			$request['method'] = $method;
		}

		return $request;
	}

	/**
	 * The tax-included total of a request, computed the way m'Manager does:
	 * the nets summed by rate, then one VAT per rate rounded to the cent.
	 *
	 * @param array<string,mixed> $request Issuing request.
	 */
	public static function gross_total( array $request ): float {
		$nets = array();

		foreach ( $request['lines'] ?? array() as $line ) {
			$key          = self::key( (float) ( $line['vatRate'] ?? 0 ) );
			$nets[ $key ] = ( $nets[ $key ] ?? 0.0 ) + round( (float) ( $line['quantity'] ?? 0 ) * (float) ( $line['netUnitPrice'] ?? 0 ), 2 );
		}

		foreach ( $request['adjustments'] ?? array() as $adjustment ) {
			$key          = self::key( (float) ( $adjustment['vatRate'] ?? 0 ) );
			$amount       = round( (float) ( $adjustment['amount'] ?? 0 ), 2 );
			$nets[ $key ] = ( $nets[ $key ] ?? 0.0 ) + ( empty( $adjustment['isCharge'] ) ? -$amount : $amount );
		}

		$total = 0.0;
		foreach ( $nets as $key => $net ) {
			$net    = round( $net, 2 );
			$total += $net + round( $net * (float) $key / 100, 2 );
		}

		return round( $total, 2 );
	}

	/**
	 * The tax-excluded total of a request, computed the way m'Manager does:
	 * each line rounded to the cent, then document-level allowances and charges.
	 *
	 * @param array<string,mixed> $request Issuing request.
	 */
	public static function net_total( array $request ): float {
		$total = 0.0;

		foreach ( $request['lines'] ?? array() as $line ) {
			$total += round( (float) ( $line['quantity'] ?? 0 ) * (float) ( $line['netUnitPrice'] ?? 0 ), 2 );
		}

		foreach ( $request['adjustments'] ?? array() as $adjustment ) {
			$amount = round( (float) ( $adjustment['amount'] ?? 0 ), 2 );
			$total += empty( $adjustment['isCharge'] ) ? -$amount : $amount;
		}

		return round( $total, 2 );
	}

	/**
	 * What an invoice and a credit note share: the buyer, the terms, the order
	 * reference.
	 *
	 * @param WC_Order                  $order              Order.
	 * @param string                    $type_code          380 invoice, 381 credit note.
	 * @param string                    $external_reference Idempotency key.
	 * @param list<array<string,mixed>> $lines              Lines.
	 * @return array<string,mixed>
	 * @throws Mapping_Exception When the order is not in euros.
	 */
	private static function common( WC_Order $order, string $type_code, string $external_reference, array $lines ): array {
		$currency = strtoupper( $order->get_currency() );

		// m'Manager only invoices in euros: another currency requires the VAT in
		// euros and an exchange rate it does not hold.
		if ( 'EUR' !== $currency ) {
			$message = sprintf(
				/* translators: %s: ISO currency code of the order. */
				__( 'The order is in %s. m\'Manager only invoices in euros: invoice it in m\'Manager, in euros.', 'mmanager-for-woocommerce' ),
				$currency
			);
			throw new Mapping_Exception( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
		}

		$today = self::paris_date( time() );
		$buyer = self::buyer( $order );

		$request = array(
			'issueDate'         => $today,
			'dueDate'           => $today,
			'typeCode'          => $type_code,
			// B1/S1 rather than B2/S2 ("already paid"): that framework requires
			// BT-113 equal to the total, which m'Manager never reads from the
			// request. The payment follows right after the invoice.
			'billingFramework'  => 'services' === Settings::nature() ? 'S1' : 'B1',
			'currency'          => 'EUR',
			'profile'           => 'en16931',
			'orderReference'    => mb_substr( (string) $order->get_order_number(), 0, 60 ),
			'buyer'             => $buyer,
			'lines'             => $lines,
			'externalReference' => $external_reference,
		);

		// Only an invoice whose payment is vouched for says it was paid; a
		// credit note carries no payment terms.
		if ( '380' === $type_code ) {
			$request['paymentTerms'] = Payments::vouched( $order )
				? __( 'Paid on order', 'mmanager-for-woocommerce' )
				: __( 'Payable on receipt', 'mmanager-for-woocommerce' );
		}

		$foreign = self::foreign_vat_country( $order, $buyer );
		if ( null !== $foreign ) {
			$request['foreignVatCountry'] = $foreign;
		}

		return $request;
	}

	/**
	 * The EU country whose VAT the store charged a consumer, or null.
	 *
	 * Under the OSS scheme a store charges a consumer elsewhere in the EU the
	 * VAT of that country (21 % in Belgium). m'Manager then accepts that
	 * country's rates, prints the foreign VAT statement and reports only the
	 * net amount. WooCommerce keeps, on each tax line of the order, the rate it
	 * applied, and the rate row says its country. A store below the OSS
	 * threshold charges the French rate (a row for France or for every
	 * country): nothing is sent and the sale goes out as a French one. A
	 * business buyer is out of scope (reverse charge).
	 *
	 * @param WC_Order            $order Order.
	 * @param array<string,mixed> $buyer Buyer.
	 */
	private static function foreign_vat_country( WC_Order $order, array $buyer ): ?string {
		if ( 'individual' !== ( $buyer['kind'] ?? '' ) ) {
			return null;
		}

		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$row     = \WC_Tax::_get_tax_rate( $tax->get_rate_id() );
			$country = strtoupper( (string) ( $row['tax_rate_country'] ?? '' ) );

			if ( in_array( $country, self::EU_OUTSIDE_FRANCE, true ) ) {
				return $country;
			}
		}

		return null;
	}

	/**
	 * The buyer, from the billing address.
	 *
	 * A French company is identified by its SIREN, read from the SIREN or SIRET
	 * field of the checkout, then from the VAT number an EU VAT plugin stored:
	 * SIRET first, then SIREN, then French VAT number (see Siren::identity).
	 * Without a valid identifier the buyer is a consumer, company name or not,
	 * and the invoice goes to e-reporting instead of the network: a SIREN is
	 * never guessed from a name, since an invoice filed with the wrong company
	 * is far worse than a declaration. m'Manager decides, not the store.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>
	 */
	private static function buyer( WC_Order $order ): array {
		$country  = strtoupper( $order->get_billing_country() );
		$country  = '' !== $country ? $country : 'FR';
		$company  = trim( $order->get_billing_company() );
		$person   = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$vat      = strtoupper( Siren::strip( self::vat_number( $order ) ) );
		$identity = Siren::identity( array( (string) $order->get_meta( self::SIREN_META ), $vat ), $country );

		if ( $identity['conflict'] ) {
			wc_get_logger()->warning(
				sprintf( 'Order %d: the buyer identifiers point to different companies; the first valid one was kept (SIRET, then SIREN, then VAT number) and the others left out.', $order->get_id() ),
				array( 'source' => 'mmanager-for-woocommerce' )
			);
		}

		$common = array(
			'countryCode' => $country,
			'addressLine' => mb_substr( trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ), 0, 200 ),
			'city'        => $order->get_billing_city(),
			'postalCode'  => $order->get_billing_postcode(),
			'email'       => $order->get_billing_email(),
		);

		if ( null !== $identity['siren'] ) {
			return $common + array(
				'name'      => '' !== $company ? $company : $person,
				'siren'     => $identity['siren'],
				'siret'     => $identity['siret'],
				'vatNumber' => $identity['vat'],
				'kind'      => 'company',
			);
		}

		// A company from another country: no SIREN, but a VAT number.
		if ( '' !== $company && ! Siren::in_france( $country ) && '' !== $vat ) {
			return $common + array(
				'name'      => $company,
				'vatNumber' => $vat,
				'kind'      => 'company',
			);
		}

		if ( '' === $person && '' === $company ) {
			throw new Mapping_Exception( __( 'The order has no billing name, and an invoice must name its buyer. Add it to the order, then retry.', 'mmanager-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
		}

		return $common + array(
			'name' => '' !== $person ? $person : $company,
			'kind' => 'individual',
		);
	}

	/**
	 * The VAT number an EU VAT plugin stored on the order, if any.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function vat_number( WC_Order $order ): string {
		/**
		 * Filters the order meta keys read for the buyer's VAT number.
		 *
		 * @param list<string> $keys  Meta keys, first match wins.
		 * @param WC_Order     $order Order.
		 */
		$keys = (array) apply_filters( 'mmanager_wc_vat_number_meta_keys', self::VAT_META, $order );

		foreach ( $keys as $key ) {
			$value = trim( (string) $order->get_meta( (string) $key ) );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * One document line.
	 *
	 * @param WC_Order_Item $item     Order or refund item.
	 * @param float         $rate     VAT rate in percent.
	 * @param int           $quantity Quantity, positive.
	 * @param float         $total    Tax-excluded total of the line, positive.
	 * @return array<string,mixed>
	 */
	private static function line( WC_Order_Item $item, float $rate, int $quantity, float $total ): array {
		return array(
			'description'  => self::label( $item ),
			'quantity'     => $quantity,
			'unitCode'     => self::UNIT,
			// Six decimals: m'Manager rounds quantity × unit price to the cent,
			// which gives back the line total WooCommerce computed.
			'netUnitPrice' => round( $total / $quantity, 6 ),
			'vatRate'      => $rate,
			'vatCategory'  => 'S',
			'nature'       => Settings::nature(),
		);
	}

	/**
	 * A line without an item: an amount refunded beyond the items.
	 *
	 * @param string $label Description.
	 * @param float  $rate  VAT rate in percent.
	 * @param float  $net   Tax-excluded amount.
	 * @return array<string,mixed>
	 */
	private static function bare_line( string $label, float $rate, float $net ): array {
		return array(
			'description'  => $label,
			'quantity'     => 1,
			'unitCode'     => self::UNIT,
			'netUnitPrice' => $net,
			'vatRate'      => $rate,
			'vatCategory'  => 'S',
			'nature'       => Settings::nature(),
		);
	}

	/**
	 * A document-level allowance.
	 *
	 * @param float  $net    Tax-excluded amount, positive.
	 * @param float  $rate   VAT rate in percent.
	 * @param string $reason Why.
	 * @return array<string,mixed>
	 */
	private static function allowance( float $net, float $rate, string $reason ): array {
		return array(
			'isCharge'    => false,
			'amount'      => round( $net, 2 ),
			'reason'      => mb_substr( trim( wp_strip_all_tags( $reason ) ), 0, 100 ),
			'reasonCode'  => '95',
			'vatCategory' => 'S',
			'vatRate'     => $rate,
		);
	}

	/**
	 * What the customer paid at each rate, tax included.
	 *
	 * @param WC_Order         $order Order.
	 * @param array<int,float> $rates Rate percent by tax rate id.
	 * @return array<string,float>
	 * @throws Mapping_Exception When the order carries no VAT.
	 */
	private static function paid_by_rate( WC_Order $order, array $rates ): array {
		$paid = array();

		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$total = round( (float) $item->get_total(), 2 );
			$rate  = self::rate_of( $item, $rates, $total );
			if ( null === $rate || $total <= 0 ) {
				continue;
			}
			$key          = self::key( $rate );
			$paid[ $key ] = ( $paid[ $key ] ?? 0.0 ) + $total + (float) $item->get_total_tax();
		}

		if ( array_sum( $paid ) <= 0 ) {
			throw new Mapping_Exception( self::no_rate( __( 'the refunded amount', 'mmanager-for-woocommerce' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
		}

		return $paid;
	}

	/**
	 * An amount split in proportion to weights, to the cent, the last share
	 * taking what rounding left.
	 *
	 * @param float               $amount  Amount to split.
	 * @param array<string,float> $weights Weight by key.
	 * @return array<string,float>
	 */
	private static function shares( float $amount, array $weights ): array {
		$weights = array_filter( $weights, static fn ( float $weight ): bool => $weight > 0 );
		$base    = array_sum( $weights );
		$shares  = array();
		$left    = round( $amount, 2 );
		$last    = array_key_last( $weights );

		foreach ( $weights as $key => $weight ) {
			$share = $key === $last ? $left : round( $amount * $weight / $base, 2 );
			$left  = round( $left - $share, 2 );
			if ( $share > 0 ) {
				$shares[ (string) $key ] = $share;
			}
		}

		return $shares;
	}

	/**
	 * The net that, with its VAT rounded the way m'Manager does, gives a
	 * tax-included amount; the closest one when none gives it exactly.
	 *
	 * @param float $gross Tax-included amount.
	 * @param float $rate  VAT rate in percent.
	 */
	private static function net_of( float $gross, float $rate ): float {
		$net = round( $gross / ( 1 + $rate / 100 ), 2 );

		return round( $net + self::correction( $net, $rate, $gross ), 2 );
	}

	/**
	 * The smallest change of a net, within three cents, after which the net
	 * plus its VAT equals a tax-included amount; zero when none does.
	 *
	 * @param float $net    Tax-excluded amount.
	 * @param float $rate   VAT rate in percent.
	 * @param float $gross  Tax-included amount wanted.
	 */
	private static function correction( float $net, float $rate, float $gross ): float {
		foreach ( array( 0, 1, -1, 2, -2, 3, -3 ) as $cents ) {
			$candidate = round( $net + $cents / 100, 2 );
			if ( abs( $candidate + round( $candidate * $rate / 100, 2 ) - $gross ) < 0.005 ) {
				return $cents / 100;
			}
		}

		return 0.0;
	}

	/**
	 * Moves, rate by rate, the net of a credit note by the cent or two that
	 * makes its tax-included total the one the store refunded.
	 *
	 * The cent goes to the allowance of the rate if there is one, otherwise to
	 * its last line.
	 *
	 * @param list<array<string,mixed>> $lines       Lines.
	 * @param list<array<string,mixed>> $adjustments Document allowances.
	 * @param array<string,float>       $target      Tax-included total by rate.
	 */
	private static function balance( array &$lines, array &$adjustments, array $target ): void {
		foreach ( $target as $key => $gross ) {
			$rate = (float) $key;
			$net  = 0.0;
			$last = null;
			$off  = null;

			foreach ( $lines as $i => $line ) {
				if ( self::key( (float) $line['vatRate'] ) === $key ) {
					$net += round( $line['quantity'] * $line['netUnitPrice'], 2 );
					$last = $i;
				}
			}
			foreach ( $adjustments as $i => $adjustment ) {
				if ( self::key( (float) $adjustment['vatRate'] ) === $key ) {
					$net -= $adjustment['amount'];
					$off  = $i;
				}
			}

			$delta = self::correction( round( $net, 2 ), $rate, round( $gross, 2 ) );
			if ( 0.0 === $delta ) {
				continue;
			}

			if ( null !== $off ) {
				$adjustments[ $off ]['amount'] = round( $adjustments[ $off ]['amount'] - $delta, 2 );
			} elseif ( null !== $last ) {
				$line                           = $lines[ $last ];
				$lines[ $last ]['netUnitPrice'] = round( ( round( $line['quantity'] * $line['netUnitPrice'], 2 ) + $delta ) / $line['quantity'], 6 );
			}
		}
	}

	/**
	 * The key of a rate in the per-rate tables.
	 *
	 * @param float $rate Rate in percent.
	 */
	private static function key( float $rate ): string {
		return number_format( $rate, 2, '.', '' );
	}

	/**
	 * The rate percent of each tax rate applied to the order, by rate id.
	 *
	 * Read from the order's own tax lines, which keep the percent in force when
	 * the order was placed, even if the rate has been edited or deleted since.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @return array<int,float>
	 */
	private static function rates( WC_Abstract_Order $order ): array {
		$rates = array();

		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$percent = $tax->get_rate_percent();
			if ( null === $percent || '' === $percent ) {
				$percent = \WC_Tax::get_rate_percent_value( $tax->get_rate_id() );
			}
			$rates[ (int) $tax->get_rate_id() ] = (float) $percent;
		}

		return $rates;
	}

	/**
	 * The net of an item by rate.
	 *
	 * An item carries one rate, except a negative fee: WooCommerce taxes a
	 * discount granted on the whole cart at each rate of the cart, in
	 * proportion. Its net is then split as its VAT was.
	 *
	 * @param WC_Order_Item    $item  Item.
	 * @param array<int,float> $rates Rate percent by tax rate id.
	 * @param float            $total Tax-excluded total of the item.
	 * @return array<string,float> Net by rate key; empty for a free line without VAT.
	 * @throws Mapping_Exception When a paying line has no VAT rate.
	 */
	private static function split( WC_Order_Item $item, array $rates, float $total ): array {
		$taxes = is_callable( array( $item, 'get_taxes' ) ) ? $item->get_taxes() : array();
		$by    = array();

		foreach ( $taxes['total'] ?? array() as $rate_id => $amount ) {
			if ( '' !== $amount && isset( $rates[ (int) $rate_id ] ) && $rates[ (int) $rate_id ] > 0 ) {
				$key        = self::key( $rates[ (int) $rate_id ] );
				$by[ $key ] = ( $by[ $key ] ?? 0.0 ) + abs( (float) $amount );
			}
		}

		if ( count( $by ) < 2 || 'fee' !== $item->get_type() ) {
			$rate = self::rate_of( $item, $rates, $total );

			return null === $rate ? array() : array( self::key( $rate ) => $total );
		}

		// The net behind each rate's VAT, then shares of the fee's net in that
		// proportion: the shares add up to the fee to the cent.
		$weights = array();
		foreach ( $by as $key => $vat ) {
			$weights[ $key ] = $vat / ( (float) $key / 100 );
		}
		$sign = $total < 0 ? -1 : 1;

		return array_map( static fn ( float $share ): float => $sign * $share, self::shares( abs( $total ), $weights ) );
	}

	/**
	 * The VAT rate of an item, or null for a free line that carries none.
	 *
	 * @param WC_Order_Item    $item  Item.
	 * @param array<int,float> $rates Rate percent by tax rate id.
	 * @param float            $total Tax-excluded total of the item.
	 * @throws Mapping_Exception When a paying line has no VAT rate.
	 */
	private static function rate_of( WC_Order_Item $item, array $rates, float $total ): ?float {
		$taxes = is_callable( array( $item, 'get_taxes' ) ) ? $item->get_taxes() : array();
		$rate  = 0.0;
		$found = false;

		foreach ( $taxes['total'] ?? array() as $rate_id => $amount ) {
			if ( '' === $amount || ! isset( $rates[ (int) $rate_id ] ) ) {
				continue;
			}
			$rate += $rates[ (int) $rate_id ];
			$found = true;
		}

		if ( $found && $rate > 0 ) {
			return round( $rate, 2 );
		}

		if ( abs( $total ) < 0.005 ) {
			return null;
		}

		// A zero rate is not an error in itself (VAT franchise, exemption), but
		// it requires an exemption reason the store does not hold.
		throw new Mapping_Exception( self::no_rate( $item->get_name() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stored, then escaped where it is displayed.
	}

	/**
	 * The message for a line without VAT.
	 *
	 * @param string $what What has no rate.
	 */
	private static function no_rate( string $what ): string {
		return sprintf(
			/* translators: %s: order line name. */
			__( 'No VAT rate on "%s": an exempt sale requires an exemption reason that the store does not hold. Check the taxes of the order, or invoice it in m\'Manager.', 'mmanager-for-woocommerce' ),
			$what
		);
	}

	/**
	 * The label of a line: its name, and the SKU of a product.
	 *
	 * @param WC_Order_Item $item Item.
	 */
	private static function label( WC_Order_Item $item ): string {
		$label = trim( wp_strip_all_tags( $item->get_name() ) );

		if ( 'shipping' === $item->get_type() ) {
			/* translators: %s: shipping method name. */
			$label = sprintf( __( 'Shipping — %s', 'mmanager-for-woocommerce' ), $label );
		} elseif ( is_callable( array( $item, 'get_product' ) ) && $item->get_product() ) {
			$sku = trim( (string) $item->get_product()->get_sku() );
			if ( '' !== $sku ) {
				$label .= ' (' . $sku . ')';
			}
		}

		return mb_substr( $label, 0, 200 );
	}

	/**
	 * A date in Paris, where the French invoice calendar runs.
	 *
	 * @param int $timestamp Unix timestamp.
	 */
	private static function paris_date( int $timestamp ): string {
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new \DateTimeZone( 'Europe/Paris' ) )->format( 'Y-m-d' );
	}

	/**
	 * Runs a mapping in the site's language: the documents speak the store's
	 * language, not that of the shop manager who happens to be logged in.
	 *
	 * @template T
	 * @param callable(): T $work Mapping.
	 * @return T
	 */
	private static function in_site_locale( callable $work ): mixed {
		$switched = switch_to_locale( get_locale() );

		try {
			return $work();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}
}
