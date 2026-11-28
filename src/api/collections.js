import apiFetch from '@wordpress/api-fetch';

const getConfig = () => window.wpmcData || {};

if ( getConfig().nonce ) {
	apiFetch.use( apiFetch.createNonceMiddleware( getConfig().nonce ) );
}

const listeners = new Set();

const state = {
	collections: [],
	counts: { total: 0, unassigned: 0 },
	activeCollection: getConfig().activeCollection || '',
	selectedIds: [],
	loading: false,
	error: '',
};

const notify = () => {
	listeners.forEach( ( listener ) => listener( { ...state } ) );
};

export const subscribe = ( listener ) => {
	listeners.add( listener );
	listener( { ...state } );
	return () => listeners.delete( listener );
};

export const getState = () => ( { ...state } );

export const setActiveCollection = ( collectionId ) => {
	state.activeCollection = collectionId ? String( collectionId ) : '';
	notify();
};

export const setSelectedIds = ( ids ) => {
	state.selectedIds = Array.isArray( ids ) ? ids : [];
	notify();
};

export const clearError = () => {
	state.error = '';
	notify();
};

export const loadCollections = async () => {
	state.loading = true;
	state.error = '';
	notify();

	try {
		const data = await apiFetch( { path: '/wpmc/v1/collections' } );
		state.collections = Array.isArray( data.collections ) ? data.collections : [];
		state.counts = data.counts || { total: 0, unassigned: 0 };
	} catch ( err ) {
		state.error = err?.message || 'Failed to load collections.';
	} finally {
		state.loading = false;
		notify();
	}
};

export const createCollection = async ( payload ) => {
	const created = await apiFetch( {
		path: '/wpmc/v1/collections',
		method: 'POST',
		data: payload,
	} );
	await loadCollections();
	return created;
};

export const updateCollection = async ( id, payload ) => {
	const updated = await apiFetch( {
		path: `/wpmc/v1/collections/${ id }`,
		method: 'PATCH',
		data: payload,
	} );
	await loadCollections();
	return updated;
};

export const deleteCollection = async ( id, reassignChildren = true ) => {
	await apiFetch( {
		path: `/wpmc/v1/collections/${ id }?reassign_children=${ reassignChildren ? '1' : '0' }`,
		method: 'DELETE',
	} );
	if ( String( state.activeCollection ) === String( id ) ) {
		state.activeCollection = '';
	}
	await loadCollections();
};

export const addItemsToCollection = async ( collectionId, attachmentIds ) => {
	const res = await apiFetch( {
		path: `/wpmc/v1/collections/${ collectionId }/items`,
		method: 'POST',
		data: { attachment_ids: attachmentIds },
	} );
	await loadCollections();
	return res;
};

export const removeItemsFromCollection = async ( collectionId, attachmentIds ) => {
	const res = await apiFetch( {
		path: `/wpmc/v1/collections/${ collectionId }/items`,
		method: 'DELETE',
		data: { attachment_ids: attachmentIds },
	} );
	await loadCollections();
	return res;
};
