<?php
/**
 * Image loading optimizations for the whole front-end page:
 *
 * - loading="lazy" on every image except the first N on the page (N is a setting)
 *   and except the featured image.
 * - decoding="async" on every image after the first N.
 * - fetchpriority="high" on the featured image (or, on pages without one, such
 *   as the front page and archives, on the first non-SVG image of the main
 *   content among its first N images). Images in the site header or footer
 *   and logos never get it.
 * - width and height on every image that is missing them.
 *
 * Attributes that WordPress, the theme or a page builder already added are kept.
 * The only values ever changed are the ones that would break the rules above:
 * loading="lazy" on the featured image or on one of the first N images
 * becomes loading="eager", and the featured image's fetchpriority becomes "high".
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Loading
 */
class NGIC_Loading {

	/**
	 * Image types whose size can be read from the file.
	 */
	const SIZE_TYPES = 'jpe?g|png|gif|webp|avif|bmp|svg';

	/**
	 * Number of images at the top of the page that are not lazy-loaded.
	 *
	 * @var int
	 */
	private $skip = 2;

	/**
	 * Featured image of the current post/page (0 if none).
	 *
	 * @var int
	 */
	private $featured_id = 0;

	/**
	 * Folder + file name (without size suffix and extension) of the featured image, lowercase.
	 *
	 * @var string
	 */
	private $featured_stem = '';

	/**
	 * Cache: URL => array( width, height ) or false, for this request.
	 *
	 * @var array
	 */
	private $size_cache = array();

	/**
	 * Used to map uploads URLs to file paths.
	 *
	 * @var NGIC_Delivery|null
	 */
	private $delivery = null;

