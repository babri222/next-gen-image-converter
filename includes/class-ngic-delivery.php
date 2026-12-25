<?php
/**
 * Delivery of WebP files to visitors.
 *
 * Mode "picture": wraps <img> tags in <picture> with a WebP <source>.
 * Mode "rewrite": .htaccess rules in the uploads folder (Apache/LiteSpeed).
 * Mode "off":     nothing.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Delivery
 */
class NGIC_Delivery {

	/**
	 * Marker name used in uploads/.htaccess.
	 */
	const MARKER = 'NGIC';

	/**
	 * Cache: URL => WebP URL (or false) for this request.
	 *
	 * @var array
	 */
	private $url_cache = array();

	/**
	 * Uploads info for URL → path mapping.
	 *
	 * @var array|null
	 */
	private $uploads = null;

	/**
	 * Registers front-end hooks for <picture> mode.
	 *
	 * @param bool $register_hooks False to use only the URL helpers (no hooks).
	 */
	public function __construct( $register_hooks = true ) {
		if ( ! $register_hooks ) {
			return;
		}
		if ( 'picture' !== NGIC_Plugin::get_setting( 'delivery_mode' ) ) {
			return;
		}

		// Post content, widgets. Priority 20 = after WordPress adds srcset/sizes (priority 12).
		add_filter( 'the_content', array( $this, 'filter_html' ), 20 );
		add_filter( 'widget_text_content', array( $this, 'filter_html' ), 20 );
		add_filter( 'widget_block_content', array( $this, 'filter_html' ), 20 );

		// Featured images and template output (themes, Elementor, WooCommerce…).
		add_filter( 'wp_get_attachment_image', array( $this, 'filter_html' ), 20 );

		// Optional: whole page, to catch images printed by themes/page builders directly.
		if ( NGIC_Plugin::get_setting( 'full_page' ) ) {
			add_action( 'template_redirect', array( $this, 'start_buffer' ), PHP_INT_MAX );
		}
	}

