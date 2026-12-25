<?php
/**
 * Settings tab (Settings API form).
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

$ngic_name = NGIC_Plugin::OPTION;

// Warnings about the saved delivery mode.
if ( 'rewrite' === $settings['delivery_mode'] ) {
	if ( 'nginx' === $env['server'] ) {
		printf(
			'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Your server runs Nginx, which ignores .htaccess, so "Server rewrite" does nothing on its own. Use the <picture> mode, or ask your host to add the Nginx snippet.', 'next-gen-image-converter' ),
			esc_url( add_query_arg( 'tab', 'help', $page_url ) ),
			esc_html__( 'See the snippet', 'next-gen-image-converter' )
		);
	} elseif ( ! NGIC_Delivery::rules_present() ) {
		printf(
			'<div class="notice notice-error inline"><p>%s</p></div>',
			esc_html__( 'The rules could not be written to uploads/.htaccess (file not writable). Fix the permissions and save again, or use the <picture> mode.', 'next-gen-image-converter' )
		);
	}
}
?>
<form method="post" action="options.php" class="ngic-settings-form">
	<?php settings_fields( NGIC_Admin::GROUP ); ?>

	<h2><?php esc_html_e( 'Conversion', 'next-gen-image-converter' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Output format', 'next-gen-image-converter' ); ?></th>
			<td>
				<label><input type="radio" name="<?php echo esc_attr( $ngic_name ); ?>[format]" value="webp" checked> WebP</label>
				<p class="description"><?php esc_html_e( 'AVIF will be added in a later version.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-quality"><?php esc_html_e( 'Quality', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-quality" name="<?php echo esc_attr( $ngic_name ); ?>[quality]" value="<?php echo esc_attr( $settings['quality'] ); ?>" min="1" max="100" step="1" class="small-text">
				<p class="description"><?php esc_html_e( '1–100. 80 is a good balance between size and quality.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Automatic conversion', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[auto_convert]" value="1" <?php checked( $settings['auto_convert'] ); ?>>
					<?php esc_html_e( 'Convert new images when they are uploaded', 'next-gen-image-converter' ); ?>
				</label>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'File types', 'next-gen-image-converter' ); ?></th>
			<td>
				<fieldset>
					<label><input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[convert_jpeg]" value="1" <?php checked( $settings['convert_jpeg'] ); ?>> JPEG</label><br>
					<label><input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[convert_png]" value="1" <?php checked( $settings['convert_png'] ); ?>> PNG</label>
				</fieldset>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Metadata', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[strip_metadata]" value="1" <?php checked( $settings['strip_metadata'] ); ?>>
					<?php esc_html_e( 'Remove camera/EXIF data from WebP files (smaller files)', 'next-gen-image-converter' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'Applies to the WebP copies. Uploaded originals are only changed by "Compress uploads" below.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-max-size"><?php esc_html_e( 'Skip large files', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-max-size" name="<?php echo esc_attr( $ngic_name ); ?>[max_file_size_mb]" value="<?php echo esc_attr( $settings['max_file_size_mb'] ); ?>" min="0" max="500" step="1" class="small-text"> MB
				<p class="description"><?php esc_html_e( 'Skip images bigger than this. 0 = no limit.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-batch"><?php esc_html_e( 'Bulk batch size', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-batch" name="<?php echo esc_attr( $ngic_name ); ?>[batch_size]" value="<?php echo esc_attr( $settings['batch_size'] ); ?>" min="1" max="50" step="1" class="small-text">
				<p class="description"><?php esc_html_e( 'Images processed per request during bulk conversion. Lower this if bulk conversion times out.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Delivery to visitors', 'next-gen-image-converter' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Delivery mode', 'next-gen-image-converter' ); ?></th>
			<td>
				<fieldset>
					<label>
						<input type="radio" name="<?php echo esc_attr( $ngic_name ); ?>[delivery_mode]" value="picture" <?php checked( $settings['delivery_mode'], 'picture' ); ?>>
						<strong><?php esc_html_e( '<picture> tag (recommended)', 'next-gen-image-converter' ); ?></strong>
					</label>
					<p class="description ngic-indent"><?php esc_html_e( 'Rewrites image HTML so browsers choose WebP. Works on every server and with CDNs and caching plugins.', 'next-gen-image-converter' ); ?></p>

					<label>
						<input type="radio" name="<?php echo esc_attr( $ngic_name ); ?>[delivery_mode]" value="rewrite" <?php checked( $settings['delivery_mode'], 'rewrite' ); ?>>
						<strong><?php esc_html_e( 'Server rewrite (.htaccess)', 'next-gen-image-converter' ); ?></strong>
					</label>
					<p class="description ngic-indent">
						<?php esc_html_e( 'Apache/LiteSpeed only. The image URL stays the same but the server sends WebP. Some CDNs (e.g. Cloudflare free plan) ignore this and may show WebP to browsers that cannot display it.', 'next-gen-image-converter' ); ?>
					</p>

					<label>
						<input type="radio" name="<?php echo esc_attr( $ngic_name ); ?>[delivery_mode]" value="off" <?php checked( $settings['delivery_mode'], 'off' ); ?>>
						<strong><?php esc_html_e( 'Off', 'next-gen-image-converter' ); ?></strong>
					</label>
					<p class="description ngic-indent"><?php esc_html_e( 'Only create WebP files; I will handle delivery myself.', 'next-gen-image-converter' ); ?></p>
				</fieldset>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Full page mode', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[full_page]" value="1" <?php checked( $settings['full_page'] ); ?>>
					<?php esc_html_e( 'Also rewrite images added by themes and page builders (<picture> mode only)', 'next-gen-image-converter' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'Processes the whole page HTML. Turn on only if some images are not converted.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-cdn"><?php esc_html_e( 'CDN URL', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="url" id="ngic-cdn" name="<?php echo esc_attr( $ngic_name ); ?>[cdn_url]" value="<?php echo esc_attr( $settings['cdn_url'] ); ?>" class="regular-text" placeholder="https://cdn.example.com">
				<p class="description"><?php esc_html_e( 'Only if your images are served from a different address than your site. Leave empty otherwise.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Image loading (page speed)', 'next-gen-image-converter' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Loading optimizations', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[lazy_load]" value="1" <?php checked( $settings['lazy_load'] ); ?>>
					<?php esc_html_e( 'Optimize how images load on every page', 'next-gen-image-converter' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'Images further down the page load only when visitors scroll to them (lazy loading). The featured image is loaded first, at high priority. Missing width and height are added so the page does not jump while images load. Attributes already added by WordPress, your theme or your page builder are kept.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-lazy-skip"><?php esc_html_e( 'Images to load right away', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-lazy-skip" name="<?php echo esc_attr( $ngic_name ); ?>[lazy_skip]" value="<?php echo esc_attr( $settings['lazy_skip'] ); ?>" min="0" max="20" step="1" class="small-text">
				<p class="description"><?php esc_html_e( 'How many images at the top of each page are never lazy-loaded, counted in page order (your logo counts too). Raise it if the first big image on your pages appears late. Default: 2.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Image size and compression', 'next-gen-image-converter' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="ngic-max-width"><?php esc_html_e( 'Maximum image size', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-max-width" name="<?php echo esc_attr( $ngic_name ); ?>[max_width]" value="<?php echo esc_attr( $settings['max_width'] ); ?>" min="1024" max="8192" step="1" class="small-text"> px
				<p class="description"><?php esc_html_e( 'New uploads wider or taller than this are made smaller. 1024–8192. Default: 2048, enough for full-width images on large screens.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Compress uploads', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[opt_on_upload]" value="1" <?php checked( $settings['opt_on_upload'] ); ?>>
					<?php esc_html_e( 'Shrink and compress every new JPEG and PNG when it is uploaded', 'next-gen-image-converter' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'The uploaded file itself is made smaller (same file name and address), before WordPress creates the other sizes and the WebP copies. Files that are already small enough are left alone.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-opt-target"><?php esc_html_e( 'Target file size', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-opt-target" name="<?php echo esc_attr( $ngic_name ); ?>[opt_target_kb]" value="<?php echo esc_attr( $settings['opt_target_kb'] ); ?>" min="50" max="10000" step="1" class="small-text"> KB
				<p class="description"><?php esc_html_e( 'JPEGs bigger than this are compressed until they fit (down to quality 70). PNGs are compressed without losing any colours, so photos saved as PNG may stay bigger; visitors still get the small WebP copy. Default: 500 KB.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ngic-opt-quality"><?php esc_html_e( 'JPEG quality', 'next-gen-image-converter' ); ?></label></th>
			<td>
				<input type="number" id="ngic-opt-quality" name="<?php echo esc_attr( $ngic_name ); ?>[opt_quality]" value="<?php echo esc_attr( $settings['opt_quality'] ); ?>" min="50" max="100" step="1" class="small-text">
				<p class="description"><?php esc_html_e( 'Quality used first when compressing an uploaded JPEG (50–100). If the file is still too big, the quality is lowered in small steps, never below 70. Default: 82.', 'next-gen-image-converter' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Backups', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[opt_backup]" value="1" <?php checked( $settings['opt_backup'] ); ?>>
					<?php esc_html_e( 'Keep a copy of every original before it is changed', 'next-gen-image-converter' ); ?>
				</label>
				<p class="description">
					<?php
					/* translators: %s: folder name. */
					printf( esc_html__( 'Copies are kept in wp-content/uploads/%s/ (same year/month folders). If a copy cannot be made, the image is not changed.', 'next-gen-image-converter' ), esc_html( NGIC_Optimizer::BACKUP_DIR ) );
					?>
				</p>
			</td>
		</tr>
	</table>

	<h2><?php esc_html_e( 'Uninstall', 'next-gen-image-converter' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Delete WebP files', 'next-gen-image-converter' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $ngic_name ); ?>[delete_on_uninstall]" value="1" <?php checked( $settings['delete_on_uninstall'] ); ?>>
					<?php esc_html_e( 'Delete all generated WebP files when the plugin is deleted', 'next-gen-image-converter' ); ?>
				</label>
			</td>
		</tr>
	</table>

	<?php submit_button(); ?>
</form>
