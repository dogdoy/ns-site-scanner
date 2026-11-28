<?php
/**
 * Remove plugin data. Quarantined files in wp-content/site-scanner-quarantine are
 * left in place (renamed .quarantined, so they cannot run) for you to review or delete.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->base_prefix . 'site_scanner_results' ); // phpcs:ignore

foreach ( array( 'site_scanner_job', 'site_scanner_last', 'site_scanner_ignored', 'site_scanner_quarantine' ) as $opt ) {
	delete_option( $opt );
}
foreach ( array( 'site_scanner_db', 'site-scanner_updater_seen' ) as $opt ) {
	delete_site_option( $opt );
}
delete_site_transient( 'site_scanner_gh_release' );

$uploads = wp_upload_dir( null, false );
$work    = trailingslashit( $uploads['basedir'] ) . 'site-scanner';
if ( is_dir( $work ) ) {
	foreach ( (array) glob( $work . '/{,.}*', GLOB_BRACE ) as $f ) {
		if ( is_file( $f ) ) {
			@unlink( $f ); // phpcs:ignore
		}
	}
	@rmdir( $work ); // phpcs:ignore
}
