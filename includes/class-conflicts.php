<?php
/**
 * Other plugins that number invoices.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the active plugins that issue their own invoice numbers.
 *
 * A sale must carry a single invoice number, the m'Manager one. A PDF invoice
 * plugin left as is would give the customer a second invoice, numbered in
 * another series, which is not the one declared to the tax authority. Packing
 * slips and delivery notes can stay: only the invoice numbering must stop.
 */
final class Conflicts {

	/**
	 * Known plugins, by folder.
	 *
	 * @var array<string,string>
	 */
	private const KNOWN = array(
		'woocommerce-pdf-invoices-packing-slips' => 'PDF Invoices & Packing Slips for WooCommerce',
		'woocommerce-pdf-ips-pro'                => 'PDF Invoices & Packing Slips Professional',
		'woocommerce-pdf-invoices'               => 'Invoices for WooCommerce',
		'woocommerce-delivery-notes'             => 'Print Invoice & Delivery Notes for WooCommerce',
		'yith-woocommerce-pdf-invoice'           => 'YITH WooCommerce PDF Invoices & Packing Slips',
		'yith-woocommerce-pdf-invoice-premium'   => 'YITH WooCommerce PDF Invoices & Packing Slips Premium',
		'webappick-pdf-invoice-for-woocommerce'  => 'Challan – PDF Invoice & Packing Slip for WooCommerce',
		'woocommerce-pdf-invoice'                => 'WooCommerce PDF Invoice',
		'flexible-invoices'                      => 'Flexible Invoices',
		'woocommerce-germanized-pro'             => 'Germanized Pro',
		'sliced-invoices'                        => 'Sliced Invoices',
	);

	/**
	 * Active invoicing plugins.
	 *
	 * @return list<array{name:string, numbering:bool|null}> numbering is true when the
	 *         plugin's invoice is known to be on, null when it cannot be told.
	 */
	public static function active(): array {
		/**
		 * Filters the plugins known to number invoices, by plugin folder.
		 *
		 * @param array<string,string> $plugins Plugin name by folder.
		 */
		$known  = (array) apply_filters( 'mmanager_wc_invoicing_plugins', self::KNOWN );
		$found  = array();
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		foreach ( $active as $basename ) {
			$folder = strtok( (string) $basename, '/' );
			if ( false !== $folder && isset( $known[ $folder ] ) ) {
				$found[ $folder ] = array(
					'name'      => (string) $known[ $folder ],
					'numbering' => self::numbering( $folder ),
				);
			}
		}

		return array_values( $found );
	}

	/**
	 * Whether the plugin's invoice document is on, when its settings tell.
	 *
	 * @param string $folder Plugin folder.
	 */
	private static function numbering( string $folder ): ?bool {
		if ( 'woocommerce-pdf-invoices-packing-slips' === $folder ) {
			$settings = get_option( 'wpo_wcpdf_documents_settings_invoice', array() );

			return is_array( $settings ) && ! empty( $settings['enabled'] );
		}

		return null;
	}
}
