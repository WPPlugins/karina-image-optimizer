<?php
/**
 * Keeps old image URLs working after an existing image is converted to WebP.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Converting an existing image renames its files (photo.jpg → photo.webp), so
 * links that already point at the old files would break. This class:
 *
 * 1. rewrites those links in post content and excerpts (optional), and
 * 2. answers requests for an old file with a 301 to its replacement, whenever
 *    the request reaches WordPress (the default .htaccess and the usual nginx
 *    `try_files ... /index.php` rule send missing files to WordPress).
 *
 * Paths are stored relative to the uploads directory, e.g. "2024/05/photo.jpg".
 *
 * @since 1.2.0
 */
final class Legacy_Urls {

	/**
	 * Post meta: one row per replaced file (relative path), for lookups.
	 *
	 * @var string
	 */
	const META_OLD_FILE = '_karina_io_old_file';

	/**
	 * Post meta: map of old relative path => new relative path.
	 *
	 * @var string
	 */
	const META_REDIRECTS = '_karina_io_redirects';

	/**
	 * Register hooks.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 1 );
	}

	/**
	 * Remember which files an attachment's files replaced.
	 *
	 * @since 1.2.0
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string,string> $map           Old relative path => new relative path.
	 * @return void
	 */
	public function remember( $attachment_id, array $map ) {
		if ( empty( $map ) ) {
			return;
		}

		$known = get_post_meta( $attachment_id, self::META_REDIRECTS, true );
		$known = is_array( $known ) ? $known : array();

		foreach ( $map as $old => $new ) {
			if ( ! isset( $known[ $old ] ) ) {
				add_post_meta( $attachment_id, self::META_OLD_FILE, $old );
			}

			$known[ $old ] = $new;
		}

		update_post_meta( $attachment_id, self::META_REDIRECTS, $known );
	}

	/**
	 * Replace links to the old files in post content and excerpts.
	 *
	 * Matches on the uploads URL path (e.g. "/wp-content/uploads/2024/05/x.jpg"),
	 * so absolute, protocol-relative and root-relative URLs are all updated.
	 * Rows are written with $wpdb directly: the change is a pure URL swap, so it
	 * must not create revisions, bump modified dates or run save hooks.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string,string> $map Old relative path => new relative path.
	 * @return int Number of posts updated.
	 */
	public function update_content( array $map ) {
		global $wpdb;

		if ( empty( $map ) ) {
			return 0;
		}

		$base  = self::uploads_path();
		$pairs = array();

		foreach ( $map as $old => $new ) {
			$pairs[ $base . $old ] = $base . $new;
		}

		// Every old file of one attachment shares a prefix ("…/2024/05/photo"), so a
		// single LIKE finds all candidate posts; strtr() then swaps exact paths.
		$like = '%' . $wpdb->esc_like( self::common_prefix( array_keys( $pairs ) ) ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off content migration; results must not be cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_type <> 'revision' AND ( post_content LIKE %s OR post_excerpt LIKE %s )",
				$like,
				$like
			)
		);

		$updated = 0;

		foreach ( (array) $rows as $row ) {
			$content = strtr( $row->post_content, $pairs );
			$excerpt = strtr( $row->post_excerpt, $pairs );

			if ( $content === $row->post_content && $excerpt === $row->post_excerpt ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See the method comment; the cache is cleaned right after.
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_content' => $content,
					'post_excerpt' => $excerpt,
				),
				array( 'ID' => (int) $row->ID )
			);

			clean_post_cache( (int) $row->ID );
			++$updated;
		}

		return $updated;
	}

	/**
	 * `template_redirect`: send requests for a replaced file to its replacement.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function maybe_redirect() {
		if ( ! is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		$path = rawurldecode( $path );
		$base = self::uploads_path();

		if ( 0 !== strpos( $path, $base ) || ! preg_match( '/\.(jpe?g|png|gif|bmp)$/i', $path ) ) {
			return;
		}

		$relative = substr( $path, strlen( $base ) );

		$ids = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_key'         => self::META_OLD_FILE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only runs on 404s under the uploads path.
				'meta_value'       => $relative, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			)
		);

		if ( empty( $ids ) ) {
			return;
		}

		$map = get_post_meta( (int) $ids[0], self::META_REDIRECTS, true );

		if ( ! is_array( $map ) || empty( $map[ $relative ] ) ) {
			return;
		}

		$uploads = wp_get_upload_dir();
		$target  = trailingslashit( $uploads['baseurl'] ) . $map[ $relative ];
		$host    = wp_parse_url( $uploads['baseurl'], PHP_URL_HOST );

		// The uploads URL may live on a CDN host; allow exactly that host.
		if ( $host ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( $hosts ) use ( $host ) {
					$hosts[] = $host;

					return $hosts;
				}
			);
		}

		wp_safe_redirect( $target, 301, 'Karina Image Optimizer' );
		exit;
	}

	/**
	 * Path part of the uploads URL, with a trailing slash ("/wp-content/uploads/").
	 *
	 * @return string
	 */
	private static function uploads_path() {
		$uploads = wp_get_upload_dir();

		return trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
	}

	/**
	 * Longest common prefix of a list of strings.
	 *
	 * @param string[] $strings Strings.
	 * @return string
	 */
	private static function common_prefix( array $strings ) {
		$prefix = (string) array_shift( $strings );

		foreach ( $strings as $string ) {
			while ( '' !== $prefix && 0 !== strpos( $string, $prefix ) ) {
				$prefix = substr( $prefix, 0, -1 );
			}
		}

		return $prefix;
	}
}