	/**
	 * Whether the HTML of this request may be changed (<picture> tags, image loading attributes).
	 *
	 * @return bool
	 */
	public static function should_rewrite() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) ) {
			return false;
		}
		if ( ( function_exists( 'amp_is_request' ) && amp_is_request() ) || ( function_exists( 'is_amp_endpoint' ) && is_amp_endpoint() ) ) {
			return false;
		}
		if ( is_embed() || is_customize_preview() ) {
			return false;
		}

		// Page-builder editing screens (Elementor, Beaver Builder, Divi, Bricks, Oxygen): leave the HTML alone while editing.
		foreach ( array( 'elementor-preview', 'fl_builder', 'et_fb', 'bricks', 'ct_builder' ) as $editor_flag ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only checks whether the flag is present.
			if ( isset( $_GET[ $editor_flag ] ) ) {
				return false;
			}
		}

		/**
		 * Filters whether <picture> rewriting runs on this request.
		 *
		 * @param bool $rewrite True to rewrite.
		 */
		return (bool) apply_filters( 'ngic_should_rewrite', true );
	}

	/**
	 * Starts output buffering for "full page" mode.
	 */
	public function start_buffer() {
		if ( ! $this->should_rewrite() ) {
			return;
		}
		ob_start( array( $this, 'filter_buffer' ) );
	}

	/**
	 * Output buffer callback: only touches HTML documents.
	 *
	 * @param string $buffer Page HTML.
	 * @return string
	 */
	public function filter_buffer( $buffer ) {
		if ( ! is_string( $buffer ) || '' === $buffer || false === stripos( $buffer, '<img' ) ) {
			return $buffer;
		}
		if ( false === stripos( substr( $buffer, 0, 1024 ), '<html' ) && false === stripos( substr( $buffer, 0, 1024 ), '<!doctype' ) ) {
			return $buffer; // Not an HTML page (JSON, XML, etc.).
		}
		try {
			return $this->rewrite_html( $buffer );
		} catch ( Throwable $e ) {
			NGIC_Converter::log( 'Full-page rewrite failed: ' . $e->getMessage() );
			return $buffer;
		}
	}

	/**
	 * Filter callback for content and attachment HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public function filter_html( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) || ! $this->should_rewrite() ) {
			return $html;
		}
		try {
			return $this->rewrite_html( $html );
		} catch ( Throwable $e ) {
			NGIC_Converter::log( 'Rewrite failed: ' . $e->getMessage() );
			return $html;
		}
	}

	/**
	 * Wraps every eligible <img> in <picture>. Leaves alone images already
	 * inside <picture>, and anything inside <script>, <style>, <textarea>,
	 * <template> or HTML comments.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public function rewrite_html( $html ) {
		$pattern = '#<!--.*?-->|<(picture|script|style|textarea|template|noscript)\b.*?</\1\s*>|<img\b[^>]*>#is';

		$result = preg_replace_callback(
			$pattern,
			function ( $match ) {
				if ( 0 !== stripos( $match[0], '<img' ) ) {
					return $match[0]; // A protected block: keep as is.
				}
				return $this->wrap_img( $match[0] );
			},
			$html
		);

		return is_string( $result ) ? $result : $html; // preg error (e.g. backtrack limit): keep original.
	}

	/**
	 * Builds <picture> around one <img> tag, or returns it unchanged.
	 *
	 * @param string $img The <img …> tag.
	 * @return string
	 */
	public function wrap_img( $img ) {
		$src = $this->get_attribute( $img, 'src' );
		if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
			return $img;
		}

		$class = $this->get_attribute( $img, 'class' );
		if ( '' !== $class && preg_match( '/(^|\s)ngic-skip(\s|$)/', $class ) ) {
			return $img;
		}

		$srcset       = $this->get_attribute( $img, 'srcset' );
		$sizes        = $this->get_attribute( $img, 'sizes' );
		$entries      = array();
		$any          = false;
		$has_srcset   = '' !== $srcset;
		$source_parts = $has_srcset ? $this->parse_srcset( $srcset ) : array();

		// No srcset on the <img> (some page-builder widgets): build one for the
		// WebP <source> from the attachment's sizes, like WordPress would.
		if ( ! $has_srcset ) {
			$built = $this->srcset_from_metadata( $img, $src );
			if ( $built ) {
				$source_parts = $this->parse_srcset( $built['srcset'] );
				if ( '' === $sizes ) {
					$sizes = $built['sizes'];
				}
			}
		}

		if ( ! empty( $source_parts ) ) {
			foreach ( $source_parts as $entry ) {
				$webp = $this->webp_url( $entry['url'] );
				if ( $webp ) {
					$any = true;
				}
				// Sizes without a smaller WebP keep the original file in the list.
				$entries[] = ( $webp ? $webp : $entry['url'] ) . ( '' !== $entry['descriptor'] ? ' ' . $entry['descriptor'] : '' );
			}
		} else {
			$webp = $this->webp_url( $src );
			if ( $webp ) {
				$any       = true;
				$entries[] = $webp;
			}
		}

		if ( ! $any || empty( $entries ) ) {
			return $img;
		}

		$source = '<source type="image/webp" srcset="' . esc_attr( implode( ', ', $entries ) ) . '"';

		if ( '' !== $sizes ) {
			// "auto" (WordPress 6.7+ lazy-load sizing) is only valid on <img>.
			$sizes = trim( preg_replace( '/^\s*auto\s*,?\s*/i', '', $sizes ) );
			if ( '' !== $sizes ) {
				$source .= ' sizes="' . esc_attr( $sizes ) . '"';
			}
		}
		$source .= '>';

		// Browsers that use the <img> (no WebP support) pick from its srcset anyway;
		// only browsers without srcset support read src. Point it at the "large"
		// size instead of a multi-MB original. Only when the <img> has a srcset.
		if ( $has_srcset ) {
			$img = $this->fallback_src( $img, $src, $source_parts );
		}

		return '<picture class="ngic-picture">' . $source . $img . '</picture>';
	}

	/**
	 * Replaces the src of an <img> with the srcset candidate closest to the
	 * "large" size (largest one not wider than it), when the current src is wider.
	 *
	 * @param string  $img     <img …> tag.
	 * @param string  $src     Its current src (decoded).
	 * @param array[] $entries Parsed srcset of the <img>.
	 * @return string
	 */
	private function fallback_src( $img, $src, $entries ) {
		$target = (int) get_option( 'large_size_w', 1024 );
		if ( $target <= 0 ) {
			$target = 1024;
		}

		$src_width = 0;
		$best      = null;
		$smallest  = null;
		foreach ( $entries as $entry ) {
			if ( ! preg_match( '/^(\d+)w$/i', $entry['descriptor'], $m ) ) {
				return $img; // Density (1x/2x) descriptors: leave the tag alone.
			}
			$width = (int) $m[1];
			if ( $entry['url'] === $src ) {
				$src_width = $width;
			}
			if ( $width <= $target && ( null === $best || $width > $best['width'] ) ) {
				$best = array(
					'url'   => $entry['url'],
					'width' => $width,
				);
			}
			if ( null === $smallest || $width < $smallest['width'] ) {
				$smallest = array(
					'url'   => $entry['url'],
					'width' => $width,
				);
			}
		}

		if ( null === $best ) {
			$best = $smallest;
		}
		// Only when the src is a known candidate that is bigger than the choice.
		if ( null === $best || $src_width <= $best['width'] ) {
			return $img;
		}

		$result = preg_replace(
			'/(\ssrc\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i',
			'${1}"' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), esc_attr( $best['url'] ) ) . '"',
			$img,
			1
		);
		return is_string( $result ) ? $result : $img;
	}

	/**
	 * Builds srcset/sizes for an <img> without srcset, from its attachment metadata.
	 *
	 * @param string $img <img …> tag.
	 * @param string $src Its src (decoded).
	 * @return array|false srcset, sizes.
	 */
	private function srcset_from_metadata( $img, $src ) {
		$class = $this->get_attribute( $img, 'class' );
		if ( '' === $class || ! preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m ) ) {
			return false;
		}
		$id   = (int) $m[1];
		$meta = wp_get_attachment_metadata( $id );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return false;
		}

		// Size of the file in src: the full image or one of its sizes.
		$name = strtolower( wp_basename( preg_replace( '/[?#].*$/', '', $src ) ) );
		$dims = null;
		if ( strtolower( wp_basename( $meta['file'] ) ) === $name ) {
			$dims = array( (int) $meta['width'], (int) $meta['height'] );
		} elseif ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) && strtolower( $size['file'] ) === $name && ! empty( $size['width'] ) && ! empty( $size['height'] ) ) {
					$dims = array( (int) $size['width'], (int) $size['height'] );
					break;
				}
			}
		}
		if ( null === $dims ) {
			return false;
		}

		$srcset = wp_calculate_image_srcset( $dims, $src, $meta, $id );
		if ( ! is_string( $srcset ) || '' === $srcset ) {
			return false;
		}
		$sizes = wp_calculate_image_sizes( $dims, $src, $meta, $id );

		return array(
			'srcset' => $srcset,
			'sizes'  => is_string( $sizes ) ? $sizes : '',
		);
	}

	/**
	 * Reads an attribute value from a tag (HTML entities decoded).
	 *
	 * @param string $tag  HTML tag.
	 * @param string $name Attribute name.
	 * @return string
	 */
	private function get_attribute( $tag, $name ) {
		if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $m ) ) {
			$value = '';
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				$value = $m[3];
			} elseif ( isset( $m[2] ) && '' !== $m[2] ) {
				$value = $m[2];
			} elseif ( isset( $m[1] ) ) {
				$value = $m[1];
			}
			return trim( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
		}
		return '';
	}

	/**
	 * Splits a srcset value into URL + descriptor pairs.
	 *
	 * @param string $srcset Attribute value.
	 * @return array[] Each: url, descriptor.
	 */
	private function parse_srcset( $srcset ) {
		$out = array();
		foreach ( preg_split( '/,\s+/', trim( $srcset ) ) as $part ) {
			$part = trim( $part, " \t\n\r," );
			if ( '' === $part ) {
				continue;
			}
			$bits  = preg_split( '/\s+/', $part, 2 );
			$out[] = array(
				'url'        => $bits[0],
				'descriptor' => isset( $bits[1] ) ? trim( $bits[1] ) : '',
			);
		}
		return $out;
	}

	/**
	 * Returns the WebP URL for an uploads image URL if the WebP file exists.
	 *
	 * @param string $url Image URL (absolute, protocol-relative or root-relative).
	 * @return string|false
	 */
	public function webp_url( $url ) {
		if ( isset( $this->url_cache[ $url ] ) ) {
			return $this->url_cache[ $url ];
		}

		$result = false;
		$clean  = preg_replace( '/[?#].*$/', '', $url );

		if ( preg_match( '/\.(jpe?g|png)$/i', $clean ) ) {
			$path = $this->url_to_path( $clean );
			if ( $path && is_file( $path . '.webp' ) && NGIC_Converter::is_in_uploads( $path ) ) {
				$result = $clean . '.webp';
			}
		}

		$this->url_cache[ $url ] = $result;
		return $result;
	}

	/**
	 * Maps an uploads (or CDN) URL to a file path in the uploads folder.
	 *
	 * @param string $url URL without query string.
	 * @return string|false
	 */
	public function url_to_path( $url ) {
		if ( null === $this->uploads ) {
			$dir           = wp_upload_dir( null, false );
			$this->uploads = array(
				'basedir' => untrailingslashit( $dir['basedir'] ),
				'baseurl' => $this->strip_scheme( untrailingslashit( $dir['baseurl'] ) ),
				'home'    => $this->strip_scheme( untrailingslashit( home_url() ) ),
				'path'    => (string) wp_parse_url( $dir['baseurl'], PHP_URL_PATH ),
				'cdn'     => $this->strip_scheme( untrailingslashit( (string) NGIC_Plugin::get_setting( 'cdn_url' ) ) ),
			);
		}
		$u = $this->uploads;

		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			// Root-relative: /wp-content/uploads/…
			$relative = ( '' !== $u['path'] && 0 === strpos( $url, $u['path'] . '/' ) ) ? substr( $url, strlen( $u['path'] ) ) : false;
		} else {
			$url = $this->strip_scheme( $url );

			// A CDN address stands in for the site address.
			if ( '' !== $u['cdn'] && 0 === strpos( $url, $u['cdn'] . '/' ) ) {
				$url = $u['home'] . substr( $url, strlen( $u['cdn'] ) );
			}

			$relative = 0 === strpos( $url, $u['baseurl'] . '/' ) ? substr( $url, strlen( $u['baseurl'] ) ) : false;
		}

		if ( false === $relative || false !== strpos( $relative, '..' ) ) {
			return false;
		}

		return $u['basedir'] . rawurldecode( $relative );
	}

	/**
	 * Removes "http:" / "https:" so both match.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function strip_scheme( $url ) {
		return preg_replace( '#^https?:#i', '', $url );
	}

	/*
	 * ------------------------------------------------------------------
	 * Mode "rewrite": .htaccess rules.
	 * ------------------------------------------------------------------
	 */

	/**
	 * Path of uploads/.htaccess.
	 *
	 * @return string
	 */
	public static function htaccess_path() {
		$dir = wp_upload_dir( null, false );
		return trailingslashit( $dir['basedir'] ) . '.htaccess';
	}

	/**
	 * The rules written between the markers.
	 *
	 * @return string[]
	 */
	public static function htaccess_rules() {
		return array(
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
			'RewriteCond %{HTTP_ACCEPT} image/webp',
			'RewriteCond %{REQUEST_FILENAME}.webp -f',
			'RewriteRule ^(.+\.(?:jpe?g|png))$ $1.webp [NC,T=image/webp,L]',
			'</IfModule>',
			'<IfModule mod_headers.c>',
			'<FilesMatch "\.(?i:jpe?g|png)(\.webp)?$">',
			'Header append Vary Accept',
			'</FilesMatch>',
			'</IfModule>',
			'<IfModule mod_mime.c>',
			'AddType image/webp .webp',
			'</IfModule>',
		);
	}

	/**
	 * Writes the rules (rewrite mode) or removes them (other modes).
	 * Nothing is written on Nginx, which ignores .htaccess.
	 *
	 * @return bool|WP_Error True on success.
	 */
	public static function sync_htaccess() {
		$mode = NGIC_Plugin::get_setting( 'delivery_mode' );
		$env  = NGIC_Environment::get();

		if ( 'rewrite' === $mode && 'nginx' !== $env['server'] ) {
			return self::write_rules();
		}
		return self::remove_rules();
	}

	/**
	 * Adds the NGIC block to uploads/.htaccess.
	 *
	 * @return bool|WP_Error
	 */
	public static function write_rules() {
		$file = self::htaccess_path();
		if ( ! NGIC_Converter::is_in_uploads( $file ) ) {
			return new WP_Error( 'ngic_htaccess_path', __( 'The uploads folder could not be found.', 'next-gen-image-converter' ) );
		}

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		if ( ! insert_with_markers( $file, self::MARKER, self::htaccess_rules() ) ) {
			return new WP_Error( 'ngic_htaccess_write', __( 'Could not write uploads/.htaccess. Check the file permissions, or use the <picture> delivery mode.', 'next-gen-image-converter' ) );
		}
		return true;
	}

	/**
	 * Removes the NGIC block (markers included). Deletes the file if nothing else is left in it.
	 *
	 * @return bool|WP_Error
	 */
	public static function remove_rules() {
		$file = self::htaccess_path();
		if ( ! file_exists( $file ) || ! NGIC_Converter::is_in_uploads( $file ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$contents = file_get_contents( $file );
		if ( false === $contents || false === strpos( $contents, '# BEGIN ' . self::MARKER ) ) {
			return true;
		}

		$new = preg_replace( '/\r?\n?# BEGIN ' . self::MARKER . '\r?\n.*?# END ' . self::MARKER . '\r?\n?/s', '', $contents );
		if ( null === $new ) {
			return new WP_Error( 'ngic_htaccess_parse', __( 'Could not update uploads/.htaccess.', 'next-gen-image-converter' ) );
		}

		if ( '' === trim( $new ) ) {
			wp_delete_file( $file );
			return ! file_exists( $file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local file, same as insert_with_markers().
		return false !== file_put_contents( $file, $new, LOCK_EX );
	}

	/**
	 * Whether our rules are currently in uploads/.htaccess.
	 *
	 * @return bool
	 */
	public static function rules_present() {
		$file = self::htaccess_path();
		if ( ! is_readable( $file ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		return false !== strpos( (string) file_get_contents( $file ), '# BEGIN ' . self::MARKER );
	}

	/**
	 * Live check: requests one converted image like a WebP-capable browser
	 * would, and reports the Content-Type the server sent back.
	 *
	 * @return array ok (bool|null), message, url.
	 */
	public static function self_test() {
		$sample = self::find_sample_image();
		if ( ! $sample ) {
			return array(
				'ok'      => null,
				'message' => __( 'No converted image found yet. Convert some images first.', 'next-gen-image-converter' ),
				'url'     => '',
			);
		}

		$response = wp_remote_get(
			$sample,
			array(
				'timeout'             => 10,
				'redirection'         => 2,
				'sslverify'           => false, // Local/self-signed sites.
				'headers'             => array( 'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8' ),
				'limit_response_size' => 1024,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => null,
				/* translators: %s: error message. */
				'message' => sprintf( __( 'The test request could not reach your site (%s). Check in your browser instead (see Help).', 'next-gen-image-converter' ), $response->get_error_message() ),
				'url'     => $sample,
			);
		}

		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$vary = (string) wp_remote_retrieve_header( $response, 'vary' );
		$ok   = 0 === stripos( $type, 'image/webp' );

		return array(
			'ok'      => $ok,
			'message' => sprintf(
				/* translators: 1: content type, 2: Vary header. */
				__( 'Server answered Content-Type: %1$s, Vary: %2$s', 'next-gen-image-converter' ),
				'' !== $type ? $type : '—',
				'' !== $vary ? $vary : '—'
			),
			'url'     => $sample,
		);
	}

	/**
	 * URL of the original (JPEG/PNG) of a recently converted image.
	 *
	 * @return string|false
	 */
	private static function find_sample_image() {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 10,
				'fields'         => 'ids',
				'meta_key'       => NGIC_Converter::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Small, admin-only.
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);

		foreach ( $ids as $id ) {
			$file = get_attached_file( $id );
			if ( $file && is_file( $file . '.webp' ) ) {
				return wp_get_attachment_url( $id );
			}
		}
		return false;
	}
}
