/**
 * Internal dependencies
 */
import { expect, test } from '../utils/fixtures';
import { CONNECTION_TO_SECOND, setOption, uniqueTitle } from '../utils/helpers';

test.describe( 'Settings', () => {
	test.afterEach( async ( { requestUtils, second } ) => {
		await setOption( requestUtils, 'dt_settings', null );
		await setOption( second, 'dt_settings', null );
	} );

	test( 'saves the settings', async ( { admin, page, requestUtils } ) => {
		await setOption( requestUtils, 'dt_settings', {
			override_author_byline: true,
			media_handling: 'featured',
		} );
		const byline = page.getByRole( 'checkbox', {
			name: /replace the author name/,
		} );
		const media = ( name: RegExp ) => page.getByRole( 'radio', { name } );

		await admin.visitAdminPage( 'admin.php', 'page=distributor-settings' );
		await expect( byline ).toBeChecked();
		await expect( media( /featured image only/ ) ).toBeChecked();

		await byline.uncheck();
		await media( /any attached images/ ).check();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await page.waitForURL( /settings-updated/ );
		await expect( byline ).not.toBeChecked();
		await expect( media( /any attached images/ ) ).toBeChecked();

		await byline.check();
		await media( /featured image only/ ).check();
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await page.waitForLoadState();
		await expect( byline ).toBeChecked();
		await expect( media( /featured image only/ ) ).toBeChecked();
	} );

	test( 'credits a distributed post to the origin site only when the setting is on', async ( {
		distributor,
		page,
		requestUtils,
		second,
	} ) => {
		const title = uniqueTitle( 'Byline' );
		const { id } = await requestUtils.createPost( {
			title,
			status: 'publish',
		} );
		await distributor.push( id, CONNECTION_TO_SECOND );
		const { link } = await distributor.getCopy( title );
		const byline = page.locator( '.byline a' );

		await setOption( second, 'dt_settings', {
			override_author_byline: true,
		} );
		await page.goto( link );
		await expect( byline ).toHaveText( 'Main Site' );

		await setOption( second, 'dt_settings', {
			override_author_byline: false,
		} );
		await page.goto( link );
		await expect( byline ).toHaveText( 'admin' );
	} );
} );
