<?php
/**
 * Settings screen (Settings > Karina Image Optimizer).
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer\Admin;

use Karina_Image_Optimizer\Api_Client;
use Karina_Image_Optimizer\Image_File;
use Karina_Image_Optimizer\Queue;
use Karina_Image_Optimizer\Settings;
use Karina_Image_Optimizer\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the page, its fields (Settings API) and its assets.
 *
 * @since 1.0.0
 */
final class Settings_Page {

	/**
	 * Page slug.
	 *
	 * @var string
	 */
	const SLUG = 'karina-image-optimizer';

	/**
	 * Section IDs.
	 *
	 * @var string
	 */
	const SECTION_CONNECTION   = 'karina_io_connection';
	const SECTION_OPTIMIZATION = 'karina_io_optimization';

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
	 * Background queue.
	 *
	 * @var Queue
	 */
	private $queue;

	/**
	 * Hook suffix returned by add_options_page().
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Stats    $stats    Counters.
	 * @param Queue    $queue    Background queue.
	 */
	public function __construct( Settings $settings, Stats $stats, Queue $queue ) {
		$this->settings = $settings;
		$this->stats    = $stats;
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
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * URL of the settings page.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	/**
	 * Add the page under Settings.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function add_page() {
		$this->hook = (string) add_options_page(
			__( 'Karina Image Optimizer Settings', 'karina-image-optimizer' ),
			__( 'Karina Image Optimizer', 'karina-image-optimizer' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Register the option, sections and fields.
	 *
	 * `settings_fields()` in the form outputs the nonce that options.php
	 * verifies; `sanitize()` cleans every value before it is stored.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			Settings::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section( self::SECTION_CONNECTION, __( 'API connection', 'karina-image-optimizer' ), '__return_false', self::SLUG );
		add_settings_section( self::SECTION_OPTIMIZATION, __( 'Optimization', 'karina-image-optimizer' ), '__return_false', self::SLUG );

		add_settings_field(
			'endpoint',
			__( 'API endpoint URL', 'karina-image-optimizer' ),
			array( $this, 'field_endpoint' ),
			self::SLUG,
			self::SECTION_CONNECTION,
			array( 'label_for' => 'karina-io-endpoint' )
		);

		add_settings_field(
			'api_key',
			__( 'API key', 'karina-image-optimizer' ),
			array( $this, 'field_api_key' ),
			self::SLUG,
			self::SECTION_CONNECTION,
			array( 'label_for' => 'karina-io-api-key' )
		);

		add_settings_field(
			'timeout',
			__( 'Timeout', 'karina-image-optimizer' ),
			array( $this, 'field_timeout' ),
			self::SLUG,
			self::SECTION_CONNECTION,
			array( 'label_for' => 'karina-io-timeout' )
		);

		add_settings_field(
			'enabled',
			__( 'Optimize on upload', 'karina-image-optimizer' ),
			array( $this, 'field_enabled' ),
			self::SLUG,
			self::SECTION_OPTIMIZATION,
			array( 'label_for' => 'karina-io-enabled' )
		);

		add_settings_field(
			'output_format',
			__( 'Output format', 'karina-image-optimizer' ),
			array( $this, 'field_output_format' ),
			self::SLUG,
			self::SECTION_OPTIMIZATION
		);

		add_settings_field(
			'formats',
			__( 'Formats to optimize', 'karina-image-optimizer' ),
			array( $this, 'field_formats' ),
			self::SLUG,
			self::SECTION_OPTIMIZATION
		);

		add_settings_field(
			'skip_larger',
			__( 'Never make files bigger', 'karina-image-optimizer' ),
			array( $this, 'field_skip_larger' ),
			self::SLUG,
			self::SECTION_OPTIMIZATION,
			array( 'label_for' => 'karina-io-skip-larger' )
		);

		add_settings_field(
			'update_links',
			__( 'Links to converted images', 'karina-image-optimizer' ),
			array( $this, 'field_update_links' ),
			self::SLUG,
			self::SECTION_OPTIMIZATION,
			array( 'label_for' => 'karina-io-update-links' )
		);
	}

	/**
	 * Enqueue the page's CSS/JS, on this page only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}

		wp_enqueue_style( 'karina-io-admin', KARINA_IO_URL . 'admin/assets/css/admin.css', array(), KARINA_IO_VERSION );
		wp_enqueue_script( 'karina-io-admin', KARINA_IO_URL . 'admin/assets/js/admin.js', array(), KARINA_IO_VERSION, true );

		wp_localize_script(
			'karina-io-admin',
			'karinaIoAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => Ajax::TEST_ACTION,
				'nonce'   => wp_create_nonce( Ajax::TEST_ACTION ),
				'queue'   => array(
					'action' => Ajax::TICK_ACTION,
					'nonce'  => wp_create_nonce( Ajax::TICK_ACTION ),
				),
				'i18n'    => array(
					'testing' => __( 'Testing…', 'karina-image-optimizer' ),
					'failed'  => __( 'The request failed. Check your connection and try again.', 'karina-image-optimizer' ),
					'show'    => __( 'Show', 'karina-image-optimizer' ),
					'hide'    => __( 'Hide', 'karina-image-optimizer' ),
				),
			)
		);
	}

	/**
	 * Render the page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$karina_io_stats   = $this->stats->all();
		$karina_io_status  = $this->status();
		$karina_io_checks  = $this->checks();
		$karina_io_saved   = max( 0, (int) $karina_io_stats['bytes_before'] - (int) $karina_io_stats['bytes_after'] );
		$karina_io_percent = $karina_io_stats['bytes_before'] > 0 ? round( $karina_io_saved / $karina_io_stats['bytes_before'] * 100, 1 ) : 0;
		$karina_io_webp    = $this->settings->converts_to_webp();

		// Existing images (background queue).
		$karina_io_queue    = $this->queue->snapshot();
		$karina_io_active   = in_array( $karina_io_queue['status'], array( Queue::STATUS_RUNNING, Queue::STATUS_PAUSED ), true );
		$karina_io_eligible = $karina_io_active ? 0 : $this->queue->eligible_count();
		$karina_io_types    = Queue::featured_post_types();
		$karina_io_targets  = $karina_io_active ? array() : $this->target_options( $karina_io_eligible, $karina_io_types );
		$karina_io_blocked  = $this->queue->blocking_problem();
		$karina_io_failures = $this->queue->recent_failures();
		$karina_io_no_cron  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		// Out of tokens at the default service: offer the pricing page.
		$karina_io_buy_tokens = is_array( $karina_io_stats['last_error'] )
			&& isset( $karina_io_stats['last_error']['code'] )
			&& Api_Client::needs_tokens(
				$karina_io_stats['last_error']['code'],
				isset( $karina_io_stats['last_error']['status'] ) ? $karina_io_stats['last_error']['status'] : 0
			)
			&& $this->settings->uses_default_service();

		// Read-only flag set by our own redirect after a nonce-checked action.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$karina_io_notice = isset( $_GET['karina-io-notice'] ) ? sanitize_key( wp_unslash( $_GET['karina-io-notice'] ) ) : '';

		$karina_io_tabs = array(
			'optimization' => __( 'Optimization', 'karina-image-optimizer' ),
			'connection'   => __( 'API connection', 'karina-image-optimizer' ),
			'bulk'         => __( 'Existing images', 'karina-image-optimizer' ),
			'server'       => __( 'Server check', 'karina-image-optimizer' ),
		);
		$karina_io_tab  = $this->current_tab( $karina_io_tabs, $karina_io_notice, $karina_io_active );

		require KARINA_IO_PATH . 'admin/views/settings-page.php';
	}

	/**
	 * Tab shown when the page loads: the one in the URL (kept across a save,
	 * see admin.js), else the queue after a queue action or while it runs,
	 * else the connection while no API key is set.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, string> $tabs   Tabs: key => label.
	 * @param string                $notice One-off notice key.
	 * @param bool                  $active Whether a queue run is running or paused.
	 * @return string
	 */
	private function current_tab( array $tabs, $notice, $active ) {
		// Read-only: only selects which tab is visible.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested = isset( $_GET['karina-io-tab'] ) ? sanitize_key( wp_unslash( $_GET['karina-io-tab'] ) ) : '';

		if ( isset( $tabs[ $requested ] ) ) {
			return $requested;
		}

		if ( $active || 0 === strpos( $notice, 'queue-' ) ) {
			return 'bulk';
		}

		return '' === $this->settings->api_key() ? 'connection' : 'optimization';
	}

	/**
	 * Print one of the page's line icons (24×24, stroked with currentColor).
	 *
	 * @since 1.5.0
	 *
	 * @param string $name Icon name.
	 * @return void
	 */
	public static function icon( $name ) {
		$icons = array(
			'sparkles' => '<path d="m12 3 1.1 3.1L16 7.5l-2.9 1.4L12 12l-1.1-3.1L8 7.5l2.9-1.4L12 3ZM6 13l.8 2.2L9 16l-2.2.8L6 19l-.8-2.2L3 16l2.2-.8L6 13ZM18 12l.7 1.8 1.8.7-1.8.7L18 17l-.7-1.8-1.8-.7 1.8-.7L18 12Z"/>',
			'image'    => '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/>',
			'key'      => '<circle cx="8" cy="15" r="4"/><path d="m11 12 8-8M16 7l2 2M14 9l2 2"/>',
			'help'     => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.6 2.6 0 1 1 4.3 2c-1 .8-1.8 1.2-1.8 2.5M12 17h.01"/>',
			'cloud'    => '<path d="M17.5 19H6a4 4 0 0 1-.5-8A6.5 6.5 0 0 1 18 9.5a4.8 4.8 0 0 1-.5 9.5Z"/><path d="m9 14 2 2 4-4"/>',
			'bolt'     => '<path d="m13 2-9 12h7l-1 8 9-12h-7l1-8Z"/>',
			'save'     => '<path d="M5 21h14a2 2 0 0 0 2-2V7l-4-4H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2Z"/><path d="M7 3v6h9V3M8 21v-7h8v7"/>',
			'check'    => '<path d="m5 12 4 4L19 6"/>',
			'alert'    => '<path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>',
			'info'     => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
		);

		if ( ! isset( $icons[ $name ] ) ) {
			return;
		}

		$svg = '<svg class="karina-io-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $icons[ $name ] . '</svg>';

		$shape = array(
			'd'      => true,
			'x'      => true,
			'y'      => true,
			'width'  => true,
			'height' => true,
			'rx'     => true,
			'cx'     => true,
			'cy'     => true,
			'r'      => true,
		);

		echo wp_kses(
			$svg,
			array(
				'svg'    => array(
					'class'           => true,
					'viewbox'         => true,
					'width'           => true,
					'height'          => true,
					'fill'            => true,
					'stroke'          => true,
					'stroke-width'    => true,
					'stroke-linecap'  => true,
					'stroke-linejoin' => true,
					'aria-hidden'     => true,
					'focusable'       => true,
				),
				'path'   => $shape,
				'rect'   => $shape,
				'circle' => $shape,
			)
		);
	}

	/**
	 * Markup of a toggle switch: a real checkbox, restyled.
	 *
	 * @since 1.5.0
	 *
	 * @param string $id      Input ID.
	 * @param string $key     Setting key.
	 * @param bool   $checked Whether it is on.
	 * @param string $label   Visible label (not yet escaped).
	 * @return void
	 */
	private function switch_field( $id, $key, $checked, $label ) {
		printf(
			'<label class="karina-io-switch"><input type="checkbox" role="switch" id="%1$s" name="%2$s[%3$s]" value="1" %4$s /><span class="karina-io-switch__track" aria-hidden="true"></span><span class="karina-io-switch__label">%5$s</span></label>',
			esc_attr( $id ),
			esc_attr( Settings::OPTION ),
			esc_attr( $key ),
			checked( $checked, true, false ),
			esc_html( $label )
		);
	}

	/**
	 * Image counts and start-button labels for every choice in "Existing
	 * images": "all", and "featured:<types>" for each combination of the
	 * featured post types (in featured_post_types() order, as the form's
	 * checkboxes). The script swaps the button label as the choice changes.
	 *
	 * @param int                   $all   Images "optimize all" would process.
	 * @param array<string, string> $types Featured post types.
	 * @return array<string, array{count: int, label: string}>
	 */
	private function target_options( $all, array $types ) {
		$options = array(
			Queue::TARGET_ALL => array(
				'count' => $all,
				'label' => sprintf(
					/* translators: %s: Number of images. */
					_n( 'Optimize %s existing image', 'Optimize %s existing images', max( 1, $all ), 'karina-image-optimizer' ),
					number_format_i18n( $all )
				),
			),
		);

		$slugs = array_keys( $types );

		// Every non-empty combination; the list holds a handful of types at most.
		if ( count( $slugs ) > 4 ) {
			$slugs = array_slice( $slugs, 0, 4 );
		}

		$combinations = 1 << count( $slugs );

		for ( $mask = 1; $mask < $combinations; $mask++ ) {
			$subset = array();

			foreach ( $slugs as $index => $slug ) {
				if ( $mask & ( 1 << $index ) ) {
					$subset[] = $slug;
				}
			}

			$count = $this->queue->eligible_count( Queue::TARGET_FEATURED, $subset );

			$options[ Queue::TARGET_FEATURED . ':' . implode( ',', $subset ) ] = array(
				'count' => $count,
				'label' => sprintf(
					/* translators: %s: Number of images. */
					_n( 'Optimize %s featured image', 'Optimize %s featured images', max( 1, $count ), 'karina-image-optimizer' ),
					number_format_i18n( $count )
				),
			);
		}

		return $options;
	}

	/**
	 * Header status pill.
	 *
	 * @return array{class: string, label: string}
	 */
	private function status() {
		if ( '' === $this->settings->api_key() ) {
			return array(
				'class' => 'is-setup',
				'label' => __( 'Needs an API key', 'karina-image-optimizer' ),
			);
		}

		if ( ! $this->settings->get( 'enabled' ) ) {
			return array(
				'class' => 'is-paused',
				'label' => __( 'Paused', 'karina-image-optimizer' ),
			);
		}

		return array(
			'class' => 'is-active',
			'label' => __( 'Active', 'karina-image-optimizer' ),
		);
	}

	/**
	 * Server compatibility checks for the sidebar.
	 *
	 * @return array<int, array{state: string, label: string, detail: string}>
	 */
	private function checks() {
		$checks = array();

		$webp       = Image_File::server_supports_webp();
		$converting = $this->settings->converts_to_webp();

		if ( $webp ) {
			$webp_state  = 'ok';
			$webp_detail = __( 'Your image editor (GD/Imagick) can create WebP sub-sizes.', 'karina-image-optimizer' );
		} elseif ( $converting ) {
			$webp_state  = 'error';
			$webp_detail = __( 'Your server cannot create WebP sub-sizes, so uploads are left unchanged. Ask your host to enable WebP in GD or Imagick, or keep the original format.', 'karina-image-optimizer' );
		} else {
			$webp_state  = 'info';
			$webp_detail = __( 'Your server cannot create WebP sub-sizes. This only matters if you switch to converting to WebP.', 'karina-image-optimizer' );
		}

		$checks[] = array(
			'state'  => $webp_state,
			'label'  => __( 'WebP thumbnails', 'karina-image-optimizer' ),
			'detail' => $webp_detail,
		);

		$https    = 'https' === wp_parse_url( (string) $this->settings->get( 'endpoint' ), PHP_URL_SCHEME );
		$checks[] = array(
			'state'  => $https ? 'ok' : 'warning',
			'label'  => __( 'Secure endpoint', 'karina-image-optimizer' ),
			'detail' => $https
				? __( 'Images and the API key are sent over HTTPS.', 'karina-image-optimizer' )
				: __( 'The endpoint is not HTTPS, so the API key is sent unencrypted.', 'karina-image-optimizer' ),
		);

		$limit      = (int) ini_get( 'max_execution_time' );
		$timeout    = $this->settings->timeout();
		$extendable = Api_Client::can_extend_time_limit();
		$enough     = $limit <= 0 || $limit > $timeout || $extendable;

		if ( $limit <= 0 ) {
			$detail = __( 'No PHP execution time limit.', 'karina-image-optimizer' );
		} elseif ( $limit > $timeout ) {
			/* translators: 1: PHP max_execution_time, 2: Configured API timeout. */
			$detail = sprintf( __( 'PHP stops after %1$d s; the API timeout is %2$d s.', 'karina-image-optimizer' ), $limit, $timeout );
		} elseif ( $extendable ) {
			/* translators: %d: PHP max_execution_time. */
			$detail = sprintf( __( 'PHP stops after %d s, but Karina Image Optimizer extends the limit while it waits for the API.', 'karina-image-optimizer' ), $limit );
		} else {
			/* translators: 1: PHP max_execution_time, 2: Configured API timeout. */
			$detail = sprintf( __( 'PHP stops after %1$d s; the API timeout is %2$d s.', 'karina-image-optimizer' ), $limit, $timeout )
				. ' ' . __( 'Your host does not let plugins raise this limit; ask it to raise max_execution_time.', 'karina-image-optimizer' );
		}

		$checks[] = array(
			'state'  => $enough ? 'ok' : 'warning',
			'label'  => __( 'PHP time limit', 'karina-image-optimizer' ),
			'detail' => $detail,
		);

		// Upload + optimization of a big image can take longer than 30 s.
		if ( $timeout < Settings::DEFAULT_TIMEOUT ) {
			$checks[] = array(
				'state'  => 'warning',
				'label'  => __( 'API timeout', 'karina-image-optimizer' ),
				'detail' => sprintf(
					/* translators: 1: Configured API timeout, 2: Recommended timeout. */
					__( 'The API timeout is %1$d s. Large images can take longer to upload and optimize, and then fail with "Operation timed out"; %2$d s or more is recommended.', 'karina-image-optimizer' ),
					$timeout,
					Settings::DEFAULT_TIMEOUT
				),
			);
		}

		$checks[] = array(
			'state'  => 'info',
			'label'  => __( 'Upload limit', 'karina-image-optimizer' ),
			'detail' => sprintf(
				/* translators: 1: Server upload limit, 2: API file size limit. */
				__( 'Server: %1$s. Files over %2$s are not sent to the API.', 'karina-image-optimizer' ),
				size_format( wp_max_upload_size() ),
				size_format( Image_File::max_file_size() )
			),
		);

		return $checks;
	}

	/**
	 * Endpoint field.
	 *
	 * @return void
	 */
	public function field_endpoint() {
		printf(
			'<input type="url" id="karina-io-endpoint" name="%1$s[endpoint]" value="%2$s" class="regular-text code" placeholder="%3$s" required spellcheck="false" dir="ltr" />',
			esc_attr( Settings::OPTION ),
			esc_attr( (string) $this->settings->get( 'endpoint' ) ),
			esc_attr( Settings::DEFAULT_ENDPOINT )
		);

		echo '<p class="description">' . esc_html__( 'Full URL of the optimization endpoint. Images are sent here as multipart/form-data.', 'karina-image-optimizer' ) . '</p>';
	}

	/**
	 * Links to the API keys page and the pricing page of the default (Karina)
	 * service. Only shown while the endpoint points at that service — an
	 * account there is useless for any other API.
	 *
	 * @since 1.4.0
	 *
	 * @param bool $has_key Whether an API key is already set.
	 * @return void
	 */
	private function account_links( $has_key ) {
		if ( ! $this->settings->uses_default_service() ) {
			return;
		}

		$keys_link = self::external_link(
			Settings::API_KEYS_URL,
			$has_key
				? __( 'Manage your API keys at karinaco.net', 'karina-image-optimizer' )
				: __( 'Get your API key from your karinaco.net dashboard', 'karina-image-optimizer' )
		);

		$pricing_link = self::external_link( Settings::PRICING_URL, __( 'buy more tokens', 'karina-image-optimizer' ) );

		echo '<p class="description">' . wp_kses(
			sprintf(
				/* translators: 1: Link to the API keys page, 2: Link to the pricing page. */
				esc_html__( '%1$s. Each optimized image uses tokens from your balance; when it runs low, %2$s.', 'karina-image-optimizer' ),
				$keys_link,
				$pricing_link
			),
			self::link_html()
		) . '</p>';
	}

	/**
	 * Markup of a link that opens in a new tab.
	 *
	 * @since 1.4.0
	 *
	 * @param string $url  Address.
	 * @param string $text Link text (not yet escaped).
	 * @return string
	 */
	public static function external_link( $url, $text ) {
		return sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( $url ),
			esc_html( $text ),
			esc_html__( '(opens in a new tab)', 'karina-image-optimizer' )
		);
	}

