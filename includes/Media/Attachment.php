<?php
/**
 *
 */

declare(strict_types=1);

namespace Imageshop\WordPress\Media;

use Imageshop\WordPress\API\REST_Controller;
use Imageshop\WordPress\Imageshop;
use Imageshop\WordPress\REST\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Class Attachment
 */
class Attachment {
	private static $instance;

	private $max_filename_length = 128;

	private $documents = array();

	private $iterative_src = false;

	private $is_srcset_content_img_tag_disabled = 'no';

	/**
	 * Whether the current request is running WordPress core's "crop/edit image" REST
	 * endpoint (`POST /wp/v2/media/{id}/edit`). Set by flag_image_edit_request(); consulted
	 * by export_to_imageshop() so the attachment that endpoint creates is never uploaded to
	 * Imageshop, before that attachment has any metadata of its own to check.
	 *
	 * @var bool
	 */
	private $is_editing_image_via_rest = false;

	/**
	 * Class constructor.
	 */
	public function __construct() {
		if ( Imageshop::onboarding_completed() ) {
			\add_filter( 'wp_get_attachment_image_src', array( $this, 'attachment_image_src' ), 10, 3 );
			\add_filter( 'wp_get_attachment_url', array( $this, 'attachment_url' ), 10, 2 );
			\add_action( 'add_attachment', array( $this, 'export_to_imageshop' ), 10, 1 );
			\add_filter( 'wp_generate_attachment_metadata', array( $this, 'filter_wp_generate_attachment_metadata' ), 20, 2 );
			\add_filter( 'media_send_to_editor', array( $this, 'media_send_to_editor' ), 10, 2 );
			\add_filter( 'wp_get_attachment_image_attributes', array( $this, 'validate_post_thumbnail_srcset' ), 10, 3 );
			\add_filter( 'wp_content_img_tag', array( $this, 'validate_post_content_image_srcset' ), 10, 3 );

			\add_filter( 'wp_get_attachment_caption', array( $this, 'get_attachment_caption' ), 10, 2 );

			\add_filter( 'get_attached_file', array( $this, 'filter_virtual_attachment_file' ), 10, 2 );
			\add_filter( 'get_post_metadata', array( $this, 'filter_virtual_attachment_metadata' ), 10, 4 );
			\add_filter( 'wp_prepare_attachment_for_js', array( $this, 'filter_virtual_attachment_filename' ), 10, 2 );

			\add_filter( 'rest_request_before_callbacks', array( $this, 'flag_image_edit_request' ), 10, 3 );
			\add_filter( 'wp_edited_image_metadata', array( $this, 'flag_cropped_attachment_as_local_only' ), 10, 2 );

			\add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

			\add_filter( 'wp_calculate_image_srcset_meta', array( $this, 'disable_srcset_for_svg' ), 10, 3 );

			\add_filter( 'the_content', array( self::class, 'apply_cdn_domain' ), 20, 1 );

			$this->is_srcset_content_img_tag_disabled = \get_option( 'imageshop_disable_srcset', 'no' );
		}
	}

