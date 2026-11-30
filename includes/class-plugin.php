<?php
/**
 * Plugin bootstrap.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the services together. Created once, on `plugins_loaded`.
 *
 * @since 1.0.0
 */
final class Plugin {

	/**
	 * The single instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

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
	 * Upload optimizer.
	 *
	 * @var Optimizer
	 */
	private $optimizer;

	/**
	 * Old-URL handling for converted existing images.
	 *
	 * @var Legacy_Urls
	 */
	private $legacy_urls;

	/**
	 * Background queue for existing images.
	 *
	 * @var Queue
	 */
	private $queue;

	/**
	 * The plugin instance, created and booted on first call.
	 *
	 * @since 1.0.0
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	/**
	 * Build the services.
	 */
	private function __construct() {
		$this->settings    = new Settings();
		$this->stats       = new Stats();
		$this->client      = new Api_Client( $this->settings );
		$this->optimizer   = new Optimizer( $this->settings, $this->client, $this->stats );
		$this->legacy_urls = new Legacy_Urls();
		$this->queue       = new Queue(
			$this->settings,
			new Attachment_Converter( $this->settings, $this->client, $this->legacy_urls ),
			$this->stats
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	private function boot() {
		// The former "Imagepress" must not run alongside: both would send every
		// upload to the API. Its data is moved over once it is gone.
		if ( Migration::old_plugin_active() ) {
			add_action( 'admin_notices', array( Migration::class, 'old_plugin_notice' ) );
			return;
		}

		add_action( 'init', array( Migration::class, 'maybe_run' ), 5 );

		// Uploads also arrive through REST and WP-CLI, the queue runs in WP-Cron and
		// old-URL redirects on the front end, so none of this is admin-only.
		$this->optimizer->register();
		$this->queue->register();
		$this->legacy_urls->register();

		if ( is_admin() ) {
			( new Admin\Admin( $this->settings, $this->stats, $this->client, $this->queue ) )->register();
		}
	}

	/**
	 * Background queue.
	 *
	 * @since 1.2.0
	 *
	 * @return Queue
	 */
	public function queue() {
		return $this->queue;
	}

	/**
	 * Settings service.
	 *
	 * @since 1.0.0
	 *
	 * @return Settings
	 */
	public function settings() {
		return $this->settings;
	}

	/**
	 * Optimizer service.
	 *
	 * @since 1.0.0
	 *
	 * @return Optimizer
	 */
	public function optimizer() {
		return $this->optimizer;
	}
}
