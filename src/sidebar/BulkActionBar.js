import { useState } from '@wordpress/element';
import { Button, SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { addItemsToCollection, removeItemsFromCollection } from '../api/collections';

export default function BulkActionBar( {
	selectedIds,
	collections,
	activeCollection,
	onAfterChange,
	onClearSelection,
} ) {
	const [ targetCollectionId, setTargetCollectionId ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	if ( ! selectedIds.length ) {
		return null;
	}

	const staticCollections = collections.filter( ( c ) => c.collection_type !== 'smart' );
	const options = [
		{ label: __( 'Choose a collection…', 'wp-media-collections' ), value: '' },
		...staticCollections.map( ( c ) => ( { label: c.name, value: String( c.id ) } ) ),
	];

	const activeNumericId =
		activeCollection && activeCollection !== 'unassigned' ? Number( activeCollection ) : 0;
	const activeColObj = collections.find( ( c ) => Number( c.id ) === activeNumericId );
	const canRemoveFromActive = activeNumericId > 0 && activeColObj?.collection_type !== 'smart';

	const handleAdd = async () => {
		if ( ! targetCollectionId ) {
			return;
		}
		setBusy( true );
		try {
			await addItemsToCollection( Number( targetCollectionId ), selectedIds );
			setTargetCollectionId( '' );
			onAfterChange?.();
		} finally {
			setBusy( false );
		}
	};

	const handleRemove = async () => {
		if ( ! activeNumericId ) {
			return;
		}
		setBusy( true );
		try {
			await removeItemsFromCollection( activeNumericId, selectedIds );
			onAfterChange?.();
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="wpmc-bulk-bar" role="region" aria-label={ __( 'Collection bulk actions', 'wp-media-collections' ) }>
			<span className="wpmc-bulk-bar__count">
				{ sprintf(
					/* translators: %d: number of selected media items */
					__( '%d selected', 'wp-media-collections' ),
					selectedIds.length
				) }
			</span>

			<div className="wpmc-bulk-bar__controls">
				<SelectControl
					value={ targetCollectionId }
					options={ options }
					onChange={ setTargetCollectionId }
					__nextHasNoMarginBottom
				/>
				<Button
					variant="primary"
					size="compact"
					disabled={ ! targetCollectionId || busy }
					isBusy={ busy }
					onClick={ handleAdd }
				>
					{ __( 'Add to Collection', 'wp-media-collections' ) }
				</Button>

				{ canRemoveFromActive && (
					<Button
						variant="secondary"
						size="compact"
						isDestructive
						disabled={ busy }
						onClick={ handleRemove }
					>
						{ __( 'Remove from Collection', 'wp-media-collections' ) }
					</Button>
				) }

				<Button variant="tertiary" size="compact" onClick={ onClearSelection }>
					{ __( 'Clear', 'wp-media-collections' ) }
				</Button>
			</div>
		</div>
	);
}
