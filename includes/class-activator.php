<?php
/**
 * Activation routine.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Seeds the plugin options on activation.
 *
 * @since 1.0.0
 */
final class Activator {

	/**
	 * Create the options with their defaults if they do not exist yet.
	 *
	 * `add_option()` never overwrites, so re-activating keeps the user's
	 * configuration. Neither option is needed on the front end, so neither is
	 * autoloaded.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function activate() {
		add_option( Settings::OPTION, Settings::defaults(), '', false );
		add_option( Stats::OPTION, Stats::defaults(), '', false );
	}

	/**
	 * Pause the background queue and remove its cron event.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function deactivate() {
		Queue::suspend();
	}
}
