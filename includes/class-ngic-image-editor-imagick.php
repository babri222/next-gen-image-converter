<?php
/**
 * Small extension of WordPress's own Imagick editor so metadata can be
 * stripped when saving a WebP copy without resizing.
 *
 * WordPress only strips metadata while resizing; for a full-size copy we call
 * its own strip_meta() method, which keeps colour profiles intact.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';

/**
 * Class NGIC_Image_Editor_Imagick
 */
class NGIC_Image_Editor_Imagick extends WP_Image_Editor_Imagick {

	/**
	 * Strips EXIF/IPTC/XMP data (keeps ICC colour profiles), respecting
	 * WordPress's `image_strip_meta` filter.
	 *
	 * @return true|WP_Error
	 */
	public function ngic_strip_meta() {
		return $this->strip_meta();
	}

	/**
	 * Strongest lossless PNG compression (the same options WordPress uses for
	 * its resized PNGs). Pixels are not changed.
	 *
	 * @return bool
	 */
	public function ngic_png_options() {
		if ( ! $this->image ) {
			return false;
		}
		$this->image->setOption( 'png:compression-filter', '5' );
		$this->image->setOption( 'png:compression-level', '9' );
		$this->image->setOption( 'png:compression-strategy', '1' );
		return true;
	}
}
