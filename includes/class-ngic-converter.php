<?php
/**
 * Conversion engine: converts one file or every file of one attachment.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Converter
 *
 * Result meta `_ngic_data` (per attachment):
 * array(
 *   'format' => 'webp',
 *   'time'   => 1700000000,
 *   'sizes'  => array(
 *     'full' => array( 'file' => 'photo.jpg', 'status' => 'converted', 'orig_bytes' => 1000, 'new_bytes' => 600, 'error' => '' ),
 *     ...
 *   ),
 * )
 */
class NGIC_Converter {

	/**
	 * Post meta key holding conversion results.
	 */
	const META = '_ngic_data';

	/**
	 * Result statuses.
	 */
	const CONVERTED = 'converted';
	const SKIPPED   = 'skipped';
	const FAILED    = 'failed';

	/**
	 * Extensions of every format this plugin may generate (used for clean-up).
	 *
	 * @var string[]
	 */
	private static $generated_extensions = array( 'webp', 'avif' );

	/**
	 * Mime types the user allowed in settings.
	 *
	 * @return string[]
	 */
	public static function allowed_mime_types() {
		$settings = NGIC_Plugin::get_settings();
		$types    = array();
		if ( ! empty( $settings['convert_jpeg'] ) ) {
			$types[] = 'image/jpeg';
		}
		if ( ! empty( $settings['convert_png'] ) ) {
			$types[] = 'image/png';
		}
		return $types;
	}

	/**
	 * Whether this attachment is a type we convert.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_convertible( $attachment_id ) {
		return in_array( get_post_mime_type( $attachment_id ), self::allowed_mime_types(), true );
	}

	/**
	 * Converts the full image, the pre-scaled original and every thumbnail size.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param bool       $force         True to re-create files that already exist.
	 * @param array|null $metadata      Attachment metadata (pass it when WordPress has not saved it yet).
	 * @return array|WP_Error The saved `_ngic_data` array, or an error if nothing could be attempted.
	 */
	public static function convert_attachment( $attachment_id, $force = false, $metadata = null ) {
		$attachment_id = absint( $attachment_id );

		if ( ! NGIC_Environment::can_convert() ) {
			return new WP_Error( 'ngic_unsupported', __( 'This server cannot create WebP images.', 'next-gen-image-converter' ) );
		}
		if ( ! self::is_convertible( $attachment_id ) ) {
			return new WP_Error( 'ngic_type', __( 'This file type is not set to be converted.', 'next-gen-image-converter' ) );
		}

		$files = self::get_attachment_files( $attachment_id, $metadata );
		if ( empty( $files ) ) {
			return new WP_Error( 'ngic_no_files', __( 'The image file could not be found.', 'next-gen-image-converter' ) );
		}

		$previous = $force ? array() : self::get_data( $attachment_id );
		$sizes    = array();
		$done     = array(); // Path => result, so files shared by several sizes are converted once.

		foreach ( $files as $size => $path ) {
			if ( isset( $done[ $path ] ) ) {
				$sizes[ $size ] = $done[ $path ];
				continue;
			}

			$dest = self::destination( $path, 'webp' );

			// Keep earlier results when the WebP file is still there (e.g. regenerated thumbnails).
			if ( ! $force && isset( $previous['sizes'][ $size ] ) && self::CONVERTED === $previous['sizes'][ $size ]['status']
				&& wp_basename( $path ) === $previous['sizes'][ $size ]['file'] && file_exists( $dest ) ) {
				$result = $previous['sizes'][ $size ];
			} elseif ( ! $force && isset( $previous['sizes'][ $size ] ) && self::SKIPPED === $previous['sizes'][ $size ]['status']
				&& wp_basename( $path ) === $previous['sizes'][ $size ]['file'] ) {
				$result = $previous['sizes'][ $size ];
			} else {
				$result = self::convert_file( $path, $dest );
			}

			$done[ $path ]  = $result;
			$sizes[ $size ] = $result;
		}

		$data = array(
			'format' => 'webp',
			'time'   => time(),
			'sizes'  => $sizes,
		);
		update_post_meta( $attachment_id, self::META, $data );

		return $data;
	}

