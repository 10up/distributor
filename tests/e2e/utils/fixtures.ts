/**
 * The WordPress test fixtures, extended with the network's second site and the
 * screens that distribute posts to it.
 */

/**
 * External dependencies
 */
import type { Locator, Page } from '@playwright/test';

/**
 * WordPress dependencies
 */
import { expect, test as base } from '@wordpress/e2e-test-utils-playwright';
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	CONNECTION_TO_MAIN,
	CONNECTION_TO_SECOND,
	getStoredPost,
	NETWORK_SECOND,
	siteUtils,
} from './helpers';
import type { StoredPost } from './helpers';

/** A distributed copy on the second site. */
type Copy = StoredPost & { id: number; link: string };

/** Distributes posts from the main site to the second site through the UI. */
class Distributor {
	readonly page: Page;
	readonly second: RequestUtils;
	readonly pushMenu: Locator;
	readonly connections: Locator;
	readonly selectedConnections: Locator;

	constructor( page: Page, second: RequestUtils ) {
		this.page = page;
		this.second = second;
		this.pushMenu = page.locator( '#wp-admin-bar-distributor' );
		this.connections = page.locator(
			'#distributor-push-wrapper .new-connections-list .add-connection'
		);
		this.selectedConnections = page.locator(
			'#distributor-push-wrapper .selected-connections-list > *'
		);
	}

	/**
	 * Opens a post of the main site for editing, then its push menu.
	 *
	 * @param postId Post ID.
	 */
	async openPushMenu( postId: number ) {
		await this.page.goto(
			`/wp-admin/post.php?post=${ postId }&action=edit`
		);
		await this.pushMenu.locator( '> a' ).hover();
		await expect( this.connections.first() ).toBeVisible();
	}

	/**
	 * Pushes a post of the main site to a connection from the push menu.
	 *
	 * @param postId          Post ID.
	 * @param connection      Name or URL the menu lists the connection under.
	 * @param options
	 * @param options.asDraft Whether to keep the "As draft" box checked.
	 */
	async push(
		postId: number,
		connection: string | RegExp,
		{ asDraft = false } = {}
	) {
		await this.openPushMenu( postId );
		await this.connections.filter( { hasText: connection } ).click();
		await this.page
			.getByRole( 'checkbox', { name: 'As draft' } )
			.setChecked( asDraft );
		await this.page
			.getByRole( 'button', { name: 'Distribute', exact: true } )
			.click();
		await expect(
			this.page.getByText( 'Post successfully distributed.' )
		).toBeVisible( { timeout: 30_000 } );
	}

	/**
	 * Opens the second site's pull screen.
	 *
	 * @param options
	 * @param options.connection Name of the connection to pull from. Defaults to the main site as a network connection.
	 * @param options.status     Tab to open.
	 */
	async openPullScreen( {
		connection,
		status = 'new',
	}: {
		connection?: string;
		status?: 'new' | 'pulled' | 'skipped';
	} = {} ) {
		await this.page.goto(
			`/second/wp-admin/admin.php?page=pull&status=${ status }`
		);

		const select = this.page.locator( '#pull_connections' );
		const label = ( name: Locator ) =>
			name.evaluate( ( option ) => option.textContent?.trim() ?? '' );
		const wanted = await label(
			select
				.locator( 'option' )
				.filter( { hasText: connection ?? /^localhost(:\d+)?$/ } )
		);

		// Changing the connection loads its posts.
		if ( wanted !== ( await label( select.locator( ':checked' ) ) ) ) {
			await Promise.all( [
				this.page.waitForURL( /connection_id=/ ),
				select.selectOption( { label: wanted } ),
			] );
		}
	}

	/**
	 * Applies a bulk action to a post on the open pull screen.
	 *
	 * @param postId Post ID on the origin site.
	 * @param action Label of the bulk action.
	 */
	async applyPullAction( postId: number, action: string ) {
		await this.page.locator( `#cb-select-${ postId }` ).check();
		await this.page
			.locator( '#bulk-action-selector-top' )
			.selectOption( action );
		await Promise.all( [
			this.page.waitForURL( /status=(pulled|skipped|new)/ ),
			this.page.locator( '#doaction' ).click(),
		] );
	}

	/**
	 * Pulls a post of the main site into the second site from the pull screen.
	 *
	 * @param postId     Post ID on the main site.
	 * @param connection Name of the connection. Defaults to the network connection.
	 */
	async pull( postId: number, connection?: string ) {
		await this.openPullScreen( { connection } );
		await this.applyPullAction( postId, 'bulk-syndicate' );
	}

	/**
	 * Returns the one copy of a post on the second site.
	 *
	 * @param title Title of the origin post.
	 * @return The copy as stored.
	 */
	async getCopy( title: string ): Promise< Copy > {
		const posts = ( await this.second.rest( {
			path: '/wp/v2/posts',
			params: { search: title, status: 'any' },
		} ) ) as { id: number; link: string }[];
		expect( posts, `Copies of "${ title }"` ).toHaveLength( 1 );
		const [ { id, link } ] = posts;

		return { ...( await getStoredPost( this.second, id ) ), id, link };
	}
}

/** Every way a post gets from the main site to the second site. */
export const METHODS: {
	name: string;
	distribute: ( distributor: Distributor, postId: number ) => Promise< void >;
	uploadsPath: string;
}[] = [
	{
		name: 'pushing to a network connection',
		distribute: ( distributor, id ) =>
			distributor.push( id, NETWORK_SECOND ),
		// Core builds these from the main site's URL while switched to another
		// site. See https://core.trac.wordpress.org/ticket/25650.
		uploadsPath: '/wp-content/uploads/sites/2/',
	},
	{
		name: 'pulling from a network connection',
		distribute: ( distributor, id ) => distributor.pull( id ),
		uploadsPath: '/second/wp-content/uploads/',
	},
	{
		name: 'pushing to an external connection',
		distribute: ( distributor, id ) =>
			distributor.push( id, CONNECTION_TO_SECOND ),
		uploadsPath: '/second/wp-content/uploads/',
	},
	{
		name: 'pulling from an external connection',
		distribute: ( distributor, id ) =>
			distributor.pull( id, CONNECTION_TO_MAIN ),
		uploadsPath: '/second/wp-content/uploads/',
	},
];

export const test = base.extend<
	{ distributor: Distributor },
	{ second: RequestUtils }
>( {
	// Request utils of the network's second site.
	second: [
		async ( {}, provide, workerInfo ) => {
			const second = await siteUtils(
				workerInfo.project.use.baseURL,
				'second'
			);
			await provide( second );
			await second.request.dispose();
		},
		{ scope: 'worker' },
	],
	distributor: async ( { page, second }, provide ) => {
		await provide( new Distributor( page, second ) );
	},
} );

export { expect };
