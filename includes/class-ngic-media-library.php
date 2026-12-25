<?php
/**
 * Media Library integration: WebP column, row actions, edit-screen box.
 *
 * @package NextGenImageConverter
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class NGIC_Media_Library
 */
class NGIC_Media_Library {

	/**
	 * admin-post.php action name.
	 */
	const ACTION = 'ngic_media';

	/**
	 * Registers admin hooks.
	 */
	public function __construct() {
		add_filter( 'manage_media_columns', array( $this, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'media_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'attachment_submitbox_misc_actions', array( $this, 'edit_screen_box' ), 20 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'modal_field' ), 20, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_action' ) );
		add_action( 'admin_notices', array( $this, 'result_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'column_css' ) );
	}

	/**
	 * Adds the "WebP" column to Media → Library (list view).
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns['ngic'] = __( 'WebP', 'next-gen-image-converter' );
		return $columns;
	}

	/**
	 * Prints the column cell.
	 *
	 * @param string $column_name Column.
	 * @param int    $post_id     Attachment ID.
	 */
	public function render_column( $column_name, $post_id ) {
		if ( 'ngic' !== $column_name ) {
			return;
		}
		$this->print_status( $post_id );
	}

	/**
	 * Prints the status badge and detail line.
	 *
	 * @param int $post_id Attachment ID.
	 */
	private function print_status( $post_id ) {
		$status = NGIC_Stats::attachment_status( $post_id );

		printf(
			'<span class="ngic-media-status ngic-media-status--%1$s">%2$s</span>',
			esc_attr( $status['state'] ),
			esc_html( $status['label'] )
		);
		if ( '' !== $status['detail'] ) {
			printf( '<br><span class="description">%s</span>', esc_html( $status['detail'] ) );
		}
	}

	/**
	 * The actions available for an attachment, as label => URL.
	 *
	 * @param int $post_id Attachment ID.
	 * @return array
	 */
	private function action_links( $post_id ) {
		if ( ! $this->user_can( $post_id ) ) {
			return array();
		}

		$links = array();
		if ( NGIC_Converter::is_convertible( $post_id ) ) {
			if ( empty( NGIC_Converter::get_data( $post_id ) ) ) {
				$links['convert'] = __( 'Convert now', 'next-gen-image-converter' );
			} else {
				$links['reconvert'] = __( 'Re-convert', 'next-gen-image-converter' );
				$links['revert']    = __( 'Revert', 'next-gen-image-converter' );
			}
		}
		if ( current_user_can( 'manage_options' ) && NGIC_Optimizer::backup_path( $post_id ) ) {
			$links['restore'] = __( 'Restore original', 'next-gen-image-converter' );
		}

		$out = array();
		foreach ( $links as $do => $label ) {
			$out[ $do ] = array(
				'label' => $label,
				'url'   => $this->action_url( $do, $post_id ),
			);
		}
		return $out;
	}

	/**
	 * Nonce-protected URL for one action.
	 *
	 * @param string $do      convert | reconvert | revert.
	 * @param int    $post_id Attachment ID.
	 * @return string
	 */
	private function action_url( $do, $post_id ) {
		$url = add_query_arg(
			array(
				'action' => self::ACTION,
				'do'     => $do,
				'id'     => (int) $post_id,
			),
			admin_url( 'admin-post.php' )
		);
		return wp_nonce_url( $url, self::ACTION . '_' . $do . '_' . (int) $post_id );
	}

	/**
	 * Single-image permission: upload_files + edit_post.
	 *
	 * @param int $post_id Attachment ID.
	 * @return bool
	 */
	private function user_can( $post_id ) {
		return current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Adds Convert now / Re-convert / Revert under the file name in the list view.
	 *
	 * @param array   $actions Row actions.
	 * @param WP_Post $post    Attachment.
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		foreach ( $this->action_links( $post->ID ) as $do => $link ) {
			$confirm = array(
				'revert'  => __( 'Delete the WebP files of this image? The original is not touched.', 'next-gen-image-converter' ),
				'restore' => __( 'Put the original file back from the backup? The optimized file is replaced, then the backup is deleted.', 'next-gen-image-converter' ),
			);
			$extra   = isset( $confirm[ $do ] ) ? ' onclick="return confirm(\'' . esc_js( $confirm[ $do ] ) . '\');"' : '';
			$actions[ 'ngic_' . $do ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( $link['url'] ),
				$extra,
				esc_html( $link['label'] )
			);
		}
		return $actions;
	}

	/**
	 * Box in the "Save" sidebar of the attachment edit screen.
	 *
	 * @param WP_Post $post Attachment.
	 */
	public function edit_screen_box( $post ) {
		if ( ! NGIC_Converter::is_convertible( $post->ID ) ) {
			return;
		}
		echo '<div class="misc-pub-section misc-pub-ngic">';
		echo esc_html__( 'WebP:', 'next-gen-image-converter' ) . ' <strong>';
		$this->print_status( $post->ID );
		echo '</strong>';
		$this->print_links( $post->ID );
		echo '</div>';
	}

	/**
	 * Same information in the media modal (grid view, "Attachment details").
	 *
	 * @param array   $fields Form fields.
	 * @param WP_Post $post   Attachment.
	 * @return array
	 */
	public function modal_field( $fields, $post ) {
		// The attachment edit screen (post.php) already has the sidebar box. Everywhere else
		// (media modal over AJAX, or preloaded on upload.php?item=…) show the field.
		global $pagenow;
		if ( ( ! wp_doing_ajax() && 'post.php' === $pagenow ) || ! NGIC_Converter::is_convertible( $post->ID ) ) {
			return $fields;
		}

		ob_start();
		$this->print_status( $post->ID );
		$this->print_links( $post->ID );

		$fields['ngic'] = array(
			'label' => __( 'WebP', 'next-gen-image-converter' ),
			'input' => 'html',
			'html'  => ob_get_clean(),
		);
		return $fields;
	}

	/**
	 * Prints action links separated by "|".
	 *
	 * @param int $post_id Attachment ID.
	 */
	private function print_links( $post_id ) {
		$links = $this->action_links( $post_id );
		if ( empty( $links ) ) {
			return;
		}
		$html = array();
		foreach ( $links as $link ) {
			$html[] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link['url'] ), esc_html( $link['label'] ) );
		}
		echo '<br>' . implode( ' | ', $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each part escaped above.
	}

	/**
	 * Handles admin-post.php?action=ngic_media.
	 */
	public function handle_action() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified by check_admin_referer() below.
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// phpcs:enable

		if ( ! in_array( $do, array( 'convert', 'reconvert', 'revert', 'restore' ), true ) || ! $id ) {
			wp_die( esc_html__( 'Invalid request.', 'next-gen-image-converter' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::ACTION . '_' . $do . '_' . $id );

		if ( 'attachment' !== get_post_type( $id ) || ! $this->user_can( $id ) || ( 'restore' === $do && ! current_user_can( 'manage_options' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'next-gen-image-converter' ), '', array( 'response' => 403 ) );
		}

		$message = 'error';
		try {
			if ( 'restore' === $do ) {
				$row     = NGIC_Optimizer::restore_attachment( $id );
				$message = 'restored' === $row['status'] ? 'restored' : 'restore_failed';
			} elseif ( 'revert' === $do ) {
				NGIC_Converter::revert( $id );
				$message = 'reverted';
			} else {
				$result  = NGIC_Converter::convert_attachment( $id, 'reconvert' === $do );
				$message = is_wp_error( $result ) ? 'error' : 'converted';
			}
		} catch ( Throwable $e ) {
			NGIC_Converter::log( sprintf( 'Media action %s failed for %d: %s', $do, $id, $e->getMessage() ) );
		}

		$back = wp_get_referer();
		if ( ! $back ) {
			$back = admin_url( 'upload.php' );
		}
		$back = remove_query_arg( array( 'ngic_msg', 'ngic_id' ), $back );

		wp_safe_redirect(
			add_query_arg(
				array(
					'ngic_msg' => $message,
					'ngic_id'  => $id,
				),
				$back
			)
		);
		exit;
	}

	/**
	 * Shows the result of a Convert/Re-convert/Revert click.
	 */
	public function result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		if ( empty( $_GET['ngic_msg'] ) || empty( $_GET['ngic_id'] ) ) {
			return;
		}
		$msg = sanitize_key( wp_unslash( $_GET['ngic_msg'] ) );
		$id  = absint( $_GET['ngic_id'] );
		// phpcs:enable

		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}

		$title = get_the_title( $id );
		switch ( $msg ) {
			case 'converted':
				$status = NGIC_Stats::attachment_status( $id );
				/* translators: 1: image title, 2: status such as "✓ −45%". */
				$text  = sprintf( __( '"%1$s" converted to WebP: %2$s', 'next-gen-image-converter' ), $title, $status['label'] . ( '' !== $status['detail'] ? ' (' . $status['detail'] . ')' : '' ) );
				$class = 'converted' === $status['state'] ? 'notice-success' : 'notice-warning';
				break;
			case 'restored':
				/* translators: %s: image title. */
				$text  = sprintf( __( 'The original file of "%s" is back and its WebP copies were made again. Clear your page cache and CDN so visitors get it.', 'next-gen-image-converter' ), $title );
				$class = 'notice-success';
				break;
			case 'restore_failed':
				/* translators: %s: image title. */
				$text  = sprintf( __( 'Could not restore "%s". See Settings → Next-Gen Images → Optimize images → Recent actions.', 'next-gen-image-converter' ), $title );
				$class = 'notice-error';
				break;
			case 'reverted':
				/* translators: %s: image title. */
				$text  = sprintf( __( 'WebP files of "%s" were deleted. The original image is unchanged.', 'next-gen-image-converter' ), $title );
				$class = 'notice-success';
				break;
			default:
				/* translators: %s: image title. */
				$text  = sprintf( __( 'Could not convert "%s". Check the Status tab of Next-Gen Images.', 'next-gen-image-converter' ), $title );
				$class = 'notice-error';
		}

		printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $text ) );
	}

	/**
	 * Small style for the column (Media Library list only).
	 *
	 * @param string $hook Current admin page.
	 */
	public function column_css( $hook ) {
		if ( 'upload.php' !== $hook ) {
			return;
		}
		wp_register_style( 'ngic-media', false, array(), NGIC_VERSION );
		wp_enqueue_style( 'ngic-media' );
		wp_add_inline_style( 'ngic-media', '.fixed .column-ngic{width:12%}.ngic-media-status--converted{color:#00731f;font-weight:600}.ngic-media-status--failed{color:#b32d2e;font-weight:600}.ngic-media-status--skipped{color:#996800}' );
	}
}
