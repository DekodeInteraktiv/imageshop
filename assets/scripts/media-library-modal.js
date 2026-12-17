/**
 * Implement filters to the media library modal.
 *
 * Courtesy of Daniel Bachhuber (danielbachhuber.com)
 */

(function(){
	let ImageshopOriginFilters = wp.media.view.AttachmentFilters.extend({
		id: 'imageshop-media-library-origin',

		createFilters: function() {
			var filters = {};

			filters.all = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.origins.imageshop : 'Search Imageshop' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					imageshop_origin: 'imageshop'
				},
				priority: 10
			}

			filters.wp = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.origins.wordpress : 'Search WordPress library' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					imageshop_origin: 'wordpress'
				},
				priority: 10
			}

			this.filters = filters;
		}
	})

	/**
	 * Create a new MediaLibraryTaxonomyFilter we later will instantiate
	 */
	let ImageshopInterfaceFilters = wp.media.view.AttachmentFilters.extend({
		id: 'imageshop-media-library-interface',

		select: function() {
			var current = this.model.get( 'imageshop_interface' );
			var value = 'all';

			_.find( this.filters, function( filter, id ) {
				// eslint-disable-next-line eqeqeq
				if ( filter.props && filter.props.imageshop_interface != null && current == filter.props.imageshop_interface ) {
					value = id;
					return true;
				}
			} );

			this.$el.val( value );
		},

		createFilters: function() {
			var filters = {};
			// Formats the 'terms' we've included via wp_localize_script()
			_.each( ImageshopMediaLibrary.interfaces || [], function( value, index ) {
				if ( value.Id && value.Name ) {
					filters[ value.Id ] = {
						text: value.Name,
						props: {
							// Change this: key needs to be the WP_Query var for the taxonomy
							imageshop_interface: value.Id,
							dataTest: 'nope',
						},
						selected: ( ImageshopMediaLibrary.default_interface.toString() === value.Id.toString() ),
					};
				}
			});
			filters.all = {
				// Change this: use whatever default label you'd like
				text:  ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.interfaces.all : 'All interfaces' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					imageshop_interface: '0'
				},
				priority: 10
			};
			this.filters = filters;
		}
	});

	let ImageshopPostsPerPageFilter = wp.media.view.AttachmentFilters.extend({
		id: 'imageshop-posts-per-page',

		createFilters: function() {
			var filters = {};

			filters.all = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.pagination.all : '25 results per page' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					posts_per_page: 25
				},
				priority: 10
			};
			this.filters = filters;
		}
	});

	let ImageshopLanguageFilter = wp.media.view.AttachmentFilters.extend({
		id: 'imageshop-media-library-language',

		createFilters: function() {
			var filters = {};
			var defaultFilter = {
				slug: '',
				language: {
					label: ''
				}
			};

			if ( ImageshopMediaLibrary.languages ) {
				for ( const[ slug, language ] of Object.entries( ImageshopMediaLibrary.languages ) ) {
					if ( language.default ) {
						defaultFilter = {
							slug,
							language,
						};
					}

					filters[ slug ] = {
						text: language.label,
						props: {
							imageshop_language: slug,
						}
					};
				}
			}
			filters.all = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.language.all : 'Language' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					imageshop_language: ''
				},
				priority: 10
			};
			this.filters = filters;
		}
	})

	let ImageshopCategoryFilters = wp.media.view.AttachmentFilters.extend({
		id: 'imageshop-media-library-category',

		createFilters: function() {
			var filters = {};
			var incremental = 0;

			if ( ImageshopMediaLibrary.categories ) {
				ImageshopMediaLibrary.categories.map( ( category ) => {
					incremental++;
					filters[ incremental ] = {
						text: category.name,
						props: {
							// Change this: key needs to be the WP_Query var for the taxonomy
							imageshop_category: category.id,
						}
					};

					if ( category.categoryroots ) {
						category.categoryroots.forEach( ( child ) => {
							incremental++;
							filters[ incremental ] = {
								text: ' - ' + child.Root.CategoryName,
								props: {
									// Change this: key needs to be the WP_Query var for the taxonomy
									imageshop_category: child.Root.CategoryID,
								}
							};
						} );
					}
				} );
			}
			filters.all = {
				// Change this: use whatever default label you'd like
				text: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.categories.all : 'All categories' ),
				props: {
					// Change this: key needs to be the WP_Query var for the taxonomy
					imageshop_category: ''
				},
				priority: 10
			};
			this.filters = filters;
		}
	});

	/**
	 * Wrapper that visually groups related filters, such as interfaces and their categories.
	 */
	let ImageshopFilterGroup = wp.media.View.extend({
		className: 'imageshop-filter-group',
	});

	/**
	 * Extend and override wp.media.view.AttachmentsBrowser to include our new filter
	 */
	let AttachmentsBrowser = wp.media.view.AttachmentsBrowser;
	wp.media.view.AttachmentsBrowser = wp.media.view.AttachmentsBrowser.extend({
		initialize: function() {
			this.collection.props.set( {
				posts_per_page: 25,
				imageshop_interface: ImageshopMediaLibrary.default_interface,
			}, { silent: true } );
			AttachmentsBrowser.prototype.initialize.call( this );
		},
		createToolbar: function() {
			// Make sure to load the original toolbar
			AttachmentsBrowser.prototype.createToolbar.call( this );

			this.toolbar.set( 'ImageshopOriginFiltersLabel', new wp.media.view.Label({
				value: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.origins.label : 'Media library source origin' ),
				attributes: {
					'for': 'imageshop-media-library-origin'
				},
				priority: -75
			}).render() );
			this.toolbar.set( 'ImageshopOriginFilters', new ImageshopOriginFilters({
				controller: this.controller,
				model:      this.collection.props,
				priority: -75
			}).render() );

			// Only offer an interface selector when the API key exposes more than one interface.
			const hasMultipleInterfaces = ( ImageshopMediaLibrary.interfaces || [] ).length > 1;

			// Filters that only apply to Imageshop searches, disabled while searching the WordPress library.
			const imageshopOnlyViews = [];
			const isImageshopOrigin = () => 'wordpress' !== this.collection.props.get( 'imageshop_origin' );
			const syncImageshopOnlyViews = () => {
				const disabled = ! isImageshopOrigin();

				imageshopOnlyViews.forEach( ( view ) => {
					view.$el.toggleClass( 'imageshop-filter-disabled', disabled );

					if ( 'SELECT' === view.el.tagName ) {
						view.el.disabled = disabled;
					}
				} );
			};

			const categoryLabel = new wp.media.view.Label({
				value: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.categories.label : 'Imageshop Category' ),
				attributes: {
					'for': 'imageshop-media-library-category'
				},
				priority: -75
			}).render();
			let categoryFilter = new ImageshopCategoryFilters({
				controller: this.controller,
				model:      this.collection.props,
				priority: -75
			}).render();

			if ( hasMultipleInterfaces ) {
				// Categories depend on the selected interface, so keep the two together in one visual group.
				const filterGroup = new ImageshopFilterGroup({
					controller: this.controller,
					priority: -75
				});
				const interfaceFilter = new ImageshopInterfaceFilters({
					controller: this.controller,
					model:      this.collection.props,
					priority: -75
				}).render();

				const interfaceLabel = new wp.media.view.Label({
					value: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.interfaces.label : 'Imageshop Interface' ),
					attributes: {
						'for': 'imageshop-media-library-interface'
					},
					priority: -75
				}).render();

				filterGroup.views.add( [
					interfaceLabel,
					interfaceFilter,
					categoryLabel,
					categoryFilter,
				] );
				imageshopOnlyViews.push( filterGroup, interfaceLabel, interfaceFilter, categoryLabel, categoryFilter );

				this.toolbar.set( 'ImageshopInterfaceCategoryGroup', filterGroup );

				interfaceFilter.$el.on( 'change', () => {
					this.collection.props.set( { imageshop_category: '' } );

					wp.apiFetch( {
						path: '/imageshop/v1/categories/' + interfaceFilter.el.value,
						method: 'GET'
					} ).then( ( response ) => {
						ImageshopMediaLibrary.categories = response;

						// Replace the category selector in place, so it stays inside the group.
						filterGroup.views.unset( categoryFilter );
						imageshopOnlyViews.splice( imageshopOnlyViews.indexOf( categoryFilter ), 1 );

						categoryFilter = new ImageshopCategoryFilters({
							controller: this.controller,
							model:      this.collection.props,
							priority: -75
						}).render();
						filterGroup.views.add( categoryFilter );
						imageshopOnlyViews.push( categoryFilter );
						syncImageshopOnlyViews();
					} );
				} );
			} else {
				this.toolbar.set( 'ImageshopCategoryFiltersLabel', categoryLabel );
				this.toolbar.set( 'ImageshopCategoryFilters', categoryFilter );
				imageshopOnlyViews.push( categoryLabel, categoryFilter );
			}

			const languageLabel = new wp.media.view.Label({
				value: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.language.label : 'Imageshop Language' ),
				attributes: {
					'for': 'imageshop-media-library-language'
				},
				priority: -75
			}).render();
			const languageFilter = new ImageshopLanguageFilter({
				controller: this.controller,
				model: this.collection.props,
				priority: -75
			}).render();

			this.toolbar.set( 'ImageshopLanguageFilterLabel', languageLabel );
			this.toolbar.set( 'ImageshopLanguageFilter', languageFilter );
			imageshopOnlyViews.push( languageLabel, languageFilter );

			this.listenTo( this.collection.props, 'change:imageshop_origin', syncImageshopOnlyViews );
			syncImageshopOnlyViews();

			this.toolbar.set( 'ImageshopPostsPerPageFilterLabel', new wp.media.view.Label({
				value: ( ImageshopMediaLibrary.labels ? ImageshopMediaLibrary.labels.pagination.label : 'Results per page' ),
				attributes: {
					'for': 'imageshop-posts-per-page'
				},
				priority: -75
			}).render() );
			this.toolbar.set( 'ImageshopPostsPerPageFilter', new ImageshopPostsPerPageFilter({
				controller: this.controller,
				model:      this.collection.props,
				priority: -75
			}).render() );
		}
	});
})();

