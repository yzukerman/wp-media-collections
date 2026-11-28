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
const uploadTarget = {
	collectionId: '',
	newName: '',
	newParentId: '0',
	lastNotice: '',
	lastTargetName: '',
	batchCount: 0,
};

const progressListeners = new Set();
const uploadProgress = {
	active: false,
	total: 0,
	completed: 0,
	percent: 0,
	targetName: '',
	doneMessage: '',
};
let doneTimer = null;

function notifyProgress() {
	const snapshot = { ...uploadProgress };
	progressListeners.forEach( ( fn ) => fn( snapshot ) );
}

export function subscribeUploadProgress( fn ) {
	progressListeners.add( fn );
	fn( { ...uploadProgress } );
	return () => progressListeners.delete( fn );
}

export function dismissUploadProgress() {
	uploadProgress.doneMessage = '';
	notifyProgress();
}

function getEffectiveTargetName() {
	if ( uploadTarget.collectionId === '__new__' ) {
		return uploadTarget.newName.trim();
	}
	return uploadTarget.lastTargetName || '';
}

function updateUploadStatusHint( container ) {
	const hint = container?.querySelector( '.wpmc-upload-target__hint' );
	if ( ! hint ) {
		return;
	}

	const select = container.querySelector( '.wpmc-upload-target__select' );
	const input = container.querySelector( '.wpmc-upload-target__new-name' );
	const val = select ? select.value : '';
	const newName = input ? input.value.trim() : '';

	if ( val === '__new__' ) {
		hint.textContent = newName
			? `"${ newName }" will be created automatically when you drop or select files.`
			: 'Enter a collection name — it will be created when you drop or select files.';
		hint.className = 'wpmc-upload-target__hint is-pending';
	} else if ( val ) {
		const label = select.options[ select.selectedIndex ]?.textContent || 'selected collection';
		hint.textContent = `✓ New uploads will be added to "${ label }".`;
		hint.className = 'wpmc-upload-target__hint is-ready';
	} else {
		hint.textContent = '';
		hint.className = 'wpmc-upload-target__hint';
	}
}

function renderPostUploadNotice( container, message, collectionName ) {
	let notice = container?.querySelector( '.wpmc-upload-target__notice' );
	if ( ! message ) {
		if ( notice ) {
			notice.remove();
		}
		return;
	}

	if ( ! notice ) {
		notice = document.createElement( 'div' );
		notice.className = 'wpmc-upload-target__notice';
		container.appendChild( notice );
	}

	notice.innerHTML = '';
	const text = document.createElement( 'span' );
	text.textContent = message;
	notice.appendChild( text );

	if ( window.wpmcData?.isMediaLibrary && collectionName ) {
		const viewBtn = document.createElement( 'button' );
		viewBtn.type = 'button';
		viewBtn.className = 'button button-small wpmc-upload-target__view-btn';
		viewBtn.textContent = 'View Collection';
		viewBtn.addEventListener( 'click', () => {
			const col = getState().collections.find( ( c ) => c.name === collectionName );
			if ( col ) {
				setActiveCollection( String( col.id ) );
				applyCollectionFilterToBrowser( String( col.id ) );
			}
			const closeBtn = document.querySelector( '.uploader-inline .close' );
			if ( closeBtn ) {
				closeBtn.click();
			}
		} );
		notice.appendChild( viewBtn );
	}
}

export function syncUploadMultipartParams( uploaderInstance ) {
	const params =
		uploaderInstance?.settings?.multipart_params ||
		window.wp?.Uploader?.defaults?.multipart_params;

	if ( ! params ) {
		return;
	}

	if ( uploadTarget.collectionId === '__new__' && uploadTarget.newName.trim() ) {
		delete params.wpmc_collection_id;
		params.wpmc_new_collection_name = uploadTarget.newName.trim();
		if ( Number( uploadTarget.newParentId ) > 0 ) {
			params.wpmc_new_collection_parent = uploadTarget.newParentId;
		} else {
			delete params.wpmc_new_collection_parent;
		}
	} else if ( uploadTarget.collectionId && uploadTarget.collectionId !== '__new__' ) {
		delete params.wpmc_new_collection_name;
		delete params.wpmc_new_collection_parent;
		params.wpmc_collection_id = uploadTarget.collectionId;
	} else {
		delete params.wpmc_collection_id;
		delete params.wpmc_new_collection_name;
		delete params.wpmc_new_collection_parent;
	}
}

