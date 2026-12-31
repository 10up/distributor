/**
 * WordPress dependencies
 */
import type { Editor } from '@wordpress/e2e-test-utils-playwright';

/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { expect, test } from '../utils/fixtures';
import {
	CONNECTION_TO_SECOND,
	NETWORK_SECOND,
	uniqueTitle,
} from '../utils/helpers';

/**
 * Opens the Content Distribution panel of the post being edited.
 *
 * @param page   Page showing the block editor.
 * @param editor Editor utilities.
 */
async function openDistributionPanel( page: Page, editor: Editor ) {
	await editor.openDocumentSettingsSidebar();
	const settings = page.getByRole( 'region', { name: 'Editor settings' } );
	await settings.getByRole( 'tab', { name: 'Post' } ).click();
	const toggle = settings.getByRole( 'button', {
		name: 'Content Distribution',
	} );

	if ( 'false' === ( await toggle.getAttribute( 'aria-expanded' ) ) ) {
		await toggle.click();
	}
}

/**
 * The editor region holding the notices and the canvas.
 *
 * @param page Page showing the block editor.
 * @return Locator of the region.
 */
const editorContent = ( page: Page ) =>
	page.getByRole( 'region', { name: 'Editor content' } );

test.describe( 'Distributed posts', () => {
	test( 'counts the connections a post was distributed to', async ( {
		distributor,
		editor,
		page,
		requestUtils,
	} ) => {
		const { id } = await requestUtils.createPost( {
			title: uniqueTitle( 'Counted' ),
			status: 'publish',
		} );

		await distributor.push( id, NETWORK_SECOND );
		await page.reload();
		await openDistributionPanel( page, editor );
		await expect( page.locator( '#distributed-to' ) ).toHaveText(
			'Distributed to 1 connection.'
		);

		await distributor.push( id, CONNECTION_TO_SECOND );
		await page.reload();
		await openDistributionPanel( page, editor );
		await expect( page.locator( '#distributed-to' ) ).toHaveText(
			'Distributed to 2 connections.'
		);
	} );

	test( 'shows where a distributed copy came from', async ( {
		distributor,
		editor,
		page,
		requestUtils,
	} ) => {
		const title = uniqueTitle( 'Sourced' );
		const { id, link } = await requestUtils.createPost( {
			title,
			status: 'publish',
		} );
		await distributor.push( id, NETWORK_SECOND );
		const copy = await distributor.getCopy( title );

		// On the front end.
		await page.goto( copy.link );
		await expect( page.locator( 'link[rel=canonical]' ) ).toHaveAttribute(
			'href',
			link
		);
		const notice = page.locator(
			'#wp-admin-bar-distributor .syndicated-notice'
		);
		await expect( notice ).toContainText(
			'This post was distributed from'
		);
		await expect( notice ).toContainText( 'View the origin post.' );

		// In the editor.
		await page.goto(
			`/second/wp-admin/post.php?post=${ copy.id }&action=edit`
		);
		await expect( editorContent( page ) ).toContainText(
			/Distributed from Main Site\. This post is linked to the origin post\. Edits to the origin post will update this remote version\./
		);
		await openDistributionPanel( page, editor );
		await expect( page.locator( '#distributed-from' ) ).toContainText(
			'Pulled & linked on'
		);
	} );

	test( 'locks a linked copy until it is unlinked', async ( {
		distributor,
		page,
		requestUtils,
	} ) => {
		const title = uniqueTitle( 'Linked' );
		const { id } = await requestUtils.createPost( {
			title,
			status: 'publish',
		} );
		await distributor.push( id, NETWORK_SECOND );
		const copy = await distributor.getCopy( title );
		const visualEditor = page.locator( '.edit-post-visual-editor' );

		await page.goto(
			`/second/wp-admin/post.php?post=${ copy.id }&action=edit`
		);
		await expect( visualEditor ).toHaveCSS( 'pointer-events', 'none' );

		await page
			.getByRole( 'link', { name: 'Unlink from the origin post.' } )
			.click();
		await expect( editorContent( page ) ).toContainText(
			/Originally distributed from Main Site\. This post has been unlinked from the origin post\. Edits to the origin post will not update this remote version\./
		);
		await expect( visualEditor ).not.toHaveCSS( 'pointer-events', 'none' );
	} );
} );