/* global ImageshopMediaLibrary, _ */

/**
 * Prepare Imageshop media before it is inserted.
 *
 * Imageshop URLs only work once confirmed, so unconfirmed media is registered when a
 * selection button (Select, Insert, etc.) is clicked, never while browsing.
 */
( function () {
	if (
		! window.wp ||
		! wp.media ||
		! wp.media.view ||
		! wp.apiFetch ||
		! window.ImageshopMediaLibrary
	) {
		return;
	}

	const labels = ImageshopMediaLibrary.labels.prepare;

	const getSelection = function ( view ) {
		const state =
			view.controller && view.controller.state && view.controller.state();
		const selection = state && state.get( 'selection' );

		return selection && selection.models ? selection.models : null;
	};

	const getPending = function ( view ) {
		const models = getSelection( view );

		return models
			? models.filter( ( model ) => model.get( 'imageshopPending' ) )
			: null;
	};

	/*
	 * Imageshop generates each image size the first time it is requested, which for large
	 * originals takes several seconds. When a selection button is clicked, request the size
	 * that will be inserted and keep the modal open until it has loaded, so the editor does
	 * not show an empty image after the modal closes. Never request sizes while browsing.
	 */
	const WARM_TIMEOUT = 10000;
	const warmed = {};

	const isImageshopImage = ( model ) =>
		model.has( 'imageshopPending' ) && 'image' === model.get( 'type' );

	const getInsertUrl = function ( model ) {
		const sizes = model.get( 'sizes' ) || {};
		let size = 'large';

		if ( wp.data && wp.data.select( 'core/block-editor' ) ) {
			const settings = wp.data.select( 'core/block-editor' ).getSettings();

			if ( settings && settings.imageDefaultSize ) {
				size = settings.imageDefaultSize;
			}
		}

		return ( sizes[ size ] || sizes.full || {} ).url || model.get( 'url' );
	};

	// Never request unconfirmed media, its URLs do not work until it is prepared.
	const warm = function ( model ) {
		if ( ! isImageshopImage( model ) || model.get( 'imageshopPending' ) ) {
			return null;
		}

		const url = getInsertUrl( model );

		if ( ! url ) {
			return null;
		}

		if ( ! warmed[ url ] ) {
			warmed[ url ] = { done: false };
			warmed[ url ].promise = new Promise( ( resolve ) => {
				const image = new window.Image();

				image.onload = image.onerror = () => {
					warmed[ url ].done = true;
					resolve();
				};
				image.src = url;
			} );
		}

		return warmed[ url ];
	};

	const isWarm = function ( model ) {
		const entry = warm( model );

		return ! entry || entry.done;
	};

	const waitForWarm = function ( models ) {
		const loading = models.filter( ( model ) => ! isWarm( model ) );

		if ( ! loading.length ) {
			return Promise.resolve();
		}

		loading.forEach( ( model ) => model.set( 'imageshopPreparing', true ) );

		return Promise.race( [
			Promise.all( loading.map( ( model ) => warm( model ).promise ) ),
			new Promise( ( resolve ) => setTimeout( resolve, WARM_TIMEOUT ) ),
		] ).then( () =>
			loading.forEach( ( model ) =>
				model.set( 'imageshopPreparing', false )
			)
		);
	};

	const prepare = function ( models ) {
		models.forEach( ( model ) =>
			model.set( { imageshopPreparing: true, imageshopError: null } )
		);
		if ( wp.a11y && wp.a11y.speak ) {
			wp.a11y.speak( labels.preparing );
		}

		return Promise.all(
			_.chunk( models, 50 ).map( ( chunk ) =>
				wp
					.apiFetch( {
						path: '/imageshop/v1/attachments/prepare',
						method: 'POST',
						data: {
							ids: chunk.map( ( model ) => model.get( 'id' ) ),
						},
					} )
					.then( ( response ) => {
						const items = ( response && response.items ) || {};

						chunk.forEach( ( model ) => {
							const item = items[ model.get( 'id' ) ];

							model.set(
								item && item.success
									? Object.assign( {}, item.attachment, {
											imageshopPending: false,
											imageshopPreparing: false,
											imageshopError: null,
										} )
									: {
											imageshopPreparing: false,
											imageshopError:
												( item && item.message ) ||
												labels.failed,
										}
							);
						} );
					} )
					.catch( ( error ) =>
						chunk.forEach( ( model ) =>
							model.set( {
								imageshopPreparing: false,
								imageshopError:
									( error && error.message ) || labels.failed,
							} )
						)
					)
			)
		).then( () => {
			const prepared = models.every(
				( model ) => ! model.get( 'imageshopPending' )
			);

			if ( ! prepared ) {
				// eslint-disable-next-line no-alert
				window.alert(
					[ labels.failed ]
						.concat(
							_.uniq(
								models
									.map( ( model ) =>
										model.get( 'imageshopError' )
									)
									.filter( Boolean )
							)
						)
						.join( '\n\n' )
				);
			}

			return prepared;
		} );
	};

	const Button = wp.media.view.Button;
	const buttonClick = Button.prototype.click;

	Button.prototype.click = function ( event ) {
		const requiresSelection =
			this.options.requires && this.options.requires.selection;
		const selected = ( requiresSelection && getSelection( this ) ) || [];
		const pending = selected.filter( ( model ) =>
			model.get( 'imageshopPending' )
		);
		const images = selected.filter( isImageshopImage );

		if (
			this.model.get( 'disabled' ) ||
			( ! pending.length && images.every( isWarm ) )
		) {
			return buttonClick.apply( this, arguments );
		}

		event.preventDefault();

		( pending.length ? prepare( pending ) : Promise.resolve( true ) )
			.then( ( prepared ) =>
				prepared ? waitForWarm( images ).then( () => true ) : false
			)
			.then( ( prepared ) => {
				// The modal may have been closed while waiting.
				if ( prepared && this.$el.is( ':visible' ) ) {
					buttonClick.call( this, event );
				}
			} );
	};

	const Toolbar = wp.media.view.Toolbar;
	const toolbarInitialize = Toolbar.prototype.initialize;
	const toolbarRefresh = Toolbar.prototype.refresh;

	Toolbar.prototype.initialize = function () {
		toolbarInitialize.apply( this, arguments );

		if ( this.selection ) {
			this.selection.on(
				'change:imageshopPreparing',
				this.refresh,
				this
			);
		}
	};

	Toolbar.prototype.refresh = function () {
		toolbarRefresh.apply( this, arguments );

		const preparing = ( getSelection( this ) || [] ).some( ( model ) =>
			model.get( 'imageshopPreparing' )
		);

		// Show progress in the selection buttons, and restore their text afterwards.
		_.each( this._views, ( button ) => {
			if (
				! button.model ||
				! button.options ||
				! button.options.requires ||
				! button.options.requires.selection
			) {
				return;
			}

			if ( preparing ) {
				button.imageshopText =
					button.imageshopText || button.model.get( 'text' );
				button.model.set( { disabled: true, text: labels.preparing } );
			} else if ( button.imageshopText ) {
				button.model.set( 'text', button.imageshopText );
				delete button.imageshopText;
			}
		} );
	};
} )();
jQuery( document ).ready( function( $ ) {
	$( document ).on( 'click', '.imageshop-edit-cancel', function( event ) {
		event.preventDefault();

		$( '.imageshop-edit-form' ).hide();
		$( '.imageshop-edit-form-feedback' ).hide();
		$( '.imageshop-edit-toggle-visibility' )
			.prev( '.links-separator' )
			.addBack()
			.show();
	} );
	$( document ).on( 'click', '.imageshop-edit-toggle-visibility', function( event ) {
		event.preventDefault();

		$( '.imageshop-edit-form' ).show();
		$( '.imageshop-edit-toggle-visibility' )
			.prev( '.links-separator' )
			.addBack()
			.hide();
	} );
	$( document ).on( 'click', '.imageshop_perform_edit', function( event ) {
		event.preventDefault();

		const form = $( this ).closest( 'form' )[0];
		const data = new FormData( form );
		const editorFormFeedback = $( '.imageshop-edit-form-feedback' );

		editorFormFeedback.hide();

		$.ajax( {
			type: 'POST',
			url: ImageshopMediaLibrary.rest_url.update_metadata,
			data: data,
			processData: false,
			contentType: false,
			dataType: 'json'
		} )
			.done( function ( response ) {
				$( '#attachment-details-alt-text' ).val( response.alt );
				$( '#attachment-details-two-column-alt-text' ).val( response.alt );
				$( '#attachment-details-title' ).val( response.title );
				$( '#attachment-details-two-column-title' ).val( response.title );
				$( '#attachment-details-caption' ).val ( response.caption );
				$( '#attachment-details-two-column-caption' ).val ( response.caption );
				$( '#attachment-details-description' ).val( response.description );
				$( '#attachment-details-two-column-description' ).val( response.description );
			} )
			.fail( function ( response ) {
				editorFormFeedback.show().text( response.responseJSON.message );
			} );
	} );

	$( document ).on( 'click', '.imageshop-flush-cache', function( event ) {
		event.preventDefault();

		const feedbackWrapper = $( '.imageshop-ajax-generic-feedback' );

		// Clear existing AJAX feedbacks and states.
		feedbackWrapper
			.removeClass( 'notice-error' )
			.removeClass( 'notice-success' )
			.removeClass( 'notice-warning' )
			.hide();

		$.ajax( {
			type: 'POST',
			url: ImageshopMediaLibrary.rest_url.flush_cache,
			data: {
				_wpnonce: ImageshopMediaLibrary.nonce.rest,
				edit_nonce: $( this ).data( 'flush-nonce' ),
				id: $( this ).data( 'imageshop-id' )
			},
			dataType: 'json'
		} )
			.done( function ( response ) {
				feedbackWrapper.addClass( 'notice-success' ).text( response.message ).show();
			} )
			.fail( function ( response ) {
				console.log( response );
				feedbackWrapper.addClass( 'notice-error' ).text( response.responseJSON.message ).show();
			} );
	} );

	$( document ).on( 'click', '.imageshop-check-link', function( event ) {
		event.preventDefault();

		const button = $( this );
		const feedbackWrapper = $( '.imageshop-ajax-generic-feedback' );

		feedbackWrapper
			.removeClass( 'notice-error' )
			.removeClass( 'notice-success' )
			.removeClass( 'notice-warning' )
			.hide();

		button.prop( 'disabled', true );

		$.ajax( {
			type: 'POST',
			url: ImageshopMediaLibrary.rest_url.check_link,
			data: {
				_wpnonce: ImageshopMediaLibrary.nonce.rest,
				id: button.data( 'imageshop-id' )
			},
			dataType: 'json'
		} )
			.done( function ( response ) {
				feedbackWrapper.addClass( 'notice-success' ).text( response.message ).show();
			} )
			.fail( function ( response ) {
				feedbackWrapper.addClass( 'notice-error' ).text( response.responseJSON ? response.responseJSON.message : response.statusText ).show();
			} )
			.always( function () {
				button.prop( 'disabled', false );
			} );
	} );
} );
