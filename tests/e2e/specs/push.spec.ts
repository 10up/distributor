/**
 * External dependencies
 */
import path from 'path';

/**
 * Internal dependencies
 */
import { expect, test } from '../utils/fixtures';
import {
	CONNECTION_TO_SECOND,
	NETWORK_SECOND,
	setPostMeta,
	uniqueTitle,
} from '../utils/helpers';

test.describe( 'Push menu', () => {
	test( 'is hidden until a post is published', async ( {
		admin,
		distributor,
		editor,
	} ) => {
		await admin.createNewPost( { title: uniqueTitle( 'Unpublished' ) } );
		await expect( distributor.pushMenu ).toBeHidden();

		await editor.publishPost();
		await expect( distributor.pushMenu ).toBeVisible();
	} );

	test( 'does not offer a connection the post was already pushed to', async ( {
		distributor,
		requestUtils,
	} ) => {
		const { id } = await requestUtils.createPost( {
			title: uniqueTitle( 'Pushed once' ),
			status: 'publish',
		} );
		await distributor.push( id, NETWORK_SECOND );

		await distributor.openPushMenu( id );

		await expect(
			distributor.connections.filter( { hasText: NETWORK_SECOND } )
		).toBeDisabled();
		await expect(
			distributor.connections.filter( { hasText: CONNECTION_TO_SECOND } )
		).toBeEnabled();
	} );

	test( 'selects and deselects connections', async ( {
		distributor,
		requestUtils,
	} ) => {
		const { id } = await requestUtils.createPost( {
			title: uniqueTitle( 'Selection' ),
			status: 'publish',
		} );
		const { connections, selectedConnections } = distributor;
		await distributor.openPushMenu( id );

		await connections.filter( { hasText: NETWORK_SECOND } ).click();
		await connections.filter( { hasText: CONNECTION_TO_SECOND } ).click();
		await expect( selectedConnections ).toHaveText( [
			NETWORK_SECOND,
			CONNECTION_TO_SECOND,
		] );

		await selectedConnections
			.filter( { hasText: NETWORK_SECOND } )
			.locator( '.remove-connection' )
			.click();
		await expect( selectedConnections ).toHaveText( [
			CONNECTION_TO_SECOND,
		] );

		await selectedConnections.locator( '.remove-connection' ).click();
		await expect( selectedConnections ).toHaveCount( 0 );
	} );
} );

test.describe( 'Network push', () => {
	test( 'creates a draft by default', async ( {
		distributor,
		requestUtils,
	} ) => {
		const title = uniqueTitle( 'Draft' );
		const { id } = await requestUtils.createPost( {
			title,
			status: 'publish',
		} );

		await distributor.push( id, NETWORK_SECOND, { asDraft: true } );

		expect( ( await distributor.getCopy( title ) ).status ).toBe( 'draft' );
	} );

	test( 'publishes the copy with its content, terms, meta and featured image', async ( {
		distributor,
		requestUtils,
	} ) => {
		const title = uniqueTitle( 'Everything' );
		const [ category, tag ] = await Promise.all(
			[ 'categories', 'tags' ].map(
				( taxonomy ) =>
					requestUtils.rest( {
						method: 'POST',
						path: `/wp/v2/${ taxonomy }`,
						data: { name: uniqueTitle( taxonomy ) },
					} ) as Promise< { id: number; name: string } >
			)
		);
		const image = await requestUtils.uploadMedia(
			path.resolve( 'assets/img/banner-772x250.png' )
		);
		const { id } = await requestUtils.createPost( {
			title,
			content: 'Test content',
			status: 'publish',
			categories: [ category.id ],
			tags: [ tag.id ],
			featured_media: image.id,
		} );
		await setPostMeta( requestUtils, id, {
			custom_meta_key: 'custom_meta_value',
		} );

		await distributor.push( id, NETWORK_SECOND );

		const copy = await distributor.getCopy( title );
		expect( copy ).toMatchObject( {
			title,
			status: 'publish',
			categories: [ category.name ],
			tags: [ tag.name ],
			meta: { custom_meta_key: 'custom_meta_value' },
		} );
		expect( copy.content ).toContain( 'Test content' );
		// An image on the second site, not the main site's ID.
		expect( Number( copy.meta._thumbnail_id ) ).toBeGreaterThan( 0 );
		expect( Number( copy.meta._thumbnail_id ) ).not.toBe( image.id );
	} );
} );
