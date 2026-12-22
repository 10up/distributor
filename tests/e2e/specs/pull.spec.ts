/**
 * External dependencies
 */
import type { APIRequestContext, Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { expect, test } from '../utils/fixtures';
import {
	getStoredPost,
	SECOND_USER,
	setOption,
	siteUtils,
	uniqueTitle,
} from '../utils/helpers';

/**
 * Whether the pull screen's table lists a post.
 *
 * @param page  Page showing the pull screen.
 * @param title Post title.
 * @return Locator of the post's row.
 */
const row = ( page: Page, title: string ) =>
	page.locator( '.wp-list-table tbody tr' ).filter( { hasText: title } );

test.describe( 'Network pull', () => {
	test( 'moves a post from the New tab to the Pulled tab', async ( {
		distributor,
		page,
		requestUtils,
	} ) => {
		const title = uniqueTitle( 'Pulled' );
		const { id } = await requestUtils.createPost( {
			title,
			status: 'publish',
		} );

		await distributor.openPullScreen();
		await expect( row( page, title ) ).toBeVisible();
		for ( const status of [ 'pulled', 'skipped' ] as const ) {
			await distributor.openPullScreen( { status } );
			await expect( row( page, title ) ).toHaveCount( 0 );
		}

		await distributor.pull( id );

		await distributor.openPullScreen( { status: 'pulled' } );
		await expect( row( page, title ) ).toBeVisible();
		await distributor.openPullScreen();
		await expect( row( page, title ) ).toHaveCount( 0 );
		// The pull screen's "Pull as draft" box is checked by default.
		expect( ( await distributor.getCopy( title ) ).status ).toBe( 'draft' );
	} );

	test( 'moves a skipped post to the Skipped tab without copying it', async ( {
		distributor,
		page,
		requestUtils,
		second,
	} ) => {
		const title = uniqueTitle( 'Skipped' );
		const { id } = await requestUtils.createPost( {
			title,
			status: 'publish',
		} );

		await distributor.openPullScreen();
		await distributor.applyPullAction( id, 'bulk-skip' );

		await distributor.openPullScreen( { status: 'skipped' } );
		await expect( row( page, title ) ).toBeVisible();
		await distributor.openPullScreen();
		await expect( row( page, title ) ).toHaveCount( 0 );
		expect(
			await second.rest( {
				path: '/wp/v2/posts',
				params: { search: title, status: 'any' },
			} )
		).toEqual( [] );
	} );

	test( 'searches for posts to pull', async ( {
		distributor,
		page,
		requestUtils,
	} ) => {
		const match = uniqueTitle( 'Findable two words' );
		const other = uniqueTitle( 'Unrelated' );
		for ( const title of [ match, other ] ) {
			await requestUtils.createPost( { title, status: 'publish' } );
		}

		await distributor.openPullScreen();
		await page.locator( '#post-search-input' ).fill( 'findable words' );
		await page.locator( '#search-submit' ).click();

		await expect( row( page, match ) ).toBeVisible();
		await expect( row( page, other ) ).toHaveCount( 0 );
	} );
} );

/**
 * The pull screen takes the source site from the query string, so it has to be
 * checked against the sites the user can pull from.
 *
 * The user here administers the main and second sites, so they have a working
 * connection on the pull screen and a valid bulk action nonce, but they aren't
 * a member of the third site.
 */
test.describe( 'Pulling from a site the user is not a member of', () => {
	const title = uniqueTitle( 'Unauthorized' );
	let privatePostId: number;
	let thirdBlogId: number;

	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeAll( async ( { baseURL } ) => {
		const third = await siteUtils( baseURL, 'third' );
		( { id: privatePostId } = await third.createPost( {
			title,
			status: 'private',
		} ) );
		( { blog_id: thirdBlogId } = await getStoredPost(
			third,
			privatePostId
		) );
		await third.request.dispose();
	} );

	test.beforeEach( async ( { page, second } ) => {
		// The log records every site pulled from, so start from a known state.
		await setOption( second, 'dt_sync_log', null );

		await page.request.post( '/wp-login.php', {
			form: { log: SECOND_USER.username, pwd: SECOND_USER.password },
		} );
		await page.goto( '/second/wp-admin/admin.php?page=pull' );
	} );

	/**
	 * Requests a pull screen action the way its form does.
	 *
	 * @param page   Page showing the pull screen, for its nonce.
	 * @param action Pull screen action.
	 * @param blogId Site to pull from.
	 * @param postId Post on that site.
	 * @return HTTP status: 302 when the action was handled.
	 */
	async function requestAction(
		page: Page,
		action: 'syndicate' | 'skip',
		blogId: number,
		postId: number
	): Promise< number > {
		const nonce = await page
			.locator( '#posts-filter input[name="_wpnonce"]' )
			.inputValue();
		const client: APIRequestContext = page.request;
		const response = await client.get( '/second/wp-admin/admin.php', {
			params: {
				page: 'pull',
				action,
				connection_type: 'internal',
				connection_id: blogId,
				pull_post_type: 'post',
				'post[]': postId,
				_wpnonce: nonce,
			},
			headers: { Referer: page.url() },
			maxRedirects: 0,
		} );

		return response.status();
	}

	test( 'is not offered', async ( { page } ) => {
		const connections = page.locator( '#pull_connections' );
		await expect( connections ).toContainText( /localhost/ );
		await expect( connections ).not.toContainText( 'third' );
	} );

	test( 'does not copy the post', async ( { page, second } ) => {
		expect(
			await requestAction( page, 'syndicate', thirdBlogId, privatePostId )
		).toBe( 200 );
		expect(
			await second.rest( {
				path: '/wp/v2/posts',
				params: { search: title, status: 'any' },
			} )
		).toEqual( [] );
	} );

	test( 'does not record the post as skipped', async ( {
		page,
		requestUtils,
		second,
	} ) => {
		const { id } = await requestUtils.createPost( {
			title: uniqueTitle( 'Authorized' ),
			status: 'publish',
		} );

		// The same request works for a site the user can pull from.
		expect( await requestAction( page, 'skip', 1, id ) ).toBe( 302 );
		expect(
			await requestAction( page, 'skip', thirdBlogId, privatePostId )
		).toBe( 200 );

		const { value } = ( await second.rest( {
			path: '/distributor-e2e/v1/options/dt_sync_log',
		} ) ) as { value: Record< string, unknown > };
		expect( Object.keys( value ) ).toEqual( [ '1' ] );
	} );
} );
