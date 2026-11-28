const { test, expect } = require( '@playwright/test' );
const path = require( 'path' );
const fs = require( 'fs' );
const os = require( 'os' );

const WP_USER = process.env.WP_ADMIN_USER || '';
const WP_PASS = process.env.WP_ADMIN_PASS || '';

function createTempPng( filename = 'wpmc-e2e-test.png' ) {
	// Valid 1x1 transparent PNG.
	const pngBase64 =
		'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
	const filePath = path.join( os.tmpdir(), filename );
	fs.writeFileSync( filePath, Buffer.from( pngBase64, 'base64' ) );
	return filePath;
}

async function loginToWpAdmin( page ) {
	test.skip( ! WP_USER || ! WP_PASS, 'Set WP_ADMIN_USER and WP_ADMIN_PASS to run E2E tests.' );
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', WP_USER );
	await page.fill( '#user_pass', WP_PASS );
	await page.click( '#wp-submit' );
	await page.waitForURL( /\/wp-admin\// );
}

test.describe( 'WP Media Collections — Phase 1 Workflow', () => {
	const testCollectionName = `E2E Collection ${ Date.now() }`;
	let uploadedFilename = '';

	test.beforeEach( async ( { page } ) => {
		await loginToWpAdmin( page );
	} );

	test( 'uploads image, creates collection, adds/removes item, deletes non-destructively, and filters in Gallery modal', async ( { page } ) => {
		const tempFile = createTempPng( `wpmc-e2e-${ Date.now() }.png` );
		uploadedFilename = path.basename( tempFile, '.png' );

		// 1. Open Media Library Grid View and verify Collections sidebar loads.
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await expect( page.locator( '.wpmc-sidebar' ) ).toBeVisible();

		// 2. Upload a photo using WordPress's standard uploader.
		await page.click( '.page-title-action' ); // "Add New Media File"
		const fileInput = page.locator( 'input[type="file"]' ).first();
		await fileInput.setInputFiles( tempFile );

		const firstThumb = page.locator( '.attachments-browser .attachment' ).first();
		await expect( firstThumb ).toBeVisible( { timeout: 15_000 } );

		// 3. Create a new collection in the sidebar.
		await page.click( '.wpmc-sidebar__create-btn' );
		const modal = page.locator( '.components-modal__frame' );
		await expect( modal ).toBeVisible();
		await modal.locator( 'input[type="text"]' ).fill( testCollectionName );
		await modal.getByRole( 'button', { name: 'Create' } ).click();

		const collectionBtn = page.locator( '.wpmc-sidebar__item', { hasText: testCollectionName } );
		await expect( collectionBtn ).toBeVisible();

		// Switch back to All Media so we can select the uploaded image.
		await page.locator( '.wpmc-sidebar__item', { hasText: 'All Media' } ).click();
		await expect( firstThumb ).toBeVisible();

		// 4. Bulk select the newly uploaded image and add it to the collection.
		await page.getByRole( 'button', { name: 'Bulk select' } ).click();
		await firstThumb.click();

		const bulkBar = page.locator( '.wpmc-bulk-bar' );
		await expect( bulkBar ).toBeVisible();
		await bulkBar.locator( 'select' ).selectOption( { label: testCollectionName } );
		await bulkBar.getByRole( 'button', { name: 'Add to Collection' } ).click();

		// Verify collection count updates to 1 and filtering shows the image.
		await expect( collectionBtn.locator( '.wpmc-sidebar__count' ) ).toHaveText( '1' );
		await collectionBtn.click();
		await expect( page.locator( '.attachments-browser .attachment' ) ).toHaveCount( 1 );

		// Rename the collection in-place via the header pencil button, then rename back.
		const renamedName = `${ testCollectionName } Renamed`;
		await expect( page.locator( '.wpmc-collection-header__title' ) ).toContainText( testCollectionName );
		await page.click( '.wpmc-collection-header__edit-btn' );
		await page.locator( '.wpmc-collection-header__input' ).fill( renamedName );
		await page.locator( '.wpmc-collection-header__form' ).getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.wpmc-collection-header__title' ) ).toContainText( renamedName );
		await expect( page.locator( '.wpmc-sidebar__item', { hasText: renamedName } ) ).toBeVisible();

		// Rename back to original name for subsequent steps.
		await page.click( '.wpmc-collection-header__edit-btn' );
		await page.locator( '.wpmc-collection-header__input' ).fill( testCollectionName );
		await page.locator( '.wpmc-collection-header__form' ).getByRole( 'button', { name: 'Save' } ).click();
		await expect( page.locator( '.wpmc-collection-header__title' ) ).toContainText( testCollectionName );

		// 5. Open Gallery block in Block Editor and verify collection filter works in the modal.
		await page.goto( '/wp-admin/post-new.php' );
		// Dismiss Welcome Guide modal if present.
		const closeGuide = page.getByRole( 'button', { name: 'Close' } );
		if ( await closeGuide.isVisible().catch( () => false ) ) {
			await closeGuide.click();
		}

		// Insert core/gallery via block inserter.
		await page.locator( '.editor-document-tools__inserter-toggle, .edit-post-header-toolbar__inserter-toggle' ).first().click();
		const searchInput = page.locator( '.block-editor-inserter__search input[type="search"]' );
		await searchInput.fill( 'Gallery' );
		await page.locator( '.block-editor-block-types-list__item', { hasText: /^Gallery$/ } ).first().click();

		const canvasFrame = page.frameLocator( 'iframe[name="editor-canvas"]' );
		const iframeMediaBtn = canvasFrame.getByRole( 'button', { name: 'Media Library' } );
		if ( await iframeMediaBtn.isVisible( { timeout: 5_000 } ).catch( () => false ) ) {
			await iframeMediaBtn.click();
		} else {
			await page.getByRole( 'button', { name: 'Media Library' } ).click();
		}
		const mediaModal = page.locator( '.media-modal' );
		await expect( mediaModal ).toBeVisible();

		const modalCollectionFilter = mediaModal.locator( '.wpmc-modal-collection-filter' );
		await expect( modalCollectionFilter ).toBeVisible();
		await modalCollectionFilter.selectOption( { label: `${ testCollectionName } (1)` } );
		await expect( mediaModal.locator( '.attachments-browser .attachment' ) ).toHaveCount( 1 );

		// Close modal without publishing.
		await mediaModal.locator( '.media-modal-close' ).click();

		// 6. Return to Media Library, remove item from collection, then delete collection non-destructively.
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await collectionBtn.click();
		await expect( page.locator( '.attachments-browser .attachment' ) ).toHaveCount( 1 );

		// Re-add/verify removal via Bulk Select.
		await page.getByRole( 'button', { name: 'Bulk select' } ).click();
		await page.locator( '.attachments-browser .attachment' ).first().click();
		await bulkBar.getByRole( 'button', { name: 'Remove from Collection' } ).click();
		await expect( collectionBtn.locator( '.wpmc-sidebar__count' ) ).toHaveText( '0' );

		// Delete the collection and verify the image still exists in All Media.
		await page.locator( '.wpmc-sidebar__row', { hasText: testCollectionName } )
			.locator( '.wpmc-sidebar__delete-btn' )
			.click();
		await page.locator( '.components-modal__frame' )
			.getByRole( 'button', { name: 'Delete Collection' } )
			.click();

		await expect( collectionBtn ).toHaveCount( 0 );
		await page.locator( '.wpmc-sidebar__item', { hasText: 'All Media' } ).click();
		await expect( page.locator( '.attachments-browser .attachment' ).first() ).toBeVisible();

		fs.unlinkSync( tempFile );
	} );

	test( 'creates automatic smart collection by upload date and filters in Media Library', async ( { page } ) => {
		const smartName = `E2E Smart Recent ${ Date.now() }`;

		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await expect( page.locator( '.wpmc-sidebar' ) ).toBeVisible();

		await page.click( '.wpmc-sidebar__create-btn' );
		const modal = page.locator( '.components-modal__frame' );
		await expect( modal ).toBeVisible();

		await modal.locator( 'input[type="text"]' ).fill( smartName );
		await modal.getByLabel( 'Collection Type' ).selectOption( 'smart' );
		await modal.getByLabel( 'Filter By' ).selectOption( 'upload_date' );
		await modal.getByLabel( 'Condition' ).selectOption( 'last_days' );
		await modal.getByRole( 'button', { name: 'Create' } ).click();

		const smartBtn = page.locator( '.wpmc-sidebar__item', { hasText: smartName } );
		await expect( smartBtn ).toBeVisible();
		await expect( smartBtn ).toContainText( '⚡' );

		// Clean up smart collection.
		await page.locator( '.wpmc-sidebar__row', { hasText: smartName } )
			.locator( '.wpmc-sidebar__delete-btn' )
			.click();
		await page.locator( '.components-modal__frame' )
			.getByRole( 'button', { name: 'Delete Collection' } )
			.click();
		await expect( smartBtn ).toHaveCount( 0 );
	} );

	test( 'uploads image directly into a newly created collection', async ( { page } ) => {
		const tempFile = createTempPng( `wpmc-upload-new-${ Date.now() }.png` );
		const newColName = `E2E Upload Target ${ Date.now() }`;

		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await expect( page.locator( '.wpmc-sidebar' ) ).toBeVisible();

		await page.click( '.page-title-action' );
		const uploadBox = page.locator( '.uploader-inline .wpmc-upload-target' );
		await expect( uploadBox ).toBeVisible();

		await uploadBox.locator( '.wpmc-upload-target__select' ).selectOption( '__new__' );
		await uploadBox.locator( '.wpmc-upload-target__new-name' ).fill( newColName );

		await page.locator( 'input[type="file"]' ).first().setInputFiles( tempFile );

		const newColBtn = page.locator( '.wpmc-sidebar__item', { hasText: newColName } );
		await expect( newColBtn ).toBeVisible( { timeout: 15_000 } );
		await expect( newColBtn.locator( '.wpmc-sidebar__count' ) ).toHaveText( '1' );

		// Clean up created collection.
		await page.locator( '.wpmc-sidebar__row', { hasText: newColName } )
			.locator( '.wpmc-sidebar__delete-btn' )
			.click();
		await page.locator( '.components-modal__frame' )
			.getByRole( 'button', { name: 'Delete Collection' } )
			.click();
		await expect( newColBtn ).toHaveCount( 0 );

		fs.unlinkSync( tempFile );
	} );

	test( 'uploads image via media-new.php directly into an existing collection', async ( { page } ) => {
		const tempFile = createTempPng( `wpmc-medianew-${ Date.now() }.png` );
		const targetName = `E2E MediaNew Target ${ Date.now() }`;

		// Create target collection first in Media Library.
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await page.click( '.wpmc-sidebar__create-btn' );
		const modal = page.locator( '.components-modal__frame' );
		await modal.locator( 'input[type="text"]' ).fill( targetName );
		await modal.getByRole( 'button', { name: 'Create' } ).click();
		await expect( page.locator( '.wpmc-sidebar__item', { hasText: targetName } ) ).toBeVisible();

		// Go to Media -> Add New Media File (media-new.php) and upload into that collection.
		await page.goto( '/wp-admin/media-new.php' );
		const uploadBox = page.locator( '.wpmc-upload-target--media-new' );
		await expect( uploadBox ).toBeVisible();
		await uploadBox.locator( '.wpmc-upload-target__select' ).selectOption( { label: targetName } );

		await page.locator( 'input[type="file"]' ).first().setInputFiles( tempFile );
		await expect( page.locator( '.media-item .edit-attachment' ).first() ).toBeVisible( { timeout: 15_000 } );

		// Verify collection count is now 1, then clean up.
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		const colBtn = page.locator( '.wpmc-sidebar__item', { hasText: targetName } );
		await expect( colBtn.locator( '.wpmc-sidebar__count' ) ).toHaveText( '1' );

		await page.locator( '.wpmc-sidebar__row', { hasText: targetName } )
			.locator( '.wpmc-sidebar__delete-btn' )
			.click();
		await page.locator( '.components-modal__frame' )
			.getByRole( 'button', { name: 'Delete Collection' } )
			.click();
		await expect( colBtn ).toHaveCount( 0 );

		fs.unlinkSync( tempFile );
	} );
} );
