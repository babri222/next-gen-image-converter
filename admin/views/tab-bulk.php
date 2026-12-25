<?php
/**
 * Bulk convert tab.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

$ngic_counts = NGIC_Bulk::library_counts();
$ngic_can    = NGIC_Environment::can_convert();
?>
<h2><?php esc_html_e( 'Bulk convert', 'next-gen-image-converter' ); ?></h2>
<p><?php esc_html_e( 'Convert the images already in your Media Library. Images are processed a few at a time, so this works on shared hosting. You can pause, close the tab and resume later.', 'next-gen-image-converter' ); ?></p>

<?php if ( ! $ngic_can ) : ?>
	<div class="notice notice-error inline"><p><?php esc_html_e( 'This server cannot create WebP images, so bulk conversion is not available. See the Status tab.', 'next-gen-image-converter' ); ?></p></div>
	<?php
	return;
endif;
?>

<table class="widefat striped ngic-library-table">
	<tbody>
		<tr>
			<th scope="row"><?php esc_html_e( 'Images in your library (JPEG/PNG types enabled in Settings)', 'next-gen-image-converter' ); ?></th>
			<td><?php echo esc_html( number_format_i18n( $ngic_counts['total'] ) ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Already processed', 'next-gen-image-converter' ); ?></th>
			<td><?php echo esc_html( number_format_i18n( $ngic_counts['converted'] ) ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Not processed yet', 'next-gen-image-converter' ); ?></th>
			<td><strong><?php echo esc_html( number_format_i18n( $ngic_counts['remaining'] ) ); ?></strong></td>
		</tr>
	</tbody>
</table>

<div id="ngic-bulk" class="ngic-bulk">
	<fieldset class="ngic-bulk-mode">
		<legend class="screen-reader-text"><?php esc_html_e( 'Which images', 'next-gen-image-converter' ); ?></legend>
		<label>
			<input type="radio" name="ngic_bulk_mode" value="unconverted" checked>
			<?php esc_html_e( 'Only images not processed yet (recommended)', 'next-gen-image-converter' ); ?>
		</label><br>
		<label>
			<input type="radio" name="ngic_bulk_mode" value="all">
			<?php esc_html_e( 'Re-convert everything (use after changing quality)', 'next-gen-image-converter' ); ?>
		</label>
	</fieldset>

	<p class="ngic-bulk-buttons">
		<button type="button" class="button button-primary" id="ngic-bulk-start"><?php esc_html_e( 'Start', 'next-gen-image-converter' ); ?></button>
		<button type="button" class="button" id="ngic-bulk-pause" hidden><?php esc_html_e( 'Pause', 'next-gen-image-converter' ); ?></button>
		<button type="button" class="button button-primary" id="ngic-bulk-resume" hidden><?php esc_html_e( 'Resume', 'next-gen-image-converter' ); ?></button>
	</p>

	<div class="ngic-progress" id="ngic-bulk-progress" hidden>
		<div class="ngic-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
			<span class="ngic-progress__fill" style="width:0%"></span>
		</div>
		<p class="ngic-progress__text"><strong id="ngic-bulk-count"></strong> <span id="ngic-bulk-percent"></span></p>
		<p id="ngic-bulk-saved"></p>
		<p id="ngic-bulk-counts" class="description"></p>
		<p id="ngic-bulk-message" class="ngic-bulk-message" aria-live="polite"></p>
	</div>

	<div id="ngic-bulk-failed" hidden></div>
</div>
