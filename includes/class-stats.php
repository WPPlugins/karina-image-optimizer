<?php
/**
 * Running totals shown on the settings page.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Stores optimization counters and the last API error.
 *
 * @since 1.0.0
 */
final class Stats {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	const OPTION = 'karina_io_stats';

	/**
	 * Default counters.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'optimized'    => 0,
			'skipped'      => 0,
			'failed'       => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
			'last_error'   => null,
		);
	}

	/**
	 * Current counters.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public function all() {
		$stored = get_option( self::OPTION, array() );

		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	/**
	 * Record a replaced image.
	 *
	 * @since 1.0.0
	 *
	 * @param int $bytes_before Original size.
	 * @param int $bytes_after  Optimized size.
	 * @return void
	 */
	public function record_success( $bytes_before, $bytes_after ) {
		$stats = $this->all();

		++$stats['optimized'];
		$stats['bytes_before'] += (int) $bytes_before;
		$stats['bytes_after']  += (int) $bytes_after;

		$this->save( $stats );
	}

	/**
	 * Record an image that was processed but kept as-is.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function record_skip() {
		$stats = $this->all();

		++$stats['skipped'];

		$this->save( $stats );
	}

	/**
	 * Record a failed API call.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Error $error What went wrong.
	 * @return void
	 */
	public function record_failure( WP_Error $error ) {
		$stats = $this->all();

		$data = $error->get_error_data();

		++$stats['failed'];
		$stats['last_error'] = array(
			'code'    => (string) $error->get_error_code(),
			'message' => (string) $error->get_error_message(),
			'status'  => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0,
			'time'    => time(),
		);

		$this->save( $stats );
	}

	/**
	 * Reset all counters.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function reset() {
		$this->save( self::defaults() );
	}

	/**
	 * Persist the counters (never autoloaded).
	 *
	 * @param array $stats Counters.
	 * @return void
	 */
	private function save( array $stats ) {
		update_option( self::OPTION, $stats, false );
	}
}
