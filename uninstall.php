<?php
/**
 * Remove plugin data. Quarantined files in wp-content/ns-site-scanner-quarantine are
 * left in place (renamed .quarantined, so they cannot run) for you to review or delete.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->base_prefix . 'ns_site_scanner_results' ); // phpcs:ignore

foreach ( array( 'ns_site_scanner_job', 'ns_site_scanner_last', 'ns_site_scanner_ignored', 'ns_site_scanner_quarantine', 'ns_site_scanner_fixes', 'ns_site_scanner_schedule', 'ns_site_scanner_schedule_state', 'ns_site_scanner_seen' ) as $opt ) {
	delete_option( $opt );
}
foreach ( array( 'ns_site_scanner_db', 'ns-site-scanner_updater_seen' ) as $opt ) {
	delete_site_option( $opt );
}
delete_site_transient( 'ns_site_scanner_gh_release' );
wp_clear_scheduled_hook( 'ns_site_scanner_cron' );
wp_clear_scheduled_hook( 'ns_site_scanner_cron_continue' );

$uploads = wp_upload_dir( null, false );
$work    = trailingslashit( $uploads['basedir'] ) . 'ns-site-scanner';
if ( is_dir( $work ) ) {
	foreach ( (array) glob( $work . '/{,.}*', GLOB_BRACE ) as $f ) {
		if ( is_file( $f ) ) {
			@unlink( $f ); // phpcs:ignore
		}
	}
	@rmdir( $work ); // phpcs:ignore
}