	/**
	 * Registers the front-end hook when the setting is on.
	 */
	public function __construct() {
		if ( ! NGIC_Plugin::get_setting( 'lazy_load' ) ) {
			return;
		}
		add_action( 'template_redirect', array( $this, 'start_buffer' ), PHP_INT_MAX );

		// The featured image gets its attributes when WordPress builds the tag, so it
		// is right even on pages where the output buffer does not run.
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'featured_attributes' ), 20, 2 );
	}

	/**
	 * Featured image of the post/page being shown: never lazy, fetchpriority="high".
	 * Only the first time it is printed on the page; existing values other than
	 * loading="lazy" are kept.
	 *
	 * @param array        $attr       Attributes WordPress is about to print.
	 * @param WP_Post|null $attachment Attachment post.
	 * @return array
	 */
	public function featured_attributes( $attr, $attachment ) {
		static $done = false;

		if ( $done || ! is_array( $attr ) || ! $attachment instanceof WP_Post || ! is_singular() ) {
			return $attr;
		}
		if ( (int) get_post_thumbnail_id( get_queried_object_id() ) !== (int) $attachment->ID ) {
			return $attr;
		}
		if ( ! NGIC_Delivery::should_rewrite() || ! apply_filters( 'ngic_optimize_loading', true ) ) {
			return $attr;
		}
		$done = true;

		if ( isset( $attr['loading'] ) && 'lazy' === strtolower( (string) $attr['loading'] ) ) {
			unset( $attr['loading'] ); // Browsers load images eagerly by default.
		}
		if ( empty( $attr['fetchpriority'] ) ) {
			$attr['fetchpriority'] = 'high';
		}
		return $attr;
	}

	/**
	 * Starts output buffering for the page.
	 */
	public function start_buffer() {
		if ( ! NGIC_Delivery::should_rewrite() ) {
			return;
		}
		/**
		 * Filters whether image loading attributes are added on this request.
		 *
		 * @param bool $optimize True to optimize.
		 */
		if ( ! apply_filters( 'ngic_optimize_loading', true ) ) {
			return;
		}

		$this->skip = min( 20, absint( NGIC_Plugin::get_setting( 'lazy_skip' ) ) );
		$this->find_featured_image();

		ob_start( array( $this, 'filter_buffer' ) );
	}

	/**
	 * Remembers the featured image of the post or page being shown.
	 */
	private function find_featured_image() {
		if ( ! is_singular() ) {
			return;
		}
		$id = (int) get_post_thumbnail_id( get_queried_object_id() );
		if ( ! $id ) {
			return;
		}
		$this->featured_id = $id;

		$file = get_attached_file( $id, true );
		if ( $file ) {
			$this->featured_stem = $this->stem( $file );
		}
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
		$head = substr( $buffer, 0, 1024 );
		if ( false === stripos( $head, '<html' ) && false === stripos( $head, '<!doctype' ) ) {
			return $buffer; // Not an HTML page (JSON, XML, etc.).
		}
		try {
			return $this->optimize_html( $buffer );
		} catch ( Throwable $e ) {
			NGIC_Converter::log( 'Loading optimization failed: ' . $e->getMessage() );
			return $buffer;
		}
	}

	/**
	 * Adds loading attributes to every <img> in the HTML. Images inside
	 * <script>, <style>, <textarea>, <template>, <noscript> and HTML comments
	 * are left alone and not counted.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	public function optimize_html( $html ) {
		$pattern = '#<!--.*?-->|<(script|style|textarea|template|noscript)\b.*?</\1\s*>|<img\b[^>]*>#is';

		// Pass 1: look at every image once, so pass 2 knows the whole page.
		$images  = array();
		$offsets = array();
		$found   = preg_match_all( $pattern, $html, $matches, PREG_OFFSET_CAPTURE );
		if ( ! $found ) {
			return $html;
		}
		foreach ( $matches[0] as $match ) {
			if ( 0 === stripos( $match[0], '<img' ) ) {
				$images[]  = $match[0];
				$offsets[] = $match[1];
			}
		}
		if ( empty( $images ) ) {
			return $html;
		}

		// Images in the site header or footer (logos, menus, badges) never get fetchpriority.
		$chrome   = $this->chrome_ranges( $html, $matches[0] );
		$in_frame = array();
		foreach ( $offsets as $n => $offset ) {
			$in_frame[ $n ] = $this->in_ranges( $offset, $chrome );
		}

		$plan = $this->plan( $images, $in_frame );

		// Pass 2: apply the plan in the same order.
		$index  = 0;
		$result = preg_replace_callback(
			$pattern,
			function ( $match ) use ( &$index, $plan ) {
				if ( 0 !== stripos( $match[0], '<img' ) ) {
					return $match[0];
				}
				$i = $index++;
				return isset( $plan[ $i ] ) ? $this->apply( $match[0], $plan[ $i ] ) : $match[0];
			},
			$html
		);

		return is_string( $result ) ? $result : $html; // preg error (e.g. backtrack limit): keep original.
	}

	/**
	 * Decides, for each image in page order, what it should get.
	 *
	 * @param string[] $images   <img> tags in page order.
	 * @param bool[]   $in_frame Per image: inside the site header or footer.
	 * @return array[] Per image: above (bool), featured (bool), high (bool), skip (bool).
	 */
	private function plan( $images, $in_frame = array() ) {
		$plan          = array();
		$featured_seen = false;
		$any_high      = false;

		foreach ( $images as $n => $tag ) {
			$class = $this->get_attribute( $tag, 'class' );
			$skip  = '' !== $class && (bool) preg_match( '/(^|\s)(ngic-skip|ngic-no-lazy)(\s|$)/', $class );

			$featured = false;
			if ( ! $featured_seen && $this->is_featured( $tag, $class ) ) {
				$featured      = true;
				$featured_seen = true;
			}

			// Header/footer images and logos are never the page's main image.
			$frame = ! $featured && ( ! empty( $in_frame[ $n ] ) || $this->is_logo( $tag, $class ) );

			if ( ! $frame && 'high' === strtolower( $this->get_attribute( $tag, 'fetchpriority' ) ) ) {
				$any_high = true;
			}

			$plan[ $n ] = array(
				'above'    => $n < $this->skip,
				'featured' => $featured,
				'high'     => $featured,
				'skip'     => $skip,
				'frame'    => $frame,
			);
		}

		// No featured image on this page and nobody marked a content image as
		// important: give "high" to the first photo of the main content (e.g. the
		// first post card on the front page and archives), if it is among the
		// first N content images. Header/footer images, logos and SVGs are skipped.
		if ( ! $featured_seen && ! $any_high ) {
			$content = 0;
			foreach ( $plan as $n => $item ) {
				if ( $item['frame'] ) {
					continue;
				}
				if ( $content++ >= $this->skip ) {
					break;
				}
				if ( $item['skip'] ) {
					continue;
				}
				$src = $this->get_attribute( $images[ $n ], 'src' );
				if ( '' !== $src && 0 !== strpos( $src, 'data:' ) && ! preg_match( '/\.svg(\?|#|$)/i', $src ) ) {
					$plan[ $n ]['high'] = true;
					break;
				}
			}
		}

		return $plan;
	}

	/**
	 * Applies the plan to one <img> tag.
	 *
	 * @param string $tag  <img …> tag.
	 * @param array  $item Plan entry.
	 * @return string
	 */
	private function apply( $tag, $item ) {
		if ( $item['skip'] ) {
			return $tag;
		}

		$loading  = strtolower( $this->get_attribute( $tag, 'loading', $has_loading ) );
		$priority = strtolower( $this->get_attribute( $tag, 'fetchpriority', $has_priority ) );

		if ( $item['featured'] || $item['above'] ) {
			// Must not be lazy-loaded.
			if ( 'lazy' === $loading ) {
				$tag = $this->set_attribute( $tag, 'loading', 'eager' );
			}
		} elseif ( ! $has_loading && 'high' !== $priority ) {
			// Below the top of the page. An image someone marked "high" is never made lazy.
			$tag = $this->add_attribute( $tag, 'loading', 'lazy' );
		}

		if ( ! $item['featured'] && ! $item['above'] ) {
			$this->get_attribute( $tag, 'decoding', $has_decoding );
			if ( ! $has_decoding ) {
				$tag = $this->add_attribute( $tag, 'decoding', 'async' );
			}
		}

		if ( $item['high'] ) {
			if ( ! $has_priority ) {
				$tag = $this->add_attribute( $tag, 'fetchpriority', 'high' );
			} elseif ( $item['featured'] && 'high' !== $priority ) {
				$tag = $this->set_attribute( $tag, 'fetchpriority', 'high' );
			}
		}

		return $this->add_dimensions( $tag );
	}

	/**
	 * Adds width and/or height when missing. Existing values are never changed.
	 *
	 * @param string $tag <img …> tag.
	 * @return string
	 */
	private function add_dimensions( $tag ) {
		$width  = $this->get_attribute( $tag, 'width', $has_width );
		$height = $this->get_attribute( $tag, 'height', $has_height );
		if ( $has_width && $has_height ) {
			return $tag;
		}

		$src = $this->get_attribute( $tag, 'src' );
		if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
			return $tag;
		}
		$size = $this->metadata_size( $tag, $src );
		if ( ! $size ) {
			$size = $this->image_size( $src );
		}
		if ( ! $size ) {
			return $tag;
		}
		list( $w, $h ) = $size;

		if ( ! $has_width && ! $has_height ) {
			$tag = $this->add_attribute( $tag, 'width', (string) $w );
			return $this->add_attribute( $tag, 'height', (string) $h );
		}

		// One of the two is there: keep it and add the other with the same aspect ratio.
		if ( $has_width && is_numeric( $width ) && (float) $width > 0 ) {
			return $this->add_attribute( $tag, 'height', (string) max( 1, (int) round( (float) $width * $h / $w ) ) );
		}
		if ( $has_height && is_numeric( $height ) && (float) $height > 0 ) {
			return $this->add_attribute( $tag, 'width', (string) max( 1, (int) round( (float) $height * $w / $h ) ) );
		}
		return $tag;
	}

	/**
	 * Whether an <img> shows the featured image (any size of it).
	 *
	 * @param string $tag   <img …> tag.
	 * @param string $class Its class attribute.
	 * @return bool
	 */
	private function is_featured( $tag, $class ) {
		if ( ! $this->featured_id ) {
			return false;
		}
		if ( '' !== $class && preg_match( '/(^|\s)wp-image-' . $this->featured_id . '(\s|$)/', $class ) ) {
			return true;
		}
		if ( '' === $this->featured_stem ) {
			return false;
		}
		$src = $this->get_attribute( $tag, 'src' );
		if ( '' === $src ) {
			return false;
		}
		$path = $this->url_to_path( $src );
		return $path && $this->stem( $path ) === $this->featured_stem;
	}

	/**
	 * Whether an <img> is a logo: "logo" in its class, alt text or file name.
	 *
	 * @param string $tag   <img …> tag.
	 * @param string $class Its class attribute.
	 * @return bool
	 */
	private function is_logo( $tag, $class ) {
		if ( false !== stripos( $class, 'logo' ) || false !== stripos( $this->get_attribute( $tag, 'alt' ), 'logo' ) ) {
			return true;
		}
		$src = (string) wp_parse_url( $this->get_attribute( $tag, 'src' ), PHP_URL_PATH );
		return false !== stripos( wp_basename( $src ), 'logo' );
	}

	/**
	 * Start and end offsets of the site header and footer: <header> and <footer>
	 * elements that are not inside <main> or <article> (a post's own header is
	 * content), and Elementor's header/footer locations.
	 *
	 * @param string $html  Page HTML.
	 * @param array  $skips Matches of the main pattern (comments, scripts… and <img>), with offsets.
	 * @return array[] List of array( start, end ).
	 */
	private function chrome_ranges( $html, $skips ) {
		if ( false === stripos( $html, '<header' ) && false === stripos( $html, '<footer' ) && false === stripos( $html, 'elementor-location-' ) ) {
			return array();
		}

		// Blank out comments, scripts, styles… (same length, so offsets stay right).
		foreach ( $skips as $skip ) {
			if ( 0 !== stripos( $skip[0], '<img' ) ) {
				$html = substr_replace( $html, str_repeat( ' ', strlen( $skip[0] ) ), $skip[1], strlen( $skip[0] ) );
			}
		}

		$frames  = array();
		$content = array();
		if ( preg_match_all( '#<(/?)(header|footer|main|article)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			$open = array();
			foreach ( $tags as $tag ) {
				$name = strtolower( $tag[2][0] );
				if ( '' === $tag[1][0] ) {
					$open[ $name ][] = $tag[0][1];
				} elseif ( ! empty( $open[ $name ] ) ) {
					$range = array( array_pop( $open[ $name ] ), $tag[0][1] + strlen( $tag[0][0] ) );
					if ( 'main' === $name || 'article' === $name ) {
						$content[] = $range;
					} else {
						$frames[] = $range;
					}
				}
			}
		}

		// Elementor Pro header/footer printed in a <div> (themes without header.php support).
		if ( preg_match_all( '#<div\b[^>]*\belementor-location-(?:header|footer)\b[^>]*>#i', $html, $divs, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $divs[0] as $div ) {
				$end = $this->element_end( $html, 'div', $div[1] + strlen( $div[0] ) );
				if ( $end ) {
					$frames[] = array( $div[1], $end );
				}
			}
		}

		$ranges = array();
		foreach ( $frames as $frame ) {
			if ( ! $this->in_ranges( $frame[0], $content ) ) {
				$ranges[] = $frame;
			}
		}
		return $ranges;
	}

	/**
	 * Offset just after the closing tag of the element whose content starts at $from.
	 *
	 * @param string $html HTML.
	 * @param string $name Tag name.
	 * @param int    $from Offset just after the opening tag.
	 * @return int|false
	 */
	private function element_end( $html, $name, $from ) {
		$depth = 1;
		if ( ! preg_match_all( '#<(/?)' . $name . '\b[^>]*>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, $from ) ) {
			return false;
		}
		foreach ( $tags as $tag ) {
			$depth += '' === $tag[1][0] ? 1 : -1;
			if ( 0 === $depth ) {
				return $tag[0][1] + strlen( $tag[0][0] );
			}
		}
		return false;
	}

	/**
	 * Whether an offset falls inside one of the ranges.
	 *
	 * @param int     $offset Offset.
	 * @param array[] $ranges List of array( start, end ).
	 * @return bool
	 */
	private function in_ranges( $offset, $ranges ) {
		foreach ( $ranges as $range ) {
			if ( $offset >= $range[0] && $offset < $range[1] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Folder + file name without "-300x200", "-scaled" and extension, lowercase.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	private function stem( $path ) {
		$path = strtolower( wp_normalize_path( $path ) );
		$path = preg_replace( '/\.[a-z0-9]+$/', '', $path );
		$path = preg_replace( '/-\d+x\d+$/', '', $path );
		return preg_replace( '/-(scaled|rotated)$/', '', $path );
	}

	/**
	 * Width and height from the attachment metadata, for images with a
	 * "wp-image-123" class whose file is the full image or one of its sizes.
	 * Cheaper than opening the file.
	 *
	 * @param string $tag <img …> tag.
	 * @param string $src Its src.
	 * @return int[]|false array( width, height ).
	 */
	private function metadata_size( $tag, $src ) {
		$class = $this->get_attribute( $tag, 'class' );
		if ( '' === $class || ! preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $m ) ) {
			return false;
		}
		$meta = wp_get_attachment_metadata( (int) $m[1] );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return false;
		}

		$name = strtolower( wp_basename( preg_replace( '/[?#].*$/', '', html_entity_decode( $src, ENT_QUOTES, 'UTF-8' ) ) ) );

		if ( strtolower( wp_basename( $meta['file'] ) ) === $name && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
			return array( (int) $meta['width'], (int) $meta['height'] );
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) && strtolower( $size['file'] ) === $name && ! empty( $size['width'] ) && ! empty( $size['height'] ) ) {
					return array( (int) $size['width'], (int) $size['height'] );
				}
			}
		}
		return false; // The src is some other file: fall back to reading it.
	}

	/**
	 * Width and height of an image on this site, read from its file.
	 *
	 * @param string $url Image URL.
	 * @return int[]|false array( width, height ).
	 */
	private function image_size( $url ) {
		if ( array_key_exists( $url, $this->size_cache ) ) {
			return $this->size_cache[ $url ];
		}
		$size = false;
		$path = $this->url_to_path( $url );

		if ( $path && preg_match( '/\.(' . self::SIZE_TYPES . ')$/i', $path, $m ) && is_file( $path ) ) {
			if ( 'svg' === strtolower( $m[1] ) ) {
				$size = $this->svg_size( $path );
			} else {
				$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A broken file must not print a warning on the page.
				if ( $info && $info[0] > 0 && $info[1] > 0 ) {
					$size = array( (int) $info[0], (int) $info[1] );
				}
			}
		}

		$this->size_cache[ $url ] = $size;
		return $size;
	}

	/**
	 * Reads the size of an SVG from its width/height or viewBox.
	 *
	 * @param string $path SVG file.
	 * @return int[]|false
	 */
	private function svg_size( $path ) {
		if ( filesize( $path ) > 2 * MB_IN_BYTES ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file, read only.
		$svg = file_get_contents( $path, false, null, 0, 8192 );
		if ( ! is_string( $svg ) || ! preg_match( '/<svg\b[^>]*>/is', $svg, $root ) ) {
			return false;
		}
		$w = $this->get_attribute( $root[0], 'width' );
		$h = $this->get_attribute( $root[0], 'height' );
		if ( preg_match( '/^\d+(\.\d+)?(px)?$/', $w ) && preg_match( '/^\d+(\.\d+)?(px)?$/', $h ) && (float) $w > 0 && (float) $h > 0 ) {
			return array( (int) round( (float) $w ), (int) round( (float) $h ) );
		}
		$box = preg_split( '/[\s,]+/', $this->get_attribute( $root[0], 'viewBox' ) );
		if ( 4 === count( $box ) && (float) $box[2] > 0 && (float) $box[3] > 0 ) {
			return array( (int) round( (float) $box[2] ), (int) round( (float) $box[3] ) );
		}
		return false;
	}

	/**
	 * Maps an image URL on this site to a file path: uploads first (incl. CDN
	 * setting), then anything else under the WordPress folder (themes, plugins).
	 *
	 * @param string $url Image URL.
	 * @return string|false
	 */
	private function url_to_path( $url ) {
		$url = preg_replace( '/[?#].*$/', '', html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url || false !== strpos( $url, '..' ) ) {
			return false;
		}

		if ( null === $this->delivery ) {
			$this->delivery = new NGIC_Delivery( false );
		}
		$path = $this->delivery->url_to_path( $url );
		if ( $path ) {
			return $path;
		}

		$plain = preg_replace( '#^https?:#i', '', $url );
		foreach ( array( content_url() => WP_CONTENT_DIR, site_url() => ABSPATH ) as $base_url => $base_dir ) {
			$base_url = untrailingslashit( preg_replace( '#^https?:#i', '', $base_url ) );
			if ( 0 === strpos( $plain, $base_url . '/' ) ) {
				$path = untrailingslashit( $base_dir ) . rawurldecode( substr( $plain, strlen( $base_url ) ) );
				$real = realpath( $path );
				$root = realpath( ABSPATH );
				if ( $real && $root && 0 === strpos( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $root ) ) ) ) {
					return $real;
				}
				return false;
			}
		}
		return false;
	}

	/**
	 * Reads an attribute value from a tag (HTML entities decoded).
	 *
	 * @param string $tag    HTML tag.
	 * @param string $name   Attribute name.
	 * @param bool   $exists Set to whether the attribute is present at all.
	 * @return string
	 */
	private function get_attribute( $tag, $name, &$exists = null ) {
		$exists = false;
		if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?(?=[\s\/>])/i', $tag, $m ) ) {
			$exists = true;
			$value  = '';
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
	 * Adds an attribute just before the end of the tag.
	 *
	 * @param string $tag   HTML tag.
	 * @param string $name  Attribute name.
	 * @param string $value Value.
	 * @return string
	 */
	private function add_attribute( $tag, $name, $value ) {
		if ( ! preg_match( '#\s*/?>$#', $tag, $m ) ) {
			return $tag;
		}
		return substr( $tag, 0, -strlen( $m[0] ) ) . ' ' . $name . '="' . esc_attr( $value ) . '"' . ( false !== strpos( $m[0], '/' ) ? ' />' : '>' );
	}

	/**
	 * Changes the value of an existing attribute.
	 *
	 * @param string $tag   HTML tag.
	 * @param string $name  Attribute name.
	 * @param string $value New value.
	 * @return string
	 */
	private function set_attribute( $tag, $name, $value ) {
		$result = preg_replace(
			'/(\s)' . preg_quote( $name, '/' ) . '(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?(?=[\s\/>])/i',
			'${1}' . $name . '="' . esc_attr( $value ) . '"',
			$tag,
			1
		);
		return is_string( $result ) ? $result : $tag;
	}
}

