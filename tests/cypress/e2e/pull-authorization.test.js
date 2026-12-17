import { randomName } from '../support/functions';

/**
 * The pull screen takes the source site from the query string. These tests
 * check it is validated against the sites the user is authorized to pull from,
 * rather than trusted.
 *
 * The `second` user administers the main site and the second site, so they have
 * a working connection on the pull screen and a valid bulk action nonce, but
 * they are not a member of the third site.
 */
describe( 'Pull authorization', () => {
	const canary = `unauthorized-pull-canary-${ randomName() }`;
	let privatePostId;
	let unauthorizedBlogId;

	before( () => {
		cy.login();
		cy.networkActivatePlugin( 'distributor' );

		// A site the attacking user is not a member of.
		cy.wpCli(
			'wp site create --slug=third --title=ThirdSite --email=admin@example.com',
			true
		);

		cy.wpCli( 'wp site list --fields=blog_id,url --format=json' ).then(
			( response ) => {
				const sites = JSON.parse( response.stdout );
				const unauthorized = sites.find( ( site ) =>
					site.url.includes( '/third/' )
				);

				unauthorizedBlogId = unauthorized.blog_id;
			}
		);

		cy.wpCli(
			`wp post create --post_title=${ canary } --post_status=private --porcelain --url=localhost/third`
		).then( ( response ) => {
			privatePostId = parseInt( response.stdout.trim(), 10 );
		} );
	} );

	beforeEach( () => {
		cy.login( 'second', 'password' );
	} );

	it( 'Should not offer an unauthorized site to pull from', () => {
		cy.visit( 'second/wp-admin/admin.php?page=pull' );

		cy.get( '#pull_connections' ).should( 'exist' );
		cy.get( '#pull_connections' ).should( 'not.contain', 'ThirdSite' );
	} );

	it( 'Should not pull a post from an unauthorized site', () => {
		cy.visit( 'second/wp-admin/admin.php?page=pull' );

		cy.get( '#posts-filter input[name="_wpnonce"]' )
			.invoke( 'val' )
			.then( ( nonce ) => {
				// Direct request to manipulate URL to use an authorized site ID.
				cy.request( {
					url:
						`/second/wp-admin/admin.php?page=pull&action=syndicate` +
						`&connection_type=internal&connection_id=${ unauthorizedBlogId }` +
						`&pull_post_type=post&post[]=${ privatePostId }&_wpnonce=${ nonce }`,
					failOnStatusCode: false,
				} ).then( ( response ) => {
					expect( response.redirects || [] ).to.have.length(
						0,
						'The pull should not be handled.'
					);
				} );
			} );

		cy.wpCli(
			'wp post list --post_type=post --post_status=any --format=json --fields=post_title --url=localhost/second'
		)
			.its( 'stdout' )
			.should( 'not.contain', canary );
	} );

	it( 'Should not skip a post on an unauthorized site', () => {
		// The log records every site pulled from, so start from a known state.
		cy.wpCli( 'wp option delete dt_sync_log --url=localhost/second', true );

		cy.visit( 'second/wp-admin/admin.php?page=pull' );

		cy.get( '#posts-filter input[name="_wpnonce"]' )
			.invoke( 'val' )
			.then( ( nonce ) => {
				// Direct request to manipulate URL to use an authorized site ID.
				cy.request( {
					url:
						`/second/wp-admin/admin.php?page=pull&action=skip` +
						`&connection_type=internal&connection_id=${ unauthorizedBlogId }` +
						`&post[]=${ privatePostId }&_wpnonce=${ nonce }`,
					failOnStatusCode: false,
				} ).then( ( response ) => {
					expect( response.redirects || [] ).to.have.length(
						0,
						'The skip should not be handled.'
					);
				} );
			} );

		cy.wpCli(
			'wp option get dt_sync_log --format=json --url=localhost/second',
			true
		)
			.its( 'stdout' )
			.should( 'not.contain', `"${ unauthorizedBlogId }":` );
	} );
} );
