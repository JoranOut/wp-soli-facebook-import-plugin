<?php
// Removes settings, run status, the capability and the scheduled event. Imported posts and media stay.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'soli_fb_import_run' );
delete_option( 'soli_fb_import_settings' );
delete_option( 'soli_fb_import_status' );
delete_option( 'soli_fb_import_lock' );
require_once __DIR__ . '/inc/class-access.php';
\Soli\FacebookImport\Access::remove_all();

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_soli\\_fb\\_import\\_%' OR option_name LIKE '\\_transient\\_timeout\\_soli\\_fb\\_import\\_%'" );
