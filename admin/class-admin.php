<?php
/**
 * Admin bootstrap.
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
 * Registers every wp-admin feature.
 *
 * @since 1.0.0
 */
final class Admin {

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
		( new Settings_Page( $this->settings, $this->stats, $this->queue ) )->register();
		( new Ajax( $this->settings, $this->stats, $this->client, $this->queue ) )->register();
		( new Media_Library( $this->settings, $this->queue ) )->register();

		add_filter( 'plugin_action_links_' . KARINA_IO_BASENAME, array( $this, 'action_links' ) );
		add_action( 'admin_notices', array( $this, 'setup_notice' ) );
	}

	/**
	 * Add a "Settings" link on the Plugins screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( Settings_Page::url() ),
				esc_html__( 'Settings', 'karina-image-optimizer' )
			)
		);

		return $links;
	}

	/**
	 * Remind administrators to add an API key, on the screens where it matters.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function setup_notice() {
		$screen = get_current_screen();

		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'upload', 'media' ), true ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) || '' !== $this->settings->api_key() || ! $this->settings->get( 'enabled' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Karina Image Optimizer is active, but images are not optimized until you add an API key.', 'karina-image-optimizer' ),
			esc_url( Settings_Page::url() ),
			esc_html__( 'Configure Karina Image Optimizer', 'karina-image-optimizer' )
		);
	}
}
