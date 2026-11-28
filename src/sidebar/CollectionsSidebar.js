import { useState, useMemo } from '@wordpress/element';
import { Button, TextControl, Modal, ToggleControl, SelectControl, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { createCollection, deleteCollection } from '../api/collections';

export function buildCollectionTree( collections, search = '' ) {
	const term = search.trim().toLowerCase();
	const filtered = term
		? collections.filter( ( c ) => c.name.toLowerCase().includes( term ) )
		: collections;

	if ( term ) {
		return filtered.map( ( c ) => ( { ...c, children: [], depth: 0 } ) );
	}

	const byId = new Map();
	filtered.forEach( ( c ) => byId.set( c.id, { ...c, children: [] } ) );

	const roots = [];
	byId.forEach( ( node ) => {
		if ( node.parent_id && byId.has( node.parent_id ) ) {
			byId.get( node.parent_id ).children.push( node );
		} else {
			roots.push( node );
		}
	} );

	const flattened = [];
	const walk = ( nodes, depth ) => {
		nodes.forEach( ( node ) => {
			flattened.push( { ...node, depth } );
			if ( node.children.length ) {
				walk( node.children, depth + 1 );
			}
		} );
	};
	walk( roots, 0 );
	return flattened;
}

export default function CollectionsSidebar( {
	collections,
	counts,
	activeCollection,
	onSelectCollection,
	canCreate,
	collapsed,
	onToggleCollapse,
} ) {
	const [ search, setSearch ] = useState( '' );
	const [ isCreateOpen, setIsCreateOpen ] = useState( false );
	const [ newName, setNewName ] = useState( '' );
	const [ newParentId, setNewParentId ] = useState( '0' );
	const [ isPrivate, setIsPrivate ] = useState( false );
	const [ submitting, setSubmitting ] = useState( false );
	const [ formError, setFormError ] = useState( '' );
	const [ deleteTarget, setDeleteTarget ] = useState( null );

	const treeItems = useMemo(
		() => buildCollectionTree( collections, search ),
		[ collections, search ]
	);

	const parentOptions = useMemo( () => {
		const opts = [ { label: __( 'None (Top Level)', 'wp-media-collections' ), value: '0' } ];
		collections.forEach( ( c ) => {
			opts.push( { label: c.name, value: String( c.id ) } );
		} );
		return opts;
	}, [ collections ] );

	const handleCreate = async ( e ) => {
		e.preventDefault();
		if ( ! newName.trim() ) {
			setFormError( __( 'Please enter a collection name.', 'wp-media-collections' ) );
			return;
		}
		setSubmitting( true );
		setFormError( '' );
		try {
			const created = await createCollection( {
				name: newName.trim(),
				parent_id: Number( newParentId ) || 0,
				visibility: isPrivate ? 'private' : 'public',
			} );
			setNewName( '' );
			setNewParentId( '0' );
			setIsPrivate( false );
			setIsCreateOpen( false );
			if ( created?.id ) {
				onSelectCollection( String( created.id ) );
			}
		} catch ( err ) {
			setFormError( err?.message || __( 'Could not create collection.', 'wp-media-collections' ) );
		} finally {
			setSubmitting( false );
		}
	};

	const handleConfirmDelete = async () => {
		if ( ! deleteTarget ) {
			return;
		}
		setSubmitting( true );
		try {
			await deleteCollection( deleteTarget.id, true );
			setDeleteTarget( null );
		} finally {
			setSubmitting( false );
		}
	};

	if ( collapsed ) {
		return (
			<aside className="wpmc-sidebar wpmc-sidebar--collapsed">
				<Button
					variant="secondary"
					size="small"
					onClick={ onToggleCollapse }
					title={ __( 'Expand Collections', 'wp-media-collections' ) }
				>
					»
				</Button>
			</aside>
		);
	}

	return (
		<aside className="wpmc-sidebar" aria-label={ __( 'Media Collections', 'wp-media-collections' ) }>
			<div className="wpmc-sidebar__header">
				<h2 className="wpmc-sidebar__title">{ __( 'Collections', 'wp-media-collections' ) }</h2>
				<Button
					variant="tertiary"
					size="small"
					onClick={ onToggleCollapse }
					title={ __( 'Collapse Sidebar', 'wp-media-collections' ) }
				>
					«
				</Button>
			</div>

			{ canCreate && (
				<Button
					variant="primary"
					className="wpmc-sidebar__create-btn"
					onClick={ () => setIsCreateOpen( true ) }
				>
					+ { __( 'New Collection', 'wp-media-collections' ) }
				</Button>
			) }

			<TextControl
				className="wpmc-sidebar__search"
				placeholder={ __( 'Filter collections…', 'wp-media-collections' ) }
				value={ search }
				onChange={ setSearch }
				__nextHasNoMarginBottom
			/>

			<ul className="wpmc-sidebar__list">
				<li>
					<button
						type="button"
						className={ `wpmc-sidebar__item ${ activeCollection === '' ? 'is-active' : '' }` }
						onClick={ () => onSelectCollection( '' ) }
					>
						<span className="wpmc-sidebar__item-label">{ __( 'All Media', 'wp-media-collections' ) }</span>
						<span className="wpmc-sidebar__count">{ counts.total ?? 0 }</span>
					</button>
				</li>
				<li>
					<button
						type="button"
						className={ `wpmc-sidebar__item ${ activeCollection === 'unassigned' ? 'is-active' : '' }` }
						onClick={ () => onSelectCollection( 'unassigned' ) }
					>
						<span className="wpmc-sidebar__item-label">{ __( 'Uncategorized', 'wp-media-collections' ) }</span>
						<span className="wpmc-sidebar__count">{ counts.unassigned ?? 0 }</span>
					</button>
				</li>
			</ul>

			<hr className="wpmc-sidebar__divider" />

			<ul className="wpmc-sidebar__list">
				{ treeItems.map( ( col ) => (
					<li
						key={ col.id }
						className="wpmc-sidebar__row"
						style={ { paddingLeft: `${ col.depth * 14 }px` } }
					>
						<button
							type="button"
							className={ `wpmc-sidebar__item ${ String( activeCollection ) === String( col.id ) ? 'is-active' : '' }` }
							onClick={ () => onSelectCollection( String( col.id ) ) }
						>
							<span className="wpmc-sidebar__item-label">
								{ col.visibility === 'private' ? '🔒 ' : '' }
								{ col.name }
							</span>
							<span className="wpmc-sidebar__count">{ col.count }</span>
						</button>
						<button
							type="button"
							className="wpmc-sidebar__delete-btn"
							title={ __( 'Delete collection', 'wp-media-collections' ) }
							aria-label={ `${ __( 'Delete', 'wp-media-collections' ) } ${ col.name }` }
							onClick={ () => setDeleteTarget( col ) }
						>
							×
						</button>
					</li>
				) ) }
				{ treeItems.length === 0 && (
					<li className="wpmc-sidebar__empty">
						{ __( 'No collections yet.', 'wp-media-collections' ) }
					</li>
				) }
			</ul>

			{ isCreateOpen && (
				<Modal
					title={ __( 'Create Collection', 'wp-media-collections' ) }
					onRequestClose={ () => setIsCreateOpen( false ) }
				>
					<form onSubmit={ handleCreate }>
						{ formError && (
							<Notice status="error" isDismissible={ false }>
								{ formError }
							</Notice>
						) }
						<TextControl
							label={ __( 'Collection Name', 'wp-media-collections' ) }
							value={ newName }
							onChange={ setNewName }
							maxLength={ 120 }
							autoFocus
						/>
						<SelectControl
							label={ __( 'Parent Collection', 'wp-media-collections' ) }
							value={ newParentId }
							options={ parentOptions }
							onChange={ setNewParentId }
						/>
						<ToggleControl
							label={ __( 'Private (only visible to you and admins)', 'wp-media-collections' ) }
							checked={ isPrivate }
							onChange={ setIsPrivate }
						/>
						<div className="wpmc-modal-actions">
							<Button variant="tertiary" onClick={ () => setIsCreateOpen( false ) }>
								{ __( 'Cancel', 'wp-media-collections' ) }
							</Button>
							<Button variant="primary" type="submit" isBusy={ submitting } disabled={ submitting }>
								{ __( 'Create', 'wp-media-collections' ) }
							</Button>
						</div>
					</form>
				</Modal>
			) }

			{ deleteTarget && (
				<Modal
					title={ __( 'Delete Collection', 'wp-media-collections' ) }
					onRequestClose={ () => setDeleteTarget( null ) }
				>
					<p>
						{ __(
							'Are you sure you want to delete this collection? Your images and media files will NOT be deleted.',
							'wp-media-collections'
						) }
					</p>
					<p>
						<strong>{ deleteTarget.name }</strong>
					</p>
					<div className="wpmc-modal-actions">
						<Button variant="tertiary" onClick={ () => setDeleteTarget( null ) }>
							{ __( 'Cancel', 'wp-media-collections' ) }
						</Button>
						<Button
							variant="primary"
							isDestructive
							isBusy={ submitting }
							disabled={ submitting }
							onClick={ handleConfirmDelete }
						>
							{ __( 'Delete Collection', 'wp-media-collections' ) }
						</Button>
					</div>
				</Modal>
			) }
		</aside>
	);
}
