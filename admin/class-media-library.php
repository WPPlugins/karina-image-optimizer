<?php
/**
 * Media Library integration (list view).
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer\Admin;

use Karina_Image_Optimizer\Optimizer;
use Karina_Image_Optimizer\Queue;
use Karina_Image_Optimizer\Settings;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * In Media > Library (list view):
 *
 * - An "karina-image-optimizer" column with the saving, or the queue state of the image.
 * - An "Optimize" row action and an "Optimize with Karina Image Optimizer" bulk action
 *   that add images to the background queue.
 *
 * @since 1.0.0
 */
final class Media_Library {

	/**
	 * Column key.
	 *
	 * @var string
	 */
	const COLUMN = 'karina-image-optimizer';

	/**
	 * Bulk action key.
	 *
	 * @var string
	 */
	const BULK_ACTION = 'karina_io_optimize';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Background queue.
	 *
	 * @var Queue
	 */
	private $queue;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Queue    $queue    Background queue.
	 */
	public function __construct( Settings $settings, Queue $queue ) {
		$this->settings = $settings;
		$this->queue    = $queue;
	}

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'manage_media_columns', array( $this, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-upload', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'queued_notice' ) );
	}

	/**
	 * Add the column.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $columns Columns.
	 * @return string[]
	 */
	public function add_column( $columns ) {
		$columns[ self::COLUMN ] = esc_html__( 'Karina Image Optimizer', 'karina-image-optimizer' );

		return $columns;
	}

	/**
	 * Render the column cell.
	 *
	 * @since 1.0.0
	 *
	 * @param string $column        Column key.
	 * @param int    $attachment_id Attachment ID.
	 * @return void
	 */
	public function render_column( $column, $attachment_id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$result = get_post_meta( $attachment_id, Optimizer::META_KEY, true );

		if ( ! is_array( $result ) || empty( $result['original_size'] ) ) {
			$this->render_state( $attachment_id );
			return;
		}

		$before  = (int) $result['original_size'];
		$after   = (int) $result['optimized_size'];
		$percent = $before > 0 ? round( ( 1 - $after / $before ) * 100, 1 ) : 0;
		$formats = Settings::formats();
		$from    = '';
		$to      = 'WebP'; // Results stored before 1.1.0 were always WebP.

		foreach ( $formats as $format ) {
			if ( isset( $result['original_mime'] ) && $format['mime'] === $result['original_mime'] ) {
				$from = $format['label'];
			}

			if ( isset( $result['mime'] ) && $format['mime'] === $result['mime'] ) {
				$to = $format['label'];
			}
		}

		printf(
			'<strong>%s</strong><br><span class="description">%s</span>',
			/* translators: %s: Percentage saved, e.g. 42.5. */
			esc_html( sprintf( __( '%s%% smaller', 'karina-image-optimizer' ), number_format_i18n( $percent, 1 ) ) ),
			esc_html(
				sprintf(
					/* translators: 1: Original format, 2: Original size, 3: Optimized format, 4: Optimized size. */
					__( '%1$s %2$s → %3$s %4$s', 'karina-image-optimizer' ),
					$from,
					size_format( $before, 1 ),
					$to,
					size_format( $after, 1 )
				)
			)
		);
	}

	/**
	 * Queue state of an image that is not optimized.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private function render_state( $attachment_id ) {
		$failed  = (string) get_post_meta( $attachment_id, Queue::META_FAILED, true );
		$skipped = (string) get_post_meta( $attachment_id, Queue::META_SKIPPED, true );
		$reasons = Queue::skip_reasons();

		if ( get_post_meta( $attachment_id, Queue::META_QUEUED, true ) ) {
			echo '<span class="description">' . esc_html__( 'Queued', 'karina-image-optimizer' ) . '</span>';
		} elseif ( '' !== $failed ) {
			printf(
				'<strong>%s</strong><br><span class="description">%s</span>',
				esc_html__( 'Failed', 'karina-image-optimizer' ),
				esc_html( $failed )
			);
		} elseif ( '' !== $skipped ) {
			printf(
				'<strong>%s</strong><br><span class="description">%s</span>',
				esc_html__( 'Skipped', 'karina-image-optimizer' ),
				esc_html( isset( $reasons[ $skipped ] ) ? $reasons[ $skipped ] : $skipped )
			);
		} else {
			echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not optimized', 'karina-image-optimizer' ) . '</span>';
		}
	}

	/**
	 * "Optimize" row action on images that can be queued.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $actions Row actions.
	 * @param WP_Post  $post    Attachment.
	 * @return string[]
	 */
	public function row_actions( $actions, $post ) {
		if ( ! $this->can_queue( $post->ID ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => Ajax::QUEUE_ITEM_ACTION,
					'id'     => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			Ajax::QUEUE_ITEM_ACTION . '_' . $post->ID
		);

		$actions['karina_io_optimize'] = sprintf(
			'<a href="%s" aria-label="%s">%s</a>',
			esc_url( $url ),
			/* translators: %s: Attachment title. */
			esc_attr( sprintf( __( 'Optimize “%s” with Karina Image Optimizer', 'karina-image-optimizer' ), _draft_or_post_title( $post ) ) ),
			esc_html__( 'Optimize', 'karina-image-optimizer' )
		);

		return $actions;
	}

	/**
	 * Add the bulk action.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $actions Bulk actions.
	 * @return string[]
	 */
	public function bulk_actions( $actions ) {
		if ( current_user_can( 'manage_options' ) ) {
			$actions[ self::BULK_ACTION ] = __( 'Optimize with Karina Image Optimizer', 'karina-image-optimizer' );
		}

		return $actions;
	}

	/**
	 * Handle the bulk action. Core has already checked the `bulk-media` nonce.
	 *
	 * @since 1.2.0
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action.
	 * @param int[]  $ids      Attachment IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect, $action, $ids ) {
		if ( self::BULK_ACTION !== $action || ! current_user_can( 'manage_options' ) ) {
			return $redirect;
		}

		$added = $this->queue->add( (array) $ids );

		return add_query_arg( 'karina_io_queued', $added, $redirect );
	}

	/**
	 * Result notice after queueing from the Media Library.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function queued_notice() {
		$screen = get_current_screen();

		// Read-only count set by our own redirect after a nonce-checked action.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $screen || 'upload' !== $screen->id || ! isset( $_GET['karina_io_queued'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$added = absint( wp_unslash( $_GET['karina_io_queued'] ) );

		if ( 0 === $added ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'No images were queued. They are already optimized or queued, or their format is not enabled in Karina Image Optimizer.', 'karina-image-optimizer' )
			);

			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: Number of images. */
					_n( '%s image was added to the Karina Image Optimizer queue.', '%s images were added to the Karina Image Optimizer queue.', $added, 'karina-image-optimizer' ),
					number_format_i18n( $added )
				)
			),
			esc_url( Settings_Page::url() . '#karina-io-bulk' ),
			esc_html__( 'View progress', 'karina-image-optimizer' )
		);
	}

	/**
	 * Whether an image can be queued: an optimizable format, not optimized or
	 * queued yet, and a user who may spend API quota.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function can_queue( $attachment_id ) {
		return current_user_can( 'manage_options' )
			&& in_array( get_post_mime_type( $attachment_id ), $this->settings->optimizable_mime_types(), true )
			&& ! get_post_meta( $attachment_id, Optimizer::META_KEY, true )
			&& ! get_post_meta( $attachment_id, Queue::META_QUEUED, true );
	}
}
