jest.mock( '@wordpress/element', () => ( {
	useState: jest.fn(),
	useMemo: jest.fn(),
} ) );
jest.mock( '@wordpress/components', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/i18n', () => ( { __: ( s ) => s } ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
	use: jest.fn(),
	createNonceMiddleware: jest.fn(),
} ), { virtual: true } );

import { buildCollectionTree } from './CollectionsSidebar';

describe( 'buildCollectionTree', () => {
	const sample = [
		{ id: 1, name: 'Summer 2026', parent_id: 0, count: 5 },
		{ id: 2, name: 'Portraits', parent_id: 1, count: 3 },
		{ id: 3, name: 'Candid', parent_id: 2, count: 1 },
		{ id: 4, name: 'Winter', parent_id: 0, count: 2 },
	];

	it( 'flattens nested collections with correct depth', () => {
		const tree = buildCollectionTree( sample );
		expect( tree.map( ( c ) => [ c.id, c.depth ] ) ).toEqual( [
			[ 1, 0 ],
			[ 2, 1 ],
			[ 3, 2 ],
			[ 4, 0 ],
		] );
	} );

	it( 'filters collections by search term at depth 0', () => {
		const tree = buildCollectionTree( sample, 'port' );
		expect( tree.map( ( c ) => [ c.id, c.depth ] ) ).toEqual( [ [ 2, 0 ] ] );
	} );

	it( 'hides descendants when parent is collapsed', () => {
		const tree = buildCollectionTree( sample, '', new Set( [ 1 ] ) );
		expect( tree.map( ( c ) => c.id ) ).toEqual( [ 1, 4 ] );
	} );
} );
