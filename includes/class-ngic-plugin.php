<?php
/**
 * Main plugin class: holds settings and wires the other classes together.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Plugin
 */
final class NGIC_Plugin {

	/**
	 * Option name for all plugin settings (stored per site).
	 */
	const OPTION = 'ngic_settings';

	/**
	 * Single instance.
	 *
	 * @var NGIC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the single instance, creating it on first call.
	 *
	 * @return NGIC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks. No translated strings here: WordPress loads translations later.
	 */
	private function __construct() {
		// Uploads can happen outside wp-admin too (REST API, block editor), so always load.
		new NGIC_Uploads();
		new NGIC_Optimizer(); // Shrinks new uploads (setting) + dry-run AJAX handler.
		new NGIC_Stats(); // Clears cached totals when results change (uploads can happen anywhere).

		// Front-end <picture> rewriting (does nothing unless that mode is chosen).
		if ( ! is_admin() ) {
			new NGIC_Delivery();
			new NGIC_Loading(); // Lazy-loading, fetchpriority, width/height (does nothing when turned off).
		}

		if ( is_admin() ) {
			new NGIC_Admin();
			new NGIC_Bulk(); // AJAX handlers (admin-ajax.php counts as admin).
			new NGIC_Media_Library();
		}
	}

	/**
	 * Default values for every setting.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'format'              => 'webp',
			'quality'             => 80,
			'auto_convert'        => 1,
			'convert_jpeg'        => 1,
			'convert_png'         => 1,
			'delivery_mode'       => 'picture', // picture | rewrite | off.
			'full_page'           => 0,
			'cdn_url'             => '',
			'strip_metadata'      => 1,
			'max_file_size_mb'    => 0, // 0 = no limit.
			'batch_size'          => 5,
			'lazy_load'           => 1, // Image loading attributes (lazy, fetchpriority, width/height).
			'lazy_skip'           => 2, // Images at the top of each page that are not lazy-loaded.
			'max_width'           => 2048, // Uploads bigger than this are scaled down by WordPress (big_image_size_threshold).
			'opt_on_upload'       => 1, // Resize/recompress the uploaded JPEG/PNG itself.
			'opt_target_kb'       => 500, // Target file size for uploaded images.
			'opt_quality'         => 82, // JPEG quality to start from (steps down to 70 to reach the target).
			'opt_backup'          => 1, // Keep a copy of the uploaded original in uploads/ngic-backups/.
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Returns all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Returns one setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed|null
	 */
	public static function get_setting( $key ) {
		$settings = self::get_settings();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Activation: store defaults and run the environment check.
	 */
	public static function activate() {
		add_option( self::OPTION, self::defaults() );
		update_option( 'ngic_version', NGIC_VERSION );
		NGIC_Environment::refresh();
		NGIC_Delivery::sync_htaccess(); // Re-adds .htaccess rules if "Server rewrite" mode was chosen before.
	}

	/**
	 * Deactivation: remove .htaccess rules and clear cached data.
	 */
	public static function deactivate() {
		NGIC_Delivery::remove_rules();
		delete_transient( NGIC_Environment::TRANSIENT );
	}
}
