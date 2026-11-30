<?php
/**
 * Admin AJAX and admin-post handlers.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer\Admin;

use Karina_Image_Optimizer\Api_Client;
use Karina_Image_Optimizer\Queue;
use Karina_Image_Optimizer\Settings;
use Karina_Image_Optimizer\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX: "Test connection" and the queue progress tick.
 * admin-post (nonce-protected forms/links): "Reset statistics", queue
 * start/pause/resume/cancel, and queueing a single image.
 *
 * @since 1.0.0
 */
final class Ajax {

	/**
	 * Nonce action for the connection test.
	 *
	 * @var string
	 */
	const TEST_ACTION = 'karina_io_test_connection';

	/**
	 * Nonce / admin-post action for resetting statistics.
	 *
	 * @var string
	 */
	const RESET_ACTION = 'karina_io_reset_stats';

	/**
	 * AJAX action / nonce for the queue tick.
	 *
	 * @var string
	 */
	const TICK_ACTION = 'karina_io_queue_tick';

	/**
	 * Admin-post action / nonce for queue start, pause, resume and cancel.
	 *
	 * @var string
	 */
	const QUEUE_ACTION = 'karina_io_queue';

	/**
	 * Admin-post action for queueing one image (nonce gets "_{id}").
	 *
	 * @var string
	 */
	const QUEUE_ITEM_ACTION = 'karina_io_queue_item';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Counters.
	 *
	 * @var Stats
	 */
	private $stats;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $client;

	/**
	 * Background queue.
	 *
	 * @var Queue
	 */
	private $queue;

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings Settings.
	 * @param Stats      $stats    Counters.
	 * @param Api_Client $client   API client.
	 * @param Queue      $queue    Background queue.
	 */
	public function __construct( Settings $settings, Stats $stats, Api_Client $client, Queue $queue ) {
		$this->settings = $settings;
		$this->stats    = $stats;
		$this->client   = $client;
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
		add_action( 'wp_ajax_' . self::TEST_ACTION, array( $this, 'test_connection' ) );
		add_action( 'wp_ajax_' . self::TICK_ACTION, array( $this, 'queue_tick' ) );
		add_action( 'admin_post_' . self::RESET_ACTION, array( $this, 'reset_stats' ) );
		add_action( 'admin_post_' . self::QUEUE_ACTION, array( $this, 'queue_command' ) );
		add_action( 'admin_post_' . self::QUEUE_ITEM_ACTION, array( $this, 'queue_item' ) );
	}

