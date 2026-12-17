<?php
/**
 * The library class.
 */

declare(strict_types=1);

namespace Imageshop\WordPress\Media;

use Imageshop\WordPress\Imageshop;
use Imageshop\WordPress\API\REST_Controller;
use Imageshop\WordPress\Upgrade;

if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Class Library
 */
class Library {

	/**
	 * Class constructor.
	 */
	public function __construct() {
		if ( Imageshop::onboarding_completed() ) {
			\add_filter( 'get_user_option_media_library_mode', array( $this, 'force_grid_view' ) );
			\add_action( 'admin_init', array( $this, 'override_list_view_mode_url' ) );
			\add_action( 'admin_head', array( $this, 'hide_list_view_button' ) );

			// Infinite scrolling doesn't fit the API-backed nature of a DAM solution.
			\add_filter( 'media_library_infinite_scrolling', '__return_false' );

			\add_action( 'wp_enqueue_media', array( $this, 'add_custom_media_modal_filters' ) );
		}
	}

	/**
	 * Register the scripts and styles needed for the Imageshop media library controls.
	 *
	 * @return void
	 */
	public function add_custom_media_modal_filters() {
		$imageshop = REST_Controller::get_instance();

		if ( ! function_exists( 'get_current_screen' ) ) {
			require_once ABSPATH . 'wp-admin/includes/screen.php';
		}
		$screen = get_current_screen();
		if ( $screen && 'upload' === $screen->id ) {
			\wp_enqueue_script(
				'imageshop-media-library-filters',
				\plugins_url( '/assets/scripts/media-library.js', IMAGESHOP_PLUGIN_BASE_NAME ),
				array(
					'media-editor',
					'media-views',
					'media-grid',
					'wp-api-fetch',
				),
				$this->asset_version( 'assets/scripts/media-library.js' )
			);
		}

		\wp_enqueue_script(
			'imageshop-media-library-modal-filters',
			\plugins_url( '/assets/scripts/media-library-modal.js', IMAGESHOP_PLUGIN_BASE_NAME ),
			array(
				'media-editor',
				'media-views',
				'wp-api-fetch',
				'wp-a11y',
			),
			$this->asset_version( 'assets/scripts/media-library-modal.js' )
		);

		$modal_file = 'media-modal.css';
		if ( version_compare( wp_get_wp_version(), '7.0', '<' ) ) {
			$modal_file = 'media-modal-pre-70.css';
		}

		\wp_enqueue_style(
			'media-modal',
			\plugins_url( '/assets/styles/' . $modal_file, IMAGESHOP_PLUGIN_BASE_NAME ),
			array(),
			$this->asset_version( 'assets/styles/' . $modal_file )
		);

		\wp_localize_script(
			'imageshop-media-library-modal-filters',
			'ImageshopMediaLibrary',
			array(
				'sources'           => array(
					array(
						'label' => __( 'Imageshop DAM Connector', 'imageshop-dam-connector' ),
						'value' => 'imageshop',
					),
					array(
						'label' => __( 'WordPress\'s Media Library', 'imageshop-dam-connector' ),
						'value' => 'wordpress',
					),
				),
				'interfaces'        => $imageshop->get_interfaces(),
				'default_interface' => 'all',
				'categories'        => $imageshop->get_categories( 0 ),
				'languages'         => Imageshop::available_locales(),
				'labels'            => array(
					'prepare'    => array(
						'preparing' => __( 'Preparing image…', 'imageshop-dam-connector' ),
						'failed'    => __( 'The image could not be prepared by Imageshop. Please try again.', 'imageshop-dam-connector' ),
					),
					'origins'    => array(
						'label'     => esc_html__( 'Media library source origin', 'imageshop-dam-connector' ),
						'imageshop' => esc_html__( 'Search Imageshop', 'imageshop-dam-connector' ),
						'wordpress' => esc_html__( 'Search WordPress library', 'imageshop-dam-connector' ),
					),
					'mime_type'  => array(
						'label'     => esc_html__( 'Media type', 'imageshop-dam-connector' ),
						'all'       => esc_html__( 'All media types', 'imageshop-dam-connector' ),
						'images'    => esc_html__( 'Images', 'imageshop-dam-connector' ),
						'videos'    => esc_html__( 'Videos', 'imageshop-dam-connector' ),
						'audio'     => esc_html__( 'Audio files', 'imageshop-dam-connector' ),
						'documents' => esc_html__( 'Documents', 'imageshop-dam-connector' ),
						'vectors'   => esc_html__( 'Vector graphics', 'imageshop-dam-connector' ),
					),
					'interfaces' => array(
						'label' => esc_html__( 'Imageshop Interface', 'imageshop-dam-connector' ),
						'all'   => esc_html__( 'All interfaces', 'imageshop-dam-connector' ),
					),
					'language'   => array(
						'label' => esc_html__( 'Imageshop Language', 'imageshop-dam-connector' ),
						'all'   => esc_html__( 'Language', 'imageshop-dam-connector' ),
					),
					'categories' => array(
						'label' => esc_html__( 'Imageshop Category', 'imageshop-dam-connector' ),
						'all'   => esc_html__( 'All categories', 'imageshop-dam-connector' ),
					),
					'pagination' => array(
						'label' => esc_html__( 'Results per page', 'imageshop-dam-connector' ),
						'all'   => esc_html__( '25 results per page', 'imageshop-dam-connector' ),
					),
				),
				'nonce'             => array(
					'rest' => \wp_create_nonce( 'wp_rest' ),
				),
				'rest_url'          => array(
					'update_metadata' => \rest_url( 'imageshop/v1/update-metadata' ),
					'flush_cache'     => \rest_url( 'imageshop/v1/flush-cache' ),
					'check_link'      => \rest_url( 'imageshop/v1/attachments/check' ),
				),
			)
		);
		// Overrides code styling to accommodate for a third dropdown filter
		\add_action(
			'admin_footer',
			function () {
				?>
				<style>
					.media-modal-content .media-frame select.attachment-filters {
						max-width: -webkit-calc(33% - 12px);
						max-width: calc(33% - 12px);
						width: initial;
					}
				</style>
				<?php
			}
		);
	}

