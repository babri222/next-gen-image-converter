<?php
/**
 * Optimize images tab: dry run for the existing library + action log.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

$ngic_limits  = NGIC_Optimizer::limits();
$ngic_log     = array_slice( NGIC_Optimizer::get_log(), 0, 50 );
$ngic_backups = NGIC_Optimizer::backup_ids( 0, 0 );
?>
<h2><?php esc_html_e( 'Optimize images', 'next-gen-image-converter' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: 1: target size, e.g. "500 KB", 2: max size in px, 3: JPEG quality. */
		esc_html__( 'Goal for every JPEG and PNG: at most %1$s and no wider or taller than %2$s px. JPEGs start at quality %3$s and go down to 70 if needed. PNGs are only compressed without loss. File names and addresses never change.', 'next-gen-image-converter' ),
		esc_html( size_format( $ngic_limits['bytes'] ) ),
		esc_html( number_format_i18n( $ngic_limits['max'] ) ),
		esc_html( $ngic_limits['quality'] )
	);
	?>
	<a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', $page_url ) ); ?>"><?php esc_html_e( 'Change in Settings', 'next-gen-image-converter' ); ?></a>
</p>
<p>
	<?php
	if ( $settings['opt_on_upload'] ) {
		esc_html_e( 'New uploads are optimized automatically.', 'next-gen-image-converter' );
	} else {
		esc_html_e( 'Automatic optimization of new uploads is turned off in Settings.', 'next-gen-image-converter' );
	}
	?>
</p>

<h3><?php esc_html_e( 'Existing images', 'next-gen-image-converter' ); ?></h3>
<ol class="ngic-steps">
	<li><?php esc_html_e( 'Dry run: lists every image that is too big, with its current and expected size. Nothing is changed.', 'next-gen-image-converter' ); ?></li>
	<li>
		<?php
		printf(
			/* translators: %s: backup folder. */
			esc_html__( 'Optimize: each image is first copied to wp-content/uploads/%s/ (an image whose copy fails is skipped), then made smaller, and its WebP copies are made again. The smaller sizes (thumbnail, medium, large…) are kept as they are, so links to them keep working. Images already optimized are skipped. A few images at a time, so it does not time out; you can stop and start again later.', 'next-gen-image-converter' ),
			esc_html( NGIC_Optimizer::BACKUP_DIR )
		);
		?>
	</li>
	<li><?php esc_html_e( 'Restore: puts the backed-up originals back (one image: "Restore original" in the Media Library list view).', 'next-gen-image-converter' ); ?></li>
</ol>

