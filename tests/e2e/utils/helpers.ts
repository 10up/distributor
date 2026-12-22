/**
 * Helpers shared by the E2E specs.
 */

/**
 * External dependencies
 */
import { execFileSync } from 'child_process';
import { request } from '@playwright/test';

/**
 * WordPress dependencies
 */
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

/** Name of the main site's external connection to the second site. */
export const CONNECTION_TO_SECOND = 'External Site Two';

/** Name of the second site's external connection to the main site. */
export const CONNECTION_TO_MAIN = 'External Site One';

/** How the push menu lists the second site as a network connection. */
export const NETWORK_SECOND = /localhost(:\d+)?\/second/;

/** An administrator of the main and second sites who isn't in the third site. */
export const SECOND_USER = { username: 'second', password: 'password' };

/** A post as the helper plugin's /distributor-e2e/v1/posts route returns it. */
export type StoredPost = {
	blog_id: number;
	title: string;
	content: string;
	status: string;
	meta: Record< string, any >;
	categories: string[];
	tags: string[];
};

/** Options the helper plugin's /distributor-e2e/v1/options route accepts. */
type OptionName =
	'distributor_registered_data_with_type' | 'dt_settings' | 'dt_sync_log';

/**
 * Runs a command in a container of the test environment and returns its output.
 *
 * On failure the thrown error includes the command's error output.
 *
 * @param container Container name.
 * @param args      Command and arguments.
 * @return Trimmed standard output.
 */
export function wpEnvRun( container: string, args: string[] ): string {
	return execFileSync(
		'npm',
		[
			'run',
			'--silent',
			'wp-env:test',
			'--',
			'run',
			container,
			'--',
			...args,
		],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	).trim();
}

/**
 * Runs WP-CLI in the test environment and returns its output.
 *
 * Slow, so keep it out of per-test hooks.
 *
 * @param args WP-CLI arguments, without the leading `wp`.
 * @return Trimmed standard output.
 */
export function wpCli( args: string[] ): string {
	return wpEnvRun( 'cli', [ 'wp', ...args ] );
}

/**
 * Creates request utils for another site in the network, logged in as admin.
 *
 * @param baseURL URL of the main site.
 * @param slug    Slug of the site.
 * @return Request utils; dispose of their `request` after use.
 */
export async function siteUtils(
	baseURL: string | undefined,
	slug: string
): Promise< RequestUtils > {
	const siteURL = new URL( `/${ slug }/`, baseURL ).href;
	const requestContext = await request.newContext( { baseURL: siteURL } );
	const requestUtils = new RequestUtils( requestContext, {
		baseURL: siteURL,
	} );
	await requestUtils.setupRest();

	return requestUtils;
}

/**
 * Sets an option on a site, or deletes it when the value is null.
 *
 * @param site  Request utils of the site.
 * @param name  Option name.
 * @param value Option value.
 */
export async function setOption(
	site: RequestUtils,
	name: OptionName,
	value: unknown
): Promise< void > {
	await site.rest( {
		method: 'POST',
		path: `/distributor-e2e/v1/options/${ name }`,
		data: { value },
	} );
}

/**
 * Returns a post as stored, including protected meta.
 *
 * @param site Request utils of the site.
 * @param id   Post ID.
 * @return The stored post.
 */
export function getStoredPost(
	site: RequestUtils,
	id: number
): Promise< StoredPost > {
	return site.rest( { path: `/distributor-e2e/v1/posts/${ id }` } );
}

/**
 * Sets post meta on a site.
 *
 * @param site Request utils of the site.
 * @param id   Post ID.
 * @param meta Meta values by key.
 */
export async function setPostMeta(
	site: RequestUtils,
	id: number,
	meta: Record< string, unknown >
): Promise< void > {
	await site.rest( {
		method: 'POST',
		path: `/distributor-e2e/v1/posts/${ id }`,
		data: { meta },
	} );
}

/**
 * Activates or deactivates Classic Editor for the whole network, so both the
 * origin and the receiving site use it.
 *
 * @param site   Request utils of the main site.
 * @param active Whether it should be active.
 */
export async function setClassicEditor(
	site: RequestUtils,
	active: boolean
): Promise< void > {
	await site.rest( {
		method: 'PUT',
		path: '/wp/v2/plugins/classic-editor/classic-editor',
		data: { status: active ? 'network-active' : 'inactive' },
	} );
}

/**
 * Returns a title no other post has.
 *
 * @param prefix Readable start of the title.
 * @return The title.
 */
export function uniqueTitle( prefix: string ): string {
	return `${ prefix } ${ Math.random().toString( 36 ).slice( 2, 10 ) }`;
}
