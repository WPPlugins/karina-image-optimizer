<?php
/**
 * Upload pipeline integration.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces freshly uploaded images with the optimized version returned by the
 * API — in their own format (default) or converted to WebP.
 *
 * Why `wp_handle_upload` and not `wp_generate_attachment_metadata`:
 * `wp_generate_attachment_metadata` runs AFTER every sub-size has been
 * generated from the original, so swapping the file there means deleting and
 * regenerating all thumbnails and patching `_wp_attached_file`, the post MIME
 * type and the GUID by hand. The `wp_handle_upload` filter runs after the file
 * is moved into uploads/ but BEFORE the attachment post exists. Returning the
 * optimized file (and, for WebP, the new path and `image/webp`) from it lets
 * core create the attachment, its metadata and all thumbnails from the
 * optimized file in the normal way. The same filter covers the media modal,
 * the block editor (REST), media_sideload_image() and WP-CLI imports.
 *
 * @since 1.0.0
 */
final class Optimizer {

	/**
	 * Post meta key holding the per-attachment result.
	 *
	 * @var string
	 */
	const META_KEY = '_karina_io';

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
	 * Counters.
	 *
	 * @var Stats
	 */
	private $stats;

	/**
	 * Results of this request's conversions, keyed by normalized file path,
	 * waiting for the attachment post to be created.
	 *
	 * @var array<string, array>
	 */
	private $pending = array();

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings Settings.
	 * @param Api_Client $client   API client.
	 * @param Stats      $stats    Counters.
	 */
	public function __construct( Settings $settings, Api_Client $client, Stats $stats ) {
		$this->settings = $settings;
		$this->client   = $client;
		$this->stats    = $stats;
	}

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_handle_upload', array( $this, 'handle_upload' ), 10, 2 );
		add_action( 'add_attachment', array( $this, 'store_result' ) );
	}

	/**
	 * `wp_handle_upload` filter callback.
	 *
	 * Any failure leaves the upload exactly as WordPress produced it: the
	 * optimization is best-effort and must never break the upload.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $upload  { file, url, type } of the uploaded file.
	 * @param string $context 'upload' or 'sideload'.
	 * @return array
	 */
	public function handle_upload( $upload, $context = 'upload' ) {
		if ( ! $this->should_optimize( $upload, $context ) ) {
			return $upload;
		}

		$filesystem = Filesystem::direct();
		$source     = $upload['file'];
		$contents   = $filesystem->get_contents( $source );
		$format     = $this->settings->output_format();

		// WebP conversion keeps only the first frame of an animation, so animated
		// files are only sent when their format is kept.
		if ( false === $contents || '' === $contents
			|| ( Settings::OUTPUT_WEBP === $format && Image_File::is_animated( $contents, $upload['type'] ) ) ) {
			return $upload;
		}

		$result = $this->client->optimize( $contents, wp_basename( $source ), $upload['type'], $format );

		if ( is_wp_error( $result ) ) {
			return $this->fail( $result, $upload );
		}

		$original_size  = strlen( $contents );
		$optimized_size = strlen( $result['body'] );

		unset( $contents );

		if ( $this->settings->get( 'skip_larger' ) && $optimized_size >= $original_size ) {
			$this->stats->record_skip();

			return $upload;
		}

		$replaced = $this->replace_file( $upload, $result['body'], $result['mime'] );

		if ( is_wp_error( $replaced ) ) {
			return $this->fail( $replaced, $upload );
		}

		$this->stats->record_success( $original_size, $optimized_size );

		$this->pending[ wp_normalize_path( $replaced['file'] ) ] = array(
			'original_mime'  => $upload['type'],
			'mime'           => $replaced['type'],
			'original_size'  => $original_size,
			'optimized_size' => $optimized_size,
			'time'           => time(),
		);

		/**
		 * Fires after an upload was replaced by its optimized version.
		 *
		 * @since 1.0.0
		 *
		 * @param array $replaced The new { file, url, type }.
		 * @param array $upload   The original { file, url, type }. When the format
		 *                        was kept it is the same path, now optimized;
		 *                        after a WebP conversion the file is deleted.
		 */
		do_action( 'karina_io_optimized', $replaced, $upload );

		return $replaced;
	}

	/**
	 * Save the conversion result on the attachment created from it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public function store_result( $attachment_id ) {
		if ( empty( $this->pending ) ) {
			return;
		}

		$file = get_attached_file( $attachment_id, true );
		$key  = $file ? wp_normalize_path( $file ) : '';

		if ( isset( $this->pending[ $key ] ) ) {
			update_post_meta( $attachment_id, self::META_KEY, $this->pending[ $key ] );
			unset( $this->pending[ $key ] );
		}
	}

	/**
	 * Decide whether an upload is sent to the API.
	 *
	 * @param mixed  $upload  Upload array.
	 * @param string $context 'upload' or 'sideload'.
	 * @return bool
	 */
	private function should_optimize( $upload, $context ) {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return false;
		}

		// optimizable_mime_types() leaves BMP out when the format is kept: BMP has
		// no compression to optimize, so it would only spend quota.
		if ( ! $this->settings->is_ready() || ! in_array( $upload['type'], $this->settings->optimizable_mime_types(), true ) ) {
			return false;
		}

		$size = is_readable( $upload['file'] ) ? (int) filesize( $upload['file'] ) : 0;

		// When converting, core must be able to create thumbnails from the WebP file.
		$should = $size > 0 && $size <= Image_File::max_file_size()
			&& ( ! $this->settings->converts_to_webp() || Image_File::server_supports_webp() )
			&& ( current_user_can( 'upload_files' ) || ( defined( 'WP_CLI' ) && WP_CLI ) );

		/**
		 * Filters whether an upload is optimized.
		 *
		 * By default only uploads by users who can `upload_files` (and WP-CLI)
		 * are processed, so files a plugin accepts from anonymous visitors do
		 * not spend API quota.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $should  Whether to optimize.
		 * @param array  $upload  { file, url, type }.
		 * @param string $context 'upload' or 'sideload'.
		 */
		return (bool) apply_filters( 'karina_io_should_optimize', $should, $upload, $context );
	}

	/**
	 * Swap the uploaded file for the optimized bytes.
	 *
	 * The new file is written to a temporary file next to the original and
	 * validated first, so nothing is replaced until a good replacement exists.
	 * Same format: the original is overwritten in place (same name and URL).
	 * WebP: the file becomes <name>.webp and the original is deleted.
	 *
	 * @param array  $upload { file, url, type }.
	 * @param string $bytes  Optimized file.
	 * @param string $mime   Its MIME type.
	 * @return array|WP_Error The new { file, url, type }.
	 */
	private function replace_file( array $upload, $bytes, $mime ) {
		$filesystem = Filesystem::direct();
		$source     = $upload['file'];
		$dir        = trailingslashit( dirname( $source ) );
		$temp       = Image_File::write_temp( $dir, $bytes, Image_File::mode_of( $source ), $mime );

		if ( is_wp_error( $temp ) ) {
			return $temp;
		}

		// Same format keeps its name; a conversion becomes <name>.webp.
		if ( $mime === $upload['type'] ) {
			$filename = wp_basename( $source );
		} else {
			$filename = wp_unique_filename( $dir, pathinfo( $source, PATHINFO_FILENAME ) . '.webp' );
		}

		$target = $dir . $filename;

		if ( ! $filesystem->move( $temp, $target, true ) ) {
			wp_delete_file( $temp );

			return new WP_Error( 'karina_io_move_failed', __( 'Could not move the optimized image into place.', 'karina-image-optimizer' ) );
		}

		// The original is never needed again: core will build every sub-size
		// from the optimized file.
		if ( $target !== $source ) {
			wp_delete_file( $source );
		}

		$url = $upload['url'];

		return array(
			'file' => $target,
			'url'  => substr( $url, 0, strrpos( $url, '/' ) + 1 ) . $filename,
			'type' => $mime,
		);
	}

	/**
	 * Record a failure and hand the untouched upload back.
	 *
	 * @param WP_Error $error  What went wrong.
	 * @param array    $upload Original upload.
	 * @return array
	 */
	private function fail( WP_Error $error, array $upload ) {
		$this->stats->record_failure( $error );

		/**
		 * Fires when an image could not be optimized. The upload continues
		 * with the original file.
		 *
		 * @since 1.0.0
		 *
		 * @param WP_Error $error  What went wrong.
		 * @param array    $upload { file, url, type }.
		 */
		do_action( 'karina_io_optimization_failed', $error, $upload );

		return $upload;
	}
}
