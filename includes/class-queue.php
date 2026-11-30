<?php
/**
 * Background queue for optimizing images already in the Media Library.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Error;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Two ways into the queue:
 *
 * - "All": every image that was never optimized. Nothing is materialized; the
 *   worker asks the database for the next eligible image each time, so a
 *   library of any size is queued instantly.
 * - "Selected": attachments flagged with `_karina_io_queued` (Media Library
 *   bulk action / row action). These always go first.
 *
 * "All" can be narrowed to featured images only (TARGET_FEATURED): images set
 * as the featured image of posts and/or products. Those are linked by
 * attachment ID, so themes and WooCommerce follow a WebP conversion on their
 * own — the safest images to convert.
 *
 * Work happens in a WP-Cron event every minute (a time-boxed batch) and, while
 * the settings page is open, one image per AJAX tick. A lock row keeps the two
 * from processing at the same time.
 *
 * Errors that are about the account rather than the image (bad key, quota,
 * redirect) put the image back and pause the queue, so a dead API does not
 * mark the whole library as failed. Transient errors (network, timeouts, 5xx
 * such as a CDN's 502) are retried with a delay; an image that keeps failing
 * is marked failed so it cannot block the run, and only when several images
 * in a row fail that way is the queue paused (with those images put back).
 *
 * @since 1.2.0
 */
final class Queue {

	/**
	 * Cron hook.
	 *
	 * @var string
	 */
	const HOOK = 'karina_io_process_queue';

	/**
	 * Cron schedule name.
	 *
	 * @var string
	 */
	const INTERVAL = 'karina_io_every_minute';

	/**
	 * Option holding the run state.
	 *
	 * @var string
	 */
	const OPTION = 'karina_io_queue';

	/**
	 * Option row used as a lock.
	 *
	 * @var string
	 */
	const LOCK = 'karina_io_queue_lock';

	/**
	 * Post meta flag: explicitly queued.
	 *
	 * @var string
	 */
	const META_QUEUED = '_karina_io_queued';

	/**
	 * Post meta: last error message (retried on the next "optimize all").
	 *
	 * @var string
	 */
	const META_FAILED = '_karina_io_failed';

	/**
	 * Post meta: final skip reason (never picked by "optimize all" again).
	 *
	 * @var string
	 */
	const META_SKIPPED = '_karina_io_skipped';

	const STATUS_IDLE    = 'idle';
	const STATUS_RUNNING = 'running';
	const STATUS_PAUSED  = 'paused';
	const STATUS_DONE    = 'done';

	const SCOPE_ALL      = 'all';
	const SCOPE_SELECTED = 'selected';

	const TARGET_ALL      = 'all';
	const TARGET_FEATURED = 'featured';

	/**
	 * Tries per image when the API fails transiently (5xx, timeout).
	 *
	 * @var int
	 */
	const RETRY_ATTEMPTS = 3;

	/**
	 * Wait before a retry, in seconds; multiplied by the attempt number.
	 *
	 * @var int
	 */
	const RETRY_DELAY = 30;

	/**
	 * Images in a row given up on transient errors before the queue pauses.
	 *
	 * @var int
	 */
	const MAX_STRIKES = 3;

	/**
	 * Featured-image attachment IDs per post-type list, for this request.
	 *
	 * @var array<string, int[]>
	 */
	private $featured_cache = array();

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Converter.
	 *
	 * @var Attachment_Converter
	 */
	private $converter;

	/**
	 * Counters.
	 *
	 * @var Stats
	 */
	private $stats;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings  Settings.
	 * @param Attachment_Converter $converter Converter.
	 * @param Stats                $stats     Counters.
	 */
	public function __construct( Settings $settings, Attachment_Converter $converter, Stats $stats ) {
		$this->settings  = $settings;
		$this->converter = $converter;
		$this->stats     = $stats;
	}

