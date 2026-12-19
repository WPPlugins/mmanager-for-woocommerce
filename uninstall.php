<?php
/**
 * Uninstall: removes everything the plugin stored, except what belongs to the orders.
 *
 * The SIREN kept on each order stays: it is part of the order's billing record,
 * like its address. The invoices themselves live in m'Manager and are not
 * touched.
 *
 * @package Mmanager\WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

/**
 * Removes what the plugin stored on the current site.
 */
function mmanager_wc_uninstall_site(): void {
	global $wpdb;

	$options = array(
		'mmanager_wc_url',
		'mmanager_wc_key',
		'mmanager_wc_establishment',
		'mmanager_wc_nature',
		'mmanager_wc_store_id',
		'mmanager_wc_last_run',
		'mmanager_wc_db_version',
		'mmanager_wc_since',
		'mmanager_wc_site',
		'mmanager_wc_outage_since',
		'woocommerce_mmanager_wc_invoice_settings',
		'woocommerce_mmanager_wc_backlog_settings',
		'woocommerce_mmanager_wc_recovered_settings',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Network statuses and screen messages kept as transients. With a
	// persistent object cache they are not in this table, but none lives
	// more than ten minutes.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of our own transients.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_mmanager_wc_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_mmanager_wc_' ) . '%'
		)
	);

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Our own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mmanager_wc_documents' ) );

	// A site where WooCommerce never ran has no Action Scheduler tables.
	$scheduler = $wpdb->prefix . 'actionscheduler_actions';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off check before cleaning up.
	if ( function_exists( 'as_unschedule_all_actions' ) && $scheduler === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $scheduler ) ) ) ) {
		as_unschedule_all_actions( 'mmanager_wc_process_queue', array(), 'mmanager-wc' );
		as_unschedule_all_actions( 'mmanager_wc_send_now', array(), 'mmanager-wc' );
	}
}

// On a network, every site has its own settings, table and schedule.
if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $mmanager_wc_site ) {
		switch_to_blog( (int) $mmanager_wc_site );
		mmanager_wc_uninstall_site();
		restore_current_blog();
	}
} else {
	mmanager_wc_uninstall_site();
}

// The prefill of the checkout field, kept on customers. Users are shared by
// the whole network, and the plugin is gone from all of it.
delete_metadata( 'user', 0, 'billing_mmanager_siren', '', true );
delete_metadata( 'user', 0, '_wc_other/mmanager-wc/siren', '', true );
