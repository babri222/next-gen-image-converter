<?php
/**
 * Bulk conversion of the existing Media Library in small AJAX batches.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Bulk
 *
 * The browser calls `ngic_bulk_process` again and again; each call converts a
 * few attachments and saves progress in the `ngic_bulk_state` option, so the
 * job survives closed tabs and can resume where it stopped.
 */
class NGIC_Bulk {

	/**
	 * Option holding progress.
	 */
	const STATE = 'ngic_bulk_state';

	/**
	 * Option holding the list of failed images of the current run.
	 */
	const FAILED = 'ngic_bulk_failed';

	/**
	 * Transient preventing two tabs from processing at the same time.
	 */
	const LOCK = 'ngic_bulk_lock';

	/**
	 * Nonce action.
	 */
	const NONCE = 'ngic_bulk';

	/**
	 * Stop starting new images after this many seconds in one request.
	 */
	const MAX_SECONDS = 20;

	/**
	 * Most failed images remembered per run.
	 */
	const MAX_FAILED = 500;

	/**
	 * Registers AJAX handlers (logged-in users only).
	 */
	public function __construct() {
		add_action( 'wp_ajax_ngic_bulk_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_ngic_bulk_process', array( $this, 'ajax_process' ) );
		add_action( 'wp_ajax_ngic_bulk_pause', array( $this, 'ajax_pause' ) );
	}

	/**
	 * Empty progress record.
	 *
	 * @return array
	 */
	public static function default_state() {
		return array(
			'status'     => 'idle', // idle | running | paused | done.
			'mode'       => 'unconverted', // unconverted | all.
			'total'      => 0,
			'processed'  => 0,
			'last_id'    => 0,
			'current'    => 0, // Attachment being converted right now (detects crashes).
			'converted'  => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'orig_bytes' => 0,
			'new_bytes'  => 0,
			'started_at' => 0,
			'updated_at' => 0,
		);
	}

	/**
	 * Current progress.
	 *
	 * @return array
	 */
	public static function get_state() {
		$state = get_option( self::STATE, array() );
		return wp_parse_args( is_array( $state ) ? $state : array(), self::default_state() );
	}

	/**
	 * Saves progress (not autoloaded).
	 *
	 * @param array $state Progress.
	 */
	private static function save_state( $state ) {
		$state['updated_at'] = time();
		update_option( self::STATE, $state, false );
	}

	/**
	 * Progress plus display values, as sent to the browser.
	 *
	 * @param array|null $state Progress, or null to load it.
	 * @return array
	 */
	public static function public_state( $state = null ) {
		if ( null === $state ) {
			$state = self::get_state();
		}

		// A run that was "running" when the tab closed is really paused.
		if ( 'running' === $state['status'] && $state['updated_at'] < time() - 2 * MINUTE_IN_SECONDS ) {
			$state['status'] = 'paused';
		}

		$total            = max( (int) $state['total'], (int) $state['processed'] );
		$saved            = max( 0, (int) $state['orig_bytes'] - (int) $state['new_bytes'] );
		$state['total']   = $total;
		$state['percent'] = $total > 0 ? (int) floor( 100 * $state['processed'] / $total ) : 0;
		$state['saved']   = size_format( $saved, 2 );
		if ( ! $state['saved'] ) {
			$state['saved'] = '0 B';
		}
		$state['saved_percent'] = $state['orig_bytes'] > 0 ? round( 100 * $saved / $state['orig_bytes'], 1 ) : 0;

		$state['failed_list'] = array();
		if ( in_array( $state['status'], array( 'paused', 'done' ), true ) ) {
			$state['failed_list'] = self::failed_list_for_display();
		}

		unset( $state['current'] );
		return $state;
	}

	/**
	 * Failed images with title and edit link.
	 *
	 * @return array
	 */
	private static function failed_list_for_display() {
		$list = get_option( self::FAILED, array() );
		$out  = array();
		if ( ! is_array( $list ) ) {
			return $out;
		}
		foreach ( $list as $id => $message ) {
			$out[] = array(
				'id'      => (int) $id,
				'title'   => get_the_title( $id ),
				'link'    => (string) get_edit_post_link( $id, 'raw' ),
				'message' => (string) $message,
			);
		}
		return $out;
	}

