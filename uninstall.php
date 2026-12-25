<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * For every site (multisite aware):
 * - deletes generated .webp/.avif files, ONLY if "Delete WebP files" was ticked;
 * - removes the NGIC block from uploads/.htaccess;
 * - deletes the `_ngic_data` meta, options and transients.
 * Original images and the backups in uploads/ngic-backups/ are never touched.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Load the plugin's classes (the plugin is inactive at this point).
if ( ! defined( 'NGIC_VERSION' ) ) {
	require_once __DIR__ . '/next-gen-image-converter.php';
}

/**
 * Cleans up the current site.
 */
function ngic_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'ngic_settings', array() );

	if ( is_array( $settings ) && ! empty( $settings['delete_on_uninstall'] ) ) {
		$last_id = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time clean-up.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT 200",
					'_ngic_data',
					$last_id
				)
			);
			foreach ( $ids as $id ) {
				$last_id = (int) $id;
				try {
					NGIC_Converter::delete_files( $last_id );
				} catch ( Throwable $e ) {
					continue; // Never stop the uninstall because of one file.
				}
			}
		} while ( count( $ids ) === 200 );
	}

	NGIC_Delivery::remove_rules();

	delete_post_meta_by_key( '_ngic_data' );
	delete_post_meta_by_key( '_ngic_backup' ); // The backup files themselves are kept (they may be the only full-size copy).
	delete_post_meta_by_key( '_ngic_optimized' );

	foreach ( array( 'ngic_settings', 'ngic_version', 'ngic_bulk_state', 'ngic_bulk_failed', 'ngic_optimize_log' ) as $option ) {
		delete_option( $option );
	}
	foreach ( array( 'ngic_environment', 'ngic_bulk_lock', 'ngic_stats', 'ngic_optimize_lock' ) as $transient ) {
		delete_transient( $transient );
	}
}

if ( is_multisite() ) {
	$ngic_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $ngic_site_ids as $ngic_site_id ) {
		switch_to_blog( $ngic_site_id );
		ngic_uninstall_site();
		restore_current_blog();
	}
} else {
	ngic_uninstall_site();
}
