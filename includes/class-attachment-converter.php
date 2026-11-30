<?php
/**
 * Optimizes an attachment that is already in the Media Library.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The upload optimizer works before an attachment exists. Images uploaded
 * earlier already have sub-sizes, metadata and URLs in content, so they need
 * this separate path:
 *
 * - The best source is sent to the API: the unscaled original when WordPress
 *   made a "-scaled" copy, otherwise the attached file.
 * - Keep format: the source is overwritten in place and every sub-size is
 *   regenerated from it. File names, and so URLs, do not change.
 * - WebP: the result is saved as <name>.webp, all old files (original, scaled
 *   copy, sub-sizes, edit backups) are deleted, the attachment is pointed at
 *   the new file, sub-sizes are regenerated, and old URLs are rewritten in
 *   content and redirected (see Legacy_Urls).
 *
 * @since 1.2.0
 */
final class Attachment_Converter {

	/**
	 * Metadata keys added by core for companion files (WP 6.9+). They are not
	 * regenerated, so they are carried over to the new metadata.
	 *
	 * @var string[]
	 */
	const COMPANION_KEYS = array( 'source_image', 'animated_video', 'animated_video_poster' );

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $client;

	/**
	 * Old-URL handling.
	 *
	 * @var Legacy_Urls
	 */
	private $legacy_urls;

	/**
	 * Constructor.
	 *
	 * @param Settings    $settings    Settings.
	 * @param Api_Client  $client      API client.
	 * @param Legacy_Urls $legacy_urls Old-URL handling.
	 */
	public function __construct( Settings $settings, Api_Client $client, Legacy_Urls $legacy_urls ) {
		$this->settings    = $settings;
		$this->client      = $client;
		$this->legacy_urls = $legacy_urls;
	}

	/**
	 * Optimize one attachment.
	 *
	 * @since 1.2.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array|WP_Error {
	 *     @type string $status         'optimized' or 'skipped'.
	 *     @type string $reason         Skip reason (see Queue::skip_reasons()).
	 *     @type bool   $persist        Whether a skip is final for this image.
	 *     @type int    $original_size  Bytes before (optimized only).
	 *     @type int    $optimized_size Bytes after (optimized only).
	 * }
	 */
	public function convert( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$mime          = (string) get_post_mime_type( $attachment_id );

		// Not a format this mode handles: a setting, not a property of the image.
		if ( ! in_array( $mime, $this->settings->optimizable_mime_types(), true ) ) {
			return self::skipped( 'format', false );
		}

		$file     = get_attached_file( $attachment_id, true );
		$original = wp_get_original_image_path( $attachment_id, true );
		$source   = ( $original && is_readable( $original ) ) ? $original : $file;

		if ( ! $file || ! $source || ! is_readable( $source ) ) {
			return self::skipped( 'missing_file', true );
		}

		$size = (int) filesize( $source );

		if ( $size <= 0 ) {
			return self::skipped( 'missing_file', true );
		}

		if ( $size > Image_File::max_file_size() ) {
			return self::skipped( 'too_large', true );
		}

		// Some importers point several attachments at one file; changing it
		// would silently change the others too.
		if ( $this->shares_file( $attachment_id ) ) {
			return self::skipped( 'shared_file', true );
		}

		$contents = Filesystem::direct()->get_contents( $source );
		$format   = $this->settings->output_format();

		if ( false === $contents || '' === $contents ) {
			return self::skipped( 'missing_file', true );
		}

		if ( Settings::OUTPUT_WEBP === $format && Image_File::is_animated( $contents, $mime ) ) {
			return self::skipped( 'animated', true );
		}

		$result = $this->client->optimize( $contents, wp_basename( $source ), $mime, $format );

		unset( $contents );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$optimized_size = strlen( $result['body'] );

		if ( $this->settings->get( 'skip_larger' ) && $optimized_size >= $size ) {
			return self::skipped( 'not_smaller', true );
		}

		$done = $result['mime'] === $mime
			? $this->replace_in_place( $attachment_id, $source, $result['body'], $mime )
			: $this->convert_to_webp( $attachment_id, $file, $source, $result['body'] );

		if ( is_wp_error( $done ) ) {
			return $done;
		}

		update_post_meta(
			$attachment_id,
			Optimizer::META_KEY,
			array(
				'original_mime'  => $mime,
				'mime'           => $result['mime'],
				'original_size'  => $size,
				'optimized_size' => $optimized_size,
				'time'           => time(),
				'bulk'           => true,
			)
		);

		return array(
			'status'         => 'optimized',
			'original_size'  => $size,
			'optimized_size' => $optimized_size,
		);
	}