	/**
	 * Numbers for the Bulk tab header.
	 *
	 * @return array total, converted (have results), remaining.
	 */
	public static function library_counts() {
		$total     = self::count_ids( 'all' );
		$remaining = self::count_ids( 'unconverted' );
		return array(
			'total'     => $total,
			'converted' => max( 0, $total - $remaining ),
			'remaining' => $remaining,
		);
	}

	/**
	 * Counts matching attachments.
	 *
	 * @param string $mode     'unconverted' or 'all'.
	 * @param int    $after_id Only IDs above this.
	 * @return int
	 */
	public static function count_ids( $mode, $after_id = 0 ) {
		global $wpdb;

		$mimes = NGIC_Converter::allowed_mime_types();
		if ( empty( $mimes ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes constantly while a run is going on.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p
				WHERE p.post_type = 'attachment'
				AND p.post_status <> 'trash'
				AND p.post_mime_type IN ( %s, %s )
				AND p.ID > %d
				AND ( 'all' = %s OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s ) )",
				$mimes[0],
				end( $mimes ), // The same type twice when only one is enabled.
				(int) $after_id,
				$mode,
				NGIC_Converter::META
			)
		);
	}

	/**
	 * Next attachment IDs to process, oldest first.
	 *
	 * @param string $mode     'unconverted' or 'all'.
	 * @param int    $after_id Only IDs above this.
	 * @param int    $limit    How many.
	 * @return int[]
	 */
	public static function next_ids( $mode, $after_id, $limit ) {
		global $wpdb;

		$mimes = NGIC_Converter::allowed_mime_types();
		if ( empty( $mimes ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Changes constantly while a run is going on.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				WHERE p.post_type = 'attachment'
				AND p.post_status <> 'trash'
				AND p.post_mime_type IN ( %s, %s )
				AND p.ID > %d
				AND ( 'all' = %s OR NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s ) )
				ORDER BY p.ID ASC LIMIT %d",
				$mimes[0],
				end( $mimes ), // The same type twice when only one is enabled.
				(int) $after_id,
				$mode,
				NGIC_Converter::META,
				max( 1, (int) $limit )
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Starts a new run (resets progress).
	 *
	 * @param string $mode 'unconverted' or 'all'.
	 * @return array New state.
	 */
	public static function start( $mode ) {
		$state               = self::default_state();
		$state['mode']       = 'all' === $mode ? 'all' : 'unconverted';
		$state['status']     = 'running';
		$state['total']      = self::count_ids( $state['mode'] );
		$state['started_at'] = time();

		update_option( self::FAILED, array(), false );
		delete_transient( self::LOCK );
		self::save_state( $state );

		return $state;
	}

	/**
	 * Processes one batch.
	 *
	 * @param int $batch_size Attachments per batch.
	 * @return array State after the batch.
	 */
	public static function process_batch( $batch_size ) {
		$state = self::get_state();
		if ( 'idle' === $state['status'] || 'done' === $state['status'] ) {
			return $state;
		}

		$state['status'] = 'running';
		$failed          = get_option( self::FAILED, array() );
		$failed          = is_array( $failed ) ? $failed : array();

		// The previous request died while converting this image (memory/time limit): record and move on.
		if ( ! empty( $state['current'] ) ) {
			$crashed_id = (int) $state['current'];
			self::add_failed( $failed, $crashed_id, __( 'The server stopped while converting this image (probably out of memory or time). Try a lower quality or a file size limit.', 'next-gen-image-converter' ) );
			++$state['failed'];
			++$state['processed'];
			$state['last_id'] = max( (int) $state['last_id'], $crashed_id );
			$state['current'] = 0;
			self::save_state( $state );
			update_option( self::FAILED, $failed, false );
		}

		$ids = self::next_ids( $state['mode'], $state['last_id'], $batch_size );
		if ( empty( $ids ) ) {
			$state['status'] = 'done';
			self::save_state( $state );
			return $state;
		}

		$started = microtime( true );

		foreach ( $ids as $id ) {
			if ( microtime( true ) - $started > self::MAX_SECONDS ) {
				break;
			}

			// Mark as "in progress" first, so a fatal error cannot cause an endless retry.
			$state['current'] = $id;
			self::save_state( $state );

			$summary = self::convert_one( $id, 'all' === $state['mode'] );

			$state['orig_bytes'] += $summary['orig_bytes'];
			$state['new_bytes']  += $summary['new_bytes'];
			++$state[ $summary['status'] ];
			if ( 'failed' === $summary['status'] ) {
				self::add_failed( $failed, $id, $summary['error'] );
			}

			++$state['processed'];
			$state['last_id'] = $id;
			$state['current'] = 0;
		}

		// Nothing left after this batch?
		if ( 0 === self::count_ids( $state['mode'], $state['last_id'] ) ) {
			$state['status'] = 'done';
		}

		update_option( self::FAILED, $failed, false );
		self::save_state( $state );

		return $state;
	}

	/**
	 * Converts one attachment and summarises it for the run totals.
	 *
	 * @param int  $id    Attachment ID.
	 * @param bool $force Re-create existing files.
	 * @return array status (converted|skipped|failed), orig_bytes, new_bytes, error.
	 */
	private static function convert_one( $id, $force ) {
		try {
			$data = NGIC_Converter::convert_attachment( $id, $force );
		} catch ( Throwable $e ) {
			$data = new WP_Error( 'ngic_exception', $e->getMessage() );
		}

		if ( is_wp_error( $data ) ) {
			return array(
				'status'     => 'failed',
				'orig_bytes' => 0,
				'new_bytes'  => 0,
				'error'      => $data->get_error_message(),
			);
		}

		$summary = NGIC_Converter::summarize( $data );

		if ( $summary['failed'] > 0 ) {
			$status = 'failed';
		} elseif ( $summary['converted'] > 0 ) {
			$status = 'converted';
		} else {
			$status = 'skipped';
		}

		return array(
			'status'     => $status,
			'orig_bytes' => $summary['orig_bytes'],
			'new_bytes'  => $summary['new_bytes'],
			'error'      => $summary['first_error'],
		);
	}

	/**
	 * Adds an entry to the failed list (bounded).
	 *
	 * @param array  $failed  List, by reference.
	 * @param int    $id      Attachment ID.
	 * @param string $message Error.
	 */
	private static function add_failed( &$failed, $id, $message ) {
		if ( count( $failed ) < self::MAX_FAILED ) {
			$failed[ (int) $id ] = sanitize_text_field( $message );
		}
	}

	/**
	 * Common checks for every AJAX request: nonce + capability.
	 */
	private function verify_request() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'next-gen-image-converter' ) ), 403 );
		}
	}

	/**
	 * AJAX: start a run.
	 */
	public function ajax_start() {
		$this->verify_request();

		if ( ! NGIC_Environment::can_convert() ) {
			wp_send_json_error( array( 'message' => __( 'This server cannot create WebP images.', 'next-gen-image-converter' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked by verify_request() above.
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'unconverted';
		wp_send_json_success( self::public_state( self::start( $mode ) ) );
	}

	/**
	 * AJAX: process one batch.
	 */
	public function ajax_process() {
		$this->verify_request();

		if ( get_transient( self::LOCK ) ) {
			wp_send_json_success( array_merge( self::public_state(), array( 'busy' => true ) ) );
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS ); // Matches the time limit below.

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Only for this one batch request; may be disabled on shared hosting.
			@set_time_limit( 120 );
		}
		ignore_user_abort( true ); // Finish the current image even if the tab closes.

		$state = self::process_batch( (int) NGIC_Plugin::get_setting( 'batch_size' ) );

		delete_transient( self::LOCK );
		wp_send_json_success( self::public_state( $state ) );
	}

	/**
	 * AJAX: pause.
	 */
	public function ajax_pause() {
		$this->verify_request();

		$state = self::get_state();
		if ( 'running' === $state['status'] ) {
			$state['status'] = 'paused';
			self::save_state( $state );
		}
		wp_send_json_success( self::public_state( $state ) );
	}
}
