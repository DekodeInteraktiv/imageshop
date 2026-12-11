<?php

namespace Imageshop\WordPress\Compatibility;

if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Compatibility layer for Advanced Custom Fields.
 *
 * ACF only enforces a field's allowed file types when it can derive an extension from the
 * attachment file name, which Imageshop attachments do not expose, so it is enforced here by
 * mime type instead.
 */
class AdvancedCustomFields {

	/**
	 * ACF field types that select attachments.
	 *
	 * @var string[]
	 */
	private $media_field_types = array( 'image', 'gallery', 'file' );

	/**
	 * Initialize the ACF compatibility layer
	 */
	public function __construct() {
		foreach ( $this->media_field_types as $field_type ) {
			\add_filter( 'acf/validate_attachment/type=' . $field_type, array( $this, 'validate_allowed_file_types' ), 10, 4 );
		}
	}

	/**
	 * Enforce a field's "Allowed file types" setting for Imageshop attachments.
	 *
	 * ACF derives the file type from the extension of the attachment file name, which is empty
	 * for Imageshop attachments, so its own check is skipped. Compare mime types instead.
	 *
	 * @param array $errors     Validation errors.
	 * @param array $file       Normalized file data.
	 * @param array $attachment Attachment data for the current context.
	 * @param array $field      The field array.
	 *
	 * @return array
	 */
	public function validate_allowed_file_types( $errors, $file, $attachment, $field ) {
		$attachment_id = (int) \acf_maybe_get( $attachment, 'id', 0 );

		if ( ! empty( $file['type'] ) || ! $attachment_id || ! \get_post_meta( $attachment_id, '_imageshop_document_id', true ) ) {
			return $errors;
		}

		$extensions = \array_filter( \explode( ',', \str_replace( array( ' ', '.' ), '', \strtolower( (string) \acf_maybe_get( $field, 'mime_types', '' ) ) ) ) );

		if ( empty( $extensions ) ) {
			return $errors;
		}

		$allowed_mimes = array();
		foreach ( $extensions as $extension ) {
			$allowed_mimes[] = \wp_check_filetype( 'file.' . $extension )['type'];
		}

		if ( ! \in_array( \get_post_mime_type( $attachment_id ), $allowed_mimes, true ) ) {
			/* translators: %s: Comma-separated list of allowed file extensions. */
			$errors['mime_types'] = \sprintf( \__( 'File type must be %s.', 'imageshop-dam-connector' ), \implode( ', ', $extensions ) );
		}

		return $errors;
	}
}
