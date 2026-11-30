<?php
/**
 * Removes all plugin data when the plugin is deleted from wp-admin.
 *
 * Optimized images stay in the Media Library: they are the site's content.
 *
 * @package Karina_Image_Optimizer
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete the plugin's options and post meta on the current site.
 *
 * @return void
 */
function karina_io_uninstall_site() {
	wp_clear_scheduled_hook( 'karina_io_process_queue' );

	foreach ( array( 'karina_io_settings', 'karina_io_stats', 'karina_io_queue', 'karina_io_queue_lock', 'karina_io_migrated' ) as $karina_io_option ) {
		delete_option( $karina_io_option );
	}

	foreach ( array( '_karina_io', '_karina_io_queued', '_karina_io_failed', '_karina_io_skipped', '_karina_io_old_file', '_karina_io_redirects' ) as $karina_io_meta_key ) {
		delete_post_meta_by_key( $karina_io_meta_key );
	}
}

if ( is_multisite() ) {
	$karina_io_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $karina_io_site_ids as $karina_io_site_id ) {
		switch_to_blog( $karina_io_site_id );
		karina_io_uninstall_site();
		restore_current_blog();
	}
} else {
	karina_io_uninstall_site();
}
