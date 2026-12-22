/**
 * External dependencies
 */
import path from 'path';

/**
 * Internal dependencies
 */
import { expect, METHODS, test } from '../utils/fixtures';
import {
	setClassicEditor,
	setOption,
	setPostMeta,
	uniqueTitle,
} from '../utils/helpers';

type Media = Awaited<
	ReturnType<
		import( '@wordpress/e2e-test-utils-playwright' ).RequestUtils[ 'uploadMedia' ]
	>
>;

const TWEET_URL = 'https://twitter.com/10up/status/1067517868441387008';

/** Images the distributed posts use. */
let featuredImage: Media;
let contentImage: Media;

/** The post and category whose IDs the distributed posts store. */
let relatedPost: { id: number; title: string };
let term: { id: number; slug: string };

test.beforeAll( async ( { requestUtils, second } ) => {
	// Distribute images in the content too, not only the featured image.
	for ( const site of [ requestUtils, second ] ) {
		await setOption( site, 'dt_settings', { media_handling: 'attached' } );
	}

	featuredImage = await requestUtils.uploadMedia(
		path.resolve( 'assets/img/banner-772x250.png' )
	);
	contentImage = await requestUtils.uploadMedia(
		path.resolve( 'assets/img/banner-1544x500.png' )
	);

	const title = uniqueTitle( 'Related post' );
	const { id } = await requestUtils.createPost( {
		title,
		content: 'Related content',
		status: 'publish',
	} );
	relatedPost = { id, title };
	term = ( await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/categories',
		data: { name: uniqueTitle( 'Stored term' ) },
	} ) ) as typeof term;
} );

test.afterAll( async ( { requestUtils, second } ) => {
	await setClassicEditor( requestUtils, false );

	for ( const site of [ requestUtils, second ] ) {
		await setOption( site, 'dt_settings', null );
		await setOption( site, 'distributor_registered_data_with_type', null );
	}
} );

test.describe( 'Block editor posts', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setClassicEditor( requestUtils, false );
	} );

	for ( const { name, distribute, uploadsPath } of METHODS ) {
		test( `keeps blocks and embeds, and copies images, when ${ name }`, async ( {
			admin,
			baseURL,
			distributor,
			editor,
			requestUtils,
		} ) => {
			const title = uniqueTitle( 'Blocks' );

			await admin.createNewPost( { title } );
			await editor.insertBlock( {
				name: 'core/paragraph',
				attributes: { content: 'Distributed paragraph' },
			} );
			await editor.insertBlock( {
				name: 'core/embed',
				attributes: {
					url: TWEET_URL,
					type: 'rich',
					providerNameSlug: 'twitter',
				},
			} );
			await editor.insertBlock( {
				name: 'core/image',
				attributes: {
					id: contentImage.id,
					url: contentImage.source_url,
				},
			} );
			const postId = ( await editor.publishPost() ) as number;
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/posts/${ postId }`,
				data: { featured_media: featuredImage.id },
			} );

			await distribute( distributor, postId );

			const copy = await distributor.getCopy( title );
			expect( copy.content ).toContain( '<!-- wp:paragraph -->\n<p' );
			expect( copy.content ).toContain(
				`<!-- wp:embed {"url":"${ TWEET_URL }"`
			);
			expect( copy.content ).toContain(
				`<img src="${ new URL( uploadsPath, baseURL ).href }`
			);
			expect( Number( copy.meta._thumbnail_id ) ).toBeGreaterThan( 0 );
		} );
	}

	// Both ways to register stored IDs: with a built-in type, or with callbacks.
	for ( const withType of [ true, false ] ) {
		test.describe( `IDs registered with ${ withType ? 'a type' : 'callbacks' }`, () => {
			test.beforeAll( async ( { requestUtils, second } ) => {
				for ( const site of [ requestUtils, second ] ) {
					await setOption(
						site,
						'distributor_registered_data_with_type',
						withType || null
					);
				}
			} );

			for ( const { name, distribute, uploadsPath } of METHODS ) {
				test( `converts stored IDs when ${ name }`, async ( {
					admin,
					baseURL,
					distributor,
					editor,
					requestUtils,
					second,
				} ) => {
					const title = uniqueTitle( 'Stored IDs' );
					const uploadsUrl = new URL( uploadsPath, baseURL ).href;

					await admin.createNewPost( { title } );
					await editor.insertBlock( {
						name: 'core/shortcode',
						attributes: {
							text: `[dt_term_shortcode id="${ term.id }"]`,
						},
					} );
					await editor.insertBlock( {
						name: 'core/cover',
						attributes: {
							id: contentImage.id,
							url: contentImage.source_url,
							sizeSlug: 'full',
						},
					} );
					const postId = ( await editor.publishPost() ) as number;
					await setPostMeta( requestUtils, postId, {
						related_post_id: relatedPost.id,
					} );

					await distribute( distributor, postId );

					const copy = await distributor.getCopy( title );

					// The shortcode refers to the second site's own term.
					const [ copiedTerm ] = ( await second.rest( {
						path: '/wp/v2/categories',
						params: { slug: term.slug },
					} ) ) as { id: number }[];
					expect( copiedTerm.id ).not.toBe( term.id );
					expect( copy.content ).toContain(
						`[dt_term_shortcode id="${ copiedTerm.id }"]`
					);

					// The meta refers to the second site's copy of the related post.
					const copiedRelated = await distributor.getCopy(
						relatedPost.title
					);
					expect( Number( copy.meta.related_post_id ) ).toBe(
						copiedRelated.id
					);

					expect( copy.content ).toContain( `src="${ uploadsUrl }` );

					// Only the callbacks replace the block's url attribute.
					if ( ! withType ) {
						expect( copy.content ).toContain(
							`"url":"${ uploadsUrl }`
						);
					}
				} );
			}
		} );
	}
} );

