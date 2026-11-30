<?php
/**
 * Plugin settings: defaults, access and sanitization.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the `karina_io_settings` option.
 *
 * @since 1.0.0
 */
final class Settings {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	const OPTION = 'karina_io_settings';

	/**
	 * Settings API option group.
	 *
	 * @var string
	 */
	const GROUP = 'karina-image-optimizer';

	/**
	 * Default API endpoint.
	 *
	 * @var string
	 */
	const DEFAULT_ENDPOINT = 'https://karinaco.net/api/v1/image/optimize';

	/**
	 * Where users of the default service get their API key.
	 *
	 * @var string
	 */
	const API_KEYS_URL = 'https://karinaco.net/dashboard/tokens';

	/**
	 * Where users of the default service buy more tokens.
	 *
	 * @var string
	 */
	const PRICING_URL = 'https://karinaco.net/pricing';

	/**
	 * Whether the configured endpoint is the default (Karina) service, so its
	 * account links (API keys, pricing) apply.
	 *
	 * @since 1.4.0
	 *
	 * @return bool
	 */
	public function uses_default_service() {
		return wp_parse_url( (string) $this->get( 'endpoint' ), PHP_URL_HOST ) === wp_parse_url( self::DEFAULT_ENDPOINT, PHP_URL_HOST );
	}

	/**
	 * Default request timeout, in seconds.
	 *
	 * @var int
	 */
	const DEFAULT_TIMEOUT = 60;

	/**
	 * Lowest accepted timeout, in seconds.
	 *
	 * @var int
	 */
	const MIN_TIMEOUT = 5;

	/**
	 * Highest accepted timeout, in seconds.
	 *
	 * @var int
	 */
	const MAX_TIMEOUT = 300;

	/**
	 * Output format: keep the uploaded format (default).
	 *
	 * @var string
	 */
	const OUTPUT_KEEP = 'keep';

	/**
	 * Output format: convert to WebP.
	 *
	 * @var string
	 */
	const OUTPUT_WEBP = 'webp';

	/**
	 * Cached option value.
	 *
	 * @var array|null
	 */
	private $values = null;

	/**
	 * Default settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'       => true,
			'endpoint'      => self::DEFAULT_ENDPOINT,
			'api_key'       => '',
			'timeout'       => self::DEFAULT_TIMEOUT,
			'output_format' => self::OUTPUT_KEEP,
			'formats'       => array( 'jpeg', 'png', 'bmp', 'webp' ),
			'skip_larger'   => true,
			'update_links'  => true,
		);
	}

	/**
	 * Formats the API accepts, keyed by setting value.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{mime: string, label: string}>
	 */
	public static function formats() {
		return array(
			'jpeg' => array(
				'mime'  => 'image/jpeg',
				'label' => 'JPEG',
			),
			'png'  => array(
				'mime'  => 'image/png',
				'label' => 'PNG',
			),
			'gif'  => array(
				'mime'  => 'image/gif',
				'label' => 'GIF',
			),
			'bmp'  => array(
				'mime'  => 'image/bmp',
				'label' => 'BMP',
			),
			'webp' => array(
				'mime'  => 'image/webp',
				'label' => 'WebP',
			),
		);
	}

