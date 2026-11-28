import {
	getState,
	subscribe,
	loadCollections,
	setActiveCollection,
	setSelectedIds,
	addItemsToCollection,
	removeItemsFromCollection,
} from '../api/collections';

let activeBrowser = null;

export function applyCollectionFilterToBrowser( collectionId ) {
	if ( ! activeBrowser || ! activeBrowser.collection ) {
		return;
	}
	activeBrowser.collection.props.set( {
		wpmc_collection: collectionId || undefined,
	} );
}

export function refreshActiveBrowser() {
	if ( activeBrowser && activeBrowser.collection ) {
		activeBrowser.collection.more();
		if ( typeof activeBrowser.collection.reset === 'function' ) {
			activeBrowser.collection.props.set( {
				_wpmc_refresh: Date.now(),
			} );
		}
	}
}

export function initWpMediaBridge() {
	const wpMedia = window.wp?.media;
	if ( ! wpMedia?.view?.AttachmentsBrowser ) {
		return;
	}

	const CollectionFilterControl = wpMedia.View.extend( {
		tagName: 'select',
		className: 'attachment-filters wpmc-modal-collection-filter',
		attributes: {
			'aria-label': 'Filter by collection',
		},

		events: {
			change: 'onChange',
		},

		initialize() {
			this.unsubscribe = subscribe( () => this.render() );
			this.listenTo( this.model, 'change:wpmc_collection', this.syncFromModel );
			if ( ! getState().collections.length ) {
				loadCollections();
			}
		},

		remove() {
			if ( this.unsubscribe ) {
				this.unsubscribe();
			}
			wpMedia.View.prototype.remove.apply( this, arguments );
		},

		render() {
			const { collections } = getState();
			const current = this.model.get( 'wpmc_collection' ) || '';

			this.$el.empty();
			this.$el.append( '<option value="">All Collections</option>' );
			this.$el.append(
				`<option value="unassigned"${ current === 'unassigned' ? ' selected' : '' }>Uncategorized</option>`
			);

			collections.forEach( ( col ) => {
				const selected = String( current ) === String( col.id ) ? ' selected' : '';
				const option = document.createElement( 'option' );
				option.value = String( col.id );
				const prefix = col.collection_type === 'smart' ? '⚡ ' : '';
				option.textContent = `${ prefix }${ col.name } (${ col.count })`;
				if ( selected ) {
					option.selected = true;
				}
				this.$el.append( option );
			} );

			return this;
		},

		syncFromModel() {
			const val = this.model.get( 'wpmc_collection' ) || '';
			this.$el.val( val );
		},

		onChange() {
			const val = this.$el.val() || '';
			if ( val ) {
				this.model.set( { wpmc_collection: val } );
			} else {
				this.model.unset( 'wpmc_collection' );
			}
			if ( window.wpmcData?.isMediaLibrary ) {
				setActiveCollection( val );
			}
		},
	} );

	const OriginalBrowser = wpMedia.view.AttachmentsBrowser;
	wpMedia.view.AttachmentsBrowser = OriginalBrowser.extend( {
		createToolbar() {
			OriginalBrowser.prototype.createToolbar.apply( this, arguments );
			activeBrowser = this;

			this.toolbar.set(
				'wpmcCollectionFilter',
				new CollectionFilterControl( {
					controller: this.controller,
					model: this.collection.props,
					priority: -72,
				} ).render()
			);

			const selection = this.options.selection || this.controller.state().get( 'selection' );
			if ( selection ) {
				this.listenTo( selection, 'add remove reset', () => {
					const ids = selection.map( ( model ) => model.get( 'id' ) ).filter( Boolean );
					setSelectedIds( ids );
				} );
			}
		},
	} );

	if ( wpMedia.view.Attachment?.Details ) {
		const OriginalDetails = wpMedia.view.Attachment.Details;
		wpMedia.view.Attachment.Details = OriginalDetails.extend( {
			render() {
				OriginalDetails.prototype.render.apply( this, arguments );
				this.renderWpmcPicker();
				return this;
			},

			renderWpmcPicker() {
				const existing = this.$el.find( '.wpmc-details-collections' );
				if ( existing.length ) {
					existing.remove();
				}

				const attachmentId = this.model?.get( 'id' );
				if ( ! attachmentId ) {
					return;
				}

				const staticCollections = getState().collections.filter(
					( c ) => c.collection_type !== 'smart'
				);
				const assignedIds = ( this.model.get( 'wpmc_collection_ids' ) || [] ).map( Number );

				const wrapper = document.createElement( 'div' );
				wrapper.className = 'wpmc-details-collections setting';

				const label = document.createElement( 'span' );
				label.className = 'name';
				label.textContent = 'Collections';
				wrapper.appendChild( label );

				const list = document.createElement( 'div' );
				list.className = 'wpmc-details-collections__list';

				if ( ! staticCollections.length ) {
					const empty = document.createElement( 'em' );
					empty.textContent = 'No manual collections created yet.';
					list.appendChild( empty );
				} else {
					staticCollections.forEach( ( col ) => {
						const itemLabel = document.createElement( 'label' );
						itemLabel.className = 'wpmc-details-collections__item';

						const checkbox = document.createElement( 'input' );
						checkbox.type = 'checkbox';
						checkbox.checked = assignedIds.includes( Number( col.id ) );
						checkbox.addEventListener( 'change', async () => {
							checkbox.disabled = true;
							try {
								if ( checkbox.checked ) {
									await addItemsToCollection( col.id, [ attachmentId ] );
									this.model.set(
										'wpmc_collection_ids',
										Array.from( new Set( [ ...assignedIds, Number( col.id ) ] ) )
									);
								} else {
									await removeItemsFromCollection( col.id, [ attachmentId ] );
									this.model.set(
										'wpmc_collection_ids',
										assignedIds.filter( ( id ) => id !== Number( col.id ) )
									);
								}
							} finally {
								checkbox.disabled = false;
							}
						} );

						itemLabel.appendChild( checkbox );
						itemLabel.appendChild( document.createTextNode( ` ${ col.name }` ) );
						list.appendChild( itemLabel );
					} );
				}

				wrapper.appendChild( list );
				this.$el.find( '.settings' ).append( wrapper );
			},
		} );
	}
}
