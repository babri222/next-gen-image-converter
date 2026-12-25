<?php
/**
 * Plugin Name:       Next-Gen Image Converter
 * Description:       Converts JPEG and PNG images to WebP, serves them to visitors whose browsers support it, and can compress large uploads.
 * Version:           1.2.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            EaseCodifier
 * Author URI:        https://easecodifier.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       next-gen-image-converter
 * Domain Path:       /languages
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

// Another copy of this plugin (for example in an older folder name) is already running.
if ( defined( 'NGIC_VERSION' ) ) {
	return;
}

define( 'NGIC_VERSION', '1.2.2' );
define( 'NGIC_FILE', __FILE__ );
define( 'NGIC_DIR', plugin_dir_path( __FILE__ ) );
define( 'NGIC_URL', plugin_dir_url( __FILE__ ) );
define( 'NGIC_BASENAME', plugin_basename( __FILE__ ) );

// Autoloader: maps a class such as NGIC_Foo_Bar to class-ngic-foo-bar.php inside includes/ or admin/.
// A closure on purpose: a named function here would clash with an older copy of the plugin.
spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'NGIC_' ) ) {
			return;
		}

		$file = 'class-' . str_replace( '_', '-', strtolower( $class_name ) ) . '.php';

		foreach ( array( 'includes/', 'admin/' ) as $folder ) {
			$path = NGIC_DIR . $folder . $file;
			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'NGIC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'NGIC_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'NGIC_Plugin', 'instance' ) );