	/**
	 * All settings, merged over the defaults.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function all() {
		if ( null === $this->values ) {
			$stored       = get_option( self::OPTION, array() );
			$this->values = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}

		return $this->values;
	}

	/**
	 * A single setting.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( $key ) {
		$values = $this->all();

		return isset( $values[ $key ] ) ? $values[ $key ] : null;
	}

	/**
	 * Forget the cached value (after the option changes).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function flush() {
		$this->values = null;
	}

	/**
	 * The API key. `KARINA_IO_API_KEY` in wp-config.php wins over the option,
	 * so the secret can be kept out of the database.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function api_key() {
		if ( self::api_key_from_constant() ) {
			return (string) KARINA_IO_API_KEY;
		}

		return (string) $this->get( 'api_key' );
	}

	/**
	 * Whether the API key is defined in wp-config.php.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function api_key_from_constant() {
		return defined( 'KARINA_IO_API_KEY' ) && '' !== (string) KARINA_IO_API_KEY;
	}

	/**
	 * Request timeout in seconds.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function timeout() {
		return self::clamp_timeout( $this->get( 'timeout' ) );
	}

	/**
	 * Output format sent to the API: OUTPUT_KEEP or OUTPUT_WEBP.
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public function output_format() {
		return self::OUTPUT_WEBP === $this->get( 'output_format' ) ? self::OUTPUT_WEBP : self::OUTPUT_KEEP;
	}

	/**
	 * Whether uploads are converted to WebP (rather than kept in their format).
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function converts_to_webp() {
		return self::OUTPUT_WEBP === $this->output_format();
	}

	/**
	 * MIME types that should be sent to the API.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function enabled_mime_types() {
		$formats = self::formats();
		$mimes   = array();

		foreach ( (array) $this->get( 'formats' ) as $key ) {
			if ( isset( $formats[ $key ] ) ) {
				$mimes[] = $formats[ $key ]['mime'];
			}
		}

		return $mimes;
	}

	/**
	 * MIME types that are actually sent to the API in the current output mode:
	 * the enabled formats, minus BMP when the format is kept (BMP has no
	 * compression to optimize, so it would only spend quota).
	 *
	 * @since 1.2.0
	 *
	 * @return string[]
	 */
	public function optimizable_mime_types() {
		$mimes = $this->enabled_mime_types();

		if ( ! $this->converts_to_webp() ) {
			$mimes = array_values( array_diff( $mimes, array( 'image/bmp' ) ) );
		}

		return $mimes;
	}

	/**
	 * Whether an endpoint and an API key are set.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function has_credentials() {
		return '' !== (string) $this->get( 'endpoint' ) && '' !== $this->api_key();
	}

	/**
	 * Whether uploads should be processed: enabled, with an endpoint and a key.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_ready() {
		return (bool) $this->get( 'enabled' ) && $this->has_credentials();
	}

	/**
	 * Sanitize callback for `register_setting()`.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $input Raw submitted value.
	 * @return array
	 */
	public function sanitize( $input ) {
		$current = $this->all();
		$input   = is_array( $input ) ? $input : array();
		$clean   = array();

		$clean['enabled']      = ! empty( $input['enabled'] );
		$clean['skip_larger']  = ! empty( $input['skip_larger'] );
		$clean['update_links'] = ! empty( $input['update_links'] );

		// Endpoint: absolute http(s) URL, otherwise keep the previous value.
		$endpoint = isset( $input['endpoint'] ) ? esc_url_raw( trim( (string) $input['endpoint'] ), array( 'http', 'https' ) ) : '';

		if ( '' !== $endpoint && wp_http_validate_url( $endpoint ) ) {
			$clean['endpoint'] = $endpoint;
		} else {
			$clean['endpoint'] = $current['endpoint'];

			add_settings_error(
				self::OPTION,
				'karina_io_endpoint',
				__( 'The API endpoint must be a valid http:// or https:// URL. The previous value was kept.', 'karina-image-optimizer' )
			);
		}

		// API key: a blank field keeps the stored key, so it never has to be
		// printed back into the page. "Remove" clears it explicitly.
		$api_key = isset( $input['api_key'] ) ? sanitize_text_field( (string) $input['api_key'] ) : '';

		if ( ! empty( $input['clear_api_key'] ) ) {
			$clean['api_key'] = '';
		} elseif ( '' !== $api_key ) {
			$clean['api_key'] = $api_key;
		} else {
			$clean['api_key'] = $current['api_key'];
		}

		$clean['timeout'] = self::clamp_timeout( isset( $input['timeout'] ) ? $input['timeout'] : self::DEFAULT_TIMEOUT );

		$clean['output_format'] = isset( $input['output_format'] ) && self::OUTPUT_WEBP === $input['output_format'] ? self::OUTPUT_WEBP : self::OUTPUT_KEEP;

		$formats          = isset( $input['formats'] ) ? array_map( 'sanitize_key', (array) $input['formats'] ) : array();
		$clean['formats'] = array_values( array_intersect( array_keys( self::formats() ), $formats ) );

		$this->values = null;

		return $clean;
	}

	/**
	 * Clamp a timeout to the supported range.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function clamp_timeout( $value ) {
		$value = absint( $value );

		if ( 0 === $value ) {
			return self::DEFAULT_TIMEOUT;
		}

		return max( self::MIN_TIMEOUT, min( self::MAX_TIMEOUT, $value ) );
	}
}
