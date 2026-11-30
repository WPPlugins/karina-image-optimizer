<?php
/**
 * HTTP client for the optimization API.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sends images to the API and validates what comes back.
 *
 * API contract: `POST <endpoint>` as multipart/form-data with the file in
 * the `image` field, the output `format` (`keep` or `webp`) and
 * `Authorization: Bearer <key>`. Success is HTTP 200 with the optimized file
 * as the body; failures are JSON:
 * `{ "success": false, "error": { "code": "...", "message": "..." } }`.
 *
 * @since 1.0.0
 */
final class Api_Client {

	/**
	 * Multipart field the API reads the file from.
	 *
	 * @var string
	 */
	const FILE_FIELD = 'image';

	/**
	 * Multipart field the API reads the output format from.
	 *
	 * @var string
	 */
	const FORMAT_FIELD = 'format';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Optimize an image.
	 *
	 * @since 1.0.0
	 *
	 * @param string $contents Raw image bytes.
	 * @param string $filename File name sent to the API.
	 * @param string $mime     MIME type of the image.
	 * @param string $format   Settings::OUTPUT_KEEP or Settings::OUTPUT_WEBP.
	 * @return array|WP_Error {
	 *     @type string $body    The optimized file.
	 *     @type string $mime    Its MIME type (the upload's, or image/webp).
	 *     @type array  $headers Response headers (lower-case keys).
	 * }
	 */
	public function optimize( $contents, $filename, $mime, $format = Settings::OUTPUT_KEEP ) {
		$format   = Settings::OUTPUT_WEBP === $format ? Settings::OUTPUT_WEBP : Settings::OUTPUT_KEEP;
		$boundary = $this->boundary();
		$body     = $this->file_part( $boundary, self::FILE_FIELD, $filename, $mime, $contents )
			. $this->text_part( $boundary, self::FORMAT_FIELD, $format )
			. '--' . $boundary . "--\r\n";

		$response = $this->post(
			(string) $this->settings->get( 'endpoint' ),
			$this->settings->api_key(),
			$boundary,
			$body,
			$this->settings->timeout()
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = (string) wp_remote_retrieve_body( $response );

		if ( 200 !== $status ) {
			return $this->error_from_response( $status, $data );
		}

		// Keep mode must hand back the same kind of image; WebP mode a WebP.
		$expected = Settings::OUTPUT_WEBP === $format ? 'image/webp' : $mime;

		if ( self::detect_mime( $data ) !== $expected ) {
			return new WP_Error(
				'karina_io_invalid_response',
				__( 'The API answered, but the response was not an image in the expected format.', 'karina-image-optimizer' ),
				array( 'status' => $status )
			);
		}

		return array(
			'body'    => $data,
			'mime'    => $expected,
			'headers' => wp_remote_retrieve_headers( $response ),
		);
	}

	/**
	 * Check that the endpoint is reachable and accepts the key, without
	 * spending quota.
	 *
	 * The request deliberately carries no image: the API authenticates the key
	 * first and then rejects the empty request with HTTP 422, and it refunds
	 * requests that fail validation. 422 therefore means "connected".
	 *
	 * @since 1.0.0
	 *
	 * @param string $endpoint Endpoint URL.
	 * @param string $api_key  API key.
	 * @return true|WP_Error
	 */
	public function test_connection( $endpoint, $api_key ) {
		$boundary = $this->boundary();
		$body     = $this->text_part( $boundary, 'karina_io_test', '1' ) . '--' . $boundary . "--\r\n";

		$response = $this->post( $endpoint, $api_key, $boundary, $body, 15 );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 422 === $status || ( $status >= 200 && $status < 300 ) ) {
			return true;
		}

		return $this->error_from_response( $status, (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Send a multipart POST request.
	 *
	 * @param string $endpoint Endpoint URL.
	 * @param string $api_key  API key.
	 * @param string $boundary Multipart boundary.
	 * @param string $body     Encoded multipart body.
	 * @param int    $timeout  Timeout in seconds.
	 * @return array|WP_Error
	 */
	private function post( $endpoint, $api_key, $boundary, $body, $timeout ) {
		if ( '' === $endpoint || '' === $api_key ) {
			return new WP_Error(
				'karina_io_not_configured',
				__( 'Set the API endpoint and API key first.', 'karina-image-optimizer' )
			);
		}

		$args = array(
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'KarinaImageOptimizer/' . KARINA_IO_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
			'headers'     => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Accept'        => 'image/*, application/json',
				'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
			),
			'body'        => $body,
		);

		/**
		 * Filters the HTTP arguments for an API request.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $args     Arguments for wp_remote_post().
		 * @param string $endpoint Endpoint URL.
		 */
		$args = apply_filters( 'karina_io_request_args', $args, $endpoint );

		self::extend_time_limit( (int) $args['timeout'] );

		$response = wp_remote_post( $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'karina_io_http_error',
				/* translators: %s: Error message from the HTTP layer. */
				sprintf( __( 'Could not reach the API: %s', 'karina-image-optimizer' ), $response->get_error_message() )
			);
		}

		return $response;
	}

	/**
	 * Whether PHP's execution time limit can be raised at runtime.
	 *
	 * @since 1.3.2
	 *
	 * @return bool
	 */
	public static function can_extend_time_limit() {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );

		return function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', $disabled, true );
	}

	/**
	 * Make sure PHP does not stop the script while it waits for the API (many
	 * hosts cap scripts at 30 s) and then saves the result.
	 *
	 * @param int $timeout Request timeout in seconds.
	 * @return void
	 */
	private static function extend_time_limit( $timeout ) {
		$limit = (int) ini_get( 'max_execution_time' );

		if ( $limit > 0 && self::can_extend_time_limit() ) {
			// The new limit counts from now: the request plus time to save the files.
			set_time_limit( max( $limit, $timeout + MINUTE_IN_SECONDS ) ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Required: a slow API call must not be cut off by max_execution_time.
		}
	}

	/**
	 * Whether an error means the account needs (more) tokens: the balance is
	 * used up, there is no token package, or the API answered HTTP 402.
	 *
	 * @since 1.4.0
	 *
	 * @param string $code   Error code (as stored by WP_Error / Stats).
	 * @param int    $status HTTP status, 0 when unknown.
	 * @return bool
	 */
	public static function needs_tokens( $code, $status = 0 ) {
		return in_array( (string) $code, array( 'karina_io_api_quota_exhausted', 'karina_io_api_no_subscription' ), true )
			|| 402 === (int) $status;
	}

	/**
	 * Turn a non-success response into a WP_Error, preferring the API's own
	 * message (except for the known account errors of the default service).
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 * @return WP_Error
	 */
	private function error_from_response( $status, $body ) {
		$json    = json_decode( $body, true );
		$code    = 'http_' . $status;
		$message = '';

		if ( is_array( $json ) && isset( $json['error'] ) && is_array( $json['error'] ) ) {
			$code    = isset( $json['error']['code'] ) ? sanitize_key( $json['error']['code'] ) : $code;
			$message = isset( $json['error']['message'] ) ? sanitize_text_field( $json['error']['message'] ) : '';
		} elseif ( is_array( $json ) && isset( $json['message'] ) ) {
			$message = sanitize_text_field( $json['message'] );
		}

		// Known account errors of the default service: use our own (translated)
		// wording rather than the service's.
		switch ( $code ) {
			case 'missing_token':
			case 'invalid_token':
				$message = __( 'The API key is invalid or has expired.', 'karina-image-optimizer' );
				break;
			case 'no_subscription':
				$message = __( 'Your account has no active token package. Buy tokens to start optimizing images.', 'karina-image-optimizer' );
				break;
			case 'quota_exhausted':
				$message = __( 'Your token balance is used up. Buy more tokens to keep optimizing images.', 'karina-image-optimizer' );
				break;
		}

		if ( '' === $message && $status >= 300 && $status < 400 ) {
			$message = __( 'The endpoint redirects. Enter the final URL (for example the https:// address).', 'karina-image-optimizer' );
		}

		if ( '' === $message ) {
			switch ( $status ) {
				case 401:
					$message = __( 'The API key was rejected.', 'karina-image-optimizer' );
					break;
				case 402:
					$message = __( 'Your token balance is used up. Buy more tokens to keep optimizing images.', 'karina-image-optimizer' );
					break;
				case 403:
					$message = __( 'This API key is not allowed to use the service.', 'karina-image-optimizer' );
					break;
				case 413:
					$message = __( 'The image is larger than the API accepts.', 'karina-image-optimizer' );
					break;
				case 429:
					$message = __( 'The API quota is exhausted.', 'karina-image-optimizer' );
					break;
				default:
					/* translators: %d: HTTP status code. */
					$message = sprintf( __( 'The API returned HTTP %d.', 'karina-image-optimizer' ), $status );
			}
		}

		return new WP_Error( 'karina_io_api_' . $code, $message, array( 'status' => $status ) );
	}

	/**
	 * MIME type of an image from its signature, or '' when it is not one of
	 * the formats the API returns.
	 *
	 * @since 1.1.0
	 *
	 * @param string $data Bytes.
	 * @return string
	 */
	public static function detect_mime( $data ) {
		if ( strlen( $data ) < 12 ) {
			return '';
		}

		if ( "\xFF\xD8\xFF" === substr( $data, 0, 3 ) ) {
			return 'image/jpeg';
		}

		if ( "\x89PNG\r\n\x1A\n" === substr( $data, 0, 8 ) ) {
			return 'image/png';
		}

		if ( in_array( substr( $data, 0, 6 ), array( 'GIF87a', 'GIF89a' ), true ) ) {
			return 'image/gif';
		}

		if ( 'BM' === substr( $data, 0, 2 ) ) {
			return 'image/bmp';
		}

		return self::is_webp( $data ) ? 'image/webp' : '';
	}

	/**
	 * Whether a byte string is a WebP file (RIFF....WEBP signature).
	 *
	 * @since 1.0.0
	 *
	 * @param string $data Bytes.
	 * @return bool
	 */
	public static function is_webp( $data ) {
		return strlen( $data ) > 12 && 'RIFF' === substr( $data, 0, 4 ) && 'WEBP' === substr( $data, 8, 4 );
	}

	/**
	 * Random multipart boundary.
	 *
	 * @return string
	 */
	private function boundary() {
		return '----KarinaImageOptimizer' . wp_generate_password( 24, false );
	}

	/**
	 * Encode a file part.
	 *
	 * @param string $boundary Boundary.
	 * @param string $field    Field name.
	 * @param string $filename File name.
	 * @param string $mime     MIME type.
	 * @param string $contents File bytes.
	 * @return string
	 */
	private function file_part( $boundary, $field, $filename, $mime, $contents ) {
		$filename = str_replace( array( '"', "\r", "\n" ), '', $filename );

		return '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="' . $field . '"; filename="' . $filename . "\"\r\n"
			. 'Content-Type: ' . $mime . "\r\n\r\n"
			. $contents . "\r\n";
	}

	/**
	 * Encode a plain text part.
	 *
	 * @param string $boundary Boundary.
	 * @param string $field    Field name.
	 * @param string $value    Value.
	 * @return string
	 */
	private function text_part( $boundary, $field, $value ) {
		return '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="' . $field . "\"\r\n\r\n"
			. $value . "\r\n";
	}
}
