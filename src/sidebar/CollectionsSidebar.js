import { useState, useMemo } from '@wordpress/element';
import { Button, TextControl, Modal, ToggleControl, SelectControl, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { createCollection, deleteCollection } from '../api/collections';

export function buildCollectionTree( collections, search = '', collapsedParents = new Set() ) {
	const term = search.trim().toLowerCase();
	const filtered = term
		? collections.filter( ( c ) => c.name.toLowerCase().includes( term ) )
		: collections;

	if ( term ) {
		return filtered.map( ( c ) => ( { ...c, children: [], depth: 0, hasChildren: false } ) );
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
			const hasChildren = node.children.length > 0;
			flattened.push( { ...node, depth, hasChildren } );
			if ( hasChildren && ! collapsedParents.has( node.id ) ) {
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
	const [ collectionType, setCollectionType ] = useState( 'static' );
	const [ dateField, setDateField ] = useState( 'upload_date' );
	const [ dateOperator, setDateOperator ] = useState( 'last_days' );
	const [ days, setDays ] = useState( '30' );
	const [ startDate, setStartDate ] = useState( '' );
	const [ endDate, setEndDate ] = useState( '' );
	const [ submitting, setSubmitting ] = useState( false );
	const [ formError, setFormError ] = useState( '' );
	const [ deleteTarget, setDeleteTarget ] = useState( null );
	const [ collapsedParents, setCollapsedParents ] = useState( () => new Set() );

	const toggleParent = ( parentId ) => {
		setCollapsedParents( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( parentId ) ) {
				next.delete( parentId );
			} else {
				next.add( parentId );
			}
			return next;
		} );
	};

	const treeItems = useMemo(
		() => buildCollectionTree( collections, search, collapsedParents ),
		[ collections, search, collapsedParents ]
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
			const payload = {
				name: newName.trim(),
				parent_id: Number( newParentId ) || 0,
				visibility: isPrivate ? 'private' : 'public',
				collection_type: collectionType,
			};
			if ( collectionType === 'smart' ) {
				payload.smart_rules = {
					date_field: dateField,
					operator: dateOperator,
					days: Number( days ) || 30,
					start_date: startDate,
					end_date: endDate,
				};
			}
			const created = await createCollection( payload );
			setNewName( '' );
			setNewParentId( '0' );
			setIsPrivate( false );
			setCollectionType( 'static' );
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
						{ col.hasChildren ? (
							<button
								type="button"
								className="wpmc-sidebar__toggle-btn"
								aria-label={
									collapsedParents.has( col.id )
										? __( 'Expand sub-collections', 'wp-media-collections' )
										: __( 'Collapse sub-collections', 'wp-media-collections' )
								}
								aria-expanded={ ! collapsedParents.has( col.id ) }
								onClick={ () => toggleParent( col.id ) }
							>
								{ collapsedParents.has( col.id ) ? '▸' : '▾' }
							</button>
						) : (
							<span className="wpmc-sidebar__toggle-spacer" />
						) }
						<button
							type="button"
							className={ `wpmc-sidebar__item ${ String( activeCollection ) === String( col.id ) ? 'is-active' : '' }` }
							onClick={ () => onSelectCollection( String( col.id ) ) }
						>
							<span className="wpmc-sidebar__item-label">
								{ col.collection_type === 'smart' ? '⚡ ' : '' }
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
							label={ __( 'Collection Type', 'wp-media-collections' ) }
							value={ collectionType }
							options={ [
								{ label: __( 'Manual (Static)', 'wp-media-collections' ), value: 'static' },
								{ label: __( 'Automatic (Date Rule)', 'wp-media-collections' ), value: 'smart' },
							] }
							onChange={ setCollectionType }
						/>
						{ collectionType === 'static' && (
							<SelectControl
								label={ __( 'Parent Collection', 'wp-media-collections' ) }
								value={ newParentId }
								options={ parentOptions }
								onChange={ setNewParentId }
							/>
						) }
						{ collectionType === 'smart' && (
							<div className="wpmc-smart-rules">
								<SelectControl
									label={ __( 'Filter By', 'wp-media-collections' ) }
									value={ dateField }
									options={ [
										{ label: __( 'Upload Date', 'wp-media-collections' ), value: 'upload_date' },
										{ label: __( 'Date Taken (EXIF)', 'wp-media-collections' ), value: 'date_taken' },
									] }
									onChange={ setDateField }
								/>
								<SelectControl
									label={ __( 'Condition', 'wp-media-collections' ) }
									value={ dateOperator }
									options={ [
										{ label: __( 'In the last N days', 'wp-media-collections' ), value: 'last_days' },
										{ label: __( 'Between dates', 'wp-media-collections' ), value: 'between' },
										{ label: __( 'On or after', 'wp-media-collections' ), value: 'after' },
										{ label: __( 'On or before', 'wp-media-collections' ), value: 'before' },
									] }
									onChange={ setDateOperator }
								/>
								{ dateOperator === 'last_days' && (
									<TextControl
										label={ __( 'Number of days', 'wp-media-collections' ) }
										type="number"
										min={ 1 }
										value={ days }
										onChange={ setDays }
									/>
								) }
								{ ( dateOperator === 'between' || dateOperator === 'after' ) && (
									<TextControl
										label={ __( 'Start Date', 'wp-media-collections' ) }
										type="date"
										value={ startDate }
										onChange={ setStartDate }
									/>
								) }
								{ ( dateOperator === 'between' || dateOperator === 'before' ) && (
									<TextControl
										label={ __( 'End Date', 'wp-media-collections' ) }
										type="date"
										value={ endDate }
										onChange={ setEndDate }
									/>
								) }
							</div>
						) }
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