	/**
	 * Tags allowed in the output of external_link(), for wp_kses().
	 *
	 * @since 1.4.0
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function link_html() {
		return array(
			'a'    => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'span' => array( 'class' => true ),
		);
	}

	/**
	 * API key field. The stored key is never printed into the page.
	 *
	 * @return void
	 */
	public function field_api_key() {
		if ( Settings::api_key_from_constant() ) {
			printf(
				'<input type="text" id="karina-io-api-key" class="regular-text code" value="%s" disabled />',
				esc_attr__( 'Defined in wp-config.php', 'karina-image-optimizer' )
			);

			echo '<p class="description">' . esc_html__( 'The key comes from the KARINA_IO_API_KEY constant and cannot be changed here.', 'karina-image-optimizer' ) . '</p>';
			$this->account_links( true );
			return;
		}

		$stored      = (string) $this->settings->get( 'api_key' );
		$placeholder = '' === $stored
			? __( 'Paste your API key', 'karina-image-optimizer' )
			: str_repeat( '•', 12 ) . substr( $stored, -4 );

		echo '<div class="karina-io-key">';
		printf(
			'<input type="password" id="karina-io-api-key" name="%1$s[api_key]" value="" class="regular-text code" placeholder="%2$s" autocomplete="new-password" spellcheck="false" dir="ltr" />',
			esc_attr( Settings::OPTION ),
			esc_attr( $placeholder )
		);
		printf(
			'<button type="button" class="button karina-io-key__toggle" aria-controls="karina-io-api-key" aria-pressed="false">%s</button>',
			esc_html__( 'Show', 'karina-image-optimizer' )
		);
		echo '</div>';

		if ( '' === $stored ) {
			echo '<p class="description">' . esc_html__( 'Sent as a Bearer token in the Authorization header.', 'karina-image-optimizer' ) . '</p>';
			$this->account_links( false );
			return;
		}

		echo '<p class="description">' . esc_html__( 'A key is saved. Leave the field empty to keep it.', 'karina-image-optimizer' ) . '</p>';
		printf(
			'<label class="karina-io-key__clear"><input type="checkbox" name="%s[clear_api_key]" value="1" /> %s</label>',
			esc_attr( Settings::OPTION ),
			esc_html__( 'Remove the saved key', 'karina-image-optimizer' )
		);

		$this->account_links( true );
	}

