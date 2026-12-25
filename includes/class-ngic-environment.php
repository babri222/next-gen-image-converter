<?php
/**
 * Server capability checks.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Environment
 *
 * Results are cached in a transient so admin pages stay fast. The settings
 * page and plugin activation always refresh the cache.
 */
class NGIC_Environment {

	/**
	 * Transient that holds the last check.
	 */
	const TRANSIENT = 'ngic_environment';

	/**
	 * Returns cached results, running the check if the cache is empty.
	 *
	 * @return array
	 */
	public static function get() {
		$data = get_transient( self::TRANSIENT );
		if ( ! is_array( $data ) ) {
			$data = self::refresh();
		}
		return $data;
	}

	/**
	 * Runs every check and stores the result for 12 hours.
	 *
	 * @return array
	 */
	public static function refresh() {
		$data = self::detect();
		set_transient( self::TRANSIENT, $data, 12 * HOUR_IN_SECONDS );
		return $data;
	}

	/**
	 * True when this server can create WebP files and write them to uploads.
	 *
	 * @return bool
	 */
	public static function can_convert() {
		$data = self::get();
		return ! empty( $data['webp'] ) && ! empty( $data['uploads_writable'] );
	}

	/**
	 * Performs the actual detection.
	 *
	 * @return array
	 */
	private static function detect() {
		global $wp_version;

		$uploads  = wp_upload_dir( null, false );
		$basedir  = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		$htaccess = trailingslashit( $basedir ) . '.htaccess';

		if ( file_exists( $htaccess ) ) {
			$htaccess_writable = wp_is_writable( $htaccess );
		} else {
			$htaccess_writable = '' !== $basedir && wp_is_writable( $basedir );
		}

		return array(
			'webp'              => (bool) wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ),
			'avif'              => (bool) wp_image_editor_supports( array( 'mime_type' => 'image/avif' ) ),
			'editor'            => self::detect_editor(),
			'imagick_loaded'    => extension_loaded( 'imagick' ),
			'gd_loaded'         => extension_loaded( 'gd' ),
			'php_version'       => PHP_VERSION,
			'wp_version'        => $wp_version,
			'server_raw'        => self::server_software_raw(),
			'server'            => self::detect_server(),
			'uploads_dir'       => $basedir,
			'uploads_writable'  => '' !== $basedir && wp_is_writable( $basedir ),
			'htaccess_writable' => (bool) $htaccess_writable,
			'memory_limit'      => (string) ini_get( 'memory_limit' ),
			'checked_at'        => time(),
		);
	}

	/**
	 * Returns the image editor class WordPress would use for WebP
	 * (or for JPEG when WebP is unavailable).
	 *
	 * @return string 'Imagick', 'GD', another class name, or '' if none.
	 */
	private static function detect_editor() {
		if ( ! function_exists( '_wp_image_editor_choose' ) ) {
			return '';
		}

		$class = _wp_image_editor_choose( array( 'mime_type' => 'image/webp' ) );
		if ( ! $class ) {
			$class = _wp_image_editor_choose( array( 'mime_type' => 'image/jpeg' ) );
		}

		if ( 'WP_Image_Editor_Imagick' === $class ) {
			return 'Imagick';
		}
		if ( 'WP_Image_Editor_GD' === $class ) {
			return 'GD';
		}
		return $class ? (string) $class : '';
	}

	/**
	 * Raw SERVER_SOFTWARE value, sanitized.
	 *
	 * @return string
	 */
	private static function server_software_raw() {
		if ( empty( $_SERVER['SERVER_SOFTWARE'] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) );
	}

	/**
	 * Normalised server type.
	 *
	 * @return string 'apache', 'litespeed', 'nginx' or 'unknown'.
	 */
	private static function detect_server() {
		$raw = strtolower( self::server_software_raw() );

		// LiteSpeed must be tested first: it also reports itself as Apache-compatible.
		if ( false !== strpos( $raw, 'litespeed' ) ) {
			return 'litespeed';
		}
		if ( false !== strpos( $raw, 'nginx' ) || false !== strpos( $raw, 'openresty' ) ) {
			return 'nginx';
		}
		if ( false !== strpos( $raw, 'apache' ) ) {
			return 'apache';
		}
		return 'unknown';
	}

	/**
	 * Human-readable server name.
	 *
	 * @param string $server Value from detect_server().
	 * @return string
	 */
	public static function server_label( $server ) {
		$labels = array(
			'apache'    => 'Apache',
			'litespeed' => 'LiteSpeed',
			'nginx'     => 'Nginx',
			'unknown'   => __( 'Unknown', 'next-gen-image-converter' ),
		);
		return isset( $labels[ $server ] ) ? $labels[ $server ] : $labels['unknown'];
	}

	/**
	 * Whether the server understands .htaccess rewrite rules.
	 *
	 * @param array $data Result of get().
	 * @return bool
	 */
	public static function supports_htaccess( $data ) {
		return in_array( $data['server'], array( 'apache', 'litespeed' ), true );
	}
}
