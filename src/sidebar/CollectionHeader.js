import { useState, useEffect } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { updateCollection } from '../api/collections';

export default function CollectionHeader( { collection } ) {
	const [ editing, setEditing ] = useState( false );
	const [ draftName, setDraftName ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		setEditing( false );
		setError( '' );
		setDraftName( collection?.name || '' );
	}, [ collection?.id, collection?.name ] );

	if ( ! collection ) {
		return null;
	}

	const startEdit = () => {
		setDraftName( collection.name );
		setError( '' );
		setEditing( true );
	};

	const cancelEdit = () => {
		setDraftName( collection.name );
		setError( '' );
		setEditing( false );
	};

	const handleSave = async ( e ) => {
		e?.preventDefault();
		const trimmed = draftName.trim();
		if ( ! trimmed ) {
			setError( __( 'Collection name cannot be empty.', 'wp-media-collections' ) );
			return;
		}
		if ( trimmed === collection.name ) {
			setEditing( false );
			return;
		}
		setSaving( true );
		setError( '' );
		try {
			await updateCollection( collection.id, { name: trimmed } );
			setEditing( false );
		} catch ( err ) {
			setError( err?.message || __( 'Could not rename collection.', 'wp-media-collections' ) );
		} finally {
			setSaving( false );
		}
	};

	return (
		<div className="wpmc-collection-header">
			{ editing ? (
				<form className="wpmc-collection-header__form" onSubmit={ handleSave }>
					<input
						type="text"
						className="wpmc-collection-header__input"
						value={ draftName }
						maxLength={ 120 }
						autoFocus
						aria-label={ __( 'Collection name', 'wp-media-collections' ) }
						onChange={ ( e ) => setDraftName( e.target.value ) }
						onKeyDown={ ( e ) => {
							if ( e.key === 'Escape' ) {
								cancelEdit();
							}
						} }
					/>
					<Button variant="primary" size="small" type="submit" isBusy={ saving } disabled={ saving }>
						{ __( 'Save', 'wp-media-collections' ) }
					</Button>
					<Button variant="tertiary" size="small" onClick={ cancelEdit } disabled={ saving }>
						{ __( 'Cancel', 'wp-media-collections' ) }
					</Button>
					{ error && <span className="wpmc-collection-header__error">{ error }</span> }
				</form>
			) : (
				<div className="wpmc-collection-header__display">
					<h2 className="wpmc-collection-header__title">
						{ collection.collection_type === 'smart' ? '⚡ ' : '' }
						{ collection.visibility === 'private' ? '🔒 ' : '' }
						{ collection.name }
					</h2>
					<button
						type="button"
						className="wpmc-collection-header__edit-btn"
						title={ __( 'Rename collection', 'wp-media-collections' ) }
						aria-label={ __( 'Rename collection', 'wp-media-collections' ) }
						onClick={ startEdit }
					>
						✎
					</button>
				</div>
			) }
		</div>
	);
}
