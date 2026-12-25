<?php
/**
 * Settings page wrapper with tabs.
 *
 * Variables available: $tabs, $current_tab, $settings, $env, $page_url.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap ngic-wrap">
	<h1><?php esc_html_e( 'Next-Gen Image Converter', 'next-gen-image-converter' ); ?></h1>

	<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Plugin sections', 'next-gen-image-converter' ); ?>">
		<?php foreach ( $tabs as $ngic_slug => $ngic_label ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'tab', $ngic_slug, $page_url ) ); ?>"
				class="nav-tab <?php echo $ngic_slug === $current_tab ? 'nav-tab-active' : ''; ?>"
				<?php echo $ngic_slug === $current_tab ? 'aria-current="page"' : ''; ?>>
				<?php echo esc_html( $ngic_label ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<div class="ngic-tab-content">
		<?php include NGIC_DIR . 'admin/views/tab-' . $current_tab . '.php'; ?>
	</div>
</div>
