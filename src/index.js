import { createRoot, createPortal, useEffect, useState } from '@wordpress/element';
import CollectionsSidebar from './sidebar/CollectionsSidebar';
import BulkActionBar from './sidebar/BulkActionBar';
import UploadProgressToast from './sidebar/UploadProgressToast';
import CollectionHeader from './sidebar/CollectionHeader';
import {
	subscribe,
	loadCollections,
	setActiveCollection,
	setSelectedIds,
} from './api/collections';
import {
	initWpMediaBridge,
	applyCollectionFilterToBrowser,
	refreshActiveBrowser,
	bindUploadTargetDom,
	subscribeUploadProgress,
	dismissUploadProgress,
} from './media-bridge/wp-media-bridge';
import './style.scss';

function MediaLibraryApp() {
	const [ appState, setAppState ] = useState( {
		collections: [],
		counts: { total: 0, unassigned: 0 },
		activeCollection: window.wpmcData?.activeCollection || '',
		selectedIds: [],
	} );
	const [ collapsed, setCollapsed ] = useState( false );
	const [ uploadProgress, setUploadProgress ] = useState( {
		active: false,
		total: 0,
		completed: 0,
		percent: 0,
		targetName: '',
		doneMessage: '',
	} );

	useEffect( () => {
		const unsubscribe = subscribe( setAppState );
		const unsubProgress = subscribeUploadProgress( setUploadProgress );
		loadCollections();
		return () => {
			unsubscribe();
			unsubProgress();
		};
	}, [] );

	const handleSelectCollection = ( collectionId ) => {
		setActiveCollection( collectionId );

		if ( window.wpmcData?.mediaMode === 'list' ) {
			const url = new URL( window.location.href );
			url.searchParams.set( 'mode', 'list' );
			if ( collectionId ) {
				url.searchParams.set( 'wpmc_collection', collectionId );
			} else {
				url.searchParams.delete( 'wpmc_collection' );
			}
			window.location.href = url.toString();
			return;
		}

		applyCollectionFilterToBrowser( collectionId );
	};

	const activeCollectionObj = appState.collections.find(
		( c ) => String( c.id ) === String( appState.activeCollection )
	) || null;
	const headerHost = document.getElementById( 'wpmc-collection-header-root' );

	return (
		<>
			<CollectionsSidebar
				collections={ appState.collections }
				counts={ appState.counts }
				activeCollection={ appState.activeCollection }
				onSelectCollection={ handleSelectCollection }
				canCreate={ Boolean( window.wpmcData?.canCreate ) }
				collapsed={ collapsed }
				onToggleCollapse={ () => setCollapsed( ( prev ) => ! prev ) }
			/>
			{ headerHost && createPortal(
				<CollectionHeader collection={ activeCollectionObj } />,
				headerHost
			) }
			{ createPortal(
				<>
					<BulkActionBar
						selectedIds={ appState.selectedIds }
						collections={ appState.collections }
						activeCollection={ appState.activeCollection }
						onAfterChange={ () => {
							setSelectedIds( [] );
							refreshActiveBrowser();
						} }
						onClearSelection={ () => setSelectedIds( [] ) }
					/>
					<UploadProgressToast
						progress={ uploadProgress }
						onDismiss={ dismissUploadProgress }
					/>
				</>,
				document.body
			) }
		</>
	);
}

initWpMediaBridge();

document.addEventListener( 'DOMContentLoaded', () => {
	loadCollections();

	const mediaNewBox = document.querySelector( '.wpmc-upload-target--media-new' );
	if ( mediaNewBox ) {
		bindUploadTargetDom( mediaNewBox );
	}

	if ( ! window.wpmcData?.isMediaLibrary ) {
		return;
	}

	const wrap = document.querySelector( '#wpbody-content .wrap' );
	if ( ! wrap ) {
		return;
	}

	wrap.classList.add( 'wpmc-media-wrap' );
	const mountNode = document.createElement( 'div' );
	mountNode.id = 'wpmc-sidebar-root';
	wrap.insertBefore( mountNode, wrap.firstChild );

	const headerMount = document.createElement( 'div' );
	headerMount.id = 'wpmc-collection-header-root';
	const filterTarget = wrap.querySelector( '.media-frame, #posts-filter, .wp-filter' );
	if ( filterTarget ) {
		filterTarget.parentNode.insertBefore( headerMount, filterTarget );
	} else {
		wrap.appendChild( headerMount );
	}

	const root = createRoot( mountNode );
	root.render( <MediaLibraryApp /> );
} );
