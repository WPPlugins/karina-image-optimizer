<?php
/**
 * Filesystem access for the uploads directory.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Filesystem_Direct;

defined( 'ABSPATH' ) || exit;

/**
 * Factory for a direct WP_Filesystem instance.
 *
 * Uploaded files have just been written by PHP itself, so the uploads
 * directory is writable by this process by definition; the direct method is
 * the correct one and never needs FTP/SSH credentials mid-upload.
 *
 * @since 1.0.0
 */
final class Filesystem {

	/**
	 * Shared instance.
	 *
	 * @var WP_Filesystem_Direct|null
	 */
	private static $instance = null;

	/**
	 * The direct filesystem.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function direct() {
		if ( null === self::$instance ) {
			if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			}

			self::$instance = new WP_Filesystem_Direct( null );
		}

		return self::$instance;
	}
}
