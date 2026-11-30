<?php
/**
 * PSR-4-style autoloader that follows the WordPress file naming convention.
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

/**
 * Maps namespaced classes to WPCS file names:
 *
 *   Karina_Image_Optimizer\Api_Client          => includes/class-api-client.php
 *   Karina_Image_Optimizer\Admin\Settings_Page => admin/class-settings-page.php
 *
 * @since 1.0.0
 */
final class Autoloader {

	/**
	 * Root namespace handled by this autoloader.
	 *
	 * @var string
	 */
	const PREFIX = 'Karina_Image_Optimizer\\';

	/**
	 * Sub-namespace => directory (relative to the plugin root).
	 *
	 * The empty key is the root namespace.
	 *
	 * @var array<string, string>
	 */
	const DIRECTORIES = array(
		''      => 'includes',
		'Admin' => 'admin',
	);

	/**
	 * Register the autoloader with SPL.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class file, if the class belongs to this plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative  = substr( $class_name, strlen( self::PREFIX ) );
		$parts     = explode( '\\', $relative );
		$class     = array_pop( $parts );
		$namespace = implode( '\\', $parts );

		if ( ! isset( self::DIRECTORIES[ $namespace ] ) ) {
			return;
		}

		$file = KARINA_IO_PATH . self::DIRECTORIES[ $namespace ] . '/class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
