<?php
/**
 * Uninstall cleanup for NS Dokan Services.
 *
 * Removes plugin options and user metadata managed by this plugin. Commission
 * metadata is only removed for service vendors so custom store-vendor settings
 * are not affected. Product and service listing post metadata is left intact.
 *
 * @package Camalg_Dokan_Services
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cds_settings' );
delete_option( 'cds_strings_repaired' );
delete_option( 'cds_service_commission_synced' );

$service_vendors = get_users(
	array(
		'fields'     => 'ID',
		'meta_key'   => 'dokan_vendor_type', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value' => 'service',
		'number'     => -1,
	)
);

foreach ( $service_vendors as $user_id ) {
	delete_user_meta( $user_id, 'dokan_admin_percentage_type' );
	delete_user_meta( $user_id, 'dokan_admin_percentage' );
	delete_user_meta( $user_id, 'dokan_admin_additional_fee' );
}

global $wpdb;
$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => 'dokan_vendor_type' ), array( '%s' ) );
// Category types are exclusively managed by this plugin.
if ( isset( $wpdb->termmeta ) ) {
	$wpdb->delete( $wpdb->termmeta, array( 'meta_key' => '_cds_category_type' ), array( '%s' ) );
}