test.describe( 'Classic editor posts', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setClassicEditor( requestUtils, true );
	} );

	for ( const { name, distribute, uploadsPath } of METHODS ) {
		test( `copies images when ${ name }`, async ( {
			baseURL,
			distributor,
			requestUtils,
		} ) => {
			const title = uniqueTitle( 'Classic images' );
			const { id } = await requestUtils.createPost( {
				title,
				content: `<img class="alignnone size-full wp-image-${ contentImage.id }" src="${ contentImage.source_url }" alt="" />`,
				status: 'publish',
				featured_media: featuredImage.id,
			} );
			// The classic editor attaches an image when it inserts one.
			await requestUtils.rest( {
				method: 'POST',
				path: `/wp/v2/media/${ contentImage.id }`,
				data: { post: id },
			} );

			await distribute( distributor, id );

			const copy = await distributor.getCopy( title );
			expect( copy.content ).toContain(
				` src="${ new URL( uploadsPath, baseURL ).href }`
			);
			expect( Number( copy.meta._thumbnail_id ) ).toBeGreaterThan( 0 );
		} );
	}

	for ( const withType of [ true, false ] ) {
		test.describe( `IDs registered with ${ withType ? 'a type' : 'callbacks' }`, () => {
			test.beforeAll( async ( { requestUtils, second } ) => {
				for ( const site of [ requestUtils, second ] ) {
					await setOption(
						site,
						'distributor_registered_data_with_type',
						withType || null
					);
				}
			} );

			for ( const { name, distribute } of METHODS ) {
				test( `converts stored IDs when ${ name }`, async ( {
					distributor,
					requestUtils,
				} ) => {
					const title = uniqueTitle( 'Classic stored IDs' );
					const { id } = await requestUtils.createPost( {
						title,
						content: `[dt_term_shortcode id="${ term.id }"]`,
						status: 'publish',
					} );
					await setPostMeta( requestUtils, id, {
						related_post_id: relatedPost.id,
					} );

					await distribute( distributor, id );

					const copy = await distributor.getCopy( title );
					const copiedRelated = await distributor.getCopy(
						relatedPost.title
					);
					expect( Number( copy.meta.related_post_id ) ).toBe(
						copiedRelated.id
					);
				} );
			}
		} );
	}
} );
