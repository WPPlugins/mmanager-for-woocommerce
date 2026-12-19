<?php
/**
 * The SIREN field at checkout.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Asks businesses for their SIREN or SIRET, optionally.
 *
 * WooCommerce has no such field, and without it m'Manager sees every buyer as
 * a consumer: a business would get an e-reporting entry instead of an
 * e-invoice on the network. The field exists in both checkouts:
 *
 * - classic (shortcode): a billing field, kept on the customer for next time;
 * - blocks: an additional field of the contact step, also kept on the customer.
 *
 * Either way the number ends up, normalised, in one order meta that the
 * mapper reads.
 */
final class Checkout {

	/** Classic checkout field, also the customer meta that prefills it. */
	private const CLASSIC_FIELD = 'billing_mmanager_siren';

	/** Block checkout field id (namespace/name). */
	private const BLOCK_FIELD = 'mmanager-wc/siren';

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_billing_fields', array( self::class, 'classic_field' ) );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_after_save_address_validation', array( self::class, 'validate_address' ), 10, 4 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'save_classic' ), 10, 2 );

		add_action( 'woocommerce_init', array( self::class, 'block_field' ) );
		add_action( 'woocommerce_set_additional_field_value', array( self::class, 'save_block' ), 10, 4 );
	}

	/**
	 * Adds the field after the company name.
	 *
	 * @param array<string,array<string,mixed>> $fields Billing fields.
	 * @return array<string,array<string,mixed>>
	 */
	public static function classic_field( $fields ) {
		$fields[ self::CLASSIC_FIELD ] = array(
			// The classic checkout appends "(optional)" by itself.
			'label'             => __( 'SIREN or SIRET (businesses)', 'mmanager-for-woocommerce' ),
			'required'          => false,
			'class'             => array( 'form-row-wide' ),
			'priority'          => 35,
			'autocomplete'      => 'off',
			'description'       => self::description(),
			'custom_attributes' => array(
				'inputmode' => 'numeric',
				'maxlength' => '20',
			),
		);

		return $fields;
	}

	/**
	 * Rejects a number with a wrong check digit, before the order is placed.
	 *
	 * @param array<string,mixed> $data   Posted checkout data.
	 * @param \WP_Error           $errors Errors.
	 */
	public static function validate_classic( $data, $errors ): void {
		$value = trim( (string) ( $data[ self::CLASSIC_FIELD ] ?? '' ) );

		if ( '' !== $value && null === Siren::parse( $value ) ) {
			$errors->add( 'validation', self::invalid() );
		}
	}

	/**
	 * The same check when the customer edits their billing address.
	 *
	 * @param int                 $user_id      Customer.
	 * @param string              $address_type billing or shipping.
	 * @param array<string,mixed> $address      Fields.
	 * @param \WC_Customer        $customer     Customer.
	 */
	public static function validate_address( $user_id, $address_type, $address, $customer ): void {
		if ( 'billing' !== $address_type ) {
			return;
		}

		$value = trim( (string) $customer->get_meta( self::CLASSIC_FIELD ) );
		if ( '' !== $value && null === Siren::parse( $value ) ) {
			wc_add_notice( self::invalid(), 'error' );
		}
	}

	/**
	 * Stores the number on the order, normalised.
	 *
	 * WooCommerce has already copied the raw billing field into its own meta;
	 * only the normalised one is kept.
	 *
	 * @param WC_Order            $order Order being created.
	 * @param array<string,mixed> $data  Posted checkout data.
	 */
	public static function save_classic( $order, $data ): void {
		$order->delete_meta_data( '_' . self::CLASSIC_FIELD );

		$siren = Siren::normalize( (string) ( $data[ self::CLASSIC_FIELD ] ?? '' ) );
		if ( '' !== $siren ) {
			$order->update_meta_data( Mapper::SIREN_META, $siren );
		}
	}

	/**
	 * Registers the field of the block checkout.
	 */
	public static function block_field(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'                => self::BLOCK_FIELD,
				'label'             => __( 'SIREN or SIRET (businesses)', 'mmanager-for-woocommerce' ),
				'optionalLabel'     => __( 'SIREN or SIRET (businesses, optional)', 'mmanager-for-woocommerce' ),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => false,
				// The block checkout accepts only a short list of attributes:
				// inputmode is not one of them, and is refused with a notice.
				'attributes'        => array(
					'autocomplete' => 'off',
					'maxLength'    => 20,
					'title'        => self::description(),
				),
				'sanitize_callback' => static fn ( $value ): string => trim( (string) $value ),
				'validate_callback' => static function ( $value ) {
					return '' === trim( (string) $value ) || null !== Siren::parse( (string) $value )
						? true
						: new \WP_Error( 'mmanager_wc_siren', self::invalid() );
				},
			)
		);
	}

	/**
	 * Copies the block field onto the order meta the mapper reads.
	 *
	 * @param string $key       Field id.
	 * @param mixed  $value     Sanitised value.
	 * @param string $group     Field group.
	 * @param mixed  $wc_object Order or customer being saved.
	 */
	public static function save_block( $key, $value, $group, $wc_object ): void {
		if ( self::BLOCK_FIELD !== $key || ! $wc_object instanceof WC_Order ) {
			return;
		}

		// On the order screen, WooCommerce saves its copy of the field after
		// the m'Manager box: the box alone decides there, or the old value
		// would come back over a correction, and change the buyer of an
		// invoice already issued.
		if ( doing_action( 'woocommerce_process_shop_order_meta' ) ) {
			return;
		}

		$siren = Siren::normalize( (string) $value );
		if ( '' !== $siren ) {
			$wc_object->update_meta_data( Mapper::SIREN_META, $siren );
		} else {
			$wc_object->delete_meta_data( Mapper::SIREN_META );
		}
	}

	/**
	 * Field help.
	 */
	private static function description(): string {
		return __( 'For a business purchase: your invoice is then issued to your company, as an e-invoice.', 'mmanager-for-woocommerce' );
	}

	/**
	 * Validation message.
	 */
	private static function invalid(): string {
		return __( 'The SIREN (9 digits) or SIRET (14 digits) is not valid. Check it, or leave the field empty.', 'mmanager-for-woocommerce' );
	}
}