	/**
	 * Converts one image file to WebP.
	 *
	 * @param string $source Absolute path of the JPEG/PNG.
	 * @param string $dest   Absolute path of the WebP to create.
	 * @return array Result: file, status, orig_bytes, new_bytes, error.
	 */
	public static function convert_file( $source, $dest ) {
		$result = array(
			'file'       => wp_basename( $source ),
			'status'     => self::FAILED,
			'orig_bytes' => 0,
			'new_bytes'  => 0,
			'error'      => '',
		);

		try {
			if ( ! self::is_in_uploads( $source ) || ! self::is_in_uploads( $dest ) ) {
				throw new RuntimeException( __( 'File is outside the uploads folder.', 'next-gen-image-converter' ) );
			}
			if ( ! is_readable( $source ) ) {
				throw new RuntimeException( __( 'File is missing or not readable.', 'next-gen-image-converter' ) );
			}

			$orig_bytes           = (int) filesize( $source );
			$result['orig_bytes'] = $orig_bytes;

			$max_mb = (int) NGIC_Plugin::get_setting( 'max_file_size_mb' );
			if ( $max_mb > 0 && $orig_bytes > $max_mb * MB_IN_BYTES ) {
				$result['status'] = self::SKIPPED;
				$result['error']  = __( 'Skipped – file is larger than the size limit.', 'next-gen-image-converter' );
				return $result;
			}

			wp_raise_memory_limit( 'image' );

			$editor = self::get_editor( $source );
			if ( is_wp_error( $editor ) ) {
				throw new RuntimeException( $editor->get_error_message() );
			}

			// Turn by EXIF orientation, because the WebP copy has no EXIF to tell browsers.
			if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
				$editor->maybe_exif_rotate();
			}

			$editor->set_quality( (int) NGIC_Plugin::get_setting( 'quality' ) );

			if ( NGIC_Plugin::get_setting( 'strip_metadata' ) && $editor instanceof NGIC_Image_Editor_Imagick ) {
				$editor->ngic_strip_meta();
			}
			if ( $editor instanceof NGIC_Image_Editor_GD && ! $editor->ngic_prepare_for_webp() ) {
				throw new RuntimeException( __( 'Could not prepare this 8-bit image for WebP.', 'next-gen-image-converter' ) );
			}

			$saved = $editor->save( $dest, 'image/webp' );
			unset( $editor );

			if ( is_wp_error( $saved ) ) {
				throw new RuntimeException( $saved->get_error_message() );
			}
			if ( empty( $saved['path'] ) || wp_normalize_path( $saved['path'] ) !== wp_normalize_path( $dest ) ) {
				// Another plugin changed the output format or name. Remove what was written.
				if ( ! empty( $saved['path'] ) && self::is_in_uploads( $saved['path'] ) && $saved['path'] !== $source ) {
					wp_delete_file( $saved['path'] );
				}
				throw new RuntimeException( __( 'The WebP file was not saved where expected.', 'next-gen-image-converter' ) );
			}

			clearstatcache( true, $dest );
			$new_bytes = file_exists( $dest ) ? (int) filesize( $dest ) : 0;
			if ( $new_bytes <= 0 ) {
				throw new RuntimeException( __( 'The WebP file is empty.', 'next-gen-image-converter' ) );
			}

			if ( $new_bytes >= $orig_bytes ) {
				wp_delete_file( $dest );
				$result['status']    = self::SKIPPED;
				$result['new_bytes'] = $new_bytes;
				$result['error']     = __( 'Skipped – no saving (WebP was not smaller).', 'next-gen-image-converter' );
				return $result;
			}

			$result['status']    = self::CONVERTED;
			$result['new_bytes'] = $new_bytes;
		} catch ( Throwable $e ) {
			$result['status'] = self::FAILED;
			$result['error']  = $e->getMessage();
			self::log( sprintf( 'Failed to convert %s: %s', $source, $e->getMessage() ) );

			if ( file_exists( $dest ) && self::is_in_uploads( $dest ) ) {
				wp_delete_file( $dest );
			}
		}

