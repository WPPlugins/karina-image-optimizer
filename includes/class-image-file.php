<?php
/**
 * Helpers for writing and inspecting image files.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the upload optimizer and the existing-media converter.
 *
 * @since 1.2.0
 */
final class Image_File {

	/**
	 * Largest file sent to the API, in bytes (20 MB, the API's own limit).
	 *
	 * @var int
	 */
	const MAX_FILE_SIZE = 20971520;

	/**
	 * Largest file sent to the API, after the `karina_io_max_file_size` filter.
	 *
	 * @since 1.2.0
	 *
	 * @return int
	 */
	public static function max_file_size() {
		/**
		 * Filters the largest file (in bytes) sent to the API.
		 *
		 * @since 1.0.0
		 *
		 * @param int $max_size Bytes. Default 20 MB, the API's own limit.
		 */
		return (int) apply_filters( 'karina_io_max_file_size', self::MAX_FILE_SIZE );
	}

	/**
	 * Whether the active image editor can write WebP (needed for sub-sizes).
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public static function server_supports_webp() {
		static $supported = null;

		if ( null === $supported ) {
			$supported = wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
		}

		return $supported;
	}

	/**
	 * Write optimized bytes to a temporary file in `$dir` and check that it is
	 * a valid image of the expected type. The caller moves the file into place
	 * or deletes it, so nothing is replaced until a good replacement exists.
	 *
	 * @since 1.2.0
	 *
	 * @param string $dir   Directory, with trailing slash.
	 * @param string $bytes Optimized file.
	 * @param int    $mode  File permissions.
	 * @param string $mime  Expected MIME type.
	 * @return string|WP_Error Temporary file path.
	 */
	public static function write_temp( $dir, $bytes, $mode, $mime ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$filesystem = Filesystem::direct();
		$temp       = wp_tempnam( 'karina-image-optimizer', $dir );

		if ( ! $temp || ! $filesystem->put_contents( $temp, $bytes, $mode ) ) {
			if ( $temp ) {
				wp_delete_file( $temp );
			}

			return new WP_Error( 'karina_io_write_failed', __( 'Could not write the optimized image to the uploads folder.', 'karina-image-optimizer' ) );
		}

		$info = wp_getimagesize( $temp );

		if ( ! $info || $mime !== $info['mime'] ) {
			wp_delete_file( $temp );

			return new WP_Error( 'karina_io_invalid_image', __( 'The optimized file returned by the API is not a valid image.', 'karina-image-optimizer' ) );
		}

		return $temp;
	}

	/**
	 * Permissions to give a file that replaces `$file`.
	 *
	 * @since 1.2.0
	 *
	 * @param string $file Existing file.
	 * @return int
	 */
	public static function mode_of( $file ) {
		$perms = file_exists( $file ) ? fileperms( $file ) : false;

		return $perms ? ( $perms & 0777 ) : 0644;
	}

	/**
	 * Whether the image is animated. WebP conversion keeps only the first
	 * frame, so animated GIF/WebP files are not converted.
	 *
	 * @since 1.2.0
	 *
	 * @param string $contents Image bytes.
	 * @param string $mime     MIME type.
	 * @return bool
	 */
	public static function is_animated( $contents, $mime ) {
		if ( 'image/gif' === $mime ) {
			// More than one Graphic Control Extension block means several frames.
			return substr_count( $contents, "\x00\x21\xF9\x04" ) > 1;
		}

		if ( 'image/webp' === $mime ) {
			// Extended format (VP8X) with the animation flag set.
			return 'VP8X' === substr( $contents, 12, 4 ) && 0 !== ( ord( substr( $contents, 20, 1 ) ) & 0x02 );
		}

		return false;
	}
}
