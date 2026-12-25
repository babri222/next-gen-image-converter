<?php
/**
 * Admin screens: settings page, notices, plugin links.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Admin
 */
class NGIC_Admin {

	/**
	 * Settings page slug.
	 */
	const PAGE = 'ngic';

	/**
	 * Settings group used by the Settings API.
	 */
	const GROUP = 'ngic_settings_group';

	/**
	 * Hook suffix returned by add_options_page().
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Registers admin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'environment_notice' ) );
		add_filter( 'plugin_action_links_' . NGIC_BASENAME, array( $this, 'action_links' ) );

		// Keep uploads/.htaccess in step with the chosen delivery mode.
		add_action( 'add_option_' . NGIC_Plugin::OPTION, array( $this, 'after_settings_saved' ) );
		add_action( 'update_option_' . NGIC_Plugin::OPTION, array( $this, 'after_settings_saved' ) );
	}

	/**
	 * Writes or removes the .htaccess rules after settings are saved, and
	 * reports problems on the settings screen.
	 */
	public function after_settings_saved() {
		NGIC_Environment::refresh();
		$result = NGIC_Delivery::sync_htaccess();

		if ( is_wp_error( $result ) ) {
			add_settings_error( NGIC_Plugin::OPTION, 'ngic_htaccess', $result->get_error_message(), 'error' );
		}
	}