		return $result;
	}

	/**
	 * Lists every file of an attachment that should be converted.
	 *
	 * @param int        $attachment_id Attachment ID.
	 * @param array|null $metadata      Attachment metadata, or null to load it.
	 * @return array size key => absolute path ('full', 'original_image', thumbnail names).
	 */
	public static function get_attachment_files( $attachment_id, $metadata = null ) {
		$attached = get_attached_file( $attachment_id, true );
		if ( ! $attached ) {
			return array();
		}

		if ( ! is_array( $metadata ) ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
		}

		$dir   = trailingslashit( dirname( $attached ) );
		$files = array( 'full' => $attached );
		$ok    = array( 'image/jpeg', 'image/png' );

		if ( is_array( $metadata ) ) {
			if ( ! empty( $metadata['original_image'] ) ) {
				$files['original_image'] = $dir . wp_basename( $metadata['original_image'] );
			}

			if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
				foreach ( $metadata['sizes'] as $name => $size ) {
					if ( empty( $size['file'] ) ) {
						continue;
					}
					$path = $dir . wp_basename( $size['file'] );
					$mime = ! empty( $size['mime-type'] ) ? $size['mime-type'] : wp_check_filetype( $path )['type'];
					if ( in_array( $mime, $ok, true ) ) {
						$files[ (string) $name ] = $path;
					}
				}
			}
		}

		return $files;
	}

	/**
	 * Deletes every generated WebP/AVIF file of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int Number of files deleted.
	 */
	public static function delete_files( $attachment_id ) {
		$deleted = 0;
		$paths   = array_unique( array_values( self::get_attachment_files( $attachment_id ) ) );

		// Also include files recorded earlier that may no longer be in the metadata.
		$data     = self::get_data( $attachment_id );
		$attached = get_attached_file( $attachment_id, true );
		if ( $attached && ! empty( $data['sizes'] ) ) {
			$dir = trailingslashit( dirname( $attached ) );
			foreach ( $data['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$paths[] = $dir . wp_basename( $size['file'] );
				}
			}
			$paths = array_unique( $paths );
		}

		foreach ( $paths as $path ) {
			foreach ( self::$generated_extensions as $ext ) {
				$file = self::destination( $path, $ext );
				if ( file_exists( $file ) && self::is_in_uploads( $file ) ) {
					wp_delete_file( $file );
					if ( ! file_exists( $file ) ) {
						++$deleted;
					}
				}
			}
		}

		return $deleted;
	}

	/**
	 * Removes all generated files and the stored results of an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int Number of files deleted.
	 */
	public static function revert( $attachment_id ) {
		$deleted = self::delete_files( $attachment_id );
		delete_post_meta( $attachment_id, self::META );
		return $deleted;
	}

	/**
	 * Totals for one attachment's results. Files shared by several sizes are counted once.
	 *
	 * @param array $data `_ngic_data` array.
	 * @return array converted, skipped, failed (file counts), orig_bytes and new_bytes
	 *               (converted files only), first_error.
	 */
	public static function summarize( $data ) {
		$summary = array(
			'converted'   => 0,
			'skipped'     => 0,
			'failed'      => 0,
			'orig_bytes'  => 0,
			'new_bytes'   => 0,
			'first_error' => '',
		);

		if ( empty( $data['sizes'] ) || ! is_array( $data['sizes'] ) ) {
			return $summary;
		}

		$seen = array();
		foreach ( $data['sizes'] as $size ) {
			$file = isset( $size['file'] ) ? $size['file'] : '';
			if ( isset( $seen[ $file ] ) ) {
				continue;
			}
			$seen[ $file ] = true;

			$status = isset( $size['status'] ) ? $size['status'] : self::FAILED;
			if ( self::CONVERTED === $status ) {
				++$summary['converted'];
				$summary['orig_bytes'] += (int) $size['orig_bytes'];
				$summary['new_bytes']  += (int) $size['new_bytes'];
			} elseif ( self::SKIPPED === $status ) {
				++$summary['skipped'];
			} else {
				++$summary['failed'];
				if ( '' === $summary['first_error'] && ! empty( $size['error'] ) ) {
					$summary['first_error'] = $size['error'];
				}
			}
		}

		return $summary;
	}

	/**
	 * Stored results for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Empty array when never converted.
	 */
	public static function get_data( $attachment_id ) {
		$data = get_post_meta( $attachment_id, self::META, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Path of the generated sibling: photo.jpg → photo.jpg.webp.
	 *
	 * @param string $path Original file path.
	 * @param string $ext  'webp' or 'avif'.
	 * @return string
	 */
	public static function destination( $path, $ext = 'webp' ) {
		return $path . '.' . $ext;
	}

	/**
	 * True if the path is inside this site's uploads folder (blocks path traversal).
	 * The file itself does not need to exist; its folder does.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function is_in_uploads( $path ) {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) || '' === (string) $path ) {
			return false;
		}

		$base = realpath( $uploads['basedir'] );
		$dir  = realpath( dirname( $path ) );
		if ( false === $base || false === $dir ) {
			return false;
		}

		$base = trailingslashit( wp_normalize_path( $base ) );
		$dir  = trailingslashit( wp_normalize_path( $dir ) );

		// Windows paths are case-insensitive.
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$base = strtolower( $base );
			$dir  = strtolower( $dir );
		}

		// realpath() has already resolved any "../" in the folder part.
		return 0 === strpos( $dir, $base );
	}

	/**
	 * Gets a WordPress image editor, swapping in our small subclasses of
	 * WordPress's own Imagick/GD editors (metadata stripping, 8-bit PNGs).
	 *
	 * @param string $source File path.
	 * @return WP_Image_Editor|WP_Error
	 */
	public static function get_editor( $source ) {
		$swap = static function ( $editors ) {
			$map = array(
				'WP_Image_Editor_Imagick' => 'NGIC_Image_Editor_Imagick',
				'WP_Image_Editor_GD'      => 'NGIC_Image_Editor_GD',
			);
			foreach ( $map as $core => $ours ) {
				$index = array_search( $core, $editors, true );
				if ( false !== $index && class_exists( $ours ) ) {
					$editors[ $index ] = $ours;
				}
			}
			return $editors;
		};

		add_filter( 'wp_image_editors', $swap, 999 );
		$editor = wp_get_image_editor( $source );
		remove_filter( 'wp_image_editors', $swap, 999 );

		return $editor;
	}

	/**
	 * Writes to the debug log when WP_DEBUG_LOG is on.
	 *
	 * @param string $message Message.
	 */
	public static function log( $message ) {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only when WP_DEBUG_LOG is on.
			error_log( '[Next-Gen Image Converter] ' . $message );
		}
	}
}