	/**
	 * Register hooks.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'cron_schedules', array( $this, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- A one-minute worker that only runs while the queue is active.
		add_action( self::HOOK, array( $this, 'run_cron' ) );
	}

	/**
	 * Add the one-minute schedule.
	 *
	 * @since 1.2.0
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function add_schedule( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Karina Image Optimizer queue)', 'karina-image-optimizer' ),
		);

		return $schedules;
	}

	/**
	 * Pause a running queue and remove its cron event (plugin deactivation).
	 * Resuming from the settings page schedules it again.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function suspend() {
		self::unschedule();

		$state = get_option( self::OPTION );

		if ( is_array( $state ) && isset( $state['status'] ) && self::STATUS_RUNNING === $state['status'] ) {
			$state['status']  = self::STATUS_PAUSED;
			$state['message'] = __( 'Paused because the plugin was deactivated.', 'karina-image-optimizer' );

			update_option( self::OPTION, $state, false );
		}
	}

	/**
	 * Cron callback: work for a limited time.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function run_cron() {
		/**
		 * Filters how long one cron run keeps starting new images, in seconds.
		 *
		 * @since 1.2.0
		 *
		 * @param int $seconds Default 20.
		 */
		$this->process( (int) apply_filters( 'karina_io_queue_time_budget', 20 ) );
	}

	/**
	 * Default run state.
	 *
	 * @since 1.2.0
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'status'      => self::STATUS_IDLE,
			'scope'       => self::SCOPE_SELECTED,
			'target'      => self::TARGET_ALL,
			'post_types'  => array(),
			'total'       => 0,
			'optimized'   => 0,
			'skipped'     => 0,
			'failed'      => 0,
			'saved'       => 0,
			'started'     => 0,
			'finished'    => 0,
			'message'     => '',
			'retry_id'    => 0,
			'retry_count' => 0,
			'retry_at'    => 0,
			'strikes'     => array(),
		);
	}

	/**
	 * Current run state, read fresh from the database.
	 *
	 * @since 1.2.0
	 *
	 * @return array
	 */
	public function state() {
		wp_cache_delete( self::OPTION, 'options' );

		$stored = get_option( self::OPTION, array() );

		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	/**
	 * Labels for skip reasons.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, string>
	 */
	public static function skip_reasons() {
		return array(
			'format'       => __( 'Format not enabled', 'karina-image-optimizer' ),
			'missing_file' => __( 'File missing', 'karina-image-optimizer' ),
			'too_large'    => __( 'Larger than the API limit', 'karina-image-optimizer' ),
			'shared_file'  => __( 'File shared with another attachment', 'karina-image-optimizer' ),
			'animated'     => __( 'Animated (not converted to WebP)', 'karina-image-optimizer' ),
			'not_smaller'  => __( 'Already optimal', 'karina-image-optimizer' ),
		);
	}

	/**
	 * Why the queue cannot run right now, or '' when it can.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function blocking_problem() {
		if ( ! $this->settings->has_credentials() ) {
			return __( 'Add the API endpoint and key first.', 'karina-image-optimizer' );
		}

		if ( $this->settings->converts_to_webp() && ! Image_File::server_supports_webp() ) {
			return __( 'Your server cannot create WebP thumbnails. Keep the original format, or ask your host to enable WebP in GD or Imagick.', 'karina-image-optimizer' );
		}

		if ( empty( $this->settings->optimizable_mime_types() ) ) {
			return __( 'No image format is enabled.', 'karina-image-optimizer' );
		}

		return '';
	}

	/**
	 * Post types whose featured images can be optimized on their own, as
	 * slug => label. "product" only exists with WooCommerce.
	 *
	 * @since 1.3.0
	 *
	 * @return array<string, string>
	 */
	public static function featured_post_types() {
		$types = array( 'post' => __( 'Posts', 'karina-image-optimizer' ) );

		if ( post_type_exists( 'product' ) ) {
			$types['product'] = __( 'Products', 'karina-image-optimizer' );
		}

		/**
		 * Filters the post types offered for "featured images only".
		 *
		 * @since 1.3.0
		 *
		 * @param array<string, string> $types Post type slug => label.
		 */
		return (array) apply_filters( 'karina_io_featured_post_types', $types );
	}

	/**
	 * Start optimizing every image that was never optimized — or, with
	 * TARGET_FEATURED, only the featured images of `$post_types`. Images that
	 * failed before are retried; images skipped for good are not.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added `$target` and `$post_types`.
	 *
	 * @param string   $target     TARGET_ALL or TARGET_FEATURED.
	 * @param string[] $post_types Post types whose featured images are processed (TARGET_FEATURED).
	 * @return int Number of images in the run.
	 */
	public function start_all( $target = self::TARGET_ALL, array $post_types = array() ) {
		$target     = self::TARGET_FEATURED === $target ? self::TARGET_FEATURED : self::TARGET_ALL;
		$post_types = self::TARGET_FEATURED === $target
			? array_values( array_intersect( array_keys( self::featured_post_types() ), $post_types ) )
			: array();

		if ( self::TARGET_FEATURED === $target && empty( $post_types ) ) {
			return 0;
		}

		delete_post_meta_by_key( self::META_FAILED );

		$total = $this->eligible_count( $target, $post_types ) + $this->selected_count();

		if ( 0 === $total ) {
			return 0;
		}

		$this->save(
			array_merge(
				self::defaults(),
				array(
					'status'     => self::STATUS_RUNNING,
					'scope'      => self::SCOPE_ALL,
					'target'     => $target,
					'post_types' => $post_types,
					'total'      => $total,
					'started'    => time(),
				)
			)
		);

		$this->schedule();

		return $total;
	}

	/**
	 * Queue specific attachments (bulk / row action). Previous failures and
	 * skips of these images are cleared: an explicit request means "try again".
	 *
	 * @since 1.2.0
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return int Number of images added.
	 */
	public function add( array $ids ) {
		$mimes = $this->settings->optimizable_mime_types();
		$added = 0;

		foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
			if ( ! $id || 'attachment' !== get_post_type( $id ) || ! in_array( get_post_mime_type( $id ), $mimes, true ) ) {
				continue;
			}

			if ( get_post_meta( $id, Optimizer::META_KEY, true ) || get_post_meta( $id, self::META_QUEUED, true ) ) {
				continue;
			}

			delete_post_meta( $id, self::META_FAILED );
			delete_post_meta( $id, self::META_SKIPPED );
			add_post_meta( $id, self::META_QUEUED, time(), true );
			++$added;
		}

		if ( 0 === $added ) {
			return 0;
		}

		$state = $this->state();

		if ( in_array( $state['status'], array( self::STATUS_RUNNING, self::STATUS_PAUSED ), true ) ) {
			$state['total'] += $added;
		} else {
			$state = array_merge(
				self::defaults(),
				array(
					'status'  => self::STATUS_RUNNING,
					'scope'   => self::SCOPE_SELECTED,
					'total'   => $added,
					'started' => time(),
				)
			);
		}

		$this->save( $state );

		if ( self::STATUS_RUNNING === $state['status'] ) {
			$this->schedule();
		}

		return $added;
	}

	/**
	 * Pause the run.
	 *
	 * @since 1.2.0
	 *
	 * @param string $message Why (shown on the settings page).
	 * @return void
	 */
	public function pause( $message = '' ) {
		$state = $this->state();

		if ( self::STATUS_RUNNING !== $state['status'] ) {
			return;
		}

		$state['status']  = self::STATUS_PAUSED;
		$state['message'] = $message;

		$this->save( $state );
		self::unschedule();
	}

	/**
	 * Resume a paused run.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function resume() {
		$state = $this->state();

		if ( self::STATUS_PAUSED !== $state['status'] ) {
			return;
		}

		// An explicit resume retries right away, with a fresh set of attempts.
		$state            = self::clear_retry( $state );
		$state['status']  = self::STATUS_RUNNING;
		$state['message'] = '';

		$this->save( $state );
		$this->schedule();
	}

	/**
	 * Stop the run and empty the queue. Images already optimized stay optimized.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function cancel() {
		delete_post_meta_by_key( self::META_QUEUED );
		self::unschedule();

		$state             = $this->state();
		$state['status']   = self::STATUS_IDLE;
		$state['finished'] = time();
		$state['message']  = '';

		$this->save( $state );
	}

	/**
	 * Run state plus live counts, for the settings page and the AJAX tick.
	 *
	 * @since 1.2.0
	 *
	 * @return array
	 */
	public function snapshot() {
		$state     = $this->state();
		$active    = in_array( $state['status'], array( self::STATUS_RUNNING, self::STATUS_PAUSED ), true );
		$remaining = $active ? $this->selected_count() + ( self::SCOPE_ALL === $state['scope'] ? $this->eligible_count( $state['target'], (array) $state['post_types'] ) : 0 ) : 0;
		$processed = (int) $state['optimized'] + (int) $state['skipped'] + (int) $state['failed'];
		$total     = max( (int) $state['total'], $processed + $remaining );

		return array_merge(
			$state,
			array(
				'processed' => $processed,
				'remaining' => $remaining,
				'total'     => $total,
				'percent'   => $total > 0 ? (int) floor( $processed / $total * 100 ) : 0,
			)
		);
	}

	/**
	 * Number of images "optimize all" would process.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added `$target` and `$post_types`.
	 *
	 * @param string   $target     TARGET_ALL or TARGET_FEATURED.
	 * @param string[] $post_types Post types (TARGET_FEATURED).
	 * @return int
	 */
	public function eligible_count( $target = self::TARGET_ALL, array $post_types = array() ) {
		return $this->count( $this->eligible_args( $target, $post_types ) );
	}

	/**
	 * Number of explicitly queued images.
	 *
	 * @since 1.2.0
	 *
	 * @return int
	 */
	public function selected_count() {
		return $this->count( $this->selected_args() );
	}

	/**
	 * Recently failed attachments.
	 *
	 * @since 1.2.0
	 *
	 * @param int $limit How many.
	 * @return array<int, array{id: int, message: string}>
	 */
	public function recent_failures( $limit = 5 ) {
		$query = new WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'fields'                 => 'ids',
				'posts_per_page'         => $limit,
				'no_found_rows'          => true,
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'update_post_term_cache' => false,
				'meta_key'               => self::META_FAILED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin screen only.
			)
		);

		$failures = array();

		foreach ( $query->posts as $id ) {
			$failures[] = array(
				'id'      => (int) $id,
				'message' => (string) get_post_meta( $id, self::META_FAILED, true ),
			);
		}

		return $failures;
	}

	/**
	 * Process images until `$seconds` have passed (at least one image), or
	 * `$max_items` images are done.
	 *
	 * @since 1.2.0
	 *
	 * @param int $seconds   Time budget for starting new images.
	 * @param int $max_items Stop after this many (0 = no limit).
	 * @return int Images processed.
	 */
	public function process( $seconds, $max_items = 0 ) {
		$state = $this->state();

		if ( self::STATUS_RUNNING !== $state['status'] || (int) $state['retry_at'] > time() || ! $this->lock() ) {
			return 0;
		}

		wp_raise_memory_limit( 'image' );

		$started = microtime( true );
		$count   = 0;

		try {
			while ( true ) {
				$state = $this->state();

				// Paused or cancelled from another request meanwhile.
				if ( self::STATUS_RUNNING !== $state['status'] ) {
					break;
				}

				// Waiting before retrying after a transient API error.
				if ( (int) $state['retry_at'] > time() ) {
					break;
				}

				$problem = $this->blocking_problem();

				if ( '' !== $problem ) {
					$this->pause( $problem );
					break;
				}

				$id = $this->next_id( $state );

				if ( ! $id ) {
					$state['status']   = self::STATUS_DONE;
					$state['finished'] = time();
					$this->save( $state );
					self::unschedule();
					break;
				}

				delete_post_meta( $id, self::META_QUEUED );

				$this->record( $id, $this->converter->convert( $id ) );
				++$count;

				if ( ( $max_items && $count >= $max_items ) || microtime( true ) - $started >= $seconds ) {
					break;
				}
			}
		} finally {
			$this->unlock();
		}

		return $count;
	}

	/**
	 * Store the outcome of one image and update the run counters.
	 *
	 * @param int            $id     Attachment ID.
	 * @param array|WP_Error $result Converter result.
	 * @return void
	 */
	private function record( $id, $result ) {
		$state = $this->state();

		if ( is_wp_error( $result ) ) {
			$this->stats->record_failure( $result );

			// Cancelled while this image was in flight: do not put it back.
			if ( ! in_array( $state['status'], array( self::STATUS_RUNNING, self::STATUS_PAUSED ), true )
				&& ( self::is_service_error( $result ) || self::is_transient_error( $result ) ) ) {
				return;
			}

			if ( self::is_service_error( $result ) ) {
				// Not this image's fault: put it back and stop.
				add_post_meta( $id, self::META_QUEUED, time(), true );
				$this->pause( $result->get_error_message() );

				return;
			}

			if ( self::is_transient_error( $result ) ) {
				$this->retry_later( $id, $result, $state );

				return;
			}

			update_post_meta( $id, self::META_FAILED, $result->get_error_message() );
			++$state['failed'];
		} elseif ( 'skipped' === $result['status'] ) {
			if ( ! empty( $result['persist'] ) ) {
				update_post_meta( $id, self::META_SKIPPED, $result['reason'] );
			}

			if ( 'not_smaller' === $result['reason'] ) {
				$this->stats->record_skip();
			}

			++$state['skipped'];
		} else {
			delete_post_meta( $id, self::META_FAILED );
			delete_post_meta( $id, self::META_SKIPPED );
			$this->stats->record_success( $result['original_size'], $result['optimized_size'] );

			++$state['optimized'];
			$state['saved'] += max( 0, (int) $result['original_size'] - (int) $result['optimized_size'] );
		}

		// The API answered for this image: any retry streak is over.
		$this->save( self::clear_retry( $state ) );
	}

	/**
	 * Handle a transient API error: put the image back and wait, or, after
	 * RETRY_ATTEMPTS tries, mark it failed and move on. MAX_STRIKES images in
	 * a row failing like that means the API is down rather than the images, so
	 * they are put back and the queue pauses.
	 *
	 * @param int      $id    Attachment ID.
	 * @param WP_Error $error Error.
	 * @param array    $state Run state.
	 * @return void
	 */
	private function retry_later( $id, WP_Error $error, array $state ) {
		$attempt = (int) $state['retry_id'] === (int) $id ? (int) $state['retry_count'] + 1 : 1;

		if ( $attempt < self::RETRY_ATTEMPTS ) {
			add_post_meta( $id, self::META_QUEUED, time(), true );

			$delay = self::RETRY_DELAY * $attempt;

			$state['retry_id']    = (int) $id;
			$state['retry_count'] = $attempt;
			$state['retry_at']    = time() + $delay;
			$state['message']     = sprintf(
				/* translators: 1: Error message, 2: Seconds, 3: Attempt number, 4: Number of attempts. */
				__( '%1$s Retrying in %2$d seconds (attempt %3$d of %4$d).', 'karina-image-optimizer' ),
				$error->get_error_message(),
				$delay,
				$attempt + 1,
				self::RETRY_ATTEMPTS
			);

			$this->save( $state );

			return;
		}

		update_post_meta(
			$id,
			self::META_FAILED,
			sprintf(
				/* translators: 1: Error message, 2: Number of attempts. */
				__( '%1$s (failed %2$d times)', 'karina-image-optimizer' ),
				$error->get_error_message(),
				self::RETRY_ATTEMPTS
			)
		);
		++$state['failed'];

		$strikes   = array_map( 'intval', (array) $state['strikes'] );
		$strikes[] = (int) $id;
		$state     = self::clear_retry( $state );

		if ( count( $strikes ) < self::MAX_STRIKES ) {
			$state['strikes'] = $strikes;
			$this->save( $state );

			return;
		}

		foreach ( $strikes as $struck ) {
			delete_post_meta( $struck, self::META_FAILED );
			add_post_meta( $struck, self::META_QUEUED, time(), true );
		}

		$state['failed'] = max( 0, (int) $state['failed'] - count( $strikes ) );
		$this->save( $state );

		$this->pause(
			sprintf(
				/* translators: %s: Error message. */
				__( '%s The API kept failing, so the queue stopped. Resume to try again.', 'karina-image-optimizer' ),
				$error->get_error_message()
			)
		);
	}

	/**
	 * Forget any pending retry and strike streak.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function clear_retry( array $state ) {
		$state['retry_id']    = 0;
		$state['retry_count'] = 0;
		$state['retry_at']    = 0;
		$state['strikes']     = array();

		if ( self::STATUS_RUNNING === $state['status'] ) {
			$state['message'] = '';
		}

		return $state;
	}

	/**
	 * HTTP status carried by an API error, or 0.
	 *
	 * @param WP_Error $error Error.
	 * @return int
	 */
	private static function error_status( WP_Error $error ) {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Whether an error is about the account or setup (pause now) rather than
	 * the image: bad key, quota, redirect, missing settings.
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private static function is_service_error( WP_Error $error ) {
		if ( 'karina_io_not_configured' === $error->get_error_code() ) {
			return true;
		}

		$status = self::error_status( $error );

		return in_array( $status, array( 401, 402, 403, 429 ), true ) || ( $status >= 300 && $status < 400 );
	}

	/**
	 * Whether an error may go away on its own (retry later): the API could
	 * not be reached or timed out, or answered with a 5xx (e.g. a CDN's 502
	 * when the server was briefly overloaded).
	 *
	 * @param WP_Error $error Error.
	 * @return bool
	 */
	private static function is_transient_error( WP_Error $error ) {
		return 'karina_io_http_error' === $error->get_error_code() || self::error_status( $error ) >= 500;
	}

	/**
	 * Next attachment to process: selected images first, then (scope "all")
	 * the oldest never-optimized image of the run's target.
	 *
	 * @param array $state Run state.
	 * @return int 0 when the queue is empty.
	 */
	private function next_id( array $state ) {
		$ids = $this->query_ids( $this->selected_args() );

		if ( empty( $ids ) && self::SCOPE_ALL === $state['scope'] ) {
			$ids = $this->query_ids( $this->eligible_args( $state['target'], (array) $state['post_types'] ) );
		}

		return empty( $ids ) ? 0 : (int) $ids[0];
	}

	/**
	 * Query for explicitly queued attachments.
	 *
	 * @return array
	 */
	private function selected_args() {
		return array(
			'meta_key' => self::META_QUEUED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed key lookup.
		);
	}

	/**
	 * Query for never-optimized images in an optimizable format.
	 *
	 * @param string   $target     TARGET_ALL or TARGET_FEATURED.
	 * @param string[] $post_types Post types (TARGET_FEATURED).
	 * @return array
	 */
	private function eligible_args( $target = self::TARGET_ALL, array $post_types = array() ) {
		$mimes = $this->settings->optimizable_mime_types();
		$args  = array();

		if ( self::TARGET_FEATURED === $target ) {
			$ids = $this->featured_ids( $post_types );

			// An empty list would mean "no restriction" to WP_Query.
			$args['post__in'] = empty( $ids ) ? array( 0 ) : $ids;
		}

		return $args + array(
			// An empty list would mean "any type" to WP_Query.
			'post_mime_type' => empty( $mimes ) ? array( 'karina-io/none' ) : $mimes,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Background work and admin counts only.
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => Optimizer::META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::META_SKIPPED,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::META_FAILED,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::META_QUEUED,
					'compare' => 'NOT EXISTS',
				),
			),
		);
	}

	/**
	 * Attachment IDs used as the featured image of a post of `$post_types`
	 * (WooCommerce product variations count as products). Trashed posts and
	 * auto-drafts are ignored.
	 *
	 * @param string[] $post_types Post types.
	 * @return int[]
	 */
	private function featured_ids( array $post_types ) {
		$types = array_values( array_intersect( array_keys( self::featured_post_types() ), $post_types ) );

		if ( in_array( 'product', $types, true ) ) {
			$types[] = 'product_variation';
		}

		if ( empty( $types ) ) {
			return array();
		}

		$key = implode( ',', $types );

		if ( ! isset( $this->featured_cache[ $key ] ) ) {
			global $wpdb;

			$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One DISTINCT lookup per request; $placeholders is a list of %s built above.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_thumbnail_id' AND p.post_type IN ( {$placeholders} ) AND p.post_status NOT IN ( 'trash', 'auto-draft' )",
					$types
				)
			);
			// phpcs:enable

			$this->featured_cache[ $key ] = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		}

		return $this->featured_cache[ $key ];
	}

	/**
	 * Run an attachment query and return the first IDs, oldest first.
	 *
	 * @param array $args Query args.
	 * @return int[]
	 */
	private function query_ids( array $args ) {
		$query = new WP_Query( array_merge( $this->base_args(), $args, array( 'posts_per_page' => 1 ) ) );

		return array_map( 'intval', $query->posts );
	}

	/**
	 * Count an attachment query.
	 *
	 * @param array $args Query args.
	 * @return int
	 */
	private function count( array $args ) {
		$query = new WP_Query(
			array_merge(
				$this->base_args(),
				$args,
				array(
					'posts_per_page' => 1,
					'no_found_rows'  => false,
				)
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Shared query args.
	 *
	 * @return array
	 */
	private function base_args() {
		return array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'cache_results'          => false,
		);
	}

	/**
	 * Save the run state (never autoloaded).
	 *
	 * @param array $state State.
	 * @return void
	 */
	private function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Make sure the cron event exists.
	 *
	 * @return void
	 */
	private function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Remove the cron event.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Take the processing lock. A single INSERT IGNORE is atomic, which
	 * add_option() is not; a lock older than its TTL is considered abandoned.
	 *
	 * @return bool
	 */
	private function lock() {
		global $wpdb;

		$now = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock row; must bypass the options cache.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", self::LOCK, $now ) );

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK,
				(string) ( $now + $this->settings->timeout() + 2 * MINUTE_IN_SECONDS )
			)
		);
		// phpcs:enable

		return 1 === (int) $inserted;
	}

	/**
	 * Release the processing lock.
	 *
	 * @return void
	 */
	private function unlock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See lock().
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) );
	}
}
