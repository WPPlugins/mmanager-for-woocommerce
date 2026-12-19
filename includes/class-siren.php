<?php
/**
 * French company identifiers.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * SIREN (9 digits, the company) and SIRET (14 digits, one of its establishments).
 *
 * The buyer types either; m'Manager needs the SIREN to tell a business from a
 * consumer and keeps the SIRET when there is one. Only the check digit is
 * verified here: whether the company exists is m'Manager's business, through
 * the directory.
 */
final class Siren {

	/**
	 * La Poste's SIREN: its establishments are too many for the Luhn key, and
	 * INSEE checks them by the sum of their digits instead.
	 */
	private const LA_POSTE = '356000000';

	/**
	 * Head office of La Poste: the one SIRET of that SIREN that follows Luhn
	 * instead of the sum of digits.
	 */
	private const LA_POSTE_HEAD_OFFICE = '35600000000048';

	/**
	 * Billing countries where a SIREN identifies the buyer: France and the
	 * overseas departments and collectivities WooCommerce lists apart.
	 */
	private const FRENCH = array( 'FR', 'GP', 'MQ', 'GF', 'RE', 'YT', 'PM', 'BL', 'MF' );

	/**
	 * Separators people type or paste in a number: spaces (non-breaking and
	 * narrow ones too, as French sites format them), dots, dashes.
	 */
	private const SEPARATORS = '/[\s.\-\x{00A0}\x{202F}]+/u';

	/**
	 * Parses what the buyer typed.
	 *
	 * @param string $input Raw input, spaces and dots allowed.
	 * @return array{siren:string, siret:string|null}|null Null when the number is not valid.
	 */
	public static function parse( string $input ): ?array {
		$digits = self::strip( $input );

		if ( 1 === preg_match( '/^\d{9}$/', $digits ) && self::luhn( $digits ) ) {
			return array(
				'siren' => $digits,
				'siret' => null,
			);
		}

		if ( 1 === preg_match( '/^\d{14}$/', $digits ) && self::valid_siret( $digits ) ) {
			return array(
				'siren' => substr( $digits, 0, 9 ),
				'siret' => $digits,
			);
		}

		return null;
	}

	/**
	 * The number as stored on the order: SIRET when given, SIREN otherwise.
	 *
	 * @param string $input Raw input.
	 */
	public static function normalize( string $input ): string {
		$parsed = self::parse( $input );

		return null === $parsed ? '' : ( $parsed['siret'] ?? $parsed['siren'] );
	}

	/**
	 * The French company behind the identifiers of an order.
	 *
	 * Each value may be a SIRET, a SIREN or a French VAT number (FR, a key, a
	 * valid SIREN; a numeric key must match the SIREN). Spaces, dots, dashes
	 * and case are ignored. A SIREN or a VAT number only counts for an address
	 * in France, overseas included, where those identifiers mean something; a SIRET counts
	 * everywhere. The SIRET wins over a SIREN, a SIREN over a VAT number; the
	 * SIRET and the VAT number are only kept when they belong to that SIREN.
	 * Anything else is ignored: without a valid identifier, the buyer is a
	 * consumer.
	 *
	 * @param list<string> $values  Identifiers, most trusted first.
	 * @param string       $country Country of the billing address.
	 * @return array{siren:?string, siret:?string, vat:?string, conflict:bool}
	 */
	public static function identity( array $values, string $country ): array {
		$sirets = array();
		$sirens = array();
		$vats   = array();

		foreach ( $values as $value ) {
			$clean = strtoupper( self::strip( $value ) );

			if ( 1 === preg_match( '/^\d{14}$/', $clean ) && self::valid_siret( $clean ) ) {
				$sirets[] = $clean;
			} elseif ( self::in_france( $country ) && 1 === preg_match( '/^\d{9}$/', $clean ) && self::luhn( $clean ) ) {
				$sirens[] = $clean;
			} elseif ( self::in_france( $country ) && self::is_french_vat( $clean ) ) {
				$vats[] = $clean;
			}
		}

		$found = array_merge(
			array_map( static fn ( string $siret ): string => substr( $siret, 0, 9 ), $sirets ),
			$sirens,
			array_map( static fn ( string $vat ): string => substr( $vat, 4 ), $vats )
		);
		$siren = $found[0] ?? null;

		if ( null === $siren ) {
			return array(
				'siren'    => null,
				'siret'    => null,
				'vat'      => null,
				'conflict' => false,
			);
		}

		$own = static fn ( array $candidates, int $from ): ?string => array_values( array_filter( $candidates, static fn ( string $c ): bool => substr( $c, $from, 9 ) === $siren ) )[0] ?? null;

		return array(
			'siren'    => $siren,
			'siret'    => $own( $sirets, 0 ),
			'vat'      => $own( $vats, 4 ),
			'conflict' => count( array_unique( $found ) ) > 1,
		);
	}

	/**
	 * Whether a billing country is France, overseas included.
	 *
	 * @param string $country ISO code.
	 */
	public static function in_france( string $country ): bool {
		return in_array( strtoupper( $country ), self::FRENCH, true );
	}

	/**
	 * A value without its separators.
	 *
	 * @param string $value Raw value.
	 */
	public static function strip( string $value ): string {
		return (string) preg_replace( self::SEPARATORS, '', $value );
	}

	/**
	 * Whether a value is a valid French VAT number.
	 *
	 * @param string $value Upper case, without separators.
	 */
	private static function is_french_vat( string $value ): bool {
		if ( 1 !== preg_match( '/^FR([0-9A-Z]{2})(\d{9})$/', $value, $match ) || ! self::luhn( $match[2] ) ) {
			return false;
		}

		// A numeric key is computed from the SIREN; a letter key is not checkable.
		return ! ctype_digit( $match[1] ) || (int) $match[1] === ( 12 + 3 * ( (int) $match[2] % 97 ) ) % 97;
	}

	/**
	 * Whether a 14-digit SIRET is valid.
	 *
	 * @param string $siret Fourteen digits.
	 */
	private static function valid_siret( string $siret ): bool {
		$siren = substr( $siret, 0, 9 );

		if ( self::LA_POSTE === $siren && self::LA_POSTE_HEAD_OFFICE !== $siret ) {
			return 0 === array_sum( str_split( $siret ) ) % 5;
		}

		return self::luhn( $siren ) && self::luhn( $siret );
	}

	/**
	 * Luhn check digit.
	 *
	 * @param string $digits Digits only.
	 */
	private static function luhn( string $digits ): bool {
		$sum    = 0;
		$length = strlen( $digits );

		for ( $i = 0; $i < $length; $i++ ) {
			$n = (int) $digits[ $length - 1 - $i ];
			if ( 1 === $i % 2 ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
		}

		return 0 === $sum % 10;
	}
}
