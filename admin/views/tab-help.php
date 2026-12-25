<?php
/**
 * Help tab.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;
?>
<h2><?php esc_html_e( 'How to check that WebP is working', 'next-gen-image-converter' ); ?></h2>
<ol>
	<li><?php esc_html_e( 'Open a page of your site that has images, in Chrome, Edge or Firefox.', 'next-gen-image-converter' ); ?></li>
	<li><?php esc_html_e( 'Press F12 to open Developer Tools, then click the "Network" tab.', 'next-gen-image-converter' ); ?></li>
	<li><?php esc_html_e( 'Click "Img" to show only images, then reload the page (F5).', 'next-gen-image-converter' ); ?></li>
	<li><?php esc_html_e( 'Click an image. Under "Response Headers", Content-Type should be image/webp.', 'next-gen-image-converter' ); ?></li>
</ol>

<h2><?php esc_html_e( 'Which delivery mode should I use?', 'next-gen-image-converter' ); ?></h2>
<ul class="ngic-list">
	<li><strong><?php esc_html_e( '<picture> tag:', 'next-gen-image-converter' ); ?></strong> <?php esc_html_e( 'safest choice. Works with any server, CDN or caching plugin.', 'next-gen-image-converter' ); ?></li>
	<li><strong><?php esc_html_e( 'Server rewrite:', 'next-gen-image-converter' ); ?></strong> <?php esc_html_e( 'Apache or LiteSpeed only, and best without a CDN. Some CDNs (for example the Cloudflare free plan) ignore the "Vary: Accept" header, so they could send WebP to old browsers.', 'next-gen-image-converter' ); ?></li>
</ul>

<h2><?php esc_html_e( 'CDN and caching plugins', 'next-gen-image-converter' ); ?></h2>
<p><?php esc_html_e( 'After changing the delivery mode or running a bulk conversion, clear your caching plugin\'s cache (WP Rocket, LiteSpeed Cache, etc.) and your CDN cache, so visitors get the new HTML and images.', 'next-gen-image-converter' ); ?></p>
<p><?php esc_html_e( 'If your caching plugin also has its own WebP feature, turn only one of them on to avoid conflicts.', 'next-gen-image-converter' ); ?></p>

<h2><?php esc_html_e( 'Apache / LiteSpeed rules', 'next-gen-image-converter' ); ?></h2>
<p><?php esc_html_e( 'In "Server rewrite" mode the plugin writes these rules to wp-content/uploads/.htaccess automatically, and removes them when you switch modes or deactivate the plugin. They are shown here in case you need to add them by hand.', 'next-gen-image-converter' ); ?></p>
<div class="ngic-snippet">
	<textarea id="ngic-apache-snippet" class="large-text code" rows="10" readonly><?php echo esc_textarea( implode( "\n", NGIC_Delivery::htaccess_rules() ) ); ?></textarea>
	<button type="button" class="button ngic-copy" data-target="ngic-apache-snippet"><?php esc_html_e( 'Copy', 'next-gen-image-converter' ); ?></button>
</div>

<h2><?php esc_html_e( 'Nginx configuration', 'next-gen-image-converter' ); ?></h2>
<p>
	<?php
	if ( 'nginx' === $env['server'] ) {
		esc_html_e( 'Your server runs Nginx. To use server delivery instead of <picture> tags, ask your host to add this to your Nginx configuration and reload Nginx:', 'next-gen-image-converter' );
	} else {
		esc_html_e( 'Only needed on Nginx servers (yours does not appear to be Nginx). Ask your host to add this to the Nginx configuration:', 'next-gen-image-converter' );
	}
	?>
</p>
<div class="ngic-snippet">
	<textarea id="ngic-nginx-snippet" class="large-text code" rows="12" readonly><?php echo esc_textarea( NGIC_Admin::nginx_snippet() ); ?></textarea>
	<button type="button" class="button ngic-copy" data-target="ngic-nginx-snippet"><?php esc_html_e( 'Copy', 'next-gen-image-converter' ); ?></button>
</div>
