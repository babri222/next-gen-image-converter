<?php
/**
 * Shrinks uploaded JPEG/PNG files themselves (not only the WebP copies):
 *
 * - Images wider or taller than the "Maximum image size" are resized to fit it.
 * - JPEGs bigger than the "Target file size" are recompressed, starting at the
 *   JPEG quality setting and stepping down to MIN_QUALITY until they fit.
 * - PNGs get the strongest lossless compression only (no colours are lost),
 *   so photo PNGs may stay above the target.
 * - The file name and URL never change. A backup of the original goes to
 *   uploads/ngic-backups/ (same year/month folders) before anything is replaced.
 *
 * Runs on new uploads (wp_handle_upload) and, as a dry run, from the
 * "Optimize images" tab.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Optimizer
 */
class NGIC_Optimizer {

	/**
	 * Attachment meta: backup file, relative to the uploads folder.
	 */
	const META_BACKUP = '_ngic_backup';

	/**
	 * Attachment meta: set once the main file was optimized (or could not be made
	 * smaller), so it is never compressed twice.
	 */
	const META_DONE = '_ngic_optimized';

	/**
	 * Transient that stops two tabs from optimizing at the same time.
	 */
	const LOCK = 'ngic_optimize_lock';

	/**
	 * Option holding the action log (newest first).
	 */
	const LOG = 'ngic_optimize_log';

	/**
	 * Most log entries kept.
	 */
	const LOG_MAX = 500;

	/**
	 * Lowest JPEG quality used to reach the target size.
	 */
	const MIN_QUALITY = 70;

	/**
	 * JPEG quality step.
	 */
	const QUALITY_STEP = 4;

	/**
	 * Backup folder inside uploads.
	 */
	const BACKUP_DIR = 'ngic-backups';

	/**
	 * AJAX nonce action.
	 */
	const NONCE = 'ngic_optimize';

