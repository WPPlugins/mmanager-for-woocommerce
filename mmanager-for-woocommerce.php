<?php
/**
 * Plugin Name:          m'Manager for WooCommerce
 * Description:          Issues the store's invoices through m'Manager: e-invoicing network for businesses, e-reporting for consumers, Factur-X for everyone.
 * Version:              1.0.0
 * Requires at least:    6.6
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               m'Manager
 * Author URI:           https://mmanager.fr/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          mmanager-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 9.4
 * WC tested up to:      11.3
 *
 * @package Mmanager\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'MMANAGER_WC_VERSION', '1.0.0' );
define( 'MMANAGER_WC_FILE', __FILE__ );
define( 'MMANAGER_WC_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Mmanager\\WooCommerce\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$file = MMANAGER_WC_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', substr( $class_name, strlen( $prefix ) ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( Mmanager\WooCommerce\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Mmanager\WooCommerce\Plugin::class, 'deactivate' ) );

// Order storage (HPOS) and block checkout: the plugin only goes through the
// WooCommerce CRUD and the additional checkout fields API.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( Mmanager\WooCommerce\Plugin::class, 'boot' ) );

// A site deleted from the network takes its documents table with it, even
// with the plugin inactive there.
add_filter(
	'wpmu_drop_tables',
	static function ( $tables, $site_id ) {
		global $wpdb;

		$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . 'mmanager_wc_documents';

		return $tables;
	},
	10,
	2
);
