/**
 * Implement filters to the media library screen.
 *
 * Courtesy of Daniel Bachhuber (danielbachhuber.com)
 */

(function(){
	let ImageshopMimeTypeFilters = wp.media.view.AttachmentFilters.extend({
		id: 'imageshop-media-library-mime-type',

		createFilters: function() {
			var filters = {};

			filters.all = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.all : 'All media types' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					post_mime_type: 'all'
				},
				priority: 10
			}

			filters.audio = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.audio : 'Audio' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					post_mime_type: 'audio'
				},
				priority: 10
			}
			filters.document = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.documents : 'Documents' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					post_mime_type: 'document'
				},
				priority: 10
			}
			filters.image = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.images : 'Images' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					post_mime_type: 'image_only'
				},
				priority: 10
			}
			filters.vector = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.vectors : 'Vector graphics' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					post_mime_type: 'vector'
				},
				priority: 10
			}
			filters.video = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.videos : 'Videos' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					post_mime_type: 'video'
				},
				priority: 10
			}

			this.filters = filters;
		}
	})

	/**
	 * Extend and override wp.media.view.AttachmentsBrowser to include our new filter
	 */
	let AttachmentsBrowser = wp.media.view.AttachmentsBrowser;
	wp.media.view.AttachmentsBrowser = wp.media.view.AttachmentsBrowser.extend({
		createToolbar: function() {
			// Make sure to load the original toolbar
			AttachmentsBrowser.prototype.createToolbar.call( this );

			this.toolbar.set( 'ImageshopMimeTypeFiltersLabel', new wp.media.view.Label({
				value: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.mime_type.label : 'Media library source origin' ),
				attributes: {
					'for': 'imageshop-media-library-mime-type'
				},
				priority: -75
			}).render() );
			this.toolbar.set( 'ImageshopMimeTypeFilters', new ImageshopMimeTypeFilters({
				controller: this.controller,
				model:      this.collection.props,
				priority: -75
			}).render() );
		}
	});

	/**
	 * Use the Imageshop preview thumbnail in the media library's attachment details modal.
	 *
	 * Core previews `sizes.full` (older versions `sizes.large` first), which for Imageshop media can
	 * be a very large rendition. Both are pointed at the thumbnail, but only in the template data and
	 * never in the attachment model, so the thumbnail URL can never be picked up as an image size
	 * elsewhere. The template only reads these sizes for the preview image.
	 */
	const TwoColumn = wp.media.view.Attachment.Details.TwoColumn;
	const twoColumnTemplate = TwoColumn.prototype.template;
	TwoColumn.prototype.template = function ( data ) {
		if ( data && 'image' === data.type && data.imageshopPreview ) {
			const preview = { url: data.imageshopPreview };

			data = {
				...data,
				sizes: {
					...data.sizes,
					full: preview,
					large: preview,
				},
			};
		}

		return twoColumnTemplate.call( this, data );
	};
})();
