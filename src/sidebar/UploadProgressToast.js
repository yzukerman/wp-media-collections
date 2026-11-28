import { __, sprintf } from '@wordpress/i18n';

export default function UploadProgressToast( { progress, onDismiss } ) {
	if ( ! progress.active && ! progress.doneMessage ) {
		return null;
	}

	return (
		<div
			className={ `wpmc-upload-toast ${ progress.active ? 'is-uploading' : 'is-done' }` }
			role="status"
			aria-live="polite"
		>
			{ progress.active ? (
				<>
					<div className="wpmc-upload-toast__header">
						<span>
							{ progress.targetName
								? sprintf(
									/* translators: 1: collection name, 2: completed count, 3: total count */
									__( 'Uploading to "%1$s" (%2$d/%3$d)…', 'wp-media-collections' ),
									progress.targetName,
									progress.completed,
									progress.total
								)
								: sprintf(
									/* translators: 1: completed count, 2: total count */
									__( 'Uploading (%1$d/%2$d)…', 'wp-media-collections' ),
									progress.completed,
									progress.total
								) }
						</span>
						<span className="wpmc-upload-toast__pct">{ progress.percent }%</span>
					</div>
					<div className="wpmc-upload-toast__track">
						<div
							className="wpmc-upload-toast__fill"
							style={ { width: `${ Math.min( 100, Math.max( 0, progress.percent ) ) }%` } }
						/>
					</div>
				</>
			) : (
				<div className="wpmc-upload-toast__header">
					<span>{ progress.doneMessage }</span>
					<button
						type="button"
						className="wpmc-upload-toast__close"
						aria-label={ __( 'Dismiss', 'wp-media-collections' ) }
						onClick={ onDismiss }
					>
						×
					</button>
				</div>
			) }
		</div>
	);
}