	/**
	 * Adds Settings → Next-Gen Images.
	 */
	public function add_menu() {
		$this->hook_suffix = add_options_page(
			__( 'Next-Gen Image Converter', 'next-gen-image-converter' ),
			__( 'Next-Gen Images', 'next-gen-image-converter' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Registers the single settings option.
	 */
	public function register_settings() {
		register_setting(
			self::GROUP,
			NGIC_Plugin::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => NGIC_Plugin::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Cleans every submitted value. Unknown keys are dropped.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$defaults = NGIC_Plugin::defaults();
		$input    = is_array( $input ) ? $input : array();
		$clean    = array();

		$clean['format'] = 'webp'; // Only WebP in v1.

		$quality          = isset( $input['quality'] ) ? absint( $input['quality'] ) : $defaults['quality'];
		$clean['quality'] = min( 100, max( 1, $quality ) );

		foreach ( array( 'auto_convert', 'convert_jpeg', 'convert_png', 'full_page', 'strip_metadata', 'delete_on_uninstall', 'lazy_load', 'opt_on_upload', 'opt_backup' ) as $key ) {
			$clean[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}

		$mode                   = isset( $input['delivery_mode'] ) ? sanitize_key( $input['delivery_mode'] ) : '';
		$clean['delivery_mode'] = in_array( $mode, array( 'picture', 'rewrite', 'off' ), true ) ? $mode : $defaults['delivery_mode'];

		$cdn_url          = isset( $input['cdn_url'] ) ? esc_url_raw( trim( (string) $input['cdn_url'] ), array( 'http', 'https' ) ) : '';
		$clean['cdn_url'] = untrailingslashit( $cdn_url );

		$max                       = isset( $input['max_file_size_mb'] ) ? absint( $input['max_file_size_mb'] ) : 0;
		$clean['max_file_size_mb'] = min( 500, $max );

		$batch               = isset( $input['batch_size'] ) ? absint( $input['batch_size'] ) : $defaults['batch_size'];
		$clean['batch_size'] = min( 50, max( 1, $batch ) );

		$skip               = isset( $input['lazy_skip'] ) ? absint( $input['lazy_skip'] ) : $defaults['lazy_skip'];
		$clean['lazy_skip'] = min( 20, $skip );

		$width              = isset( $input['max_width'] ) ? absint( $input['max_width'] ) : $defaults['max_width'];
		$clean['max_width'] = min( 8192, max( 1024, $width ) );

		$target                 = isset( $input['opt_target_kb'] ) ? absint( $input['opt_target_kb'] ) : $defaults['opt_target_kb'];
		$clean['opt_target_kb'] = min( 10000, max( 50, $target ) );

		$opt_quality          = isset( $input['opt_quality'] ) ? absint( $input['opt_quality'] ) : $defaults['opt_quality'];
		$clean['opt_quality'] = min( 100, max( 50, $opt_quality ) );

		return $clean;
	}

	/**
	 * Loads CSS/JS only on our own settings page.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( $hook_suffix !== $this->hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'ngic-admin', NGIC_URL . 'admin/css/ngic-admin.css', array(), NGIC_VERSION );
		wp_enqueue_script( 'ngic-admin', NGIC_URL . 'admin/js/ngic-admin.js', array(), NGIC_VERSION, true );
		$data = array(
			'copied' => __( 'Copied!', 'next-gen-image-converter' ),
		);

		if ( 'bulk' === $this->current_tab() ) {
			$data['bulk'] = array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( NGIC_Bulk::NONCE ),
				'state'   => NGIC_Bulk::public_state(),
				'i18n'    => array(
					/* translators: 1: images processed, 2: total images. */
					'progress'     => __( '%1$s of %2$s images', 'next-gen-image-converter' ),
					/* translators: 1: size saved, e.g. "12.5 MB", 2: percent. */
					'saved'        => __( 'Saved so far: %1$s (%2$s%%)', 'next-gen-image-converter' ),
					/* translators: 1: converted, 2: skipped, 3: failed. */
					'counts'       => __( 'Converted: %1$s · Skipped (no saving): %2$s · Failed: %3$s', 'next-gen-image-converter' ),
					'running'      => __( 'Converting… You can pause at any time. If you close this tab, come back later and click Resume.', 'next-gen-image-converter' ),
					'paused'       => __( 'Paused. Click Resume to continue where it stopped.', 'next-gen-image-converter' ),
					'done'         => __( 'Finished!', 'next-gen-image-converter' ),
					'nothing'      => __( 'There are no images to convert.', 'next-gen-image-converter' ),
					'busy'         => __( 'Another tab is converting right now. Waiting…', 'next-gen-image-converter' ),
					'retrying'     => __( 'The server did not answer. Retrying…', 'next-gen-image-converter' ),
					'stopped'      => __( 'Stopped because the server kept returning errors. Click Resume to try again.', 'next-gen-image-converter' ),
					'confirmStart' => __( 'Start a new run? Progress of the current run will be reset.', 'next-gen-image-converter' ),
					'leave'        => __( 'Conversion is running. Leave this page? (You can resume later.)', 'next-gen-image-converter' ),
					'failedTitle'  => __( 'Images that failed', 'next-gen-image-converter' ),
				),
			);
		}

		wp_localize_script( 'ngic-admin', 'ngicAdmin', $data );

		if ( 'optimize' === $this->current_tab() ) {
			wp_enqueue_script( 'ngic-optimize', NGIC_URL . 'admin/js/ngic-optimize.js', array(), NGIC_VERSION, true );
			wp_localize_script(
				'ngic-optimize',
				'ngicOptimize',
				array(
					'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
					'nonce'       => wp_create_nonce( NGIC_Optimizer::NONCE ),
					'targetBytes' => NGIC_Optimizer::limits()['bytes'],
					'i18n'        => array(
						/* translators: 1: images checked, 2: total images. */
						'progress_scan'    => __( '%1$s of %2$s images checked', 'next-gen-image-converter' ),
						/* translators: 1: images done, 2: total images. */
						'progress_apply'   => __( '%1$s of %2$s images done', 'next-gen-image-converter' ),
						/* translators: 1: images done, 2: images with a backup. */
						'progress_restore' => __( '%1$s of %2$s images restored', 'next-gen-image-converter' ),
						/* translators: 1: images that need work, 2: size now, 3: expected size. */
						'summary_scan'     => __( '%1$s images would change: %2$s now → about %3$s after.', 'next-gen-image-converter' ),
						/* translators: 1: images optimized, 2: size before, 3: size after. */
						'summary_apply'    => __( '%1$s images optimized: %2$s → %3$s.', 'next-gen-image-converter' ),
						/* translators: %1$s: images restored. */
						'summary_restore'  => __( '%1$s originals restored.', 'next-gen-image-converter' ),
						'running_scan'     => __( 'Checking… Nothing is changed.', 'next-gen-image-converter' ),
						'running_apply'    => __( 'Optimizing… Keep this page open. You can stop and continue later.', 'next-gen-image-converter' ),
						'running_restore'  => __( 'Restoring… Keep this page open.', 'next-gen-image-converter' ),
						'done_scan'        => __( 'Dry run finished. Nothing was changed.', 'next-gen-image-converter' ),
						'done_apply'       => __( 'Finished.', 'next-gen-image-converter' ),
						'done_restore'     => __( 'Finished. The originals are back.', 'next-gen-image-converter' ),
						'nothing_scan'     => __( 'All images are already within the limits (or already optimized).', 'next-gen-image-converter' ),
						'nothing_apply'    => __( 'Nothing to do: all images are already within the limits (or already optimized).', 'next-gen-image-converter' ),
						'nothing_restore'  => __( 'There are no backups to restore.', 'next-gen-image-converter' ),
						'confirmApply'     => __( 'Optimize all images that are too big? Each one is backed up first, and you can restore them later. This can take a while.', 'next-gen-image-converter' ),
						'confirmRestore'   => __( 'Put back the original of every image that has a backup? The optimized files are replaced and the backups deleted. Images are made smaller again only if you run "Optimize all images".', 'next-gen-image-converter' ),
						'colNow'           => __( 'Now', 'next-gen-image-converter' ),
						'colExpected'      => __( 'Expected', 'next-gen-image-converter' ),
						'colBefore'        => __( 'Before', 'next-gen-image-converter' ),
						'colAfter'         => __( 'After', 'next-gen-image-converter' ),
						'colOptimized'     => __( 'Optimized file', 'next-gen-image-converter' ),
						'colRestored'      => __( 'Original', 'next-gen-image-converter' ),
						'colWhat'          => __( 'What would happen', 'next-gen-image-converter' ),
						'colResult'        => __( 'Result', 'next-gen-image-converter' ),
						'optimized'        => __( 'Done', 'next-gen-image-converter' ),
						'restored'         => __( 'Original restored', 'next-gen-image-converter' ),
						'busy'             => __( 'Another tab is optimizing right now. Waiting…', 'next-gen-image-converter' ),
						'stopped'          => __( 'Stopped. Start again later to continue: finished images are skipped.', 'next-gen-image-converter' ),
						'retrying'         => __( 'The server did not answer. Retrying…', 'next-gen-image-converter' ),
						'error'            => __( 'Stopped because the server kept returning errors.', 'next-gen-image-converter' ),
						'resize'           => __( 'Resize and compress', 'next-gen-image-converter' ),
						'compress'         => __( 'Compress', 'next-gen-image-converter' ),
						/* translators: %1$s: JPEG quality. */
						'quality'          => __( 'quality %1$s', 'next-gen-image-converter' ),
						'overPng'          => __( 'still over the target: PNGs are only compressed without loss (visitors get the WebP copy)', 'next-gen-image-converter' ),
						'overJpeg'         => __( 'still over the target at the lowest quality (70)', 'next-gen-image-converter' ),
						'noSaving'         => __( 'Left as is: it cannot be made smaller without losing quality', 'next-gen-image-converter' ),
						'failed'           => __( 'Error:', 'next-gen-image-converter' ),
						'leave'            => __( 'Images are still being processed. Leave this page?', 'next-gen-image-converter' ),
					),
				)
			);
		}
	}

	/**
	 * Shows an error notice to admins when WebP conversion is impossible.
	 * Not shown on our own page (the Status tab explains it there).
	 */
	public function environment_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && $screen->id === $this->hook_suffix ) {
			return;
		}