	/**
	 * Test the endpoint and key currently in the form (falling back to the
	 * saved values), so they can be checked before saving.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function test_connection() {
		check_ajax_referer( self::TEST_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'karina-image-optimizer' ) ), 403 );
		}

		$endpoint = isset( $_POST['endpoint'] ) ? esc_url_raw( wp_unslash( $_POST['endpoint'] ), array( 'http', 'https' ) ) : '';
		$api_key  = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

		if ( '' === $endpoint ) {
			$endpoint = (string) $this->settings->get( 'endpoint' );
		}

		// Fall back to the saved key only for the saved service, so it is never
		// sent to another host typed into the form.
		$same_host = wp_parse_url( $endpoint, PHP_URL_HOST ) === wp_parse_url( (string) $this->settings->get( 'endpoint' ), PHP_URL_HOST );

		if ( '' === $api_key && $same_host ) {
			$api_key = $this->settings->api_key();
		}

		if ( ! wp_http_validate_url( $endpoint ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid http:// or https:// endpoint URL.', 'karina-image-optimizer' ) ) );
		}

		$result = $this->client->test_connection( $endpoint, $api_key );

		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			$reply  = array( 'message' => $result->get_error_message() );

			if ( Api_Client::needs_tokens( $result->get_error_code(), $status )
				&& wp_parse_url( $endpoint, PHP_URL_HOST ) === wp_parse_url( Settings::DEFAULT_ENDPOINT, PHP_URL_HOST ) ) {
				$reply['buyUrl']  = Settings::PRICING_URL;
				$reply['buyText'] = __( 'Buy tokens at karinaco.net', 'karina-image-optimizer' );
			}

			wp_send_json_error( $reply );
		}

		wp_send_json_success( array( 'message' => __( 'Connected. The endpoint accepted your API key.', 'karina-image-optimizer' ) ) );
	}

	/**
	 * Process one queued image (if the queue runs and nobody else is working
	 * on it) and report progress. Called repeatedly while the settings page is
	 * open; WP-Cron keeps going when it is closed.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function queue_tick() {
		check_ajax_referer( self::TICK_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'karina-image-optimizer' ) ), 403 );
		}

		$this->queue->process( 0, 1 );

		$snapshot = $this->queue->snapshot();

		wp_send_json_success(
			array(
				'status'    => $snapshot['status'],
				'percent'   => $snapshot['percent'],
				'processed' => number_format_i18n( $snapshot['processed'] ),
				'total'     => number_format_i18n( $snapshot['total'] ),
				'optimized' => number_format_i18n( $snapshot['optimized'] ),
				'skipped'   => number_format_i18n( $snapshot['skipped'] ),
				'failed'    => number_format_i18n( $snapshot['failed'] ),
				'remaining' => number_format_i18n( $snapshot['remaining'] ),
				'saved'     => size_format( (int) $snapshot['saved'], 1 ),
				'message'   => $snapshot['message'],
			)
		);
	}

	/**
	 * Start, pause, resume or cancel the queue (nonce-protected form POST).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function queue_command() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'karina-image-optimizer' ), 403 );
		}

		check_admin_referer( self::QUEUE_ACTION );

		$command = isset( $_POST['command'] ) ? sanitize_key( wp_unslash( $_POST['command'] ) ) : '';
		$notice  = '';

		switch ( $command ) {
			case 'start':
				$problem = $this->queue->blocking_problem();

				$target     = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : Queue::TARGET_ALL;
				$post_types = isset( $_POST['post_types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['post_types'] ) ) : array();

				if ( '' !== $problem ) {
					$notice = 'queue-blocked';
				} elseif ( Queue::TARGET_FEATURED === $target && empty( array_intersect( array_keys( Queue::featured_post_types() ), $post_types ) ) ) {
					$notice = 'queue-no-types';
				} else {
					$notice = $this->queue->start_all( $target, $post_types ) > 0 ? 'queue-started' : 'queue-empty';
				}
				break;
			case 'pause':
				$this->queue->pause( __( 'Paused by you.', 'karina-image-optimizer' ) );
				$notice = 'queue-paused';
				break;
			case 'resume':
				$this->queue->resume();
				$notice = 'queue-resumed';
				break;
			case 'cancel':
				$this->queue->cancel();
				$notice = 'queue-cancelled';
				break;
		}

		wp_safe_redirect( add_query_arg( 'karina-io-notice', $notice, Settings_Page::url() ) . '#karina-io-bulk' );
		exit;
	}

	/**
	 * Queue one image from its Media Library row action (nonce-protected link).
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function queue_item() {
		$id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'karina-image-optimizer' ), 403 );
		}

		check_admin_referer( self::QUEUE_ITEM_ACTION . '_' . $id );

		$added = $this->queue->add( array( $id ) );

		wp_safe_redirect( add_query_arg( 'karina_io_queued', $added, admin_url( 'upload.php?mode=list' ) ) );
		exit;
	}

	/**
	 * Reset the statistics (nonce-protected form POST).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function reset_stats() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'karina-image-optimizer' ), 403 );
		}

		check_admin_referer( self::RESET_ACTION );

		$this->stats->reset();

		wp_safe_redirect( add_query_arg( 'karina-io-notice', 'stats-reset', Settings_Page::url() ) );
		exit;
	}
}
