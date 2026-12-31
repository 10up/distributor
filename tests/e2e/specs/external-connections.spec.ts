/**
 * Internal dependencies
 */
import { expect, test } from '../utils/fixtures';
import { uniqueTitle } from '../utils/helpers';

test.describe( 'External connections', () => {
	test.beforeEach( async ( { admin, page } ) => {
		await admin.visitAdminPage(
			'post-new.php',
			'post_type=dt_ext_connection'
		);
		await page.locator( '.manual-setup-button' ).click();
	} );

	test( 'creates a connection that is listed as working', async ( {
		admin,
		baseURL,
		page,
	} ) => {
		const name = uniqueTitle( 'Connection' );

		await page.locator( '#title' ).fill( name );
		await page.locator( '#dt_username' ).fill( 'admin' );
		await page.locator( '#dt_password' ).fill( 'password' );
		await page
			.locator( '#dt_external_connection_url' )
			.pressSequentially( `${ baseURL }second/wp-json` );
		await expect( page.locator( '.endpoint-result' ) ).toHaveText(
			'Connection established.'
		);
		await page.locator( '#create-connection' ).click();
		await page.waitForURL( /post\.php\?post=\d+/ );

		await admin.visitAdminPage( 'admin.php', 'page=distributor' );
		await expect(
			page
				.getByRole( 'row' )
				.filter( { hasText: name } )
				.locator( '.connection-status' )
		).toHaveClass( /\bvalid\b/ );
	} );

	test( "suggests the REST API URL for a site's address", async ( {
		baseURL,
		page,
	} ) => {
		await page
			.locator( '#dt_external_connection_url' )
			.pressSequentially( `${ baseURL }second` );

		await expect( page.locator( '.endpoint-result' ) ).toContainText(
			'Did you mean'
		);
		await expect(
			page.locator( '.endpoint-result .suggest' )
		).toContainText( `${ baseURL }second/wp-json` );
	} );

	test( 'reports that a URL has no connection', async ( { page } ) => {
		await page
			.locator( '#dt_external_connection_url' )
			.pressSequentially( 'http://distributor.invalid' );

		await expect( page.locator( '.endpoint-result' ) ).toHaveText(
			'No connection found.'
		);
	} );

	test( 'reports invalid credentials', async ( { baseURL, page } ) => {
		await page.locator( '#dt_username' ).fill( 'invalid_username' );
		await page.locator( '#dt_password' ).fill( 'invalid_password' );
		await page
			.locator( '#dt_external_connection_url' )
			.pressSequentially( `${ baseURL }second/wp-json` );

		await expect( page.locator( '.endpoint-result' ) ).toHaveText(
			'Authentication failed due to insufficient or invalid credentials.'
		);
	} );

	test( 'names the connection after its URL', async ( { page } ) => {
		await page
			.locator( '#dt_external_connection_url' )
			.pressSequentially( 'http://distributor.invalid' );
		await page.locator( '#create-connection' ).click();

		await expect( page.locator( '#title' ) ).toHaveValue(
			'distributor.invalid'
		);
	} );

	test( 'lists a connection without a URL as failing', async ( {
		admin,
		page,
	} ) => {
		const name = uniqueTitle( 'Connection' );

		await page.locator( '#title' ).fill( name );
		await page.locator( '#create-connection' ).click();
		await page.waitForURL( /post\.php\?post=\d+/ );

		await admin.visitAdminPage( 'admin.php', 'page=distributor' );
		await expect(
			page
				.getByRole( 'row' )
				.filter( { hasText: name } )
				.locator( '.connection-status' )
		).toHaveClass( /\berror\b/ );
	} );
} );
