<?php
/**
 * Status tab: environment check and totals.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints a yes/no badge.
 *
 * @param bool   $ok    Whether the check passed.
 * @param string $label Optional text instead of Yes/No.
 */
$ngic_badge = static function ( $ok, $label = '' ) {
	if ( '' === $label ) {
		$label = $ok ? __( 'Yes', 'next-gen-image-converter' ) : __( 'No', 'next-gen-image-converter' );
	}
	printf(
		'<span class="ngic-badge %1$s">%2$s</span>',
		$ok ? 'ngic-badge--ok' : 'ngic-badge--bad',
		esc_html( $label )
	);
};

$ngic_can_convert = ! empty( $env['webp'] ) && ! empty( $env['uploads_writable'] );
?>

<?php if ( $ngic_can_convert ) : ?>
	<div class="notice notice-success inline"><p>
		<?php esc_html_e( 'Your server can create WebP images. Conversion is available.', 'next-gen-image-converter' ); ?>
	</p></div>
<?php else : ?>
	<div class="notice notice-error inline"><p>
		<?php esc_html_e( 'Your server cannot create WebP images (or the uploads folder is not writable), so conversion is turned off. Ask your host to enable WebP support in Imagick or GD.', 'next-gen-image-converter' ); ?>
	</p></div>
<?php endif; ?>

<h2><?php esc_html_e( 'Server check', 'next-gen-image-converter' ); ?></h2>
<table class="widefat striped ngic-status-table">
	<tbody>
		<tr>
			<th scope="row"><?php esc_html_e( 'WebP support', 'next-gen-image-converter' ); ?></th>
			<td><?php $ngic_badge( ! empty( $env['webp'] ) ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'AVIF support (for version 2)', 'next-gen-image-converter' ); ?></th>
			<td><?php $ngic_badge( ! empty( $env['avif'] ) ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Image library in use', 'next-gen-image-converter' ); ?></th>
			<td>
				<?php echo '' !== $env['editor'] ? esc_html( $env['editor'] ) : esc_html__( 'None found', 'next-gen-image-converter' ); ?>
				<span class="description">
					<?php
					printf(
						/* translators: 1: Yes/No for Imagick, 2: Yes/No for GD. */
						esc_html__( '(Imagick installed: %1$s, GD installed: %2$s)', 'next-gen-image-converter' ),
						$env['imagick_loaded'] ? esc_html__( 'yes', 'next-gen-image-converter' ) : esc_html__( 'no', 'next-gen-image-converter' ),
						$env['gd_loaded'] ? esc_html__( 'yes', 'next-gen-image-converter' ) : esc_html__( 'no', 'next-gen-image-converter' )
					);
					?>
				</span>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'PHP version', 'next-gen-image-converter' ); ?></th>
			<td><?php $ngic_badge( version_compare( $env['php_version'], '7.4', '>=' ), $env['php_version'] ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'WordPress version', 'next-gen-image-converter' ); ?></th>
			<td><?php $ngic_badge( version_compare( $env['wp_version'], '5.8', '>=' ), $env['wp_version'] ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'PHP memory limit', 'next-gen-image-converter' ); ?></th>
			<td><?php echo esc_html( $env['memory_limit'] ); ?></td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Web server', 'next-gen-image-converter' ); ?></th>
			<td>
				<strong><?php echo esc_html( NGIC_Environment::server_label( $env['server'] ) ); ?></strong>
				<?php if ( '' !== $env['server_raw'] ) : ?>
					<span class="description">(<?php echo esc_html( $env['server_raw'] ); ?>)</span>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Uploads folder writable', 'next-gen-image-converter' ); ?></th>
			<td>
				<?php $ngic_badge( ! empty( $env['uploads_writable'] ) ); ?>
				<code><?php echo esc_html( $env['uploads_dir'] ); ?></code>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Uploads .htaccess writable', 'next-gen-image-converter' ); ?></th>
			<td>
				<?php $ngic_badge( ! empty( $env['htaccess_writable'] ) ); ?>
				<span class="description"><?php esc_html_e( 'Only needed for the "Server rewrite" delivery mode.', 'next-gen-image-converter' ); ?></span>
			</td>
		</tr>
	</tbody>
</table>

<?php if ( 'nginx' === $env['server'] ) : ?>
	<p class="description">
		<?php esc_html_e( 'Your server runs Nginx, which ignores .htaccess files. Use the "<picture> tag" delivery mode, or add the Nginx snippet from the Help tab.', 'next-gen-image-converter' ); ?>
	</p>
