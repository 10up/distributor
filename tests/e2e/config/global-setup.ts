/**
 * Runs once before the E2E suite.
 *
 * Turns the test site into a network of three sites with the plugin
 * network-activated, logs in as admin and saves the storage state every spec
 * reuses, then connects the first two sites to each other and resets them to a
 * known state.
 */

/**
 * External dependencies
 */
import { request } from '@playwright/test';
import type { FullConfig } from '@playwright/test';

/**
 * WordPress dependencies
 */
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

/**
 * Internal dependencies
 */
import {
	CONNECTION_TO_MAIN,
	CONNECTION_TO_SECOND,
	SECOND_USER,
	setClassicEditor,
	setOption,
	siteUtils,
	wpCli,
	wpEnvRun,
} from '../utils/helpers';

/** Constants `wp core multisite-convert` writes to wp-config.php. */
const NETWORK_CONSTANTS = [
	'WP_ALLOW_MULTISITE',
	'MULTISITE',
	'SUBDOMAIN_INSTALL',
	'DOMAIN_CURRENT_SITE',
	'PATH_CURRENT_SITE',
	'SITE_ID_CURRENT_SITE',
	'BLOG_ID_CURRENT_SITE',
];

/** The push menu is in the admin bar, which fullscreen mode hides. */
const EDITOR_PREFERENCES = { fullscreenMode: false, welcomeGuide: false };

/** Network option this setup writes once the network is ready for the specs. */
const READY_OPTION = 'distributor_e2e_network_ready';

/**
 * Whether the test site is a complete network built by this setup.
 *
 * @return True when the marker option is set.
 */
function isNetwork(): boolean {
	try {
		return '1' === wpCli( [ 'site', 'option', 'get', READY_OPTION ] );
	} catch {
		return false;
	}
}

/**
 * Makes the test site a network (subdirectory install) with the sites and the
 * user the specs expect.
 *
 * A fresh environment is a single site. The site is converted here rather than
 * with wp-env's "multisite" option, because that option writes MULTISITE into
 * the wp-config.php wp-env copies the PHPUnit config from, and the core test
 * suite then stops with a database error.
 *
 * Re-configuring the environment after this has run (a config change or
 * `start --update`) copies MULTISITE into the PHPUnit config as well. Recreate
 * the environment then: `npm run wp-env:test -- cleanup --force`, then
 * `npm run wp-env:test start`.
 *
 * @param siteUrl Site URL, with a trailing slash.
 */
function ensureNetwork( siteUrl: string ) {
	if ( isNetwork() ) {
		return;
	}

	const second = `--url=${ siteUrl }second/`;

	// Let WP-CLI rewrite wp-config.php and .htaccess whichever user owns the web root.
	wpEnvRun( 'wordpress', [ 'chmod', 'ugo+w', '/var/www/html' ] );

	for ( const constant of NETWORK_CONSTANTS ) {
		try {
			wpCli( [ 'config', 'delete', constant ] );
		} catch {
			// Not defined.
		}
	}

	wpCli( [ 'db', 'reset', '--yes' ] );
	wpCli( [
		'core',
		'install',
		`--url=${ siteUrl }`,
		'--title=Main Site',
		'--admin_user=admin',
		'--admin_password=password',
		'--admin_email=wordpress@example.com',
		'--skip-email',
	] );
	wpCli( [ 'rewrite', 'structure', '/%postname%/', '--hard' ] );
	wpCli( [ 'core', 'multisite-convert', '--title=Distributor Multisite' ] );
	// Converting sets the main site's /blog/ permalink structure; rebuild the rules for it.
	wpCli( [ 'rewrite', 'flush' ] );

	// WP-CLI can't write the rewrite rules a subdirectory network needs.
	wpEnvRun( 'cli', [
		'cp',
		'wp-content/plugins/distributor-e2e-helpers/multisite.htaccess',
		'.htaccess',
	] );

	// Administers the main and second sites, but isn't a member of the third.
	wpCli( [
		'user',
		'create',
		SECOND_USER.username,
		'second@example.com',
		`--user_pass=${ SECOND_USER.password }`,
		'--role=administrator',
	] );
	wpCli( [
		'site',
		'create',
		'--slug=second',
		'--title=Second Site',
		'--email=second@example.com',
	] );
	wpCli( [
		'site',
		'create',
		'--slug=third',
		'--title=ThirdSite',
		'--email=wordpress@example.com',
	] );

	// A classic theme, so posts show the byline Distributor filters.
	wpCli( [ 'theme', 'enable', 'twentytwentyone', '--network' ] );
	wpCli( [ 'theme', 'activate', 'twentytwentyone' ] );
	wpCli( [ 'theme', 'activate', 'twentytwentyone', second ] );

	wpCli( [
		'plugin',
		'activate',
		'distributor',
		'distributor-e2e-helpers',
		'Basic-Auth-master',
		'--network',
	] );

	// Keep the second site's IDs apart from the main site's, so a spec can't
	// pass because an ID that wasn't converted happens to match.
	wpCli( [
		'eval',
		'foreach ( [ "posts", "terms", "term_taxonomy" ] as $table ) { $GLOBALS["wpdb"]->query( "ALTER TABLE {$GLOBALS["wpdb"]->$table} AUTO_INCREMENT = 5000" ); }',
		second,
	] );

	// Admin edits the second site as a super admin, not as a member, and the
	// REST API only updates the preferences of a site's members.
	wpCli( [
		'user',
		'meta',
		'update',
		'admin',
		'wp_2_persisted_preferences',
		JSON.stringify( {
			'core/edit-post': EDITOR_PREFERENCES,
			_modified: new Date().toISOString(),
		} ),
		'--format=json',
	] );

	wpCli( [ 'site', 'option', 'update', READY_OPTION, '1' ] );

	if ( ! isNetwork() ) {
		throw new Error( 'Could not turn the test site into a network.' );
	}
}

async function globalSetup( config: FullConfig ) {
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const storageStatePath =
		typeof storageState === 'string' ? storageState : undefined;
	const siteUrl = new URL( '/', baseURL ).href;

	ensureNetwork( siteUrl );

	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath,
		baseURL,
	} );

	// Authenticate and save the storageState to disk.
	await requestUtils.setupRest();

	const second = await siteUtils( baseURL, 'second' );

	// Reset both sites before running the tests.
	await Promise.all( [
		requestUtils.deleteAllPosts(),
		requestUtils.deleteAllMedia(),
		setClassicEditor( requestUtils, false ),
		requestUtils.setPreferences( 'core/edit-post', EDITOR_PREFERENCES ),
		second.deleteAllPosts(),
		second.deleteAllMedia(),
		...[ requestUtils, second ].flatMap( ( site ) => [
			setOption( site, 'dt_settings', null ),
			setOption( site, 'dt_sync_log', null ),
			setOption( site, 'distributor_registered_data_with_type', null ),
		] ),
	] );

	// Connect the sites to each other over the REST API as well.
	for ( const [ site, title, url ] of [
		[ requestUtils, CONNECTION_TO_SECOND, `${ siteUrl }second/wp-json` ],
		[ second, CONNECTION_TO_MAIN, `${ siteUrl }wp-json` ],
	] as const ) {
		const { status } = ( await site.rest( {
			method: 'POST',
			path: '/distributor-e2e/v1/connections',
			data: { title, url },
		} ) ) as { status: { can_post?: string[] } };

		if ( ! status.can_post?.includes( 'post' ) ) {
			throw new Error(
				`Could not connect to ${ url }: ${ JSON.stringify( status ) }`
			);
		}
	}

	await second.request.dispose();
	await requestContext.dispose();
}

export default globalSetup;
