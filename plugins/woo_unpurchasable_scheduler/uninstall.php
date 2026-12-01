<?php
/**
 * Remove everything WooWindow stored when the plugin is deleted from the admin.
 *
 * Note: this removes the per-product "closed" state, so products return to
 * their normal WooCommerce purchasability.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );

foreach ( array( 'spp_settings', 'spp_last_run', 'spp_applied_state', 'spp_products_cache_gen', 'spp_db_version' ) as $option ) {
    delete_option( $option );
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_spp_products_' ) . '%', $wpdb->esc_like( '_transient_timeout_spp_products_' ) . '%' ) );
delete_post_meta_by_key( '_spp_purchasable_status' );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}spp_log" );
// phpcs:enable

// Legacy (<= 1.11) log files.
$uploads = wp_upload_dir();
$log_dir = trailingslashit( $uploads['basedir'] ) . 'spp-logs';
if ( is_dir( $log_dir ) ) {
    foreach ( (array) glob( $log_dir . '/{,.}*', GLOB_BRACE ) as $file ) {
        if ( is_file( $file ) ) {
            @unlink( $file );
        }
    }
    @rmdir( $log_dir );
}

wp_cache_flush();