	/**
	 * Uploads optimized in this request: normalized path => backup + image meta.
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Registers hooks.
	 */
	public function __construct() {
		add_filter( 'wp_handle_upload', array( $this, 'on_upload' ), 20, 2 );
		add_filter( 'wp_read_image_metadata', array( $this, 'keep_image_meta' ), 10, 2 );
		add_action( 'add_attachment', array( $this, 'remember_backup' ) );

		if ( is_admin() ) {
			add_action( 'wp_ajax_ngic_optimize_scan', array( $this, 'ajax_scan' ) );
			add_action( 'wp_ajax_ngic_optimize_run', array( $this, 'ajax_run' ) );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Settings.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Current limits.
	 *
	 * @return array bytes (target size), max (px), quality, floor.
	 */
	public static function limits() {
		$quality = min( 100, max( 1, (int) NGIC_Plugin::get_setting( 'opt_quality' ) ) );
		return array(
			'bytes'   => max( 1, (int) NGIC_Plugin::get_setting( 'opt_target_kb' ) ) * KB_IN_BYTES,
			'max'     => max( 1024, (int) NGIC_Plugin::get_setting( 'max_width' ) ),
			'quality' => $quality,
			'floor'   => min( $quality, self::MIN_QUALITY ),
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * One file.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Optimizes one JPEG/PNG file, or only works out the result (dry run).
	 *
	 * @param string $path  Absolute path inside uploads.
	 * @param bool   $write True to replace the file (after a backup), false for a dry run.
	 * @param bool   $backup True to back up the original before replacing it.
	 * @return array status (fine|optimized|no_saving|failed), old/new bytes and size,
	 *               quality, resized, under_target, backup (relative path), error.
	 */
	public static function optimize_file( $path, $write = false, $backup = true ) {
		$result = array(
			'status'       => 'failed',
			'old_bytes'    => 0,
			'old_w'        => 0,
			'old_h'        => 0,
			'new_bytes'    => 0,
			'new_w'        => 0,
			'new_h'        => 0,
			'quality'      => 0,
			'resized'      => false,
			'under_target' => false,
			'backup'       => '',
			'error'        => '',
		);
		$tmp = '';

		try {
			if ( ! NGIC_Converter::is_in_uploads( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				throw new RuntimeException( __( 'File is missing or outside the uploads folder.', 'next-gen-image-converter' ) );
			}

			$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Broken files are reported below.
			if ( ! $info || ! in_array( $info['mime'], array( 'image/jpeg', 'image/png' ), true ) ) {
				throw new RuntimeException( __( 'Not a JPEG or PNG image.', 'next-gen-image-converter' ) );
			}

			$limits              = self::limits();
			$result['old_bytes'] = (int) filesize( $path );
			$result['old_w']     = (int) $info[0];
			$result['old_h']     = (int) $info[1];
			$too_wide            = $result['old_w'] > $limits['max'] || $result['old_h'] > $limits['max'];
			$too_heavy           = $result['old_bytes'] > $limits['bytes'];

			if ( ! $too_wide && ! $too_heavy ) {
				$result['status']       = 'fine';
				$result['new_bytes']    = $result['old_bytes'];
				$result['new_w']        = $result['old_w'];
				$result['new_h']        = $result['old_h'];
				$result['under_target'] = true;
				return $result;
			}

			wp_raise_memory_limit( 'image' );

			$editor = NGIC_Converter::get_editor( $path );
			if ( is_wp_error( $editor ) ) {
				throw new RuntimeException( $editor->get_error_message() );
			}

			// Turn the pixels by the EXIF orientation: the saved file has no EXIF to tell browsers.
			if ( 'image/jpeg' === $info['mime'] && method_exists( $editor, 'maybe_exif_rotate' ) ) {
				$editor->maybe_exif_rotate();
			}

			if ( $too_wide ) {
				$resized = $editor->resize( $limits['max'], $limits['max'], false );
				if ( is_wp_error( $resized ) ) {
					throw new RuntimeException( $resized->get_error_message() );
				}
				$result['resized'] = true;
			} elseif ( $editor instanceof NGIC_Image_Editor_Imagick ) {
				$editor->ngic_strip_meta(); // WordPress does this itself when resizing.
			}

			if ( 'image/png' === $info['mime'] && $editor instanceof NGIC_Image_Editor_Imagick ) {
				$editor->ngic_png_options();
			}

			$ext = 'image/png' === $info['mime'] ? 'png' : 'jpg';
			$tmp = trailingslashit( dirname( $path ) ) . 'ngic-tmp-' . wp_generate_password( 10, false ) . '.' . $ext;
			if ( ! NGIC_Converter::is_in_uploads( $tmp ) ) {
				throw new RuntimeException( __( 'File is missing or outside the uploads folder.', 'next-gen-image-converter' ) );
			}

			// JPEG: lower the quality step by step until the file fits. PNG: one lossless save.
			$qualities = array( $limits['quality'] );
			if ( 'image/jpeg' === $info['mime'] ) {
				for ( $q = $limits['quality'] - self::QUALITY_STEP; $q > $limits['floor']; $q -= self::QUALITY_STEP ) {
					$qualities[] = $q;
				}
				if ( $limits['floor'] < $limits['quality'] ) {
					$qualities[] = $limits['floor'];
				}
			}

			foreach ( $qualities as $quality ) {
				if ( 'image/jpeg' === $info['mime'] ) {
					$editor->set_quality( $quality );
				}
				$saved = $editor->save( $tmp, $info['mime'] );
				if ( is_wp_error( $saved ) ) {
					throw new RuntimeException( $saved->get_error_message() );
				}
				if ( empty( $saved['path'] ) || wp_normalize_path( $saved['path'] ) !== wp_normalize_path( $tmp ) ) {
					if ( ! empty( $saved['path'] ) && $saved['path'] !== $path && NGIC_Converter::is_in_uploads( $saved['path'] ) ) {
						wp_delete_file( $saved['path'] );
					}
					throw new RuntimeException( __( 'The compressed file was not saved where expected.', 'next-gen-image-converter' ) );
				}
				clearstatcache( true, $tmp );
				$result['new_bytes'] = (int) filesize( $tmp );
				$result['new_w']     = (int) $saved['width'];
				$result['new_h']     = (int) $saved['height'];
				$result['quality']   = 'image/jpeg' === $info['mime'] ? (int) $quality : 0;
				if ( $result['new_bytes'] <= $limits['bytes'] ) {
					break;
				}
			}
			unset( $editor );

			if ( $result['new_bytes'] <= 0 ) {
				throw new RuntimeException( __( 'The compressed file is empty.', 'next-gen-image-converter' ) );
			}

			// Not resized and not smaller: keep the original.
			if ( ! $result['resized'] && $result['new_bytes'] >= $result['old_bytes'] ) {
				wp_delete_file( $tmp );
				$result['status']       = 'no_saving';
				$result['new_bytes']    = $result['old_bytes'];
				$result['new_w']        = $result['old_w'];
				$result['new_h']        = $result['old_h'];
				$result['quality']      = 0;
				$result['under_target'] = false;
				return $result;
			}

			$result['under_target'] = $result['new_bytes'] <= $limits['bytes'];
			$result['status']       = 'optimized';

			if ( ! $write ) {
				wp_delete_file( $tmp );
				return $result;
			}

			if ( $backup ) {
				$copy = self::backup( $path );
				if ( is_wp_error( $copy ) ) {
					throw new RuntimeException( $copy->get_error_message() );
				}
				$result['backup'] = $copy;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Same folder, atomic replace; reported below.
			if ( ! @rename( $tmp, $path ) ) {
				throw new RuntimeException( __( 'Could not replace the original file.', 'next-gen-image-converter' ) );
			}
			$tmp = '';
			clearstatcache( true, $path );
		} catch ( Throwable $e ) {
			$result['status'] = 'failed';
			$result['error']  = $e->getMessage();
			NGIC_Converter::log( sprintf( 'Optimize failed for %s: %s', $path, $e->getMessage() ) );
		}

		if ( '' !== $tmp && file_exists( $tmp ) && NGIC_Converter::is_in_uploads( $tmp ) ) {
			wp_delete_file( $tmp );
		}

		return $result;
	}

	/**
	 * Copies a file to uploads/ngic-backups/, keeping its year/month folders.
	 * An existing backup is never overwritten (a new name is used instead).
	 *
	 * @param string $path File inside uploads.
	 * @return string|WP_Error Backup path relative to the uploads folder.
	 */
	public static function backup( $path ) {
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$file    = wp_normalize_path( $path );

		if ( 0 !== stripos( $file, $base ) || ! NGIC_Converter::is_in_uploads( $path ) ) {
			return new WP_Error( 'ngic_backup_path', __( 'Backup failed: the file is outside the uploads folder.', 'next-gen-image-converter' ) );
		}

		$relative = substr( $file, strlen( $base ) );
		$sub      = dirname( $relative );
		$root     = $base . self::BACKUP_DIR;
		$dir      = '.' === $sub ? $root : $root . '/' . $sub;

		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'ngic_backup_dir', __( 'Backup failed: the backup folder could not be created.', 'next-gen-image-converter' ) );
		}
		self::protect_backup_dir( $root );

		$name = wp_unique_filename( $dir, wp_basename( $file ) );
		$dest = trailingslashit( $dir ) . $name;

		if ( ! @copy( $path, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
			return new WP_Error( 'ngic_backup_copy', __( 'Backup failed: the file could not be copied.', 'next-gen-image-converter' ) );
		}
		clearstatcache( true, $dest );
		if ( ! file_exists( $dest ) || filesize( $dest ) !== filesize( $path ) ) {
			wp_delete_file( $dest );
			return new WP_Error( 'ngic_backup_copy', __( 'Backup failed: the copy is incomplete.', 'next-gen-image-converter' ) );
		}

		return substr( wp_normalize_path( $dest ), strlen( $base ) );
	}

	/**
	 * Stops folder listing of the backup folder.
	 *
	 * @param string $root Backup folder.
	 */
	private static function protect_backup_dir( $root ) {
		$index = trailingslashit( $root ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small static file.
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Optional.
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * New uploads.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Optimizes a JPEG/PNG right after it is uploaded, before WordPress makes
	 * the thumbnails and the plugin makes the WebP copies.
	 *
	 * @param array  $upload  file, url, type (or error).
	 * @param string $context 'upload' or 'sideload'.
	 * @return array Unchanged.
	 */
	public function on_upload( $upload, $context = 'upload' ) {
		if ( ! NGIC_Plugin::get_setting( 'opt_on_upload' ) ) {
			return $upload;
		}
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return $upload;
		}
		if ( ! in_array( $upload['type'], array( 'image/jpeg', 'image/png' ), true ) ) {
			return $upload;
		}

		$path = $upload['file'];

		try {
			// Read title/caption/credit now: compressing removes the embedded data
			// that WordPress reads later to fill them in.
			if ( ! function_exists( 'wp_read_image_metadata' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}
			$image_meta = wp_read_image_metadata( $path );

			$result = self::optimize_file( $path, true, (bool) NGIC_Plugin::get_setting( 'opt_backup' ) );

			if ( 'optimized' === $result['status'] || 'no_saving' === $result['status'] ) {
				if ( 'optimized' === $result['status'] && is_array( $image_meta ) ) {
					$image_meta['orientation'] = 1; // The pixels are already turned the right way.
				}
				self::$pending[ self::key( $path ) ] = array(
					'backup' => $result['backup'],
					'meta'   => 'optimized' === $result['status'] ? $image_meta : null,
					'result' => $result,
				);
			}
			if ( 'fine' !== $result['status'] ) {
				self::add_log( $path, 0, 'upload', $result );
			}
		} catch ( Throwable $e ) {
			NGIC_Converter::log( sprintf( 'Optimize on upload failed for %s: %s', $path, $e->getMessage() ) );
		}

		return $upload;
	}

	/**
	 * Gives WordPress the title/caption/credit read before compression.
	 *
	 * @param array  $meta Image meta read from the (compressed) file.
	 * @param string $file File path.
	 * @return array
	 */
	public function keep_image_meta( $meta, $file ) {
		$key = self::key( $file );
		if ( isset( self::$pending[ $key ] ) && is_array( self::$pending[ $key ]['meta'] ) ) {
			return self::$pending[ $key ]['meta'];
		}
		return $meta;
	}

	/**
	 * Stores the backup location on the new attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function remember_backup( $attachment_id ) {
		$file = get_attached_file( $attachment_id, true );
		if ( ! $file ) {
			return;
		}
		$key = self::key( $file );
		if ( empty( self::$pending[ $key ] ) ) {
			return;
		}
		if ( '' !== self::$pending[ $key ]['backup'] ) {
			update_post_meta( $attachment_id, self::META_BACKUP, self::$pending[ $key ]['backup'] );
		}
		self::mark_done( $attachment_id, self::$pending[ $key ]['result'] ); // Never compressed twice.
		self::fill_log_id( $file, $attachment_id );
	}

	/**
	 * Comparable form of a path.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function key( $path ) {
		$path = wp_normalize_path( (string) $path );
		return '\\' === DIRECTORY_SEPARATOR ? strtolower( $path ) : $path;
	}

	/*
	 * ------------------------------------------------------------------
	 * Log.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Adds one entry to the action log.
	 *
	 * @param string $path          File.
	 * @param int    $attachment_id Attachment ID (0 if not known yet).
	 * @param string $source        'upload' or 'tool'.
	 * @param array  $result        Result of optimize_file().
	 */
	public static function add_log( $path, $attachment_id, $source, $result ) {
		$result = wp_parse_args(
			$result,
			array(
				'status'    => 'failed',
				'old_bytes' => 0,
				'new_bytes' => 0,
				'old_w'     => 0,
				'old_h'     => 0,
				'new_w'     => 0,
				'new_h'     => 0,
				'quality'   => 0,
				'backup'    => '',
				'error'     => '',
			)
		);
		$log = get_option( self::LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'      => time(),
				'file'      => self::relative( $path ),
				'id'        => (int) $attachment_id,
				'source'    => $source,
				'status'    => $result['status'],
				'old_bytes' => (int) $result['old_bytes'],
				'new_bytes' => (int) $result['new_bytes'],
				'old_size'  => $result['old_w'] . '×' . $result['old_h'],
				'new_size'  => $result['new_w'] . '×' . $result['new_h'],
				'quality'   => (int) $result['quality'],
				'backup'    => (string) $result['backup'],
				'error'     => (string) $result['error'],
			)
		);
		update_option( self::LOG, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/**
	 * Fills in the attachment ID of the newest log entry for a file.
	 *
	 * @param string $path          File.
	 * @param int    $attachment_id Attachment ID.
	 */
	private static function fill_log_id( $path, $attachment_id ) {
		$log = get_option( self::LOG, array() );
		if ( ! is_array( $log ) ) {
			return;
		}
		$file = self::relative( $path );
		foreach ( $log as $i => $entry ) {
			if ( isset( $entry['file'] ) && $entry['file'] === $file && empty( $entry['id'] ) ) {
				$log[ $i ]['id'] = (int) $attachment_id;
				update_option( self::LOG, $log, false );
				return;
			}
		}
	}

	/**
	 * Returns the action log (newest first).
	 *
	 * @return array[]
	 */
	public static function get_log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Path relative to the uploads folder (for display and the log).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function relative( $path ) {
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$file    = wp_normalize_path( $path );
		return 0 === stripos( $file, $base ) ? substr( $file, strlen( $base ) ) : wp_basename( $file );
	}

	/*
	 * ------------------------------------------------------------------
	 * Existing images: dry run.
	 * ------------------------------------------------------------------
	 */

	/**
	 * JPEG/PNG attachments after an ID.
	 *
	 * @param int  $after_id Only IDs above this.
	 * @param int  $limit    How many (0 = count only).
	 * @return int[]|int IDs, or the count when $limit is 0.
	 */
	public static function library_ids( $after_id, $limit ) {
		global $wpdb;

		if ( 0 === $limit ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes constantly.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type IN ( 'image/jpeg', 'image/png' ) AND ID > %d",
					(int) $after_id
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes constantly.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type IN ( 'image/jpeg', 'image/png' ) AND ID > %d ORDER BY ID ASC LIMIT %d",
				(int) $after_id,
				max( 1, (int) $limit )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Dry run for one attachment: what would happen to its main file.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Row for the results table.
	 */
	public static function dry_run_attachment( $attachment_id ) {
		$path   = get_attached_file( $attachment_id, true );
		if ( self::is_done( $attachment_id ) ) {
			return self::row( $attachment_id, $path, array( 'status' => 'done' ) );
		}
		if ( ! self::has_details( $attachment_id ) ) {
			return self::row( $attachment_id, $path, array( 'status' => 'fine' ) );
		}
		$result = $path ? self::optimize_file( $path, false ) : array(
			'status' => 'failed',
			'error'  => __( 'The image file could not be found.', 'next-gen-image-converter' ),
		);

		$result = wp_parse_args(
			$result,
			array(
				'old_bytes'    => 0,
				'new_bytes'    => 0,
				'old_w'        => 0,
				'old_h'        => 0,
				'new_w'        => 0,
				'new_h'        => 0,
				'quality'      => 0,
				'resized'      => false,
				'under_target' => false,
				'error'        => '',
			)
		);

		return array(
			'id'           => (int) $attachment_id,
			'file'         => $path ? self::relative( $path ) : '#' . $attachment_id,
			'link'         => get_edit_post_link( $attachment_id, 'raw' ),
			'status'       => $result['status'],
			'old_bytes'    => (int) $result['old_bytes'],
			'new_bytes'    => (int) $result['new_bytes'],
			'old_size'     => $result['old_w'] . '×' . $result['old_h'],
			'new_size'     => $result['new_w'] . '×' . $result['new_h'],
			'old_human'    => size_format( (int) $result['old_bytes'], 1 ),
			'new_human'    => size_format( (int) $result['new_bytes'], 1 ),
			'quality'      => (int) $result['quality'],
			'resized'      => (bool) $result['resized'],
			'under_target' => (bool) $result['under_target'],
			'error'        => (string) $result['error'],
		);
	}

	/**
	 * AJAX: dry run for the next batch of attachments. Changes nothing.
	 */
	public function ajax_scan() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'next-gen-image-converter' ) ), 403 );
		}

		$after = isset( $_POST['after'] ) ? absint( wp_unslash( $_POST['after'] ) ) : 0;
		$batch = max( 1, min( 50, (int) NGIC_Plugin::get_setting( 'batch_size' ) ) );

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Only for this one batch request; may be disabled on shared hosting.
			@set_time_limit( 120 );
		}

		$ids  = self::library_ids( $after, $batch );
		$rows = array();
		$last = $after;
		foreach ( $ids as $id ) {
			$rows[] = self::dry_run_attachment( $id );
			$last   = $id;
		}

		wp_send_json_success(
			array(
				'rows'  => $rows,
				'after' => $last,
				'total' => 0 === $after ? self::library_ids( 0, 0 ) : null,
				'done'  => count( $ids ) < $batch || 0 === self::library_ids( $last, 0 ),
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Existing images: apply and restore.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Remembers that an attachment was handled, so it is never compressed twice
	 * (compressing a compressed JPEG again would only lose quality).
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $result        Result of optimize_file().
	 */
	public static function mark_done( $attachment_id, $result ) {
		update_post_meta(
			$attachment_id,
			self::META_DONE,
			array(
				'time'      => time(),
				'status'    => $result['status'],
				'old_bytes' => (int) $result['old_bytes'],
				'new_bytes' => (int) $result['new_bytes'],
			)
		);
	}

	/**
	 * Whether an attachment was already optimized (or found impossible to shrink).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_done( $attachment_id ) {
		return '' !== get_post_meta( $attachment_id, self::META_DONE, true );
	}

	/**
	 * Whether WordPress has image details (sizes) for an attachment. Files without
	 * them, such as page-builder screenshots, are not regular images: left alone.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private static function has_details( $attachment_id ) {
		$meta = wp_get_attachment_metadata( $attachment_id );
		return is_array( $meta ) && ! empty( $meta['width'] );
	}

	/**
	 * Absolute path of an attachment's backup, or false when there is none
	 * (or the stored path is not inside the backup folder).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|false
	 */
	public static function backup_path( $attachment_id ) {
		$relative = (string) get_post_meta( $attachment_id, self::META_BACKUP, true );
		if ( '' === $relative || false !== strpos( $relative, '..' ) || 0 !== strpos( $relative, self::BACKUP_DIR . '/' ) ) {
			return false;
		}
		$uploads = wp_upload_dir( null, false );
		$path    = trailingslashit( $uploads['basedir'] ) . $relative;
		return is_file( $path ) && NGIC_Converter::is_in_uploads( $path ) ? $path : false;
	}

	/**
	 * Optimizes the main file of one existing attachment (backup always made),
	 * then rebuilds its sizes and WebP copies.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Row for the results table (same shape as the dry run).
	 */
	public static function apply_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$path          = get_attached_file( $attachment_id, true );

		if ( self::is_done( $attachment_id ) ) {
			return self::row( $attachment_id, $path, array( 'status' => 'done' ) );
		}
		if ( ! $path ) {
			return self::row( $attachment_id, $path, array( 'error' => __( 'The image file could not be found.', 'next-gen-image-converter' ) ) );
		}
		if ( ! self::has_details( $attachment_id ) ) {
			return self::row( $attachment_id, $path, array( 'status' => 'fine' ) );
		}

		$result   = self::optimize_file( $path, true, true );

		if ( 'optimized' === $result['status'] ) {
			if ( '' !== $result['backup'] && ! self::backup_path( $attachment_id ) ) {
				update_post_meta( $attachment_id, self::META_BACKUP, $result['backup'] );
			}
			try {
				self::refresh_attachment( $attachment_id );
			} catch ( Throwable $e ) {
				$result['error'] = $e->getMessage();
				NGIC_Converter::log( sprintf( 'Rebuilding sizes failed for %d: %s', $attachment_id, $e->getMessage() ) );
			}
		}
		if ( 'optimized' === $result['status'] || 'no_saving' === $result['status'] ) {
			self::mark_done( $attachment_id, $result );
		}
		if ( 'fine' !== $result['status'] ) {
			self::add_log( $path, $attachment_id, 'tool', $result );
		}

		return self::row( $attachment_id, $path, $result );
	}

	/**
	 * Puts the backup back in place of the current file, rebuilds sizes and WebP
	 * copies, then deletes the backup.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Row: status restored|failed, old_bytes (before restore), new_bytes (restored).
	 */
	public static function restore_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$path          = get_attached_file( $attachment_id, true );
		$backup        = self::backup_path( $attachment_id );
		$result        = array(
			'status'    => 'failed',
			'old_bytes' => $path && is_file( $path ) ? (int) filesize( $path ) : 0,
			'new_bytes' => 0,
			'backup'    => '',
			'error'     => '',
		);

		try {
			if ( ! $backup ) {
				throw new RuntimeException( __( 'There is no backup of this image.', 'next-gen-image-converter' ) );
			}
			if ( ! $path || ! NGIC_Converter::is_in_uploads( $path ) ) {
				throw new RuntimeException( __( 'File is missing or outside the uploads folder.', 'next-gen-image-converter' ) );
			}
			if ( strtolower( pathinfo( $backup, PATHINFO_EXTENSION ) ) !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
				throw new RuntimeException( __( 'The backup does not match this image.', 'next-gen-image-converter' ) );
			}
			$info = $path && is_file( $path ) ? @getimagesize( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Only for the log.
			if ( $info ) {
				$result['old_w'] = (int) $info[0];
				$result['old_h'] = (int) $info[1];
			}

			// Copy next to the file, then swap it in, so a failed copy never leaves a broken image.
			$tmp = trailingslashit( dirname( $path ) ) . 'ngic-tmp-' . wp_generate_password( 10, false ) . '.' . pathinfo( $path, PATHINFO_EXTENSION );
			if ( ! @copy( $backup, $tmp ) || filesize( $tmp ) !== filesize( $backup ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Reported below.
				if ( file_exists( $tmp ) ) {
					wp_delete_file( $tmp );
				}
				throw new RuntimeException( __( 'Could not copy the backup.', 'next-gen-image-converter' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Same folder, atomic replace.
			if ( ! @rename( $tmp, $path ) ) {
				wp_delete_file( $tmp );
				throw new RuntimeException( __( 'Could not replace the current file.', 'next-gen-image-converter' ) );
			}
			clearstatcache( true, $path );
			$result['new_bytes'] = (int) filesize( $path );
			$info                = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Only for the log.
			if ( $info ) {
				$result['new_w'] = (int) $info[0];
				$result['new_h'] = (int) $info[1];
			}

			self::refresh_attachment( $attachment_id );

			wp_delete_file( $backup );
			delete_post_meta( $attachment_id, self::META_BACKUP );
			delete_post_meta( $attachment_id, self::META_DONE );
			$result['status'] = 'restored';
		} catch ( Throwable $e ) {
			$result['error'] = $e->getMessage();
			NGIC_Converter::log( sprintf( 'Restore failed for %d: %s', $attachment_id, $e->getMessage() ) );
		}

		self::add_log( $path ? $path : '#' . $attachment_id, $attachment_id, 'restore', $result );
		return self::row( $attachment_id, $path, $result );
	}

	/**
	 * Updates an attachment after its main file changed, and makes its WebP copies again.
	 *
	 * The other sizes (thumbnail, medium, large…) are kept exactly as they are:
	 * they are already small, were made from the full-quality original, and pages
	 * may link to them by name. Rebuilding them from a "-scaled" file would give
	 * them new names and break those links.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function refresh_attachment( $attachment_id ) {
		$file = get_attached_file( $attachment_id, true );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( $file ) {
			clearstatcache( true, $file );
		}
		$info = $file ? @getimagesize( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.
		if ( ! $info ) {
			throw new RuntimeException( esc_html__( 'The image file could not be read.', 'next-gen-image-converter' ) );
		}
		if ( ! is_array( $meta ) || empty( $meta ) ) {
			return; // No image details to update (e.g. an Elementor screenshot).
		}

		$meta['width']  = (int) $info[0];
		$meta['height'] = (int) $info[1];
		if ( isset( $meta['filesize'] ) ) {
			$meta['filesize'] = (int) filesize( $file );
		}
		wp_update_attachment_metadata( $attachment_id, $meta );

		// WebP copies: made again when the image had them (the main file changed).
		if ( ! empty( NGIC_Converter::get_data( $attachment_id ) ) && NGIC_Environment::can_convert() && NGIC_Converter::is_convertible( $attachment_id ) ) {
			NGIC_Converter::convert_attachment( $attachment_id, true );
		}
	}

	/**
	 * Table row for the browser.
	 *
	 * @param int          $attachment_id Attachment ID.
	 * @param string|false $path          Main file.
	 * @param array        $result        Result values.
	 * @return array
	 */
	private static function row( $attachment_id, $path, $result ) {
		$result = wp_parse_args(
			$result,
			array(
				'status'       => 'failed',
				'old_bytes'    => 0,
				'new_bytes'    => 0,
				'old_w'        => 0,
				'old_h'        => 0,
				'new_w'        => 0,
				'new_h'        => 0,
				'quality'      => 0,
				'resized'      => false,
				'under_target' => false,
				'error'        => '',
			)
		);

		return array(
			'id'           => (int) $attachment_id,
			'file'         => $path ? self::relative( $path ) : '#' . $attachment_id,
			'link'         => get_edit_post_link( $attachment_id, 'raw' ),
			'status'       => $result['status'],
			'old_bytes'    => (int) $result['old_bytes'],
			'new_bytes'    => (int) $result['new_bytes'],
			'old_size'     => $result['old_w'] . '×' . $result['old_h'],
			'new_size'     => $result['new_w'] . '×' . $result['new_h'],
			'old_human'    => size_format( (int) $result['old_bytes'], 1 ),
			'new_human'    => size_format( (int) $result['new_bytes'], 1 ),
			'quality'      => (int) $result['quality'],
			'resized'      => (bool) $result['resized'],
			'under_target' => (bool) $result['under_target'],
			'error'        => (string) $result['error'],
		);
	}

	/**
	 * Attachments that have a backup, after an ID.
	 *
	 * @param int $after_id Only IDs above this.
	 * @param int $limit    How many (0 = count only).
	 * @return int[]|int
	 */
	public static function backup_ids( $after_id, $limit ) {
		global $wpdb;

		if ( 0 === $limit ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes constantly.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d",
					self::META_BACKUP,
					(int) $after_id
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes constantly.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d",
				self::META_BACKUP,
				(int) $after_id,
				max( 1, (int) $limit )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * AJAX: apply (mode=apply) or restore (mode=restore) for the next batch.
	 * Two images per request at most: each one is compressed, resized into
	 * every size and converted to WebP again.
	 */
	public function ajax_run() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'next-gen-image-converter' ) ), 403 );
		}

		$mode  = isset( $_POST['mode'] ) && 'restore' === $_POST['mode'] ? 'restore' : 'apply';
		$after = isset( $_POST['after'] ) ? absint( wp_unslash( $_POST['after'] ) ) : 0;
		$batch = max( 1, min( 2, (int) NGIC_Plugin::get_setting( 'batch_size' ) ) );

		if ( get_transient( self::LOCK ) ) {
			wp_send_json_success( array( 'busy' => true ) );
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Only for this one batch request; may be disabled on shared hosting.
			@set_time_limit( 120 );
		}
		ignore_user_abort( true ); // Finish the current image even if the tab closes.

		$ids  = 'restore' === $mode ? self::backup_ids( $after, $batch ) : self::library_ids( $after, $batch );
		$rows = array();
		$last = $after;
		foreach ( $ids as $id ) {
			$rows[] = 'restore' === $mode ? self::restore_attachment( $id ) : self::apply_attachment( $id );
			$last   = $id;
		}

		$left = 'restore' === $mode ? self::backup_ids( $last, 0 ) : self::library_ids( $last, 0 );
		delete_transient( self::LOCK );

		wp_send_json_success(
			array(
				'rows'  => $rows,
				'after' => $last,
				'total' => 0 === $after ? ( 'restore' === $mode ? count( $ids ) + $left : self::library_ids( 0, 0 ) ) : null,
				'done'  => count( $ids ) < $batch || 0 === $left,
			)
		);
	}
}