	/**
	 * Returns a version string for an asset file in the assets/ directory.
	 * On local/development environments, uses the file's modification time for
	 * reliable cache busting. On other environments, uses the plugin version.
	 *
	 * @param string $relative_path Path relative to the plugin root (e.g. 'assets/scripts/foo.js').
	 * @return string
	 */
	private function asset_version( string $relative_path ): string {
		if ( \in_array( \wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			$abs_path = IMAGESHOP_ABSPATH . '/' . \ltrim( $relative_path, '/' );
			if ( \file_exists( $abs_path ) ) {
				return (string) \filemtime( $abs_path );
			}
		}

		return Upgrade::get_current_version();
	}

	/**
	 * Custom wp-admin styles to disable the media list view.
	 *
	 * @return void
	 */
	public function hide_list_view_button() {
		?>
		<style>
			.wp-admin #imageshop-posts-per-page,
			.wp-admin label[for="imageshop-posts-per-page"],
			.wp-admin.upload-php #media-attachment-filters,
			.wp-admin.upload-php #media-attachment-date-filters,
			.wp-admin.upload-php label[for="media-attachment-filters"],
			.wp-admin.upload-php label[for="media-attachment-date-filters"],
			.wp-admin.post-php #media-attachment-filters,
			.wp-admin.post-new-php #media-attachment-filters,
			.wp-admin.post-php #media-attachment-date-filters,
			.wp-admin.post-new-php #media-attachment-date-filters,
			.wp-admin.post-php label[for="media-attachment-filters"],
			.wp-admin.post-new-php label[for="media-attachment-filters"],
			.wp-admin.post-php label[for="media-attachment-date-filters"],
			.wp-admin.post-new-php label[for="media-attachment-date-filters"],
			.wp-admin.upload-php .view-switch .view-list,
			.wp-admin.upload-php .select-mode-toggle-button {
				display: none !important;
			}

			body.block-editor-page .media-frame select.attachment-filters:last-of-type {
				max-width: inherit;
			}
		</style>
		<?php
	}

	/**
	 * Modify direct attempts at using the media library in list view.
	 *
	 * @return void
	 */
	public function override_list_view_mode_url() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		if ( \stristr( $_SERVER['REQUEST_URI'], 'upload.php?mode=' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only used for direct comparison in a conditional.
			$_GET['mode'] = 'grid';
		}
	}

	/**
	 * Always set the media list in grid view.
	 *
	 * @return string
	 */
	public function force_grid_view() {
		return 'grid';
	}
}
