<?php
/**
 * One-time move of the data of "Imagepress", this plugin's former name.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Up to version 1.3, this plugin was distributed (outside WordPress.org) as
 * "Imagepress". This class moves that plugin's settings, statistics and
 * per-image data to the new names, once per site.
 *
 * Only the exact option and meta keys that Imagepress wrote are touched.
 *
 * @since 1.4.0
 */
final class Migration {

	/**
	 * Marks the migration as done on a site.
	 *
	 * @var string
	 */
	const DONE_OPTION = 'karina_io_migrated';

	/**
	 * Old option => new option. Copied only when the new one still holds its
	 * defaults, so nothing the user set up in this plugin is overwritten.
	 *
	 * @var array<string, string>
	 */
	const OPTIONS = array(
		'imagepress_settings' => Settings::OPTION,
		'imagepress_stats'    => Stats::OPTION,
	);

	/**
	 * Old post meta key => new post meta key.
	 *
	 * @var array<string, string>
	 */
	const META = array(
		'_imagepress'           => Optimizer::META_KEY,
		'_imagepress_failed'    => Queue::META_FAILED,
		'_imagepress_skipped'   => Queue::META_SKIPPED,
		'_imagepress_old_file'  => Legacy_Urls::META_OLD_FILE,
		'_imagepress_redirects' => Legacy_Urls::META_REDIRECTS,
	);

	/**
	 * Imagepress data that only made sense for its own (stopped) queue run.
	 *
	 * @var string[]
	 */
	const OBSOLETE_OPTIONS = array( 'imagepress_queue', 'imagepress_queue_lock' );

	/**
	 * Whether the old Imagepress plugin is loaded right now.
	 *
	 * @return bool
	 */
	public static function old_plugin_active() {
		// Defined by imagepress.php as soon as WordPress loads it.
		return defined( 'IMAGEPRESS_VERSION' ) && defined( 'IMAGEPRESS_BASENAME' );
	}

	/**
	 * Admin notice while Imagepress is still active: this plugin stays idle
	 * so images are not sent to the API twice.
	 *
	 * @return void
	 */
	public static function old_plugin_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Karina Image Optimizer is the new version of Imagepress. Deactivate and delete Imagepress: its settings and image data are then moved over automatically. Until then, Karina Image Optimizer does nothing.', 'karina-image-optimizer' ),
			esc_url( admin_url( 'plugins.php' ) ),
			esc_html__( 'Go to Plugins', 'karina-image-optimizer' )
		);
	}

	/**
	 * Run the migration on the current site unless it already ran, or wait
	 * while Imagepress itself is still active.
	 *
	 * @return void
	 */
	public static function maybe_run() {
		if ( get_option( self::DONE_OPTION ) || self::old_plugin_active() ) {
			return;
		}

		self::migrate_options();
		self::migrate_meta();

		foreach ( self::OBSOLETE_OPTIONS as $option ) {
			delete_option( $option );
		}

		delete_post_meta_by_key( '_imagepress_queued' );
		wp_clear_scheduled_hook( 'imagepress_process_queue' );

		update_option( self::DONE_OPTION, KARINA_IO_VERSION, false );
	}

	/**
	 * Copy the settings and statistics.
	 *
	 * @return void
	 */
	private static function migrate_options() {
		$defaults = array(
			Settings::OPTION => Settings::defaults(),
			Stats::OPTION    => Stats::defaults(),
		);

		foreach ( self::OPTIONS as $old => $new ) {
			$value = get_option( $old, null );

			// Imagepress always stored arrays; the settings must look like ours.
			if ( ! is_array( $value ) || ( Settings::OPTION === $new && ! isset( $value['endpoint'] ) ) ) {
				continue;
			}

			$current = get_option( $new, null );

			if ( null === $current || $current === $defaults[ $new ] ) {
				update_option( $new, array_merge( $defaults[ $new ], $value ), false );
			}

			delete_option( $old );
		}
	}

	/**
	 * Rename the per-image meta keys. An image that already has the new key
	 * keeps it; its old key is dropped.
	 *
	 * @return void
	 */
	private static function migrate_meta() {
		global $wpdb;

		$changed = false;

		foreach ( self::META as $old => $new ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time bulk rename; the meta cache is flushed below.
			$renamed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} AS old_meta
					LEFT JOIN {$wpdb->postmeta} AS new_meta ON new_meta.post_id = old_meta.post_id AND new_meta.meta_key = %s
					SET old_meta.meta_key = %s
					WHERE old_meta.meta_key = %s AND new_meta.meta_id IS NULL",
					$new,
					$new,
					$old
				)
			);
			// phpcs:enable

			$changed = $changed || $renamed > 0;

			delete_post_meta_by_key( $old );
		}

		if ( ! $changed ) {
			return;
		}

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		} else {
			wp_cache_flush();
		}
	}
}
