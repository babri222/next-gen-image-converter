<?php
/**
 * Library-wide totals: images converted and bytes saved.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Stats
 *
 * Totals are cached in a transient and the cache is cleared whenever any
 * attachment's `_ngic_data` changes.
 */
class NGIC_Stats {

	/**
	 * Cache transient.
	 */
	const TRANSIENT = 'ngic_stats';

	/**
	 * Rows read per database query (keeps memory low on big libraries).
	 */
	const CHUNK = 500;

	/**
	 * Clears the cache when results change.
	 */
	public function __construct() {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'maybe_flush' ), 10, 3 );
		}
	}

	/**
	 * Meta hook callback.
	 *
	 * @param int|int[] $meta_id   Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 */
	public function maybe_flush( $meta_id, $object_id, $meta_key ) {
		if ( NGIC_Converter::META === $meta_key ) {
			self::flush();
		}
	}

	/**
	 * Drops cached totals.
	 */
	public static function flush() {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Library totals.
	 *
	 * @return array images, images_converted, files_converted, files_skipped,
	 *               files_failed, orig_bytes, new_bytes, saved_bytes, saved_percent.
	 */
	public static function get() {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$totals = self::calculate();
		set_transient( self::TRANSIENT, $totals, DAY_IN_SECONDS );
		return $totals;
	}

	/**
	 * Reads every `_ngic_data` row in chunks and adds them up.
	 *
	 * @return array
	 */
	private static function calculate() {
		global $wpdb;

		$totals = array(
			'images'           => 0,
			'images_converted' => 0,
			'files_converted'  => 0,
			'files_skipped'    => 0,
			'files_failed'     => 0,
			'orig_bytes'       => 0,
			'new_bytes'        => 0,
		);

		$last_id = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate over all attachments; cached in a transient by the caller.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d",
					NGIC_Converter::META,
					$last_id,
					self::CHUNK
				)
			);

			foreach ( $rows as $row ) {
				$last_id = (int) $row->meta_id;
				$data    = maybe_unserialize( $row->meta_value );
				if ( ! is_array( $data ) ) {
					continue;
				}

				$summary = NGIC_Converter::summarize( $data );
				++$totals['images'];
				if ( $summary['converted'] > 0 ) {
					++$totals['images_converted'];
				}
				$totals['files_converted'] += $summary['converted'];
				$totals['files_skipped']   += $summary['skipped'];
				$totals['files_failed']    += $summary['failed'];
				$totals['orig_bytes']      += $summary['orig_bytes'];
				$totals['new_bytes']       += $summary['new_bytes'];
			}
		} while ( count( $rows ) === self::CHUNK );

		$totals['saved_bytes']   = max( 0, $totals['orig_bytes'] - $totals['new_bytes'] );
		$totals['saved_percent'] = $totals['orig_bytes'] > 0 ? round( 100 * $totals['saved_bytes'] / $totals['orig_bytes'], 1 ) : 0;

		return $totals;
	}

	/**
	 * Human-readable status of one attachment, used by the Media Library.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array state (none|converted|skipped|failed|unsupported), label, detail.
	 */
	public static function attachment_status( $attachment_id ) {
		if ( ! NGIC_Converter::is_convertible( $attachment_id ) ) {
			return array(
				'state'  => 'unsupported',
				'label'  => '—',
				'detail' => '',
			);
		}

		$data = NGIC_Converter::get_data( $attachment_id );
		if ( empty( $data ) ) {
			return array(
				'state'  => 'none',
				'label'  => __( 'Not converted', 'next-gen-image-converter' ),
				'detail' => '',
			);
		}

		$s = NGIC_Converter::summarize( $data );

		if ( $s['failed'] > 0 && 0 === $s['converted'] ) {
			return array(
				'state'  => 'failed',
				'label'  => __( 'Failed', 'next-gen-image-converter' ),
				'detail' => $s['first_error'],
			);
		}

		if ( $s['converted'] > 0 ) {
			$percent = $s['orig_bytes'] > 0 ? round( 100 * ( $s['orig_bytes'] - $s['new_bytes'] ) / $s['orig_bytes'] ) : 0;
			$detail  = sprintf(
				/* translators: 1: number of files converted, 2: size saved. */
				_n( '%1$d file, %2$s saved', '%1$d files, %2$s saved', $s['converted'], 'next-gen-image-converter' ),
				$s['converted'],
				size_format( max( 0, $s['orig_bytes'] - $s['new_bytes'] ), 1 )
			);
			if ( $s['skipped'] > 0 ) {
				/* translators: %d: number of sizes skipped. */
				$detail .= ' · ' . sprintf( _n( '%d size skipped (no saving)', '%d sizes skipped (no saving)', $s['skipped'], 'next-gen-image-converter' ), $s['skipped'] );
			}
			if ( $s['failed'] > 0 ) {
				/* translators: %d: number of sizes that failed. */
				$detail .= ' · ' . sprintf( _n( '%d size failed', '%d sizes failed', $s['failed'], 'next-gen-image-converter' ), $s['failed'] );
			}
			return array(
				'state'  => 'converted',
				/* translators: %d: percentage of file size saved. */
				'label'  => sprintf( __( '✓ −%d%%', 'next-gen-image-converter' ), $percent ),
				'detail' => $detail,
			);
		}

		return array(
			'state'  => 'skipped',
			'label'  => __( 'Skipped – no saving', 'next-gen-image-converter' ),
			'detail' => __( 'WebP would not be smaller than the original, so the original is used.', 'next-gen-image-converter' ),
		);
	}
}