	/**
	 * Same format: overwrite the source and regenerate the sub-sizes.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $source        File that was optimized.
	 * @param string $bytes         Optimized file.
	 * @param string $mime          MIME type.
	 * @return true|WP_Error
	 */
	private function replace_in_place( $attachment_id, $source, $bytes, $mime ) {
		$temp = Image_File::write_temp( trailingslashit( dirname( $source ) ), $bytes, Image_File::mode_of( $source ), $mime );

		if ( is_wp_error( $temp ) ) {
			return $temp;
		}

		if ( ! Filesystem::direct()->move( $temp, $source, true ) ) {
			wp_delete_file( $temp );

			return new WP_Error( 'karina_io_move_failed', __( 'Could not move the optimized image into place.', 'karina-image-optimizer' ) );
		}

		$new_meta = $this->regenerate( $attachment_id, $source, wp_get_attachment_metadata( $attachment_id ) );

		return is_wp_error( $new_meta ) ? $new_meta : true;
	}

	/**
	 * Convert to WebP: new file name, regenerate, delete the old files, and
	 * fix links to the old files.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          Current attached file (may be "-scaled").
	 * @param string $source        File that was optimized.
	 * @param string $bytes         WebP bytes.
	 * @return true|WP_Error
	 */
	private function convert_to_webp( $attachment_id, $file, $source, $bytes ) {
		global $wpdb;

		$dir  = trailingslashit( dirname( $source ) );
		$temp = Image_File::write_temp( $dir, $bytes, Image_File::mode_of( $source ), 'image/webp' );

		if ( is_wp_error( $temp ) ) {
			return $temp;
		}

		$target = $dir . wp_unique_filename( $dir, pathinfo( $source, PATHINFO_FILENAME ) . '.webp' );

		// The new file gets a new name, so nothing is lost if this fails.
		if ( ! Filesystem::direct()->move( $temp, $target, false ) ) {
			wp_delete_file( $temp );

			return new WP_Error( 'karina_io_move_failed', __( 'Could not move the optimized image into place.', 'karina-image-optimizer' ) );
		}

		$old_meta = wp_get_attachment_metadata( $attachment_id );
		$old_meta = is_array( $old_meta ) ? $old_meta : array();
		$backups  = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$backups  = is_array( $backups ) ? $backups : array();
		$old      = self::relative_files( $file, $old_meta, $backups );

		update_attached_file( $attachment_id, $target );

		$uploads = wp_get_upload_dir();

		// wp_update_post() keeps the old GUID, so update both columns directly,
		// like core does when it sets an attachment GUID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The post cache is cleaned right after.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_mime_type' => 'image/webp',
				'guid'           => trailingslashit( $uploads['baseurl'] ) . _wp_relative_upload_path( $target ),
			),
			array( 'ID' => $attachment_id )
		);
		clean_post_cache( $attachment_id );

		// Build the new sub-sizes before deleting anything: if that fails, the old
		// files (still listed in the old metadata) keep every old URL working.
		// The new files end in .webp, so they cannot collide with the old ones.
		$new_meta = $this->regenerate( $attachment_id, $target, $old_meta );

		if ( is_wp_error( $new_meta ) ) {
			return $new_meta;
		}

		// Core's own routine removes the original, the scaled copy, every
		// sub-size and the edit backups. Companion files are kept.
		wp_delete_attachment_files( $attachment_id, array_diff_key( $old_meta, array_flip( self::COMPANION_KEYS ) ), $backups, $file );
		delete_post_meta( $attachment_id, '_wp_attachment_backup_sizes' );

		$map = self::url_map( $old, self::relative_files( get_attached_file( $attachment_id, true ), $new_meta, array() ) );

		$this->legacy_urls->remember( $attachment_id, $map );

		if ( $this->settings->get( 'update_links' ) ) {
			$this->legacy_urls->update_content( $map );
		}

		return true;
	}

	/**
	 * Rebuild the metadata and every sub-size from `$file`.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          Full-size source.
	 * @param mixed  $old_meta      Previous metadata (companion keys are kept).
	 * @return array|WP_Error New metadata.
	 */
	private function regenerate( $attachment_id, $file, $old_meta ) {
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$meta = wp_generate_attachment_metadata( $attachment_id, $file );

		if ( empty( $meta ) || ! is_array( $meta ) ) {
			return new WP_Error( 'karina_io_metadata_failed', __( 'The image was optimized, but WordPress could not rebuild its thumbnails. Regenerate them with a thumbnail plugin or WP-CLI.', 'karina-image-optimizer' ) );
		}

		foreach ( self::COMPANION_KEYS as $key ) {
			if ( is_array( $old_meta ) && isset( $old_meta[ $key ] ) && ! isset( $meta[ $key ] ) ) {
				$meta[ $key ] = $old_meta[ $key ];
			}
		}

		wp_update_attachment_metadata( $attachment_id, $meta );

		return $meta;
	}

	/**
	 * An attachment's files as paths relative to the uploads directory.
	 *
	 * @param string $file    Attached file (absolute).
	 * @param array  $meta    Attachment metadata.
	 * @param array  $backups `_wp_attachment_backup_sizes` value.
	 * @return array{file: string, original: string, sizes: array<string,string>, backups: string[]}
	 */
	private static function relative_files( $file, array $meta, array $backups ) {
		$main = _wp_relative_upload_path( $file );
		$dir  = dirname( $main );
		$dir  = '.' === $dir ? '' : trailingslashit( $dir );

		$files = array(
			'file'     => $main,
			'original' => empty( $meta['original_image'] ) ? '' : $dir . $meta['original_image'],
			'sizes'    => array(),
			'backups'  => array(),
		);

		foreach ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array() as $name => $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files['sizes'][ $name ] = $dir . $size['file'];
			}
		}

		foreach ( $backups as $backup ) {
			if ( ! empty( $backup['file'] ) ) {
				$files['backups'][] = $dir . $backup['file'];
			}
		}

		return $files;
	}

	/**
	 * Old relative path => new relative path, size by size. A size that no
	 * longer exists maps to the new full-size image.
	 *
	 * @param array $before relative_files() before.
	 * @param array $after  relative_files() after.
	 * @return array<string,string>
	 */
	private static function url_map( array $before, array $after ) {
		$full = '' !== $after['original'] ? $after['original'] : $after['file'];
		$map  = array( $before['file'] => $after['file'] );

		if ( '' !== $before['original'] ) {
			$map[ $before['original'] ] = $full;
		}

		foreach ( $before['sizes'] as $name => $path ) {
			$map[ $path ] = isset( $after['sizes'][ $name ] ) ? $after['sizes'][ $name ] : $full;
		}

		foreach ( $before['backups'] as $path ) {
			$map[ $path ] = $after['file'];
		}

		// Nothing to fix where the name did not change.
		return array_filter(
			$map,
			static function ( $to, $from ) {
				return $to !== $from;
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Whether another attachment uses the same file.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function shares_file( $attachment_id ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 2,
				'no_found_rows'  => true,
				'meta_key'       => '_wp_attached_file', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One indexed lookup per image, in the background.
				'meta_value'     => get_post_meta( $attachment_id, '_wp_attached_file', true ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			)
		);

		return count( array_diff( array_map( 'intval', $ids ), array( $attachment_id ) ) ) > 0;
	}

	/**
	 * A skip result.
	 *
	 * @param string $reason  Reason code.
	 * @param bool   $persist Whether the image should not be picked again.
	 * @return array
	 */
	private static function skipped( $reason, $persist ) {
		return array(
			'status'  => 'skipped',
			'reason'  => $reason,
			'persist' => $persist,
		);
	}
}