<?php elseif ( 'unknown' === $env['server'] ) : ?>
	<p class="description">
		<?php esc_html_e( 'The web server type could not be detected. The "<picture> tag" delivery mode works on every server.', 'next-gen-image-converter' ); ?>
	</p>
<?php endif; ?>

<h2><?php esc_html_e( 'Delivery to visitors', 'next-gen-image-converter' ); ?></h2>
<?php
$ngic_modes = array(
	'picture' => __( '<picture> tag', 'next-gen-image-converter' ),
	'rewrite' => __( 'Server rewrite (.htaccess)', 'next-gen-image-converter' ),
	'off'     => __( 'Off (WebP files are created but not served)', 'next-gen-image-converter' ),
);
$ngic_mode = $settings['delivery_mode'];
?>
<table class="widefat striped ngic-status-table">
	<tbody>
		<tr>
			<th scope="row"><?php esc_html_e( 'Delivery mode', 'next-gen-image-converter' ); ?></th>
			<td>
				<strong><?php echo esc_html( isset( $ngic_modes[ $ngic_mode ] ) ? $ngic_modes[ $ngic_mode ] : $ngic_mode ); ?></strong>
				<?php if ( 'picture' === $ngic_mode ) : ?>
					<span class="description"><?php echo $settings['full_page'] ? esc_html__( '(full page mode on)', 'next-gen-image-converter' ) : esc_html__( '(content, featured images and template images)', 'next-gen-image-converter' ); ?></span>
				<?php endif; ?>
			</td>
		</tr>
		<?php if ( 'rewrite' === $ngic_mode ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Rules in uploads/.htaccess', 'next-gen-image-converter' ); ?></th>
				<td><?php $ngic_badge( NGIC_Delivery::rules_present() ); ?></td>
			</tr>
			<?php $ngic_test = NGIC_Delivery::self_test(); ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Live test (browser that supports WebP)', 'next-gen-image-converter' ); ?></th>
				<td>
					<?php
					if ( null === $ngic_test['ok'] ) {
						$ngic_badge( false, __( 'Not tested', 'next-gen-image-converter' ) );
					} else {
						$ngic_badge( $ngic_test['ok'], $ngic_test['ok'] ? __( 'WebP served', 'next-gen-image-converter' ) : __( 'Not served', 'next-gen-image-converter' ) );
					}
					?>
					<span class="description"><?php echo esc_html( $ngic_test['message'] ); ?></span>
					<?php if ( '' !== $ngic_test['url'] ) : ?>
						<br><code><?php echo esc_html( $ngic_test['url'] ); ?></code>
					<?php endif; ?>
				</td>
			</tr>
		<?php endif; ?>
	</tbody>
</table>

<h2><?php esc_html_e( 'Totals', 'next-gen-image-converter' ); ?></h2>
<?php $ngic_stats = NGIC_Stats::get(); ?>
<?php if ( 0 === $ngic_stats['images'] ) : ?>
	<p class="description">
		<?php esc_html_e( 'No images converted yet. Upload a new image, or use the Bulk convert tab.', 'next-gen-image-converter' ); ?>
	</p>
<?php else : ?>
	<div class="ngic-totals">
		<div class="ngic-total">
			<span class="ngic-total__number"><?php echo esc_html( number_format_i18n( $ngic_stats['images_converted'] ) ); ?></span>
			<span class="ngic-total__label"><?php esc_html_e( 'images converted', 'next-gen-image-converter' ); ?></span>
		</div>
		<div class="ngic-total">
			<span class="ngic-total__number"><?php echo esc_html( size_format( $ngic_stats['saved_bytes'], 1 ) ? size_format( $ngic_stats['saved_bytes'], 1 ) : '0 B' ); ?></span>
			<span class="ngic-total__label"><?php esc_html_e( 'saved', 'next-gen-image-converter' ); ?></span>
		</div>
		<div class="ngic-total">
			<span class="ngic-total__number"><?php echo esc_html( number_format_i18n( $ngic_stats['saved_percent'], 1 ) ); ?>%</span>
			<span class="ngic-total__label"><?php esc_html_e( 'smaller on average', 'next-gen-image-converter' ); ?></span>
		</div>
	</div>
	<p class="description">
		<?php
		printf(
			/* translators: 1: files converted, 2: files skipped, 3: files failed. */
			esc_html__( 'Image files (all sizes): %1$s converted, %2$s skipped because WebP was not smaller, %3$s failed.', 'next-gen-image-converter' ),
			esc_html( number_format_i18n( $ngic_stats['files_converted'] ) ),
			esc_html( number_format_i18n( $ngic_stats['files_skipped'] ) ),
			esc_html( number_format_i18n( $ngic_stats['files_failed'] ) )
		);
		?>
	</p>
<?php endif; ?>