export function attachUploaderHooks( pluploadInstance ) {
	if ( ! pluploadInstance || typeof pluploadInstance.bind !== 'function' || pluploadInstance._wpmcBound ) {
		return;
	}
	pluploadInstance._wpmcBound = true;

	pluploadInstance.bind( 'FilesAdded', ( up, files ) => {
		if ( doneTimer ) {
			clearTimeout( doneTimer );
			doneTimer = null;
		}
		uploadProgress.active = true;
		uploadProgress.total += files?.length || 1;
		uploadProgress.percent = up?.total?.percent || 0;
		uploadProgress.targetName = getEffectiveTargetName();
		uploadProgress.doneMessage = '';
		notifyProgress();
	} );
	pluploadInstance.bind( 'UploadProgress', ( up ) => {
		uploadProgress.active = true;
		uploadProgress.percent = up?.total?.percent ?? uploadProgress.percent;
		notifyProgress();
	} );
	pluploadInstance.bind( 'BeforeUpload', ( up ) => {
		syncUploadMultipartParams( up );
	} );
	pluploadInstance.bind( 'FileUploaded', () => {
		uploadTarget.batchCount += 1;
		uploadProgress.completed += 1;
		notifyProgress();
	} );
	pluploadInstance.bind( 'UploadComplete', async () => {
		const count = uploadTarget.batchCount;
		uploadTarget.batchCount = 0;

		const targetName = getEffectiveTargetName();

		await loadCollections();
		refreshActiveBrowser();

		uploadProgress.active = false;
		uploadProgress.total = 0;
		uploadProgress.completed = 0;
		uploadProgress.percent = 0;

		if ( count > 0 ) {
			const msg = targetName
				? `✓ Uploaded ${ count } ${ count === 1 ? 'photo' : 'photos' } to "${ targetName }".`
				: `✓ Uploaded ${ count } ${ count === 1 ? 'photo' : 'photos' }.`;
			uploadProgress.doneMessage = msg;
			if ( doneTimer ) {
				clearTimeout( doneTimer );
			}
			doneTimer = setTimeout( () => {
				uploadProgress.doneMessage = '';
				notifyProgress();
			}, 5000 );
		}
		notifyProgress();

		if ( count > 0 && targetName ) {
			uploadTarget.lastNotice = `✓ Uploaded ${ count } ${ count === 1 ? 'photo' : 'photos' } to "${ targetName }".`;
			if ( uploadTarget.collectionId === '__new__' ) {
				const created = getState().collections.find( ( c ) => c.name === targetName );
				if ( created ) {
					uploadTarget.collectionId = String( created.id );
					uploadTarget.newName = '';
				}
			}
			document.querySelectorAll( '.wpmc-upload-target' ).forEach( ( el ) => {
				renderPostUploadNotice( el, uploadTarget.lastNotice, targetName );
			} );
		}
	} );
}

export function preventAccidentalDropNavigation() {
	if ( window._wpmcDropGuardBound ) {
		return;
	}
	window._wpmcDropGuardBound = true;

	// Prevent browser from opening dropped files in new tabs if dropped outside a Plupload dropzone.
	document.addEventListener( 'dragover', ( e ) => {
		if ( e.dataTransfer?.types?.includes( 'Files' ) ) {
			e.preventDefault();
		}
	} );

	document.addEventListener( 'drop', ( e ) => {
		if ( ! e.dataTransfer?.types?.includes( 'Files' ) ) {
			return;
		}
		const insidePlupload = e.target?.closest?.( '#drag-drop-area, .uploader-window, .moxie-shim' );
		if ( ! insidePlupload ) {
			e.preventDefault();
		}
	} );
}

