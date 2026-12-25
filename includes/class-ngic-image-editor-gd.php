<?php
/**
 * Small extension of WordPress's own GD editor.
 *
 * GD cannot write WebP from palette (8-bit) images such as many optimised
 * PNGs ("Palette image not supported by webp"). This converts the image to
 * true colour first, keeping its transparency.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';

/**
 * Class NGIC_Image_Editor_GD
 */
class NGIC_Image_Editor_GD extends WP_Image_Editor_GD {

	/**
	 * Converts a palette image to true colour (with alpha) if needed.
	 *
	 * @return bool True if the image is now true colour.
	 */
	public function ngic_prepare_for_webp() {
		if ( ! $this->image ) {
			return false;
		}
		if ( imageistruecolor( $this->image ) ) {
			return true;
		}
		if ( ! function_exists( 'imagepalettetotruecolor' ) || ! imagepalettetotruecolor( $this->image ) ) {
			return false;
		}
		imagealphablending( $this->image, false );
		imagesavealpha( $this->image, true );
		return true;
	}
}
