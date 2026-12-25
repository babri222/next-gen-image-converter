<?php
/**
 * Automatic conversion of new uploads and clean-up on delete.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Uploads
 */
class NGIC_Uploads {

	/**
	 * Registers hooks.
	 */
	public function __construct() {
		// Late priority: runs after WordPress (and other plugins) have made every thumbnail.
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_generate_metadata' ), 99, 2 );
		add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ) );
		add_filter( 'big_image_size_threshold', array( $this, 'max_width' ), 20 );
	}

	/**
	 * Largest width/height WordPress keeps for an upload. Bigger uploads get a
	 * scaled-down copy that is used everywhere (WordPress keeps the original as
	 * "original_image"). If another plugin turned scaling off (false), that wins.
	 *
	 * @param int|false $threshold Current value (WordPress default: 2560).
	 * @return int|false
	 */
	public function max_width( $threshold ) {
		if ( false === $threshold ) {
			return $threshold;
		}
		$width = absint( NGIC_Plugin::get_setting( 'max_width' ) );
		return $width >= 1024 ? $width : $threshold;
	}

	/**
	 * Converts a new upload, or new sizes after "Regenerate Thumbnails".
	 * Always returns the metadata unchanged.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function on_generate_metadata( $metadata, $attachment_id ) {
		if ( ! NGIC_Plugin::get_setting( 'auto_convert' ) ) {
			return $metadata;
		}
		if ( ! is_array( $metadata ) || ! NGIC_Converter::is_convertible( $attachment_id ) ) {
			return $metadata;
		}
		if ( ! NGIC_Environment::can_convert() ) {
			return $metadata;
		}

		try {
			NGIC_Converter::convert_attachment( $attachment_id, false, $metadata );
		} catch ( Throwable $e ) {
			NGIC_Converter::log( sprintf( 'Auto-convert failed for attachment %d: %s', $attachment_id, $e->getMessage() ) );
		}

		return $metadata;
	}

	/**
	 * Deletes generated WebP/AVIF files before WordPress deletes the attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function on_delete_attachment( $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}

		try {
			NGIC_Converter::delete_files( $attachment_id );
		} catch ( Throwable $e ) {
			NGIC_Converter::log( sprintf( 'Clean-up failed for attachment %d: %s', $attachment_id, $e->getMessage() ) );
		}
	}
}