export function bindUploadTargetDom( container, pluploadInstance = null ) {
	const select = container.querySelector( '.wpmc-upload-target__select' );
	const input = container.querySelector( '.wpmc-upload-target__new-name' );
	const parentSelect = container.querySelector( '.wpmc-upload-target__parent' );
	if ( ! select || ! input ) {
		return;
	}

	preventAccidentalDropNavigation();
	attachUploaderHooks( pluploadInstance || window.uploader );

	// Forward files dropped directly onto our upload-target bar into Plupload.
	if ( ! container._wpmcDropBound ) {
		container._wpmcDropBound = true;
		container.addEventListener( 'dragover', ( e ) => {
			if ( e.dataTransfer?.types?.includes( 'Files' ) ) {
				e.preventDefault();
				container.classList.add( 'is-dragover' );
			}
		} );
		container.addEventListener( 'dragleave', () => {
			container.classList.remove( 'is-dragover' );
		} );
		container.addEventListener( 'drop', ( e ) => {
			container.classList.remove( 'is-dragover' );
			const files = e.dataTransfer?.files;
			const targetUp = pluploadInstance || ( typeof window.uploader?.addFile === 'function' ? window.uploader : null );
			if ( files?.length && targetUp && typeof targetUp.addFile === 'function' ) {
				e.preventDefault();
				e.stopPropagation();
				Array.from( files ).forEach( ( file ) => targetUp.addFile( file ) );
			}
		} );
	}

	const updateState = () => {
		const isNew = select.value === '__new__';
		uploadTarget.collectionId = select.value;
		uploadTarget.newName = input.value;
		uploadTarget.newParentId = parentSelect ? parentSelect.value : '0';
		uploadTarget.lastTargetName =
			! isNew && select.value
				? select.options[ select.selectedIndex ]?.textContent || ''
				: '';
		input.style.display = isNew ? 'inline-block' : 'none';
		if ( parentSelect ) {
			parentSelect.style.display = isNew ? 'inline-block' : 'none';
		}
		syncUploadMultipartParams( pluploadInstance || window.uploader );
		updateUploadStatusHint( container );
	};

	select.addEventListener( 'change', updateState );
	input.addEventListener( 'input', updateState );
	if ( parentSelect ) {
		parentSelect.addEventListener( 'change', updateState );
	}
	updateState();
}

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
	let lastSyncedActive = null;
	subscribe( ( { collections, activeCollection } ) => {
		if ( activeCollection === lastSyncedActive ) {
			return;
		}
		lastSyncedActive = activeCollection;
		const activeCol = collections.find(
			( c ) => String( c.id ) === String( activeCollection ) && c.collection_type !== 'smart'
		);
		if ( activeCol ) {
			uploadTarget.collectionId = String( activeCol.id );
			uploadTarget.lastTargetName = activeCol.name;
		} else if ( uploadTarget.collectionId !== '__new__' ) {
			uploadTarget.collectionId = '';
			uploadTarget.lastTargetName = '';
		}
		syncUploadMultipartParams();
	} );

	if ( window.plupload?.Uploader?.prototype?.init ) {
		const origPluploadInit = window.plupload.Uploader.prototype.init;
		window.plupload.Uploader.prototype.init = function () {
			const res = origPluploadInit.apply( this, arguments );
			attachUploaderHooks( this );
			return res;
		};
	}

	const wpMedia = window.wp?.media;
	if ( ! wpMedia?.view?.AttachmentsBrowser ) {
		return;
	}

	if ( wpMedia.view.UploaderInline ) {
		const OriginalUploaderInline = wpMedia.view.UploaderInline;
		wpMedia.view.UploaderInline = OriginalUploaderInline.extend( {
			initialize() {
				OriginalUploaderInline.prototype.initialize.apply( this, arguments );
				this.wpmcUnsubscribe = subscribe( () => this.renderWpmcUploadTarget() );
			},

			remove() {
				if ( this.wpmcUnsubscribe ) {
					this.wpmcUnsubscribe();
				}
				OriginalUploaderInline.prototype.remove.apply( this, arguments );
			},

			render() {
				OriginalUploaderInline.prototype.render.apply( this, arguments );
				this.renderWpmcUploadTarget();
				return this;
			},

			renderWpmcUploadTarget() {
				const host = this.$el.find( '.uploader-inline-content' )[ 0 ];
				if ( ! host ) {
					return;
				}

				const { collections, activeCollection } = getState();
				const staticCollections = collections.filter(
					( c ) => c.collection_type !== 'smart'
				);

				let box = host.querySelector( '.wpmc-upload-target' );
				const prevVal = box?.querySelector( '.wpmc-upload-target__select' )?.value;
				const prevNew = box?.querySelector( '.wpmc-upload-target__new-name' )?.value || '';
				const prevParent = box?.querySelector( '.wpmc-upload-target__parent' )?.value || '0';

				if ( ! box ) {
					box = document.createElement( 'div' );
					box.className = 'wpmc-upload-target';
					const uploadUi = host.querySelector( '.upload-ui' );
					host.insertBefore( box, uploadUi || host.firstChild );
				}

				const activeStaticCol = staticCollections.find(
					( c ) => String( c.id ) === String( activeCollection )
				);

				box.innerHTML = '';

				if ( window.wpmcData?.isMediaLibrary && activeStaticCol ) {
					const lockedNotice = document.createElement( 'div' );
					lockedNotice.className = 'wpmc-upload-target__hint is-ready';
					lockedNotice.textContent = `✓ New uploads will be added to "${ activeStaticCol.name }".`;
					box.appendChild( lockedNotice );

					const pluploadInst =
						this.controller?.uploader?.uploader?.uploader ||
						this.options?.uploader?.uploader ||
						( typeof window.uploader?.bind === 'function' ? window.uploader : null );
					preventAccidentalDropNavigation();
					attachUploaderHooks( pluploadInst );

					if ( uploadTarget.lastNotice ) {
						renderPostUploadNotice( box, uploadTarget.lastNotice, activeStaticCol.name );
					}
					return;
				}

				const activeStatic = activeStaticCol ? String( activeStaticCol.id ) : '';
				const selectedVal = prevVal !== undefined ? prevVal : activeStatic;

				const label = document.createElement( 'label' );
				label.textContent = 'Add uploads to collection: ';

				const select = document.createElement( 'select' );
				select.className = 'wpmc-upload-target__select';

				const noneOpt = document.createElement( 'option' );
				noneOpt.value = '';
				noneOpt.textContent = 'None (Uncategorized)';
				select.appendChild( noneOpt );

				staticCollections.forEach( ( col ) => {
					const opt = document.createElement( 'option' );
					opt.value = String( col.id );
					opt.textContent = col.name;
					select.appendChild( opt );
				} );

				if ( window.wpmcData?.canCreate ) {
					const newOpt = document.createElement( 'option' );
					newOpt.value = '__new__';
					newOpt.textContent = '+ Create new collection…';
					select.appendChild( newOpt );
				}

				select.value = selectedVal;

				const input = document.createElement( 'input' );
				input.type = 'text';
				input.className = 'wpmc-upload-target__new-name';
				input.placeholder = 'New collection name…';
				input.maxLength = 120;
				input.value = prevNew;
				input.style.display = selectedVal === '__new__' ? 'inline-block' : 'none';

				const parentSelect = document.createElement( 'select' );
				parentSelect.className = 'wpmc-upload-target__parent';
				parentSelect.setAttribute( 'aria-label', 'Parent collection' );
				parentSelect.style.display = selectedVal === '__new__' ? 'inline-block' : 'none';

				const noParentOpt = document.createElement( 'option' );
				noParentOpt.value = '0';
				noParentOpt.textContent = 'No parent (Top level)';
				parentSelect.appendChild( noParentOpt );

				staticCollections.forEach( ( col ) => {
					const pOpt = document.createElement( 'option' );
					pOpt.value = String( col.id );
					pOpt.textContent = col.name;
					parentSelect.appendChild( pOpt );
				} );
				parentSelect.value = prevParent;

				const row = document.createElement( 'div' );
				row.className = 'wpmc-upload-target__row';
				row.appendChild( label );
				row.appendChild( select );
				row.appendChild( input );
				row.appendChild( parentSelect );

				const hint = document.createElement( 'div' );
				hint.className = 'wpmc-upload-target__hint';

				box.appendChild( row );
				box.appendChild( hint );

				const pluploadInst =
					this.controller?.uploader?.uploader?.uploader ||
					this.options?.uploader?.uploader ||
					( typeof window.uploader?.bind === 'function' ? window.uploader : null );
				bindUploadTargetDom( box, pluploadInst );

				if ( uploadTarget.lastNotice ) {
					renderPostUploadNotice( box, uploadTarget.lastNotice, uploadTarget.lastTargetName );
				}
			},
		} );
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
