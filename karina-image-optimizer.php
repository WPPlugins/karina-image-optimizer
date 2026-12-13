<?php
/**
 * Plugin Name:       Karina Image Optimizer
 * Plugin URI:        https://karinaco.net/
 * Description:       Automatically optimize images on upload via an external API: keep their format or convert them to WebP.
 * Version:           1.5.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Mohsen Hasanpour
 * Author URI:        https://mohsen-hasanpour.ir
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       karina-image-optimizer
 * Domain Path:       /languages
 *
 * @package Karina_Image_Optimizer
 */

namespace Karina_Image_Optimizer;

defined( 'ABSPATH' ) || exit;

define( 'KARINA_IO_VERSION', '1.5.1' );
define( 'KARINA_IO_FILE', __FILE__ );
define( 'KARINA_IO_PATH', plugin_dir_path( __FILE__ ) );
define( 'KARINA_IO_URL', plugin_dir_url( __FILE__ ) );
define( 'KARINA_IO_BASENAME', plugin_basename( __FILE__ ) );

/*
 * Class loading. A Composer autoloader (vendor/autoload.php) is used when the
 * release ships one, e.g. for scoped third-party libraries; the plugin's own
 * classes are always served by the bundled WPCS-style autoloader.
 */
if ( is_readable( KARINA_IO_PATH . 'vendor/autoload.php' ) ) {
	require_once KARINA_IO_PATH . 'vendor/autoload.php';
}

require_once KARINA_IO_PATH . 'includes/class-autoloader.php';
Autoloader::register();

register_activation_hook( __FILE__, array( Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Activator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'instance' ) );