		$env = NGIC_Environment::get();
		if ( ! empty( $env['webp'] ) && ! empty( $env['uploads_writable'] ) ) {
			return;
		}

		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Next-Gen Image Converter:', 'next-gen-image-converter' ),
			esc_html__( 'this server cannot create WebP images, so conversion is turned off.', 'next-gen-image-converter' ),
			esc_url( $url ),
			esc_html__( 'See the status page for details.', 'next-gen-image-converter' )
		);
	}

	/**
	 * Adds a "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'next-gen-image-converter' ) )
		);
		return $links;
	}

	/**
	 * Tabs on the settings page.
	 *
	 * @return array slug => label
	 */
	private function tabs() {
		return array(
			'status'   => __( 'Status', 'next-gen-image-converter' ),
			'settings' => __( 'Settings', 'next-gen-image-converter' ),
			'bulk'     => __( 'Bulk convert', 'next-gen-image-converter' ),
			'optimize' => __( 'Optimize images', 'next-gen-image-converter' ),
			'help'     => __( 'Help', 'next-gen-image-converter' ),
		);
	}

	/**
	 * Currently selected tab.
	 *
	 * @return string
	 */
	private function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'status';
		return array_key_exists( $tab, $this->tabs() ) ? $tab : 'status';
	}

	/**
	 * Outputs the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'next-gen-image-converter' ) );
		}

		$tabs        = $this->tabs();
		$current_tab = $this->current_tab();
		$settings    = NGIC_Plugin::get_settings();

		// Always show fresh results on the Status and Help tabs.
		$env = ( 'status' === $current_tab || 'help' === $current_tab ) ? NGIC_Environment::refresh() : NGIC_Environment::get();

		$page_url = admin_url( 'options-general.php?page=' . self::PAGE );

		include NGIC_DIR . 'admin/views/page.php';
	}

	/**
	 * Nginx config snippet for serving WebP siblings.
	 *
	 * @return string
	 */
	public static function nginx_snippet() {
		$uploads = wp_upload_dir( null, false );
		$path    = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
		$path    = $path ? untrailingslashit( $path ) : '/wp-content/uploads';

		return "# 1) Inside the http { } block (e.g. nginx.conf):\n"
			. "map \$http_accept \$ngic_webp_suffix {\n"
			. "    default \"\";\n"
			. "    \"~*image/webp\" \".webp\";\n"
			. "}\n\n"
			. "# 2) Inside your site's server { } block:\n"
			. 'location ~* ^' . $path . "/.+\\.(jpe?g|png)\$ {\n"
			. "    add_header Vary Accept;\n"
			. "    try_files \$uri\$ngic_webp_suffix \$uri =404;\n"
			. "}\n";
	}
}