	public function register_rest_routes() {
		register_rest_route(
			'imageshop/v1',
			'/update-metadata',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'update_attachment_details_in_imageshop' ),
				'permission_callback' => function () {
					return \current_user_can( 'upload_files' );
				},
			)
		);

		register_rest_route(
			'imageshop/v1',
			'/flush-cache',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'flush_local_imageshop_references' ),
				'permission_callback' => function () {
					return \current_user_can( 'upload_files' );
				},
			)
		);
	}

	public function flush_local_imageshop_references( \WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( $request->get_param( 'edit_nonce' ), 'imageshop-flush-cache-' . $request->get_param( 'id' ) ) ) {
			return new \WP_Error(
				'imageshop_flush_cache',
				esc_html__( 'An invalid timed security token (nonce) was passed, please refresh your page and try again.', 'imageshop-dam-connector' ),
				array(
					'status' => 403,
				)
			);
		}

		if ( 'attachment' !== get_post_type( $request->get_param( 'id' ) ) ) {
			return new \WP_Error(
				'imageshop_flush_cache',
				esc_html__( 'The ID used with this request does not belong to an attachment.', 'imageshop-dam-connector' ),
				array(
					'status' => 400,
				)
			);
		}

		// Delete the stored metadata.
		\delete_post_meta( $request->get_param( 'id' ), '_imageshop_media_sizes' );

		// A manual flush is an explicit request for fresh data, so bypass both caches.
		$document_id = \get_post_meta( $request->get_param( 'id' ), '_imageshop_document_id', true );
		if ( ! empty( $document_id ) ) {
			REST_Controller::get_instance()->delete_document_cache( $document_id );
		}
		$this->clear_attachment_unresolved( $request->get_param( 'id' ) );

		// generate new metadata, which will also generate new permalinks as needed.
		$this->generate_imageshop_metadata( get_post( $request->get_param( 'id' ) ) );

		// Remove transient caches relating ot this entry.
		\delete_transient( '_imageshop_attachment_caption_' . $request->get_param( 'id' ) );

		return array(
			'success' => true,
			'message' => esc_html__( 'The Imageshop references have been re-created.', 'imageshop-dam-connector' ),
		);
	}

	/**
	 * Handle the REST response request to update an attachment's metadata.
	 *
	 * @param \WP_REST_Request $request The REST Request data.
	 * @return array|\WP_Error
	 */
	public function update_attachment_details_in_imageshop( \WP_REST_Request $request ) {
		$payload   = array();
		$imageshop = REST_Controller::get_instance();

		foreach ( $request->get_params() as $key => $value ) {
			switch ( $key ) {
				case 'imageshop_name':
					$payload['Name'] = $value;
					break;
				case 'imageshop_credits':
					$payload['Credits'] = $value;
					break;
				case 'imageshop_rights':
					$payload['Rights'] = $value;
					break;
				case 'imageshop_description':
					$payload['Description'] = $value;
					break;
				case 'imageshop_tags':
					$payload['Tags'] = $value;
					break;
				case 'imageshop_language':
					$payload['Language'] = $value;
					break;
			}
		}

		// Updating metadata returns a boolean value response.
		if ( $imageshop->update_meta( $request->get_param( 'imageshop_edit-id' ), $payload ) ) {
			$media = $imageshop->get_document( $request->get_param( 'imageshop_edit-id' ) );

			$caption = $media->Description; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Description` is provided by the SaaS API.

			if ( ! empty( $media->Credits ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Credits` is provided by the SaaS API.
				if ( ! empty( $caption ) ) {
					$caption = \sprintf(
						'%s (%s)',
						$caption,
						$media->Credits // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Credits` is provided by the SaaS API.
					);
				} else {
					$caption = $media->Credits; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Credits` is provided by the SaaS API.
				}
			}

			$alt_text = '';
			if ( isset( $media->AltText ) && ! empty( $media->AltText ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->AltText` is provided by the SaaS API.
				$alt_text = $media->AltText; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->AltText` is provided by the SaaS API.
			} elseif ( isset( $media->Description ) && ! empty( $media->Description ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Description` is provided by the SaaS API.
				$alt_text = $media->Description; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Description` is provided by the SaaS API.
			}

			return array(
				'title'       => $media->Name, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Name` is provided by the SaaS API.
				'alt'         => $alt_text,
				'caption'     => $caption,
				'description' => $media->Description, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Description` is provided by the SaaS API.
			);
		}

		return new \WP_Error( 'imageshop_update_metadata_error', __( 'There was an error updating the metadata for this image.', 'imageshop-dam-connector' ) );
	}

	/**
	 * Check if a Post ID is both a valid ID, and belongs to an attachment.
	 *
	 * @param int $attachment_id The Post ID to validate against the attachment post type.
	 *
	 * @return bool
	 */
	private function is_valid_attachment_id( $attachment_id ) {
		return ( ! empty( $attachment_id ) && 'attachment' === get_post_type( $attachment_id ) );
	}

	/**
	 * Check if an attachment ID contains a valid image mime-type that can be used with Imageshop.
	 *
	 * @param int $attachment_id The Post ID to validate against the attachment post type.
	 *
	 * @return bool
	 */
	private function is_valid_attachment_type( $attachment_id ) {
		$attachment = get_post( $attachment_id );

		if ( ! $attachment ) {
			return false;
		}

		$mime_type = get_post_mime_type( $attachment );

		/**
		 * A non-associative array of mime types that are allowed to be considered media
		 * files that Imageshop can generate, and supply.
		 *
		 * @param array $allowed_mimes The allowed mime types.
		 */
		$allowed_mimes = apply_filters(
			'imageshop_allowed_mimes',
			array(
				'image/jpeg',
				'image/png',
				'image/gif',
				'image/bmp',
				'image/tiff',
				'image/webp',
			)
		);

		return in_array( $mime_type, $allowed_mimes, true );
	}

	/**
	 * A collection of checks to determine if the media should be overridden with Imageshop data.
	 *
	 * @param int $attachment_id The attachment post ID to validate against.
	 *
	 * @return bool
	 */
	private function should_override_media( $attachment_id ) {
		return $this->is_valid_attachment_type( $attachment_id ) && $this->is_valid_attachment_id( $attachment_id );
	}

	/**
	 * Read this attachment's already-cached Imageshop size map, if any.
	 *
	 * Deliberately read-only: `generate_imageshop_metadata()` can make a live API call to
	 * Imageshop to populate this cache, and both filters below run on the widely-fired
	 * `get_attached_file`/`get_post_metadata` hooks, so triggering that from here could mean
	 * an outbound HTTP request on any `wp_get_attachment_metadata()` call site-wide. We only
	 * want to serve virtual-attachment data that has already been resolved elsewhere (e.g. by
	 * rendering the attachment's thumbnail via `attachment_image_src()`).
	 *
	 * @param int $attachment_id Attachment ID.
	 *
	 * @return array|false
	 */
	private function get_cached_imageshop_media_sizes( $attachment_id ) {
		$media_sizes = \get_post_meta( $attachment_id, '_imageshop_media_sizes', true );

		if ( empty( $media_sizes['sizes']['original']['file'] ) ) {
			return false;
		}

		return $media_sizes;
	}

	/**
	 * Provide a synthetic `_wp_attached_file` value for virtual Imageshop attachments (media
	 * picked directly from the Imageshop library, which have no local file or `_wp_attached_file`
	 * meta - see should_override_media() usage throughout this class).
	 *
	 * Without this, core's `get_attached_file()` returns an empty string for these attachments,
	 * and `wp_attachment_is()` rejects any attachment without an attached file before it looks
	 * at the mime type. `wp_attachment_is_image()` is then false, which hides these images from
	 * anything validating attachments that way, such as Yoast SEO's Open Graph images and ACF's
	 * image fields, and blocks the block editor's image-crop REST endpoint.
	 *
	 * The returned path never exists on disk. Core guards its file operations with
	 * `file_exists()`, and `_load_image_to_edit_path()` falls back to fetching the image from
	 * `wp_get_attachment_url()`, which points at the Imageshop CDN.
	 *
	 * Only provided once the Imageshop sizes are cached and resolved, so `image_downsize()`
	 * keeps failing over to attachment_image_src() otherwise, and never where the media
	 * screen could offer to edit the image in place (see is_media_screen_context()).
	 *
	 * @param string|false $file          The resolved attached file path, or empty if none stored.
	 * @param int          $attachment_id Attachment ID.
	 *
	 * @return string|false
	 */
	public function filter_virtual_attachment_file( $file, $attachment_id ) {
		if ( ! empty( $file ) || ! $this->should_override_media( $attachment_id ) ) {
			return $file;
		}

		if ( ! \get_post_meta( $attachment_id, '_imageshop_document_id', true ) ) {
			return $file;
		}

		$media_sizes = $this->get_cached_imageshop_media_sizes( $attachment_id );

		if ( false === $media_sizes || $this->is_attachment_unresolved( $attachment_id ) ) {
			return $file;
		}

		if ( ! $this->is_editing_image_via_rest && $this->is_media_screen_context( $attachment_id ) ) {
			return $file;
		}

		return \trailingslashit( \wp_upload_dir()['basedir'] ) . 'imageshop-virtual-' . $attachment_id . '-' . $media_sizes['sizes']['original']['file'];
	}

	/**
	 * Keep the synthetic attached file out of the media library's file name, which other
	 * plugins, such as ACF, use to derive the file type.
	 *
	 * @param array    $response   Attachment data for JavaScript.
	 * @param \WP_Post $attachment Attachment object.
	 *
	 * @return array
	 */
	public function filter_virtual_attachment_filename( $response, $attachment ) {
		$prefix = 'imageshop-virtual-' . $attachment->ID . '-';

		if ( isset( $response['filename'] ) && 0 === \strpos( $response['filename'], $prefix ) ) {
			$response['filename'] = '';
		}

		return $response;
	}

	/**
	 * The size to serve when no requested size matches, like core: the threshold-scaled `full`
	 * size, falling back to the unscaled original for caches without it.
	 *
	 * @param array $media_details The cached Imageshop media sizes.
	 *
	 * @return array|null
	 */
	private function get_fallback_size( $media_details ) {
		if ( ! empty( $media_details['sizes']['full'] ) ) {
			return $media_details['sizes']['full'];
		}

		return isset( $media_details['sizes']['original'] ) ? $media_details['sizes']['original'] : null;
	}

	/**
	 * Whether the current request is a media screen that edits, or offers to edit, this
	 * attachment's file in place. Imageshop media may only be cropped in the block editor,
	 * which creates a local copy instead.
	 *
	 * @param int $attachment_id Attachment ID.
	 *
	 * @return bool
	 */
	private function is_media_screen_context( $attachment_id ) {
		global $pagenow;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request context checks.
		if ( \wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? \sanitize_key( \wp_unslash( $_REQUEST['action'] ) ) : '';

			return \in_array( $action, array( 'image-editor', 'imgedit-preview' ), true );
		}

		if ( ! \is_admin() ) {
			return false;
		}

		if ( \in_array( $pagenow, array( 'upload.php', 'media-upload.php', 'async-upload.php' ), true ) ) {
			return true;
		}

		if ( 'post.php' === $pagenow ) {
			$post_id = isset( $_REQUEST['post'] ) ? \absint( $_REQUEST['post'] ) : 0;
			if ( ! $post_id && isset( $_REQUEST['post_ID'] ) ) {
				$post_id = \absint( $_REQUEST['post_ID'] );
			}

			return (int) $attachment_id === $post_id;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return false;
	}

	/**
	 * Synthesize `_wp_attachment_metadata` for virtual Imageshop attachments, built from the
	 * size data already cached in `_imageshop_media_sizes`.
	 *
	 * Without this, `wp_get_attachment_metadata()` returns false for these attachments (the
	 * meta key is never written for them), which - together with filter_virtual_attachment_file()
	 * above - blocks the block editor's image-crop REST endpoint before it attempts to load
	 * the image. See that method's docblock for the full chain, and why this is limited to
	 * the image edit request.
	 *
	 * `_wp_attachment_metadata` is read via `get_post_metadata`, not a dedicated filter, so this
	 * has to short-circuit the meta read itself rather than post-process a return value. It
	 * always checks for a genuinely-stored value first: an attachment can start out virtual and
	 * later be fully imported locally (see Sync::do_import_batch_from_imageshop()), at which
	 * point it has real `_wp_attachment_metadata` that must take precedence.
	 *
	 * @param mixed  $value     The value to return in place of the meta value, or null to let
	 *                          WordPress read the stored value as usual.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Whether to return a single value.
	 *
	 * @return mixed
	 */
	public function filter_virtual_attachment_metadata( $value, $object_id, $meta_key, $single ) {
		if ( ! $this->is_editing_image_via_rest || '_wp_attachment_metadata' !== $meta_key || ! $single || null !== $value ) {
			return $value;
		}

		if ( ! $this->should_override_media( $object_id ) ) {
			return $value;
		}

		if ( ! \get_post_meta( $object_id, '_imageshop_document_id', true ) ) {
			return $value;
		}

		global $wpdb;
		$already_stored = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attachment_metadata' LIMIT 1",
				$object_id
			)
		);

		if ( $already_stored ) {
			return $value;
		}

		$media_sizes = $this->get_cached_imageshop_media_sizes( $object_id );

		if ( false === $media_sizes ) {
			return $value;
		}

		$mime_type = \get_post_mime_type( $object_id );
		$sizes     = array();

		foreach ( $media_sizes['sizes'] as $size_name => $size_data ) {
			if ( 'original' === $size_name || empty( $size_data['file'] ) ) {
				continue;
			}

			$sizes[ $size_name ] = array(
				'file'      => $size_data['file'],
				'width'     => (int) $size_data['width'],
				'height'    => (int) $size_data['height'],
				'mime-type' => $mime_type,
			);
		}

		$virtual_metadata = array(
			'width'  => (int) $media_sizes['sizes']['original']['width'],
			'height' => (int) $media_sizes['sizes']['original']['height'],
			'file'   => $media_sizes['sizes']['original']['file'],
			'sizes'  => $sizes,
		);

		// get_metadata() unwraps a single-value short-circuit with `$check[0]`, so the actual
		// (array-shaped) meta value has to be wrapped in an outer array here.
		return array( $virtual_metadata );
	}

	public function get_attachment_caption( $caption, $post_id ) {
		if ( ! $this->should_override_media( $post_id ) ) {
			return $caption;
		}

		$document_id = \get_post_meta( $post_id, '_imageshop_document_id', true );

		// Don't override if there is no Imageshop ID assocaition.
		if ( ! $document_id ) {
			return $caption;
		}

		// The ID the metadata is stored under.
		$transient_id = sprintf(
			'_imageshop_attachment_caption_%s_%s',
			\get_locale(),
			$post_id
		);

		$imageshop_caption = \get_transient( $transient_id );

		if ( false === $imageshop_caption ) {
			$imageshop = REST_Controller::get_instance();

			$imageshop->set_language( \get_locale() );

			$media = $imageshop->get_document( $document_id );

			$imageshop_caption = self::generate_attachment_caption( $media );
			\set_transient( $transient_id, $imageshop_caption, WEEK_IN_SECONDS );
		}

		return $imageshop_caption;
	}

	/**
	 * Validate that post-content images being output have been given the appropriate srcset data when possible.
	 *
	 * @param string $filtered_image The HTML markup for the `img` tag.
	 * @param string $context        The context where the filter was triggered from.
	 * @param int    $attachment_id  Attachment post ID.
	 *
	 * @return string The HTML markup with `srcset` and `sizes` attributes added if applicable.
	 */
	public function validate_post_content_image_srcset( $filtered_image, $context, $attachment_id ) {
		global $wpdb;

		// If the page being processed is within the admin interface, do not manipulate anything.
		if ( \is_admin() ) {
			return $filtered_image;
		}

		$dimensions = array();
		$upload_dir = wp_upload_dir();

		// No manipulation is needed if the image has already been assigned `srcset` attributes.
		if ( stristr( $filtered_image, 'srcset=' ) ) {
			return $filtered_image;
		}

		// Extract the image size slug.
		preg_match( '/class=".+?size-(\S*)/si', $filtered_image, $size_slug );
		$size_slug = ( isset( $size_slug[1] ) ? $size_slug[1] : 'full' );

		// Check if there is an image-reference class, and if so, extract the attachment ID.
		if ( ! $this->is_valid_attachment_id( $attachment_id ) ) {
			preg_match( '/class=".+?wp-image-([0-9]{1,})/si', $filtered_image, $attachment_id );
			$attachment_id = ( isset( $attachment_id[1] ) ? $attachment_id[1] : null );
		}

		/*
		 * Large sites with a lot of manual media manipulation may encounter
		 * performance issues when extracting media information from the post
		 * content, and as such need a way to opt out of this behavior.
		 */
		if ( ! $this->is_valid_attachment_id( $attachment_id ) && 'yes' === $this->is_srcset_content_img_tag_disabled ) {
			return $filtered_image;
		}

		preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/i', $filtered_image, $src_match );
		$attachment_image_src_url = isset( $src_match[1] ) ? $src_match[1] : '';

		// SVG images do not need srcset, as they are vectorized and will scale on their own.
		if ( strtolower( substr( $attachment_image_src_url, -4 ) ) === '.svg' ) {
			return $filtered_image;
		}

		// Edge-case scenario handler for when an attachment ID isn't passed, or an invalid post type is referenced.
		if ( ! $this->is_valid_attachment_id( $attachment_id ) ) {
			preg_match( '/src="(.+?)"/si', $filtered_image, $image_url );
			$image_url = untrailingslashit( ( isset( $image_url[1] ) ? $image_url[1] : null ) );

			// Return the original markup if no URL could be extracted.
			if ( null === $image_url ) {
				return $filtered_image;
			}

			/*
			 * Manipulate the image URL to only return the expected path as used by the `_wp_attached_file` meta key.
			 *
			 * Start by checking if the image has a `YYYY/MM` path structure, and start splitting the URL from there.
			 * This is preferred, as it is more accurate, but not all media has this structure.
			 */
			if ( preg_match( '/\/\d{4}\/\d{2}\//', $image_url ) ) {
				$image_meta_parts = explode( $upload_dir['subdir'], $image_url, 2 );

				if ( $image_meta_parts ) {
					$image_meta_value = str_replace( $image_meta_parts[0], '', $image_url );
				}
			} else {
				/*
				 * If the media item doesn't have a `YYYY/MM` path structure, we need to presume it is all in one folder,
				 * and split it by the directory separator and rely on the final bit being what we need.
				 */
				$image_meta_value = explode( '/', $image_url );
				$image_meta_value = end( $image_meta_value );
			}

			// If, for whatever reason, we still don't have a value, return the original markup.
			if ( empty( $image_meta_value ) ) {
				return $filtered_image;
			}

			// Make sure there are no leading, or trailing, slashes.
			$image_meta_value = trim( $image_meta_value, '/' );

			$attachment_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE ( `meta_key` = '_wp_attachment_metadata' OR `meta_key` = '_imageshop_permalinks' OR `meta_key` = '_imageshop_media_sizes' ) AND `meta_value` LIKE %s LIMIT 1",
					sprintf(
						'%%%s%%',
						$image_meta_value
					)
				)
			);

			// Return the original markup if no attachment could be found for the URL.
			if ( ! $this->is_valid_attachment_id( $attachment_id ) ) {
				return $filtered_image;
			}
		}

		// Generate a fallback max width for images with no size defined.
		preg_match( '/src=".+?-([0-9]+?)x([0-9]+?)\/?"/si', $filtered_image, $src_dimensions );
		if ( 3 === count( $src_dimensions ) ) {
			$dimensions = array(
				'width'  => $src_dimensions[1],
				'height' => $src_dimensions[2],
			);
		}

		// The CDN src URL (__w=N_h=M) holds the actual output dimensions, and with them the displayed aspect ratio.
		preg_match( '/__w=(\d+)(?:_h=(\d+))?/', $attachment_image_src_url, $cdn_dims );

		$srcset_meta = $this->generate_attachment_srcset(
			$attachment_id,
			$size_slug,
			array(
				! empty( $cdn_dims[1] ) ? (int) $cdn_dims[1] : 0,
				! empty( $cdn_dims[2] ) ? (int) $cdn_dims[2] : 0,
			)
		);

		if ( empty( $srcset_meta ) ) {
			return $filtered_image;
		}

		if ( ! stristr( $filtered_image, 'srcset=' ) ) {
			$filtered_image = str_replace(
				'src=',
				sprintf(
					'srcset="%s" src=',
					implode( ', ', $srcset_meta['entries'] )
				),
				$filtered_image
			);
		}

		// Determine display dimensions for the sizes attribute.
		// Virtual attachments have no _wp_attachment_metadata, so WP cannot add width/height attrs.
		// Parse from the CDN src URL (__w=N_h=M) as the most reliable source for our attachments,
		// then fall back to <img> width/height attrs (standard WP), then registered size slug.
		if ( ! empty( $cdn_dims[1] ) ) {
			$display_size = array( (int) $cdn_dims[1], ! empty( $cdn_dims[2] ) ? (int) $cdn_dims[2] : 0 );
		} else {
			preg_match( '/\bwidth=["\'](\d+)["\']/i', $filtered_image, $w_match );
			preg_match( '/\bheight=["\'](\d+)["\']/i', $filtered_image, $h_match );
			if ( ! empty( $w_match[1] ) ) {
				$display_size = array( (int) $w_match[1], ! empty( $h_match[1] ) ? (int) $h_match[1] : 0 );
			} else {
				$registered   = Attachment::get_wp_image_sizes();
				$display_size = isset( $registered[ $size_slug ] )
					? array( $registered[ $size_slug ]['width'], $registered[ $size_slug ]['height'] )
					: array( $srcset_meta['widest'], 0 );
			}
		}

		// Resolve the content column cap.
		// Priority: $content_width (classic themes / page builders) > theme.json contentSize (block themes) > max_srcset_image_width (fallback).
		// Used below only when no theme filter on wp_calculate_image_sizes customised the result.
		global $content_width;
		$max_display_width     = (int) $content_width;
		$max_display_width_css = $max_display_width > 0 ? sprintf( '%dpx', $max_display_width ) : '';

		if ( 0 === $max_display_width && function_exists( 'wp_get_global_settings' ) ) {
			$global_layout = \wp_get_global_settings( array( 'layout' ) );
			$content_size  = isset( $global_layout['contentSize'] ) ? $global_layout['contentSize'] : '';
			$parsed_size   = self::parse_css_length( $content_size );

			// Keep the unit as declared in theme.json (e.g. `rem`) rather than coercing it
			// to a bare integer — `(int) "54rem"` silently truncates to `54`,
			// instead of respecting the potential relative content width.
			if ( null !== $parsed_size ) {
				$max_display_width     = $parsed_size['px_equivalent'];
				$max_display_width_css = $parsed_size['value'] . $parsed_size['unit'];
			}
		}
		if ( 0 === $max_display_width ) {
			// No content width declared — cap to max srcset width to avoid absurd sizes strings
			// (e.g. "full" size at 3000px) when no theme or page builder hook overrides them.
			$max_display_width     = (int) apply_filters( 'max_srcset_image_width', 2048, $display_size );
			$max_display_width_css = sprintf( '%dpx', $max_display_width );
		}

		// Pass uncapped dimensions to wp_calculate_image_sizes so that theme/plugin filters
		// receive the real image size and can generate accurate responsive sizes strings
		// (e.g. a theme that expands the content column at wider viewports).
		$sizes_attr           = \wp_calculate_image_sizes( $display_size, null, null, $attachment_id );
		$uncustomized_default = sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $display_size[0] );

		// If no filter customised the result and the image is wider than the content column,
		// apply the cap — do not expose the raw intrinsic image width as the layout width.
		if ( $sizes_attr === $uncustomized_default && $display_size[0] > $max_display_width ) {
			$sizes_attr = sprintf( '(max-width: %1$s) 100vw, %1$s', $max_display_width_css );
		}

		$sizes_str = ! empty( $sizes_attr ) ? $sizes_attr : $uncustomized_default;

		// Always set or replace sizes — do not skip if already present (may be stale from a prior render).
		if ( stristr( $filtered_image, 'sizes=' ) ) {
			$filtered_image = preg_replace( '/\bsizes="[^"]*"/', 'sizes="' . $sizes_str . '"', $filtered_image );
		} else {
			$filtered_image = str_replace( 'src=', sprintf( 'sizes="%s" src=', $sizes_str ), $filtered_image );
		}

		$append_classes = array();

		// Check if a `imageshop-document-id-###` class is present, and if not, add it.
		if ( ! stristr( $filtered_image, 'imageshop-document-id-' ) ) {
			$append_classes['imageshop'] = sprintf(
				'imageshop-document-id-%s',
				get_post_meta( $attachment_id, '_imageshop_document_id', true )
			);
		}

		// Check if a `wp-image-###` class is present, and if not, add it.
		if ( ! preg_match( '/class=".*?wp-image-[0-9]{1,}.*?"/si', $filtered_image ) ) {
			$append_classes['wp'] = 'wp-image-' . $attachment_id;
		}

		if ( ! empty( $append_classes ) ) {
			$filtered_image = str_replace( 'class="', 'class="' . esc_attr( implode( ' ', $append_classes ) ) . ' ', $filtered_image );
		}

		return $filtered_image;
	}

	/**
	 * Validate that featured images being output have been given the appropriate srcset data when possible.
	 *
	 * @param array    $attr       An array of all attributes for this attachment item.
	 * @param \WP_Post $attachment The attachment post object.
	 * @param string   $size       The chosen size for the attachment.
	 *
	 * @return array
	 */
	public function validate_post_thumbnail_srcset( $attr, $attachment, $size ) {
		if ( ! $this->should_override_media( $attachment->ID ) ) {
			return $attr;
		}

		if ( ! isset( $attr['srcset'] ) ) {
			$srcset_meta = $this->generate_attachment_srcset( $attachment->ID, $size );

			if ( ! empty( $srcset_meta ) ) {
				$attr['srcset'] = implode( ', ', $srcset_meta['entries'] );

				if ( ! isset( $attr['sizes'] ) || empty( $attr['sizes'] ) ) {
					if ( \is_array( $size ) ) {
						$display_size = $size;
					} else {
						$registered   = Attachment::get_wp_image_sizes();
						$display_size = isset( $registered[ $size ] )
							? array( $registered[ $size ]['width'], $registered[ $size ]['height'] )
							: array( $srcset_meta['widest'], 0 );
					}
					$sizes_attr    = \wp_calculate_image_sizes( $display_size, null, null, $attachment->ID );
					$attr['sizes'] = ! empty( $sizes_attr ) ? $sizes_attr : sprintf( '(max-width: %1$dpx) 100vw, %1$dpx', $display_size[0] );
				}
			}
		}

		return $attr;
	}

	/**
	 * Generate the `srcset` and related attribute data for an `img` tag.
	 *
	 * Only sizes matching the aspect ratio of the displayed image are included, mirroring
	 * core's `wp_calculate_image_srcset()`, so the browser never swaps a hard-cropped
	 * variant (e.g. a square thumbnail) in for a differently proportioned image.
	 *
	 * @param int          $attachment_id Attachment post ID.
	 * @param string|int[] $size          The size slug, or width/height array, for the size requested.
	 * @param int[]        $display_size  Optional. Actual width/height of the displayed image, when known.
	 *
	 * @return array
	 */
	private function generate_attachment_srcset( $attachment_id, $size, $display_size = array() ) {
		$srcset_meta = array(
			'entries' => array(),
			'widest'  => 0,
		);

		$size_array = array();

		// If this isn't an Imageshop item, break out early.
		if ( empty( \get_post_meta( $attachment_id, '_imageshop_document_id', true ) ) ) {
			return array();
		}

		// An unresolved document would otherwise trigger one API request per registered size.
		if ( $this->is_attachment_unresolved( $attachment_id ) ) {
			return array();
		}

		$reference_size = $this->get_srcset_reference_size( $attachment_id, $size, $display_size );

		$max_srcset_image_width = apply_filters( 'max_srcset_image_width', 2048, $size_array );

		foreach ( \wp_get_registered_image_subsizes() as $slug => $data ) {
			if ( $data['width'] > $max_srcset_image_width ) {
				continue;
			}

			$size_data = $this->get_image_url_for_size( $attachment_id, $data['width'], $data['height'], $data['crop'] ?? false );

			if ( empty( $size_data['source_url'] ) ) {
				continue;
			}

			// Skip sizes with a different aspect ratio, such as hard crops of a differently proportioned image.
			if ( null !== $reference_size && ! \wp_image_matches_ratio( $reference_size[0], $reference_size[1], $size_data['width'], $size_data['height'] ) ) {
				continue;
			}

			// Each width descriptor may only appear once in a valid `srcset`.
			if ( isset( $srcset_meta['entries'][ $size_data['width'] ] ) ) {
				continue;
			}

			$srcset_meta['entries'][ $size_data['width'] ] = sprintf( '%s %dw', self::apply_cdn_domain( $size_data['source_url'] ), $size_data['width'] );

			if ( $size_data['width'] > $srcset_meta['widest'] ) {
				$srcset_meta['widest'] = $size_data['width'];
			}
		}

		if ( empty( $srcset_meta['entries'] ) ) {
			return array();
		}

		\ksort( $srcset_meta['entries'] );
		$srcset_meta['entries'] = \array_values( $srcset_meta['entries'] );

		return $srcset_meta;
	}

	/**
	 * Resolve the dimensions whose aspect ratio `srcset` candidates must match.
	 *
	 * @param int          $attachment_id Attachment post ID.
	 * @param string|int[] $size          The size slug, or width/height array, for the size requested.
	 * @param int[]        $display_size  Actual width/height of the displayed image, when known.
	 *
	 * @return int[]|null Width/height pair, or null if no reference could be determined.
	 */
	private function get_srcset_reference_size( $attachment_id, $size, $display_size ) {
		if ( ! empty( $display_size[0] ) && ! empty( $display_size[1] ) ) {
			return array( (int) $display_size[0], (int) $display_size[1] );
		}

		if ( \is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
			return array( (int) $size[0], (int) $size[1] );
		}

		// Registered sizes may be soft crops, so resolve the dimensions actually produced for this image.
		$registered_sizes = \wp_get_registered_image_subsizes();
		if ( \is_string( $size ) && isset( $registered_sizes[ $size ] ) ) {
			$size_data = $this->get_image_url_for_size(
				$attachment_id,
				$registered_sizes[ $size ]['width'],
				$registered_sizes[ $size ]['height'],
				$registered_sizes[ $size ]['crop'] ?? false
			);

			if ( ! empty( $size_data['width'] ) && ! empty( $size_data['height'] ) ) {
				return array( $size_data['width'], $size_data['height'] );
			}
		}

		// Fall back to the original image, as used for `full` or unknown sizes.
		$original_image = $this->get_attachment_original_image( $attachment_id );
		if ( null === $original_image || 0 === $original_image['width'] || 0 === $original_image['height'] ) {
			return null;
		}

		return array( $original_image['width'], $original_image['height'] );
	}

	/**
	 * Return a singleton instance of this class.
	 *
	 * @return self
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Create a unique permalink token base for this attachment.
	 *
	 * Generates a site-scoped identifier that remains stable across requests.
	 * Stored in post meta so the same token is always reused for this attachment.
	 *
	 * @param int $attachment_id WordPress attachment ID.
	 *
	 * @return string
	 */
	private function get_attachment_permalink_token_base( $attachment_id ) {
		$token = \get_post_meta( $attachment_id, '_imageshop_permalink_token', true );

		if ( empty( $token ) ) {
			$domain = \get_site_url();

			$domain = str_ireplace( array( 'http://', 'https://', 'www.' ), '', $domain );
			$domain = explode( '.', $domain, 2 );
			$domain = $domain[0];
			$domain = explode( ':', $domain, 2 );
			$domain = $domain[0];

			$token = sprintf(
				'%s-%d-%s',
				$domain,
				$attachment_id,
				md5(
					sprintf(
						'%s-%s',
						gmdate( \get_the_date( 'Y-m-d H:i:s', $attachment_id ) ),
						\get_the_title( $attachment_id )
					)
				)
			);

			\update_post_meta( $attachment_id, '_imageshop_permalink_token', $token );
		}

		return $token;
	}

	/**
	 * Get the complete permalink token for an attachment's original image.
	 *
	 * @param int $attachment_id WordPress attachment ID.
	 * @param int $width         Original image width.
	 * @param int $height        Original image height.
	 *
	 * @return string Token in the format `{site}-{attachment ID}-{hash}-{W}x{H}`.
	 */
	public function get_permalink_token( $attachment_id, $width, $height ): string {
		return \sprintf( '%s-%dx%d', $this->get_attachment_permalink_token_base( $attachment_id ), $width, $height );
	}

	/**
	 * Build the request needed to register the original image permalink of an attachment.
	 *
	 * @param int $attachment_id WordPress attachment ID.
	 *
	 * @return array|null The request (see Permalinks::remember_request()), or null if the document could not be resolved.
	 */
	public function get_permalink_request( $attachment_id ) {
		$original_image = $this->get_attachment_original_image( $attachment_id );

		if ( null === $original_image || 0 === $original_image['width'] || 0 === $original_image['height'] ) {
			return null;
		}

		return Permalinks::get_instance()->remember_request(
			$attachment_id,
			$original_image['document_id'],
			$original_image['width'],
			$original_image['height'],
			$this->get_permalink_token( $attachment_id, $original_image['width'], $original_image['height'] )
		);
	}

	/**
	 * Retrieve the base CDN URL for the original image of an attachment.
	 *
	 * The base URL is the registered original-size permalink: https://v.imgi.no/{token}-{W}x{H}.
	 * On-demand sized variants are built by appending __w= / _h= parameters to this base.
	 *
	 * Returns null, and queues the registration, until Imageshop has confirmed the permalink.
	 *
	 * @param int   $attachment_id WordPress attachment ID.
	 * @param mixed $document_id   Imageshop document ID.
	 *
	 * @return string|null Base CDN URL (e.g. https://v.imgi.no/{token}-3000x2000), or null if not available yet.
	 */
	private function get_original_permalink_for_attachment( $attachment_id, $document_id ) {
		$permalinks = Permalinks::get_instance();
		$cached     = \get_post_meta( $attachment_id, Permalinks::META_URL, true );
		$token_base = $this->get_attachment_permalink_token_base( $attachment_id );

		// Validate any cached value actually contains our token (guards against stale data such
		// as the internal-only /download URL that was previously stored here).
		if ( ! empty( $cached ) && ! empty( $token_base ) && false !== strpos( $cached, $token_base ) && $permalinks->is_available( $attachment_id ) ) {
			return $cached;
		}

		$request = $permalinks->get_request( $attachment_id );
		if ( null === $request || 0 !== strpos( $request['token'], $token_base ) ) {
			$request = $this->get_permalink_request( $attachment_id );
		}

		if ( null !== $request ) {
			$permalinks->queue( $attachment_id, $request );
		}

		return null;
	}

	/**
	 * Flags requests to WordPress core's "crop/edit image" REST endpoint
	 * (`POST /wp/v2/media/{id}/edit`) so export_to_imageshop() can recognise the attachment
	 * it goes on to create - before that attachment has any post meta of its own for
	 * export_to_imageshop() to check. See flag_cropped_attachment_as_local_only() for the
	 * durable, meta-based marker that covers every export attempt after this request.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send, unmodified.
	 * @param array                                             $handler  Route handler used for the request.
	 * @param \WP_REST_Request                                  $request  Request used to generate the response.
	 *
	 * @return mixed Unmodified $response - this hook is only used as a signal.
	 */
	public function flag_image_edit_request( $response, $handler, $request ) {
		if ( 'POST' === $request->get_method() && preg_match( '#^/wp/v2/media/\d+/edit$#', $request->get_route() ) ) {
			$this->is_editing_image_via_rest = true;
		}

		return $response;
	}

	/**
	 * Mark a freshly-cropped/edited attachment as never to be exported to Imageshop, even by
	 * a later forced export.
	 *
	 * A crop or rotation applied through WordPress' own image editor is an explicit,
	 * site-specific variant of the source image - if it belonged in the DAM, the user would
	 * have created that variant there directly.
	 *
	 * @param array $new_image_meta    Meta data for the new image.
	 * @param int   $new_attachment_id Attachment post ID for the new (cropped) image.
	 *
	 * @return array Unmodified $new_image_meta.
	 */
	public function flag_cropped_attachment_as_local_only( $new_image_meta, $new_attachment_id ) {
		\update_post_meta( $new_attachment_id, '_imageshop_skip_export', 1 );

		return $new_image_meta;
	}

	/**
	 * Export an attachment to Imageshop.
	 *
	 * @param int  $post_id The attachment ID to export to Imageshop.
	 * @param bool $force   Allow the forceful re-export of an attachment.
	 *
	 * @return false|mixed
	 */
	public function export_to_imageshop( $post_id, $force = false ) {
		// Never export a local crop/edit of an existing image - see flag_image_edit_request()
		// and flag_cropped_attachment_as_local_only() for how both are set.
		if ( $this->is_editing_image_via_rest || \get_post_meta( $post_id, '_imageshop_skip_export', true ) ) {
			return $post_id;
		}

		// If automated uploading of documents to Imageshop is disabled, bail early.
		$upload_to_imageshop = \get_option( 'imageshop_upload_to_imageshop', 'no' );
		if ( 'yes' !== $upload_to_imageshop && 'force' !== $force ) {
			return $post_id;
		}

		if ( true === \wp_attachment_is_image( $post_id )
			&& ( ! \boolval( \get_post_meta( $post_id, '_imageshop_document_id', true ) ) || true === $force ) ) {
			$rest_controller = REST_Controller::get_instance();
			try {
				$file = \get_attached_file( $post_id );
				if ( \is_readable( $file ) ) {
					// create file in storage
					$meta = \get_post_meta( $post_id, '_wp_attached_file', true );
					$ret  = $rest_controller->create_document(
						\base64_encode( \file_get_contents( $file ) ),
						$meta
					);
					\update_post_meta( $post_id, '_imageshop_document_id', $ret->docId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$ret->docId` is defined by the SaaS API.

					return $post_id;
				}

				return $post_id;
			} catch ( \Exception $e ) {
				return false;
			}
		}

		return $post_id;
	}

	/**
	 * Parse a CSS length value (as used in theme.json layout settings) into a numeric
	 * value, unit, and an approximate pixel equivalent usable for width comparisons.
	 *
	 * Only `px`, `em`, and `rem` are accepted, since these are the units theme.json
	 * `contentSize`/`wideSize` values realistically use, and the only ones with a
	 * well-defined approximate pixel equivalent that can be compared against an image's
	 * intrinsic width without knowing the actual rendered root font size. Anything else
	 * (viewport units, `calc()`, percentages, etc.) is rejected so callers fall back to
	 * the `max_srcset_image_width` default instead of guessing.
	 *
	 * @param string $css_length A CSS length value, e.g. `"54rem"` or `"1200px"`.
	 *
	 * @return array{value: string, unit: string, px_equivalent: int}|null
	 */
	private static function parse_css_length( $css_length ) {
		if ( ! is_string( $css_length ) || '' === trim( $css_length ) ) {
			return null;
		}

		if ( ! preg_match( '/^(\d+(?:\.\d+)?)(px|r?em)$/', trim( $css_length ), $matches ) ) {
			return null;
		}

		$value = $matches[1];
		$unit  = $matches[2];

		// Approximate root font size, used only to decide *whether* the cap applies —
		// the original unit is preserved in the `sizes` value that actually gets emitted.
		$assumed_px_per_em = 16;

		return array(
			'value'         => $value,
			'unit'          => $unit,
			'px_equivalent' => (int) round( 'px' === $unit ? (float) $value : (float) $value * $assumed_px_per_em ),
		);
	}

	/**
	 * Helper function to return image sizes registered in WordPress.
	 *
	 * @return array
	 */
	public static function get_wp_image_sizes() {
		$image_sizes = array();

		$size_data        = \wp_get_additional_image_sizes();
		$registered_sizes = \get_intermediate_image_sizes();

		foreach ( $registered_sizes as $size ) {
			// If the size data is empty, this is likely a core size, so look them up via the database.
			if ( ! isset( $size_data[ $size ] ) ) {
				$size_data[ $size ] = array(
					'width'  => (int) \get_option( $size . '_size_w' ),
					'height' => (int) \get_option( $size . '_size_h' ),
					'crop'   => (bool) \get_option( $size . '_crop' ),
				);
			}

			$image_sizes[ $size ] = array(
				'width'  => $size_data[ $size ]['width'],
				'height' => $size_data[ $size ]['height'],
				'crop'   => $size_data[ $size ]['crop'],
			);
		}

		return $image_sizes;
	}

	/**
	 * Filter the image source attributes to replace with Imageshop resources.
	 *
	 * @param array|false  $image         Array of image data, or boolean false if no image is available.
	 * @param int          $attachment_id Image attachment ID.
	 * @param string|int[] $size          Requested image size. Can be any registered image size name, or
	 *                                    an array of width and height values in pixels (in that order).
	 * @return array|false
	 */
	public function attachment_image_src( $image, $attachment_id, $size ) {
		if ( ! $this->should_override_media( $attachment_id ) ) {
			return $image;
		}

		$media_details = \get_post_meta( $attachment_id, '_imageshop_media_sizes', true );
		$document_id   = \get_post_meta( $attachment_id, '_imageshop_document_id', true );

		// Don't override if there is no Imageshop ID association.
		if ( ! $document_id ) {
			return $image;
		}

		// Imageshop is still processing the source, or it could not be resolved; serve the original meanwhile.
		if ( $this->is_attachment_unresolved( $attachment_id ) ) {
			return $image;
		}

		// Auto-migrate: discard old-format _imageshop_media_sizes entries (pre-CDN on-demand refactor).
		// Old format: https://v.imgi.no/{token}-300x200/image.jpg (no on-demand separator)
		// New format: https://v.imgi.no/{token}-OWxOH__w=300_h=200_cropmode=ZOOM/image.jpg
		if ( ! empty( $media_details['sizes'] ) ) {
			foreach ( $media_details['sizes'] as $entry ) {
				if ( ! empty( $entry['source_url'] ) ) {
					if (
						false !== strpos( $entry['source_url'], REST_Controller::IMAGESHOP_CDN_PREFIX )
						&& false === strpos( $entry['source_url'], '__' )
					) {
						\delete_post_meta( $attachment_id, '_imageshop_media_sizes' );
						$media_details = null;
					}
					break;
				}
			}
		}

		if ( empty( $media_details ) && $document_id ) {
			$att           = Attachment::get_instance();
			$media_details = $att->generate_imageshop_metadata( \get_post( $attachment_id ) );

			// If we still do not have a valid media_details array, bail.
			if ( empty( $media_details ) || empty( $media_details['sizes'] ) ) {
				return $image;
			}
		}

		// Backfill any registered image sizes that were added after this cache was generated.
		// Additive-only: existing entries are never removed, since old size URLs may be referenced in content.
		if ( ! empty( $media_details['sizes'] ) ) {
			$registered_sizes = Attachment::get_wp_image_sizes();
			$missing_slugs    = array_diff( array_keys( $registered_sizes ), array_keys( $media_details['sizes'] ) );
			if ( ! empty( $missing_slugs ) ) {
				$backfilled = false;
				foreach ( $missing_slugs as $slug ) {
					if ( ! isset( $registered_sizes[ $slug ] ) ) {
						continue;
					}
					$size_data = $this->get_image_url_for_size(
						$attachment_id,
						$registered_sizes[ $slug ]['width'],
						$registered_sizes[ $slug ]['height'],
						$registered_sizes[ $slug ]['crop']
					);
					if ( ! empty( $size_data ) ) {
						$media_details['sizes'][ $slug ] = $size_data;
						$backfilled                      = true;
					}
				}
				if ( $backfilled ) {
					\update_post_meta( $attachment_id, '_imageshop_media_sizes', $media_details );
				}
			}
		}

		if ( \is_array( $size ) ) {

			$candidates = array();

			if ( ! isset( $media_details['file'] ) && isset( $media_details['sizes']['original'] ) ) {
				$media_details['height'] = $media_details['sizes']['original']['height'];
				$media_details['width']  = $media_details['sizes']['original']['width'];
			}

			foreach ( $media_details['sizes'] as $_size => $data ) {
				// If there's an exact match to an existing image size, short circuit.
				if ( (int) $data['width'] === (int) $size[0] && (int) $data['height'] === (int) $size[1] ) {
					$candidates[ $data['width'] * $data['height'] ] = $data;
					break;
				}

				// If it's not an exact match, consider larger sizes with the same aspect ratio.
				if ( $data['width'] >= $size[0] && $data['height'] >= $size[1] ) {
					// If '0' is passed to either size, we test ratios against the original file.
					if ( 0 === $size[0] || 0 === $size[1] ) {
						$same_ratio = \wp_image_matches_ratio( $data['width'], $data['height'], $media_details['width'], $media_details['height'] );
					} else {
						$same_ratio = \wp_image_matches_ratio( $data['width'], $data['height'], $size[0], $size[1] );
					}

					if ( $same_ratio ) {
						$candidates[ $data['width'] * $data['height'] ] = $data;
					}
				}
			}

			if ( ! empty( $candidates ) ) {
				// Sort the array by size if we have more than one candidate.
				if ( 1 < \count( $candidates ) ) {
					\ksort( $candidates );
				}

				$data = \array_shift( $candidates );
				/*
				* When the size requested is smaller than the thumbnail dimensions, we
				* fall back to the thumbnail size to maintain backward compatibility with
				* pre 4.6 versions of WordPress.
				*/
			} elseif ( ! empty( $media_details['sizes']['thumbnail'] ) && $media_details['sizes']['thumbnail']['width'] >= $size[0] && $media_details['sizes']['thumbnail']['width'] >= $size[1] ) {
				$data = $media_details['sizes']['thumbnail'];
			} else {
				$data = $this->get_fallback_size( $media_details );
			}
		} elseif ( ! empty( $media_details['sizes'][ $size ] ) ) {
			$data = $media_details['sizes'][ $size ];
		} else {
			$data = $this->get_fallback_size( $media_details );
		}
		// If we still don't have a match at this point, return false.
		if ( empty( $data ) ) {
			return false;
		}

		// If, for whatever reason, the original image is missing, get a URL for the original as a fallback.
		if ( empty( $data['source_url'] ) || ! pathinfo( $data['source_url'], PATHINFO_EXTENSION ) ) {
			$new_source = $this->get_image_url_for_size( $attachment_id, $media_details['sizes']['original']['width'], $media_details['sizes']['original']['height'], false );

			// If the returned URL is empty, return the original image.
			if ( empty( $new_source ) ) {
				return $image;
			}

			$data['source_url'] = $new_source['source_url'];
		}

		/*
		 * If a race condition has happened, and the image was generated at a 0x0 px size,
		 * try to regenerate it if we are not already iterating on the process.
		 */
		if ( false === $this->iterative_src && ( 0 === (int) $data['width'] && 0 === (int) $data['height'] ) ) {
			// Make sure we do not infinitely loop.
			$this->iterative_src = true;

			// Remove the metadata and try to regenerate it as this is invalid.
			\delete_post_meta( $attachment_id, '_imageshop_media_sizes' );

			// Attempt to fetch a fresh copy of media sizes.
			$data = $this->attachment_image_src( $image, $attachment_id, $size );

			// Reset the iterative flag.
			$this->iterative_src = false;

			/*
			 * If the data is still defined as 0x0, return the original image and
			 * abort this iteration, allowing for it to be re-checked on the next request.
			 */
			if ( 0 === $data['width'] && 0 === $data['height'] ) {
				// Remove the still faulty metadata, as keeping it may lead to unintentional processing.
				\delete_post_meta( $attachment_id, '_imageshop_media_sizes' );

				$this->mark_attachment_unresolved( $attachment_id );

				return $image;
			}
		}

		$data['source_url'] = self::apply_cdn_domain( $data['source_url'] );

		return \array_merge(
			array(
				0 => $data['source_url'],
				1 => $data['width'],
				2 => $data['height'],
				3 => ( 'original' === $size ? false : true ),
			),
			$data
		);
	}

	/**
	 * Filter the metadata for an attachment after upload.
	 *
	 * @param array $metadata      An array of attachment meta data.
	 * @param int   $attachment_id Current attachment ID.
	 *
	 * @return mixed
	 */
	public function filter_wp_generate_attachment_metadata( $metadata, $attachment_id ) {
		if ( false === \wp_attachment_is_image( $attachment_id ) ) {
			return $metadata;
		}

		if ( ! $this->should_override_media( $attachment_id ) ) {
			return $metadata;
		}

		$paths      = array();
		$upload_dir = \wp_upload_dir();

		// collect original file path
		if ( isset( $metadata['file'] ) ) {
			$path          = $upload_dir['basedir'] . DIRECTORY_SEPARATOR . $metadata['file'];
			$paths['full'] = $path;

			// set basepath for other sizes
			$file_info = \pathinfo( $path );
			$basepath  = isset( $file_info['extension'] )
				? \str_replace( $file_info['filename'] . '.' . $file_info['extension'], '', $path )
				: $path;
		}

		// collect size files path
		if ( isset( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $key => $size ) {
				if ( isset( $size['file'] ) ) {
					$paths[ $key ] = $basepath . $size['file'];
				}
			}
		}

		// process paths.
		foreach ( $paths as $key => $filepath ) {
			// remove physical file.
			if (
				! empty( $metadata['sizes'][ $key ]['imageshop_permalink'] )
				|| ( 'full' === $key ) && ! empty( $metadata['imageshop_permalink'] )
			) {
				\wp_delete_file( $filepath );
			}
		}

		return $metadata;
	}

	public function get_original_dimensions( $imageshop_interface, $original_image ) {
		if ( ! is_array( $imageshop_interface ) ) {
			$imageshop_interface = (array) $imageshop_interface;
		}

		// The API may omit the interface list, or return it empty, for some documents.
		if ( empty( $imageshop_interface[0]->InterfaceName ) || empty( $original_image->SubDocumentPath ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$imageshop_interface[0]->InterfaceName` and `$original_image->SubDocumentPath` are provided by the SaaS API.
			return array(
				'width'  => 0,
				'height' => 0,
			);
		}

		$rest = REST_Controller::get_instance();

		$url = $rest->get_document_link( $imageshop_interface[0]->InterfaceName, $original_image->SubDocumentPath ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$interface[0]->InterfaceName` and `$original_image->SubDocumentPath` are provided by the SaaS API.

		if ( ! $url ) {
			return array(
				'width'  => 0,
				'height' => 0,
			);
		}

		// Make a HEAD request to validate the resource first.
		$response     = \wp_remote_head( $url );
		$content_type = \wp_remote_retrieve_header( $response, 'content-type' );

		// Validate file types before remotely fetching dimensions.
		if ( empty( $content_type ) || ! stristr( $content_type, 'image' ) ) {
			return array(
				'width'  => 0,
				'height' => 0,
			);
		}

		$sizes = \getimagesize( $url );

		return array(
			'width'  => (int) ( $sizes[0] ?? 0 ),
			'height' => (int) ( $sizes[1] ?? 0 ),
		);
	}

	/**
	 * Generate WordPress-equivalent metadata for a pseudo-attachment post.
	 *
	 * @param \WP_Post $post The attachment post object.
	 *
	 * @return array|array[]
	 */
	public function generate_imageshop_metadata( $post ) {
		$media_details = array(
			'sizes' => array(),
		);

		$image_sizes = Attachment::get_wp_image_sizes();

		$media = $this->get_document( $post->_imageshop_document_id );

		// If no valid media object is returned for any reason, bail early.
		if ( empty( $media ) || ! isset( $media->SubDocumentList ) ) { // / phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->SubDocumentList` are provided by the SaaS API.
			// Nothing is persisted on this path, so throttle to avoid an API call on every render.
			$this->mark_attachment_unresolved( $post->ID );

			return $media_details;
		}

		$original_image = Attachment::get_document_original_file( $media, null );

		if ( $original_image && ( 0 === $original_image->Width || 0 === $original_image->Height ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` and `$original_image->Height` are provided by the SaaS API.
			$dimensions = $this->get_original_dimensions( ( $media->InterfaceList ?? array() ), $original_image ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->InterfaceList` is provided by the SaaS API.

			$original_image->Width  = $dimensions['width']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` is provided by the SaaS API.
			$original_image->Height = $dimensions['height']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Height` is provided by the SaaS API.
		}

		foreach ( $image_sizes as $slug => $size ) {
			$size_data = $this->get_image_url_for_size( $post->ID, $size['width'], $size['height'], $size['crop'] );

			if ( empty( $size_data ) ) {
				continue;
			}

			$media_details['sizes'][ $slug ] = $size_data;
		}

		if ( ! isset( $media_details['sizes']['original'] ) && $original_image ) {
			$original_size = $this->get_image_url_for_size( $post->ID, $original_image->Width, $original_image->Height, false ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` and `$original_image->Height` are provided by the SaaS API.

			if ( ! empty( $original_size ) ) {
				$media_details['sizes']['original'] = $original_size;
			}
		}

		if ( ! isset( $media_details['sizes']['full'] ) && $original_image ) {
			$full_size = $this->get_threshold_scaled_full_size( $post->ID, $original_image->Width, $original_image->Height ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` and `$original_image->Height` are provided by the SaaS API.

			if ( ! empty( $full_size ) ) {
				$media_details['sizes']['full'] = $full_size;
			}
		}

		if ( empty( $media_details['sizes']['original'] ) ) {
			// No confirmed permalink yet, so don't cache an empty size map.
			$this->mark_attachment_unresolved( $post->ID );

			return array( 'sizes' => array() );
		}

		if ( ! isset( $media_details['sizes']['full'] ) ) {
			$media_details['sizes']['full'] = $media_details['sizes']['original'];
		}

		\update_post_meta( $post->ID, '_imageshop_media_sizes', $media_details );
		return $media_details;
	}

	public function get_permalink_for_size_slug( $document_id, $filename, $size ) {
		$image_sizes = Attachment::get_wp_image_sizes();

		if ( ! isset( $image_sizes[ $size ] ) ) {
			return null;
		}
		return $this->get_permalink_for_size( $document_id, $filename, $image_sizes[ $size ]['width'], $image_sizes[ $size ]['height'], $image_sizes[ $size ]['crop'] );
	}

	public function get_image_dimensions( $size ) {
		$image_sizes = Attachment::get_wp_image_sizes();

		if ( ! isset( $image_sizes[ $size ] ) ) {
			return array(
				'width'       => 0,
				'height'      => 0,
				'orientation' => 'landscape',
			);
		}

		return array(
			'width'       => $image_sizes[ $size ]['width'],
			'height'      => $image_sizes[ $size ]['height'],
			'orientation' => ( $image_sizes[ $size ]['height'] > $image_sizes[ $size ]['width'] ? 'portrait' : 'landscape' ),
		);
	}

	public function get_document( $document_id ) {
		if ( ! isset( $this->documents[ $document_id ] ) ) {
			$imageshop = REST_Controller::get_instance();

			$this->documents[ $document_id ] = $imageshop->get_document( $document_id );
		}

		return $this->documents[ $document_id ];
	}

	public function append_document( $document_id, $document_details ) {
		$this->documents[ $document_id ] = $document_details;
	}

	/**
	 * Flag an attachment whose Imageshop document could not be resolved.
	 */
	private function mark_attachment_unresolved( $attachment_id ): void {
		\set_transient( $this->get_processing_transient_key( $attachment_id ), 'processing', 5 * \MINUTE_IN_SECONDS );
	}

	/**
	 * Check if an attachment is currently flagged as unresolved.
	 */
	private function is_attachment_unresolved( $attachment_id ): bool {
		return false !== \get_transient( $this->get_processing_transient_key( $attachment_id ) );
	}

	/**
	 * Clear the unresolved flag for an attachment.
	 */
	private function clear_attachment_unresolved( $attachment_id ): void {
		\delete_transient( $this->get_processing_transient_key( $attachment_id ) );
	}

	/**
	 * Clear the unresolved flag for an attachment, so its sizes are resolved on the next request.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function clear_unresolved_state( $attachment_id ): void {
		$this->clear_attachment_unresolved( $attachment_id );
	}

	/**
	 * Generate a unique transient key for tracking the processing state of an attachment.
	 */
	private function get_processing_transient_key( $attachment_id ): string {
		return '_imageshop_attachment_' . $attachment_id . '_processing';
	}

	public static function get_document_original_file( $media, $fallback = array() ) {
		$original_image     = array();
		$original_fallbacks = array();

		foreach ( (array) ( $media->SubDocumentList ?? array() ) as $document ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->SubDocumentList` is defined by the SaaS API.
			// The version name given to an original file is not consistent, but generally prefixed with "Original".
			if ( ! empty( $document->VersionName ) && \substr( \strtolower( $document->VersionName ), 0, 8 ) === 'original' ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$document->VersionName` is defined by the SaaS API.
				$original_fallbacks[] = $document;
			}

			// If the document is explicitly declared an original, use it.
			if ( isset( $document->IsOriginal ) && true === \boolval( $document->IsOriginal ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$document->IsOriginal` is defined by the SaaS API.
				$original_image = $document;
			}
		}

		$original = ( $original_image ? $original_image : ( $original_fallbacks ? $original_fallbacks[0] : $fallback ) );

		// We need to do some special handling for vector images, as they may not have proper dimensions for the original file.
		if ( isset( $media->DocumentType ) && 'VECTOR' === $media->DocumentType ) {// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->DocumentType` is defined by the SaaS API.
			if ( isset( $original->Width ) && 0 === $original->Width && isset( $original->Height ) && 0 === $original->Height ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original->Width` and `$original->Height` are defined by the SaaS API.
				// Find the entry with the largest `Width` and `Height`, and use that as the original image dimensions.
				$max_width  = 0;
				$max_height = 0;
				foreach ( $media->SubDocumentList as $original_sub_document ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->SubDocumentList` is defined by the SaaS API.
					if ( isset( $original_sub_document->Width, $original_sub_document->Height ) && ( $original_sub_document->Width > $max_width || $original_sub_document->Height > $max_height ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_sub_document->Width` and `$original_sub_document->Height` are defined by the SaaS API.
						$max_width  = $original_sub_document->Width; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_sub_document->Width` is defined by the SaaS API.
						$max_height = $original_sub_document->Height; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_sub_document->Height` is defined by the SaaS API.
					}
				}
				$original->Width  = $max_width; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original->Width` is used by the SaaS API, so we mimic it here.
				$original->Height = $max_height; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original->Height` is used by the SaaS API, so we mimic it here.
			}
		}

		return $original;
	}

	/**
	 * Generate an image caption from the media object.
	 *
	 * @param object $media The media object.
	 *
	 * @return string|null
	 */
	public static function generate_attachment_caption( $media ) {
		if ( ! is_object( $media ) ) {
			return null;
		}

		$caption = $media->Description; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Description` is provided by the SaaS API.

		if ( ! empty( $media->Credits ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Credits` is provided by the SaaS API.
			if ( ! empty( $caption ) ) {
				$caption = \sprintf(
					'%s (%s)',
					$caption,
					$media->Credits // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Credits` is provided by the SaaS API.
				);
			} else {
				$caption = $media->Credits; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->Credits` is provided by the SaaS API.
			}
		}

		return $caption;
	}

	/**
	 * Resolve CDN URL parameters and computed output dimensions for a requested image size.
	 *
	 * Maps WordPress image size settings to Imageshop CDN crop modes:
	 * - height=0 (width-only)  → FITWIDTH  — maintains width, derives height from aspect ratio
	 * - width=0  (height-only) → FITHEIGHT — maintains height, derives width from aspect ratio
	 * - crop=true              → ZOOM      — exact W×H, centre-crops as needed
	 * - crop=false             → NOPAD     — entire image within max bounds, no padding
	 *
	 * @param int $width           Requested width (0 = derive from height).
	 * @param int $height          Requested height (0 = derive from width).
	 * @param bool $crop           Whether hard-crop is requested.
	 * @param int $original_width  Width of the source image.
	 * @param int $original_height Height of the source image.
	 *
	 * @return array|null Array with keys query (CDN param string), width, height — or null if invalid.
	 */
	private function build_image_size_params( $width, $height, $crop, $original_width, $original_height ) {
		if ( 0 === $original_width || 0 === $original_height ) {
			return null;
		}

		$orig_ratio = $original_width / $original_height;

		if ( 0 === $height ) {
			// Width-only: FITWIDTH maintains the requested width and derives height from aspect ratio.
			$width  = min( $width, $original_width );
			$height = (int) round( $width / $orig_ratio );
			$query  = sprintf( 'w=%d_cropmode=FITWIDTH', $width );

		} elseif ( 0 === $width ) {
			// Height-only: FITHEIGHT maintains the requested height and derives width from aspect ratio.
			$height = min( $height, $original_height );
			$width  = (int) round( $height * $orig_ratio );
			$query  = sprintf( 'h=%d_cropmode=FITHEIGHT', $height );

		} elseif ( $crop ) {
			// Hard crop: ZOOM returns exactly W×H, cropping from the centre as needed.
			$width  = min( $width, $original_width );
			$height = min( $height, $original_height );
			if ( 0 === $width || 0 === $height ) {
				return null;
			}
			$query = sprintf( 'w=%d_h=%d_cropmode=ZOOM', $width, $height );

		} else {
			// Soft crop: NOPAD fits the entire image within the requested bounds without padding.
			// Compute the actual output dimensions that NOPAD will produce (binding-side logic).
			$width  = min( $width, $original_width );
			$height = min( $height, $original_height );
			if ( 0 === $width || 0 === $height ) {
				return null;
			}
			$req_ratio = $width / $height;
			if ( $req_ratio < $orig_ratio ) {
				// Original is wider relative to the box → width is the binding constraint.
				$height = (int) round( $width / $orig_ratio );
			} else {
				// Original is taller relative to the box → height is the binding constraint.
				$width = (int) round( $height * $orig_ratio );
			}
			$query = sprintf( 'w=%d_h=%d_cropmode=NOPAD', $width, $height );
		}

		return array(
			'query'  => $query,
			'width'  => $width,
			'height' => $height,
		);
	}

	/**
	 * Apply the WordPress big-image size threshold and return a scaled CDN size array.
	 *
	 * Centralises the threshold logic used by generate_imageshop_metadata(), rest_image_override(),
	 * and Search so there is a single place to maintain it.
	 *
	 * @param int $attachment_id WordPress attachment ID (used for the filter and URL generation).
	 * @param int $orig_w        Original image width in pixels.
	 * @param int $orig_h        Original image height in pixels.
	 *
	 * @return array|null Size array (source_url, width, height, file) when the image exceeds the
	 *                    threshold and a URL can be generated; null otherwise (caller should use
	 *                    original dimensions for the 'full' size).
	 */
	public function get_threshold_scaled_full_size( $attachment_id, $orig_w, $orig_h ) {
		$threshold = (int) \apply_filters(
			'big_image_size_threshold',
			2560,
			array( $orig_w, $orig_h ),
			'',
			$attachment_id
		);

		if ( ! $threshold || ( $orig_w <= $threshold && $orig_h <= $threshold ) ) {
			return null;
		}

		$scale     = $threshold / max( $orig_w, $orig_h );
		$full_size = $this->get_image_url_for_size(
			$attachment_id,
			(int) round( $orig_w * $scale ),
			(int) round( $orig_h * $scale ),
			false
		);

		return ! empty( $full_size ) ? $full_size : null;
	}

	/**
	 * Resolve the Imageshop document and original image dimensions for an attachment.
	 *
	 * @param int $attachment_id WordPress attachment ID.
	 *
	 * @return array|null Array with keys document_id, media, width, height — or null if unable to resolve.
	 */
	private function get_attachment_original_image( $attachment_id ) {
		$document_id = \get_post_meta( $attachment_id, '_imageshop_document_id', true );
		if ( empty( $document_id ) ) {
			return null;
		}

		$media = $this->get_document( $document_id );
		if ( empty( $media ) || ! isset( $media->SubDocumentList ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->SubDocumentList` is provided by the SaaS API.
			// Throttle here too: the srcset filters resolve sizes without going through generate_imageshop_metadata().
			$this->mark_attachment_unresolved( $attachment_id );

			return null;
		}

		$original_image = self::get_document_original_file( $media );
		if ( empty( $original_image ) ) {
			return null;
		}

		if ( 0 === $original_image->Width || 0 === $original_image->Height ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` and `$original_image->Height` are provided by the SaaS API.
			$dimensions             = $this->get_original_dimensions( ( $media->InterfaceList ?? array() ), $original_image ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->InterfaceList` is provided by the SaaS API.
			$original_image->Width  = $dimensions['width']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` is provided by the SaaS API.
			$original_image->Height = $dimensions['height']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Height` is provided by the SaaS API.
		}

		return array(
			'document_id' => $document_id,
			'media'       => $media,
			'width'       => (int) $original_image->Width, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Width` is provided by the SaaS API.
			'height'      => (int) $original_image->Height, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$original_image->Height` is provided by the SaaS API.
		);
	}

	/**
	 * Generate an on-demand CDN URL for a specific image size.
	 *
	 * Retrieves the original image permalink once (caching it in post meta) and appends
	 * CDN size/crop parameters for cloud-based on-demand resizing.
	 *
	 * @param int  $attachment_id WordPress attachment ID.
	 * @param int  $width         Requested width in pixels (0 = derive from height).
	 * @param int  $height        Requested height in pixels (0 = derive from width).
	 * @param bool $crop          Whether the image should be hard-cropped to exact dimensions.
	 *
	 * @return array|null Array with keys source_url, width, height, file — or null if unable to generate.
	 */
	public function get_image_url_for_size( $attachment_id, $width, $height, $crop = false ) {
		if ( 0 === (int) $width && 0 === (int) $height ) {
			return null;
		}

		$original_image = $this->get_attachment_original_image( $attachment_id );
		if ( null === $original_image ) {
			return null;
		}

		$document_id = $original_image['document_id'];
		$media       = $original_image['media'];

		$size_params = $this->build_image_size_params(
			(int) $width,
			(int) $height,
			(bool) $crop,
			$original_image['width'],
			$original_image['height']
		);
		if ( null === $size_params ) {
			return null;
		}

		$base_url = $this->get_original_permalink_for_attachment( $attachment_id, $document_id );
		if ( empty( $base_url ) ) {
			return null;
		}

		$filename = $this->get_attachment_filename( $attachment_id, $media->FileName ?? null, $media->Name ?? null ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- `$media->FileName` and `$media->Name` are provided by the SaaS API.

		return array(
			'source_url' => sprintf( '%s__%s/%s', $base_url, $size_params['query'], $filename ),
			'width'      => $size_params['width'],
			'height'     => $size_params['height'],
			'file'       => $filename,
		);
	}

	/**
	 * @deprecated Use get_image_url_for_size() instead.
	 *
	 * Kept for backward compatibility with external callers. Delegates to get_image_url_for_size()
	 * by resolving the attachment ID from the given document ID.
	 */
	public function get_permalink_for_size( $document_id, $filename, $width, $height, $crop = false, $is_not_image_media = false ) {
		$attachments = \get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => '_imageshop_document_id',
				'meta_value'     => $document_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);

		if ( empty( $attachments ) ) {
			return null;
		}

		return $this->get_image_url_for_size( (int) reset( $attachments ), $width, $height, $crop );
	}

	private function get_attachment_filename( $attach_id, $filename = null, $title = null ) {
		if ( empty( $filename ) ) {
			$filename = \get_post_field( 'post_name', $attach_id );
			$filename = basename( $filename );
		}

		// Determine the mime type and extension from the actual (Imageshop-provided) filename.
		$file_type = \wp_check_filetype( $filename );
		$file_ext  = \pathinfo( $filename, PATHINFO_EXTENSION );

		/*
		 * Prefer a human friendly title over the raw Imageshop filename, when one is set,
		 * as titles are usually more descriptive and readable than the source filename.
		 */
		if ( ! empty( $title ) ) {
			$filename = $title;
		} else {
			$filename = \pathinfo( $filename, PATHINFO_FILENAME );
		}

		/*
		 * Trim long filenames.
		 *
		 * Very long URLs may hit limitations of what webservers allow to process,
		 * we therefore enforce a max limit (by word) on the filename.
		 */
		$filename = $this->truncate_filename_by_words( $filename, '/[\s_]+/' );
		$filename = $this->truncate_filename_by_words( $filename, '/-+/' );

		// We sanitize the remaining filename to remove characters which some browsers or locales may not support properly.
		$filename = \sanitize_title( \str_replace( '_', ' ', $filename ) );

		if ( ! empty( $file_type['type'] ) && is_string( $file_type['type'] ) && stristr( $file_type['type'], 'image/' ) !== false && stristr( $file_type['type'], 'svg+xml' ) === false ) {
			// Set the file extension for the file, this is always `.jpg` for images, unless webp support is enabled.
			$use_webp = \get_option( 'imageshop_webp_support', 'yes' );
			if ( 'yes' === $use_webp ) {
				$file_ext = '.webp';
			} else {
				$file_ext = '.jpg';
			}
		}

		if ( empty( $file_ext ) && ! empty( $file_type['ext'] ) ) {
			$file_ext = '.' . $file_type['ext'];
		}

		// Return a properly formatted filename, with sanitized name and correct extension.
		return $filename . ( '.' !== substr( $file_ext, 0, 1 ) ? '.' : '' ) . $file_ext;
	}

	private function truncate_filename_by_words( $value, $delimiter_pattern ) {
		if ( strlen( $value ) <= $this->max_filename_length ) {
			return $value;
		}

		$parts = preg_split( $delimiter_pattern, $value, -1, PREG_SPLIT_NO_EMPTY );

		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return $value;
		}

		$kept = array();

		foreach ( $parts as $part ) {
			$candidate = implode( ' ', array_merge( $kept, array( $part ) ) );

			if ( strlen( $candidate ) > $this->max_filename_length ) {
				break;
			}

			$kept[] = $part;
		}

		return ! empty( $kept ) ? implode( ' ', $kept ) : $value;
	}

	/**
	 * Filter the media HTML markup sent ot the editor.
	 *
	 * @param string $html HTML markup for a media item sent to the editor.
	 * @param int    $id   The first key from the $_POST['send'] data.
	 *
	 * @return string
	 */
	public function media_send_to_editor( $html, $id ) {
		$media_details = \get_post_meta( $id, '_imageshop_media_sizes', true );
		$document_id   = \get_post_meta( $id, '_imageshop_document_id', true );

		if ( empty( $media_details ) && $document_id ) {
			$att           = Attachment::get_instance();
			$media_details = $att->generate_imageshop_metadata( \get_post( $id ) );

		}
		if ( isset( $media_details['sizes']['original'] ) ) {
			$data = $media_details['sizes']['original'];
			$html = '<img src="' . $data['source_url'] . '" alt="" width="' . $data['width'] . '" height="' . $data['height'] . '" class="alignnone size-medium wp-image-3512" />';
		}

		return $html;
	}

	/**
	 * Filter the attachment URL.
	 *
	 * The URL to an attachment may be called directly at various points in the process, so filter it as well.
	 *
	 * Prefers the `full` size (scaled to WordPress' `big_image_size_threshold`, 2560px by
	 * default) over `original` (the true, unscaled source image), matching how
	 * `wp_get_attachment_url()` behaves for a regular local upload: the "attached file" it
	 * returns there is already the threshold-scaled version, not the raw upload. Code that
	 * calls `wp_get_attachment_url()` - core's block-editor image-crop REST endpoint among
	 * them - expects that size, not the full-resolution original, and downloading the wrong
	 * one is a needless multi-megabyte fetch.
	 *
	 * @param string $url     The URL to the full sized image.
	 * @param int    $post_id The ID for the attachment post.
	 * @return string
	 */
	public function attachment_url( $url, $post_id ) {
		if ( ! $this->should_override_media( $post_id ) ) {
			return $url;
		}

		$media_meta  = \get_post_meta( $post_id, '_imageshop_media_sizes', true );
		$document_id = \get_post_meta( $post_id, '_imageshop_document_id', true );

		// Don't override if there is no Imageshop ID assocaition.
		if ( ! $document_id ) {
			return $url;
		}

		if ( ! empty( $media_meta['sizes']['full']['source_url'] ) ) {
			return self::apply_cdn_domain( $media_meta['sizes']['full']['source_url'] );
		}

		if ( ! isset( $media_meta['sizes']['original'] ) ) {
			return $url;
		}

		return self::apply_cdn_domain( $media_meta['sizes']['original']['source_url'] );
	}

	/**
	 * Replace the default Imageshop CDN host with the configured custom CDN domain.
	 *
	 * URLs are always stored using the default host, and swapped at output time, so that
	 * changing the CDN domain never requires stored data to be flushed or rewritten.
	 *
	 * @param string|mixed $content A URL, or markup containing URLs.
	 *
	 * @return string|mixed
	 */
	public static function apply_cdn_domain( $content ) {
		if ( ! \is_string( $content ) || '' === $content ) {
			return $content;
		}

		$cdn_domain = \untrailingslashit( (string) Settings::get( 'cdn_domain' ) );

		if ( empty( $cdn_domain ) || REST_Controller::IMAGESHOP_CDN_PREFIX === $cdn_domain ) {
			return $content;
		}

		return \str_replace(
			\trailingslashit( REST_Controller::IMAGESHOP_CDN_PREFIX ),
			\trailingslashit( $cdn_domain ),
			$content
		);
	}

	/**
	 * Filter out the `srcset` data for SVG images to prevent unnecessary requests and image manipulations.
	 *
	 * @param array|mixed $image_meta The image metadata.
	 * @param array|mixed $size_array The size array.
	 * @param string      $image_src  The image source URL.
	 *
	 * @return array
	 */
	public function disable_srcset_for_svg( $image_meta, $size_array, string $image_src ) {
		if ( ! is_array( $image_meta ) || empty( $image_meta ) || strtolower( substr( $image_src, -4 ) ) === '.svg' ) {
			$image_meta['sizes'] = array();
		}

		return $image_meta;
	}
}