	/**
	 * Timeout field.
	 *
	 * @return void
	 */
	public function field_timeout() {
		printf(
			'<input type="number" id="karina-io-timeout" name="%1$s[timeout]" value="%2$d" min="%3$d" max="%4$d" step="1" class="small-text" /> %5$s',
			esc_attr( Settings::OPTION ),
			(int) $this->settings->timeout(),
			(int) Settings::MIN_TIMEOUT,
			(int) Settings::MAX_TIMEOUT,
			esc_html__( 'seconds', 'karina-image-optimizer' )
		);

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: Default timeout in seconds. */
				__( 'How long to wait for the API before keeping the original image. Default: %d seconds.', 'karina-image-optimizer' ),
				Settings::DEFAULT_TIMEOUT
			)
		) . '</p>';
	}

	/**
	 * Enable switch.
	 *
	 * @return void
	 */
	public function field_enabled() {
		$this->switch_field( 'karina-io-enabled', 'enabled', (bool) $this->settings->get( 'enabled' ), __( 'Optimize new uploads automatically', 'karina-image-optimizer' ) );
	}

	/**
	 * Output format radios: keep the uploaded format (default) or convert to WebP.
	 *
	 * @return void
	 */
	public function field_output_format() {
		$current = $this->settings->output_format();
		$choices = array(
			Settings::OUTPUT_KEEP => __( 'Keep the original format', 'karina-image-optimizer' ),
			Settings::OUTPUT_WEBP => __( 'Convert to WebP', 'karina-image-optimizer' ),
		);

		echo '<fieldset class="karina-io-formats"><legend class="screen-reader-text">' . esc_html__( 'Output format', 'karina-image-optimizer' ) . '</legend>';

		foreach ( $choices as $value => $label ) {
			printf(
				'<label class="karina-io-chip"><input type="radio" name="%1$s[output_format]" value="%2$s" %3$s /><span>%4$s</span></label>',
				esc_attr( Settings::OPTION ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label )
			);
		}

		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Keep: a JPEG stays a JPEG with the same file name and URL, just smaller. Convert: every image becomes a .webp file, usually the smallest result.', 'karina-image-optimizer' ) . '</p>';
	}

	/**
	 * Formats checkboxes.
	 *
	 * @return void
	 */
	public function field_formats() {
		$enabled = (array) $this->settings->get( 'formats' );

		echo '<fieldset class="karina-io-formats"><legend class="screen-reader-text">' . esc_html__( 'Formats to optimize', 'karina-image-optimizer' ) . '</legend>';

		foreach ( Settings::formats() as $key => $format ) {
			printf(
				'<label class="karina-io-chip"><input type="checkbox" name="%1$s[formats][]" value="%2$s" %3$s /><span>%4$s</span></label>',
				esc_attr( Settings::OPTION ),
				esc_attr( $key ),
				checked( in_array( $key, $enabled, true ), true, false ),
				esc_html( $format['label'] )
			);
		}

		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'WebP uploads are re-compressed in place. BMP files are only optimized when converting to WebP, and animated GIF/WebP files are never converted to WebP.', 'karina-image-optimizer' ) . '</p>';
	}

	/**
	 * Skip-larger checkbox.
	 *
	 * @return void
	 */
	public function field_skip_larger() {
		$this->switch_field( 'karina-io-skip-larger', 'skip_larger', (bool) $this->settings->get( 'skip_larger' ), __( 'Keep the original when the optimized version is not smaller', 'karina-image-optimizer' ) );
	}

	/**
	 * Update-links checkbox (existing images converted to WebP).
	 *
	 * @return void
	 */
	public function field_update_links() {
		$this->switch_field( 'karina-io-update-links', 'update_links', (bool) $this->settings->get( 'update_links' ), __( 'Update links in posts and pages when an existing image is converted to WebP', 'karina-image-optimizer' ) );

		echo '<p class="description">' . esc_html__( 'Converting an existing image renames it (photo.jpg → photo.webp). Requests for an old file name are always redirected to the new one.', 'karina-image-optimizer' ) . '</p>';
	}
}