<div id="ngic-optimize" class="ngic-bulk">
	<p class="ngic-bulk-buttons">
		<button type="button" class="button button-primary" id="ngic-opt-start"><?php esc_html_e( 'Start dry run', 'next-gen-image-converter' ); ?></button>
		<button type="button" class="button" id="ngic-opt-apply"><?php esc_html_e( 'Optimize all images', 'next-gen-image-converter' ); ?></button>
		<button type="button" class="button" id="ngic-opt-restore" <?php disabled( 0 === $ngic_backups ); ?>>
			<?php
			/* translators: %s: number of images with a backup. */
			printf( esc_html__( 'Restore all originals (%s)', 'next-gen-image-converter' ), '<span id="ngic-opt-backups">' . esc_html( number_format_i18n( $ngic_backups ) ) . '</span>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Number escaped inside the span.
			?>
		</button>
		<button type="button" class="button" id="ngic-opt-stop" hidden><?php esc_html_e( 'Stop', 'next-gen-image-converter' ); ?></button>
	</p>

	<div class="ngic-progress" id="ngic-opt-progress" hidden>
		<div class="ngic-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
			<span class="ngic-progress__fill" style="width:0%"></span>
		</div>
		<p class="ngic-progress__text"><strong id="ngic-opt-count"></strong></p>
		<p id="ngic-opt-summary"></p>
		<p id="ngic-opt-message" class="ngic-bulk-message" aria-live="polite"></p>
	</div>

	<div class="notice notice-warning inline" id="ngic-opt-purge" hidden>
		<p><strong><?php esc_html_e( 'Purge your cache now:', 'next-gen-image-converter' ); ?></strong> <?php esc_html_e( 'the image files changed but keep the same addresses, so your page cache and CDN may still serve the old ones. Clear them in your caching plugin, your CDN and your hosting panel.', 'next-gen-image-converter' ); ?></p>
	</div>

	<table class="widefat striped ngic-opt-table" id="ngic-opt-results" hidden>
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Image', 'next-gen-image-converter' ); ?></th>
				<th scope="col" id="ngic-opt-col-before"><?php esc_html_e( 'Now', 'next-gen-image-converter' ); ?></th>
				<th scope="col" id="ngic-opt-col-after"><?php esc_html_e( 'Expected', 'next-gen-image-converter' ); ?></th>
				<th scope="col" id="ngic-opt-col-what"><?php esc_html_e( 'What would happen', 'next-gen-image-converter' ); ?></th>
			</tr>
		</thead>
		<tbody></tbody>
	</table>
</div>

<h3><?php esc_html_e( 'Recent actions', 'next-gen-image-converter' ); ?></h3>
<?php if ( empty( $ngic_log ) ) : ?>
	<p><?php esc_html_e( 'Nothing has been optimized yet.', 'next-gen-image-converter' ); ?></p>
<?php else : ?>
	<table class="widefat striped ngic-opt-table">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Date', 'next-gen-image-converter' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Image', 'next-gen-image-converter' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Before', 'next-gen-image-converter' ); ?></th>
				<th scope="col"><?php esc_html_e( 'After', 'next-gen-image-converter' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 'next-gen-image-converter' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $ngic_log as $ngic_entry ) :
				$ngic_entry = wp_parse_args(
					$ngic_entry,
					array(
						'time'      => 0,
						'file'      => '',
						'id'        => 0,
						'source'    => '',
						'status'    => '',
						'old_bytes' => 0,
						'new_bytes' => 0,
						'old_size'  => '',
						'new_size'  => '',
						'quality'   => 0,
						'backup'    => '',
						'error'     => '',
					)
				);
				$ngic_link = $ngic_entry['id'] ? get_edit_post_link( (int) $ngic_entry['id'] ) : '';
				?>
				<tr>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ngic_entry['time'] ) ); ?></td>
					<td>
						<?php if ( $ngic_link ) : ?>
							<a href="<?php echo esc_url( $ngic_link ); ?>"><?php echo esc_html( $ngic_entry['file'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $ngic_entry['file'] ); ?>
						<?php endif; ?>
						<br><span class="description"><?php
						$ngic_sources = array(
							'upload'  => __( 'On upload', 'next-gen-image-converter' ),
							'tool'    => __( 'Optimize tool', 'next-gen-image-converter' ),
							'restore' => __( 'Restore', 'next-gen-image-converter' ),
						);
						echo esc_html( isset( $ngic_sources[ $ngic_entry['source'] ] ) ? $ngic_sources[ $ngic_entry['source'] ] : $ngic_entry['source'] );
						?></span>
					</td>
					<td><?php echo esc_html( size_format( (int) $ngic_entry['old_bytes'], 1 ) . ' · ' . $ngic_entry['old_size'] ); ?></td>
					<td><?php echo esc_html( size_format( (int) $ngic_entry['new_bytes'], 1 ) . ' · ' . $ngic_entry['new_size'] ); ?></td>
					<td>
						<?php
						if ( 'optimized' === $ngic_entry['status'] ) {
							echo esc_html(
								$ngic_entry['quality']
									/* translators: %d: JPEG quality. */
									? sprintf( __( 'Optimized (quality %d)', 'next-gen-image-converter' ), (int) $ngic_entry['quality'] )
									: __( 'Optimized', 'next-gen-image-converter' )
							);
							if ( '' !== $ngic_entry['backup'] ) {
								echo '<br><span class="description">' . esc_html__( 'Backup:', 'next-gen-image-converter' ) . ' ' . esc_html( $ngic_entry['backup'] ) . '</span>';
							}
						} elseif ( 'restored' === $ngic_entry['status'] ) {
							esc_html_e( 'Original restored from the backup', 'next-gen-image-converter' );
						} elseif ( 'no_saving' === $ngic_entry['status'] ) {
							esc_html_e( 'Left as is (could not be made smaller)', 'next-gen-image-converter' );
						} else {
							echo esc_html__( 'Failed:', 'next-gen-image-converter' ) . ' ' . esc_html( $ngic_entry['error'] );
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>
