<?php
/**
 * Utils Test
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use WP_UnitTest_Factory;

use function Distributor\Utils\format_media_post;
use function Distributor\Utils\post_args_allow_list;
use function Distributor\Utils\prepare_taxonomy_terms;
use function Distributor\Utils\set_media;
use function Distributor\Utils\set_meta;
use function Distributor\Utils\set_taxonomy_terms;
use function Distributor\Utils\update_content_image_urls;

/**
 * Integration tests for includes/utils.php
 */
class Test_Utils extends WP_UnitTestCase {

	/**
	 * Shared user ID for the tests.
	 *
	 * @var int
	 */
	public static $post_id = 0;

	/**
	 * Uploads directory.
	 *
	 * @var string
	 */
	public static $upload_dir = '';

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$post_id    = $factory->post->create();
		self::$upload_dir = untrailingslashit( wp_upload_dir()['path'] );

		// Clear default post meta.
		delete_post_meta( self::$post_id, '_pingme' );
		delete_post_meta( self::$post_id, '_encloseme' );
	}

	/**
	 * Test set meta with string value and array value
	 *
	 * @group Utils
	 */
	public function test_set_meta_simple() {
		$post_id = self::$post_id;

		$mock_action = new \MockAction();
		add_action( 'dt_after_set_meta', array( $mock_action, 'action' ), 10, 3 );

		set_meta( $post_id, array( 'dt_meta' => array( 'dt_meta_value' ) ) );

		$this->assertSame( array( 'dt_meta_value' ), get_post_meta( $post_id, 'dt_meta', false ), 'Post meta with the key "dt_meta" is expected to have the value "[ dt_meta_value ]".' );

		set_meta( $post_id, array( 'dt_meta' => array( array( 'dt_meta_value' ) ) ) );

		$this->assertSame( array( array( 'dt_meta_value' ) ), get_post_meta( $post_id, 'dt_meta', false ), 'Post meta with the key "dt_meta" is expected to have the value "[ [ dt_meta_value ] ]".' );

		$this->assertSame( 2, $mock_action->get_call_count() );

		$call_args = $mock_action->get_args();

		// First call: no pre-existing meta.
		$this->assertSame( array( 'dt_meta' => array( 'dt_meta_value' ) ), $call_args[0][0], 'First firing of dt_after_set_meta should set a string.' );
		$this->assertSame( array(), $call_args[0][1], 'First firing of dt_after_set_meta should show no existing meta.' );
		$this->assertSame( $post_id, $call_args[0][2], "First firing of dt_after_set_meta should show post ID: {$post_id}." );

		// Second call: meta from the first call is now "existing".
		$this->assertSame( array( 'dt_meta' => array( array( 'dt_meta_value' ) ) ), $call_args[1][0], 'Second firing of dt_after_set_meta should set an array.' );
		$this->assertSame( array( 'dt_meta' => array( 'dt_meta_value' ) ), $call_args[1][1], 'Second firing of dt_after_set_meta should show existing meta.' );
		$this->assertSame( $post_id, $call_args[1][2], "Second firing of dt_after_set_meta should show post ID: {$post_id}." );
	}

	/**
	 * Test set meta with multiple values
	 *
	 * @group Utils
	 */
	public function test_set_meta_multi() {
		$post_id = self::$post_id;

		$mock_action = new \MockAction();
		add_action( 'dt_after_set_meta', array( $mock_action, 'action' ) );

		set_meta(
			$post_id,
			array(
				'dt_meta' => array( 'dt_meta_value' ),
				'key2'    => array( 'value2' ),
			)
		);

		$this->assertSame( array( 'dt_meta_value' ), get_post_meta( $post_id, 'dt_meta', false ), 'Post meta with the key "dt_meta" is expected to have the value "[ dt_meta_value ]".' );
		$this->assertSame( array( 'value2' ), get_post_meta( $post_id, 'key2', false ), 'Post meta with the key "key2" is expected to have the value "[ value2 ]".' );

		set_meta(
			$post_id,
			array(
				'dt_meta' => array( 'dt_meta_value', 'value2' ),
				'key2'    => array( 'value3' ),
			)
		);

		$this->assertSame( array( 'dt_meta_value', 'value2' ), get_post_meta( $post_id, 'dt_meta', false ), 'Updated post meta with the key "dt_meta" is expected to have the value "[ dt_meta_value, value2 ]".' );
		$this->assertSame( array( 'value3' ), get_post_meta( $post_id, 'key2', false ), 'Updated meta with the key "key2" is expected to have the value "[ value3 ]".' );

		$this->assertSame( 2, $mock_action->get_call_count(), 'The filter dt_after_set_meta is expected to be called twice.' );
	}

	/**
	 * Test set_meta() does not unserialize incoming values a second time.
	 *
	 * Incoming meta has already been unserialized once by prepare_meta() on the
	 * sending site, so a value that happens to look like a serialized array
	 * must be stored as-is rather than unserialized again.
	 *
	 * @group Utils
	 */
	public function test_set_meta_serialize() {
		$post_id = self::$post_id;

		set_meta( $post_id, array( 'key3' => array( 'a:1:{i:0;s:4:"test";}' ) ) );

		$this->assertSame(
			array( 'a:1:{i:0;s:4:"test";}' ),
			get_post_meta( $post_id, 'key3', false ),
			'A serialized-looking string should be stored as-is.'
		);
	}

	/**
	 * Test set taxonomy terms with an existing taxonomy and term
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_simple() {
		$post_id = self::$post_id;
		$term    = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Term Name',
				'slug'     => 'term-slug',
			)
		);

		set_taxonomy_terms(
			$post_id,
			array(
				'category' => array(
					array(
						'slug'    => $term->slug,
						'name'    => $term->name,
						'term_id' => $term->term_id,
						'parent'  => 0,
					),
				),
			)
		);

		$this->assertSame( array( $term->term_id ), wp_get_post_terms( $post_id, 'category', array( 'fields' => 'ids' ) ), "Post {$post_id} is expected to be in category {$term->term_id}." );

		// No duplicate term should have been created for the existing slug.
		$terms_with_slug = get_terms(
			array(
				'taxonomy'   => 'category',
				'slug'       => $term->slug,
				'hide_empty' => false,
			)
		);
		$this->assertCount( 1, $terms_with_slug, 'Existing terms should not be recreated.' );

		$this->assertSame( 0, get_term( $term->term_id, 'category' )->parent, 'Term should not have a parent.' );
	}

	/**
	 * Test set taxonomy terms with an existing taxonomy and non existing term
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_create_term() {
		$post_id     = self::$post_id;
		$taxonomy    = 'category';
		$slug        = 'brand-new-term';
		$name        = 'Brand New Term';
		$description = 'A description.';

		$this->assertFalse( get_term_by( 'slug', $slug, $taxonomy ) );

		set_taxonomy_terms(
			$post_id,
			array(
				$taxonomy => array(
					array(
						'slug'        => $slug,
						'name'        => $name,
						// The remote site's term ID. It only needs to be unique within this request.
						'term_id'     => 999,
						'parent'      => 0,
						'description' => $description,
					),
				),
			)
		);

		$term = get_term_by( 'slug', $slug, $taxonomy );

		$this->assertInstanceOf( 'WP_Term', $term, 'Term should be created by `set_taxonomy_terms()`.' );
		$this->assertSame( $name, $term->name, 'Term name should match value used when setting.' );
		$this->assertSame( $description, $term->description, 'Term description should match value used when setting.' );
		$this->assertSame( 0, $term->parent, 'Term should not have a parent.' );

		$this->assertSame( array( $term->term_id ), wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) ), 'Term should be assigned to post.' );
	}

	/**
	 * Test set taxonomy terms with non existing taxonomy
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_no_taxonomy() {
		$post_id  = self::$post_id;
		$taxonomy = 'a_taxonomy_that_does_not_exist';

		$this->assertFalse( taxonomy_exists( $taxonomy ), 'Test taxonomy should not exist.' );

		set_taxonomy_terms(
			$post_id,
			array(
				$taxonomy => array(
					array(
						'slug'    => 'slug',
						'name'    => 'name',
						'term_id' => 1,
						'parent'  => 0,
					),
				),
			)
		);

		$term_count = get_terms(
			array(
				'object_ids' => $post_id,
				'hide_empty' => false,
				'fields'     => 'count',
			)
		);

		// Nothing should have been created for the unregistered taxonomy.
		$this->assertSame( '1', $term_count, 'The post should only have one term (the default category).' );

		$term_count = get_terms(
			array(
				'object_ids' => $post_id,
				'hide_empty' => false,
				'fields'     => 'count',
				'taxonomy'   => $taxonomy,
			)
		);

		$this->assertWPError( $term_count, 'Calling get_terms with non-existent taxonomy should return a WP_Error.' );
	}

	/**
	 * Test that prepared hierarchical terms carry their ancestors, nearest parent first.
	 *
	 * @group Utils
	 */
	public function test_prepare_taxonomy_terms_includes_ancestors() {
		$grandparent = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'grandparent',
			)
		);
		$parent      = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'parent',
				'parent'   => $grandparent->term_id,
			)
		);
		$child       = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'child',
				'parent'   => $parent->term_id,
			)
		);
		$tag         = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'post_tag',
				'slug'     => 'a-tag',
			)
		);
		$post_id     = $this->factory()->post->create();

		wp_set_object_terms( $post_id, array( $child->term_id ), 'category' );
		wp_set_object_terms( $post_id, array( $tag->term_id ), 'post_tag' );

		$prepared = prepare_taxonomy_terms( $post_id );

		$this->assertCount( 1, $prepared['category'], 'Only the assigned category should be prepared.' );
		$this->assertSame(
			array( 'parent', 'grandparent' ),
			wp_list_pluck( $prepared['category'][0]->dt_ancestors, 'slug' ),
			'The ancestors should be listed nearest parent first.'
		);
		$this->assertSame( $grandparent->term_id, $prepared['category'][0]->dt_ancestors[0]['parent'], 'Each ancestor should include its own parent.' );
		$this->assertFalse( isset( $prepared['post_tag'][0]->dt_ancestors ), 'Terms in non-hierarchical taxonomies should not get ancestors.' );
	}

	/**
	 * Test that a child term gets its parent when only the child is assigned to the post.
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_sets_parent_from_ancestors() {
		$parent  = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'existing-parent',
			)
		);
		$post_id = $this->factory()->post->create();

		set_taxonomy_terms(
			$post_id,
			array(
				'category' => array(
					array(
						'slug'         => 'new-child',
						'name'         => 'New Child',
						'description'  => '',
						// The remote site's term IDs.
						'term_id'      => 502,
						'parent'       => 501,
						'dt_ancestors' => array(
							array(
								'term_id'     => 501,
								'slug'        => 'existing-parent',
								'name'        => 'Existing Parent',
								'description' => '',
								'parent'      => 0,
							),
						),
					),
				),
			)
		);

		$child = get_term_by( 'slug', 'new-child', 'category' );

		$this->assertSame( $parent->term_id, $child->parent, 'The child should be placed under the existing parent.' );
		$this->assertSame( array( $child->term_id ), wp_get_post_terms( $post_id, 'category', array( 'fields' => 'ids' ) ), 'Only the child should be assigned to the post.' );
	}

	/**
	 * Test that an ancestor that already exists keeps its own place in the hierarchy.
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_keeps_existing_ancestors_in_place() {
		$local_top = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'local-top',
			)
		);
		$parent    = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'placed-parent',
				'parent'   => $local_top->term_id,
			)
		);
		$post_id   = $this->factory()->post->create();

		set_taxonomy_terms(
			$post_id,
			array(
				'category' => array(
					array(
						'slug'         => 'placed-child',
						'name'         => 'Placed Child',
						'description'  => '',
						'term_id'      => 32,
						'parent'       => 31,
						'dt_ancestors' => array(
							array(
								'term_id'     => 31,
								'slug'        => 'placed-parent',
								'name'        => 'Placed Parent',
								'description' => '',
								// A top-level term on the remote site.
								'parent'      => 0,
							),
						),
					),
				),
			)
		);

		$child = get_term_by( 'slug', 'placed-child', 'category' );

		$this->assertSame( $parent->term_id, $child->parent, 'The child should be placed under the existing parent.' );
		$this->assertSame( $local_top->term_id, get_term( $parent->term_id, 'category' )->parent, 'The existing parent should keep its own parent.' );
	}

	/**
	 * Test that missing ancestors are created with their own hierarchy.
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_creates_missing_ancestors() {
		$post_id = $this->factory()->post->create();

		set_taxonomy_terms(
			$post_id,
			array(
				'category' => array(
					array(
						'slug'         => 'remote-child',
						'name'         => 'Remote Child',
						'description'  => '',
						'term_id'      => 12,
						'parent'       => 11,
						'dt_ancestors' => array(
							array(
								'term_id'     => 11,
								'slug'        => 'remote-parent',
								'name'        => 'Remote Parent',
								'description' => 'Parent description.',
								'parent'      => 10,
							),
							array(
								'term_id'     => 10,
								'slug'        => 'remote-grandparent',
								'name'        => 'Remote Grandparent',
								'description' => '',
								'parent'      => 0,
							),
						),
					),
				),
			)
		);

		$grandparent = get_term_by( 'slug', 'remote-grandparent', 'category' );
		$parent      = get_term_by( 'slug', 'remote-parent', 'category' );
		$child       = get_term_by( 'slug', 'remote-child', 'category' );

		$this->assertInstanceOf( 'WP_Term', $grandparent, 'The grandparent should be created.' );
		$this->assertInstanceOf( 'WP_Term', $parent, 'The parent should be created.' );
		$this->assertSame( 'Parent description.', $parent->description, 'The parent should keep its description.' );
		$this->assertSame( 0, $grandparent->parent, 'The grandparent should be a top-level term.' );
		$this->assertSame( $grandparent->term_id, $parent->parent, 'The parent should be placed under the grandparent.' );
		$this->assertSame( $parent->term_id, $child->parent, 'The child should be placed under the parent.' );
		$this->assertSame( array( $child->term_id ), wp_get_post_terms( $post_id, 'category', array( 'fields' => 'ids' ) ), 'Only the child should be assigned to the post.' );
	}

	/**
	 * Test that ancestors are not created when missing terms should not be created.
	 *
	 * @group Utils
	 */
	public function test_set_taxonomy_terms_does_not_create_ancestors_when_disabled() {
		$post_id = $this->factory()->post->create();
		$child   = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'local-child',
			)
		);

		add_filter( 'dt_create_missing_terms', '__return_false' );

		set_taxonomy_terms(
			$post_id,
			array(
				'category' => array(
					array(
						'slug'         => 'local-child',
						'name'         => 'Local Child',
						'term_id'      => 22,
						'parent'       => 21,
						'dt_ancestors' => array(
							array(
								'term_id'     => 21,
								'slug'        => 'unwanted-parent',
								'name'        => 'Unwanted Parent',
								'description' => '',
								'parent'      => 0,
							),
						),
					),
				),
			)
		);

		$this->assertFalse( get_term_by( 'slug', 'unwanted-parent', 'category' ), 'The ancestor should not be created.' );
		$this->assertSame( 0, get_term( $child->term_id, 'category' )->parent, 'The child should stay a top-level term.' );
	}

	/**
	 * Test the round trip through the REST API format: prepared terms encoded as JSON.
	 *
	 * @group Utils
	 */
	public function test_taxonomy_terms_hierarchy_survives_json_round_trip() {
		$parent      = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'json-parent',
				'name'     => 'JSON Parent',
			)
		);
		$child       = $this->factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'json-child',
				'name'     => 'JSON Child',
				'parent'   => $parent->term_id,
			)
		);
		$origin_post = $this->factory()->post->create();

		wp_set_object_terms( $origin_post, array( $child->term_id ), 'category' );
		$payload = json_decode( wp_json_encode( prepare_taxonomy_terms( $origin_post ) ), true );

		// Remove both terms, as if the receiving site never had them.
		wp_delete_term( $child->term_id, 'category' );
		wp_delete_term( $parent->term_id, 'category' );

		$post_id = $this->factory()->post->create();
		set_taxonomy_terms( $post_id, array( 'category' => $payload['category'] ) );

		$new_parent = get_term_by( 'slug', 'json-parent', 'category' );
		$new_child  = get_term_by( 'slug', 'json-child', 'category' );

		$this->assertInstanceOf( 'WP_Term', $new_parent, 'The parent should be recreated.' );
		$this->assertSame( $new_parent->term_id, $new_child->parent, 'The child should be placed under the recreated parent.' );
		$this->assertSame( array( $new_child->term_id ), wp_get_post_terms( $post_id, 'category', array( 'fields' => 'ids' ) ), 'Only the child should be assigned to the post.' );
	}

	/**
	 * Test format media with no feature
	 *
	 * @group Utils
	 */
	public function test_format_media_not_featured() {
		$parent_id = self::$post_id;
		$media_id  = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$parent_id,
			array(
				'post_title'     => 'title',
				'post_content'   => 'content',
				'post_excerpt'   => 'excerpt',
				'post_mime_type' => 'image/png',
			)
		);

		update_post_meta( $media_id, '_wp_attachment_image_alt', 'alt' );

		$formatted_media = format_media_post( get_post( $media_id ), $parent_id );

		$expected = array(
			'id'            => $media_id,
			'post'          => $parent_id,
			'title'         => 'title',
			'featured'      => false,
			'description'   =>
			array(
				'raw'      => 'content',
				'rendered' => "<p>content</p>\n",
			),
			'caption'       =>
			array(
				'raw' => 'excerpt',
			),
			'alt_text'      => 'alt',
			'media_type'    => 'image',
			'mime_type'     => 'image/png',
			'media_details' => false,
			'source_url'    => 'http://example.org/wp-content/uploads/test-image.jpg',
			'source_file'   => self::$upload_dir . '/test-image.jpg',
			'meta'          =>
			array(
				'_wp_attachment_image_alt' =>
				array(
					0 => 'alt',
				),
			),
		);

		$this->assertSameSetsWithIndex( $expected, $formatted_media );
	}

	/**
	 * Test format media with feature
	 *
	 * @group Utils
	 */
	public function test_format_media_featured() {
		$parent_id = self::$post_id;
		$media_id  = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$parent_id,
			array(
				'post_title'     => 'title',
				'post_mime_type' => 'image/png',
			)
		);

		set_post_thumbnail( $parent_id, $media_id );

		$formatted_media = format_media_post( get_post( $media_id ), $parent_id );

		$expected = array(
			'id'            => $media_id,
			'post'          => $parent_id,
			'title'         => 'title',
			'featured'      => true,
			'description'   =>
			array(
				'raw'      => '',
				'rendered' => '',
			),
			'caption'       =>
			array(
				'raw' => '',
			),
			'alt_text'      => '',
			'media_type'    => 'image',
			'mime_type'     => 'image/png',
			'media_details' => false,
			'source_url'    => 'http://example.org/wp-content/uploads/test-image.jpg',
			'source_file'   => self::$upload_dir . '/test-image.jpg',
			'meta'          =>
			array(),
		);

		$this->assertSameSetsWithIndex( $expected, $formatted_media );
	}

	/**
	 * Test format media excludes excluded meta, e.g. `_wp_attachment_metadata`
	 *
	 * @group Utils
	 */
	public function test_format_media_no_attachment_meta() {
		$parent_id = self::$post_id;
		$media_id  = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$parent_id,
			array( 'post_mime_type' => 'image/png' )
		);

		update_post_meta( $media_id, '_wp_attachment_metadata', array( 'width' => 100 ) );
		update_post_meta( $media_id, 'custom_meta', 'dt_meta_value' );

		$formatted_media = format_media_post( get_post( $media_id ), $parent_id );

		$this->assertArrayNotHasKey( '_wp_attachment_metadata', $formatted_media['meta'], 'Meta data should not include meta key "_wp_attachment_metadata".' );
		$this->assertArrayHasKey( 'custom_meta', $formatted_media['meta'], 'Meta data should include meta key "custom_meta".' );
	}

	/**
	 * Test set media reuses media already attached to the post when the
	 * source URL matches, rather than downloading it again.
	 *
	 * @group Utils
	 */
	public function test_set_media_reuses_already_attached_media() {
		$post_id = self::$post_id;

		$existing_media_id = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$post_id,
			array( 'post_mime_type' => 'image/jpeg' )
		);
		update_post_meta( $existing_media_id, 'dt_original_media_url', 'http://example.com/mediaitem.jpg' );

		$media_item = array(
			'id'          => 999,
			'source_url'  => 'http://example.com/mediaitem.jpg',
			'source_file' => '',
			'featured'    => true,
			'title'       => 'New Title',
			'description' => array( 'raw' => 'New content' ),
			'caption'     => array( 'raw' => 'New caption' ),
			'meta'        => array(
				'dt_test_media_meta' => array( 'media meta value' ),
			),
		);

		set_media( $post_id, array( $media_item ), array( 'use_filesystem' => false ) );

		$this->assertSame( $existing_media_id, (int) get_post_thumbnail_id( $post_id ), 'Media item should not be duplicated.' );

		$updated_media = get_post( $existing_media_id );
		$this->assertSame( 'New Title', $updated_media->post_title, 'Media title should use updated value.' );
		$this->assertSame( 'New content', $updated_media->post_content, 'Media content should use updated value.' );
		$this->assertSame( 'New caption', $updated_media->post_excerpt, 'Media excerpt should use updated value.' );
		$this->assertSame( '999', get_post_meta( $existing_media_id, 'dt_original_media_id', true ), 'Original post ID should be recorded correctly.' );
		$this->assertSame( 'media meta value', get_post_meta( $existing_media_id, 'dt_test_media_meta', true ), 'Media item meta should be transferred to the attachment.' );
	}

	/**
	 * Test set media reuses media that already exists on the site (matched by
	 * the original remote ID/URL) even if it isn't yet attached to this post.
	 *
	 * @group Utils
	 */
	public function test_set_media_reuses_media_by_original_data() {
		$post_id = self::$post_id;

		$existing_media_id = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$post_id,
			array( 'post_mime_type' => 'image/jpeg' )
		);
		update_post_meta( $existing_media_id, 'dt_original_media_id', 55 );
		update_post_meta( $existing_media_id, 'dt_original_media_url', 'http://example.com/mediaitem.jpg' );

		$media_item = array(
			'id'          => 55,
			'source_url'  => 'http://example.com/mediaitem.jpg',
			'source_file' => '',
			'featured'    => true,
			'title'       => 'Existing media',
			'description' => array( 'raw' => '' ),
			'caption'     => array( 'raw' => '' ),
		);

		set_media( $post_id, array( $media_item ), array( 'use_filesystem' => false ) );

		// The pre-existing attachment should be reused (and updated).
		$this->assertSame(
			array( $existing_media_id ),
			get_posts(
				array(
					'post_type'   => 'attachment',
					'numberposts' => 200,
					'fields'      => 'ids',
				)
			)
		);

		$this->assertSame( 'Existing media', get_post( $existing_media_id )->post_title );
		$this->assertSame( $existing_media_id, (int) get_post_thumbnail_id( $post_id ) );
	}

	/**
	 * Test set media reuses, but does not modify, media that exists on the
	 * site (matched by the original remote ID/URL) but is attached to a
	 * different post.
	 *
	 * @group Utils
	 */
	public function test_set_media_does_not_modify_media_attached_to_another_post() {
		$post_id       = self::$post_id;
		$other_post_id = $this->factory()->post->create();

		$existing_media_id = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$other_post_id,
			array(
				'post_title'     => 'Original title',
				'post_content'   => 'Original content',
				'post_excerpt'   => 'Original caption',
				'post_mime_type' => 'image/jpeg',
			)
		);
		update_post_meta( $existing_media_id, 'dt_original_media_id', 55 );
		update_post_meta( $existing_media_id, 'dt_original_media_url', 'http://example.com/mediaitem.jpg' );
		update_post_meta( $existing_media_id, '_wp_attachment_image_alt', 'Original alt' );

		$media_item = array(
			'id'          => 55,
			'source_url'  => 'http://other.example.com/mediaitem.jpg',
			'source_file' => '',
			'featured'    => true,
			'title'       => 'New title',
			'description' => array( 'raw' => 'New content' ),
			'caption'     => array( 'raw' => 'New caption' ),
			'meta'        => array(
				'_wp_attachment_image_alt' => array( 'New alt' ),
				'new_meta'                 => array( 'New meta' ),
			),
		);

		set_media( $post_id, array( $media_item ), array( 'use_filesystem' => false ) );

		// The pre-existing attachment should be reused rather than duplicated.
		$this->assertSame(
			array( $existing_media_id ),
			get_posts(
				array(
					'post_type'   => 'attachment',
					'numberposts' => 200,
					'fields'      => 'ids',
				)
			),
			'Media item should not be duplicated.'
		);
		$this->assertSame( $existing_media_id, (int) get_post_thumbnail_id( $post_id ), 'Post should use the existing media ID for thumbnail.' );

		// But it should not be modified.
		$existing_media = get_post( $existing_media_id );
		$this->assertSame( $other_post_id, $existing_media->post_parent, 'Media parent should not change.' );
		$this->assertSame( 'Original title', $existing_media->post_title, 'Media title should not change.' );
		$this->assertSame( 'Original content', $existing_media->post_content, 'Media content should not change.' );
		$this->assertSame( 'Original caption', $existing_media->post_excerpt, 'Media excerpt should not change.' );
		$this->assertSame( 'http://example.com/mediaitem.jpg', get_post_meta( $existing_media_id, 'dt_original_media_url', true ), 'Original media URL should not change.' );
		$this->assertSame( 'Original alt', get_post_meta( $existing_media_id, '_wp_attachment_image_alt', true ), 'Media meta should not change.' );
		$this->assertSame( array(), get_post_meta( $existing_media_id, 'new_meta', false ), 'Media meta should not be added.' );
	}

	/**
	 * Test set media downloads and sideloads media that doesn't already
	 * exist on the site.
	 *
	 * The network request is intercepted via `pre_http_request` and answered
	 * with a real local test image, so `media_handle_sideload()` has valid
	 * image data to work with without needing an external connection.
	 *
	 * @group Utils
	 */
	public function test_set_media_downloads_new_media() {
		$post_id    = self::$post_id;
		$source_url = 'http://example.com/new-mediaitem.jpg';
		$test_image = DIR_TESTDATA . '/images/test-image.jpg';

		$media_item = array(
			'id'          => 123,
			'source_url'  => $source_url,
			'source_file' => '',
			'featured'    => true,
			'title'       => 'Downloaded media',
			'description' => array( 'raw' => 'Downloaded content' ),
			'caption'     => array( 'raw' => 'Downloaded caption' ),
			'meta'        => array(),
		);

		$intercept_download = function ( $preempt, $parsed_args, $url ) use ( $source_url, $test_image ) {
			if ( $url !== $source_url ) {
				return $preempt;
			}

			if ( ! empty( $parsed_args['filename'] ) ) {
				copy( $test_image, $parsed_args['filename'] );
			}

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $parsed_args['filename'] ?? null,
			);
		};

		add_filter( 'pre_http_request', $intercept_download, 10, 3 );
		set_media( $post_id, array( $media_item ), array( 'use_filesystem' => false ) );
		remove_filter( 'pre_http_request', $intercept_download, 10 );

		$attached = get_attached_media( 'image', $post_id );
		$this->assertCount( 1, $attached, 'One media item should be attached.' );

		$new_media = current( $attached );
		$this->assertSame( 'Downloaded media', $new_media->post_title, 'Downloaded media should have the original (source) title.' );
		$this->assertSame( $new_media->ID, (int) get_post_thumbnail_id( $post_id ), 'Post should use imported media ID for thumbnail.' );
		$this->assertSame( $source_url, get_post_meta( $new_media->ID, 'dt_original_media_url', true ), 'Post meta should record original source URL.' );
		$this->assertSame( '123', get_post_meta( $new_media->ID, 'dt_original_media_id', true ), 'Post meta should record original source ID.' );
	}

	/**
	 * Test set media keeps backslashes in the media title, description and caption.
	 *
	 * @group Utils
	 */
	public function test_set_media_preserves_backslashes_in_media_fields() {
		$post_id = self::$post_id;

		$existing_media_id = $this->factory()->attachment->create_object(
			'test-image.jpg',
			$post_id,
			array( 'post_mime_type' => 'image/jpeg' )
		);
		update_post_meta( $existing_media_id, 'dt_original_media_url', 'http://example.com/mediaitem.jpg' );

		$media_item = array(
			'id'          => 999,
			'source_url'  => 'http://example.com/mediaitem.jpg',
			'source_file' => '',
			'featured'    => true,
			'title'       => 'Title with a \ backslash',
			'description' => array( 'raw' => 'Saved in C:\Users\example' ),
			'caption'     => array( 'raw' => 'Caption with \n literal' ),
		);

		set_media( $post_id, array( $media_item ), array( 'use_filesystem' => false ) );

		$updated_media = get_post( $existing_media_id );
		$this->assertSame( 'Title with a \ backslash', $updated_media->post_title, 'Media title should keep backslashes.' );
		$this->assertSame( 'Saved in C:\Users\example', $updated_media->post_content, 'Media description should keep backslashes.' );
		$this->assertSame( 'Caption with \n literal', $updated_media->post_excerpt, 'Media caption should keep backslashes.' );
	}

	/**
	 * Test updating image URLs keeps escaped characters in block attributes.
	 *
	 * Block attributes that contain HTML are stored with JSON unicode escapes,
	 * for example `\u003c` for `<`. These must survive the content update.
	 *
	 * @group Utils
	 */
	public function test_update_content_image_urls_preserves_block_attribute_escapes() {
		$image_id = $this->factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', self::$post_id );

		$content = '<!-- wp:distributor-test/html-attribute {"html":"\u003cstrong\u003eBold\u003c/strong\u003e"} /-->' . "\n\n"
			. '<!-- wp:image {"id":55,"sizeSlug":"full"} -->' . "\n"
			. '<figure class="wp-block-image size-full"><img src="http://example.com/mediaitem.jpg" alt="" class="wp-image-55"/></figure>' . "\n"
			. '<!-- /wp:image -->';

		$post_id = wp_insert_post( wp_slash( array( 'post_content' => $content ) ) );
		$this->assertStringContainsString( '"html":"\u003cstrong\u003eBold\u003c/strong\u003e"', get_post( $post_id )->post_content, 'Test post should be saved with its escapes.' );

		update_content_image_urls(
			$post_id,
			array(
				$image_id => array(
					'id'         => 55,
					'source_url' => 'http://example.com/mediaitem.jpg',
				),
			)
		);

		$updated_content = get_post( $post_id )->post_content;
		$blocks          = parse_blocks( $updated_content );

		$this->assertStringContainsString( '"id":' . $image_id, $updated_content, 'Image block should use the new image ID.' );
		$this->assertStringContainsString( '"html":"\u003cstrong\u003eBold\u003c/strong\u003e"', $updated_content, 'Block attribute escapes should be kept.' );
		$this->assertSame( '<strong>Bold</strong>', $blocks[0]['attrs']['html'], 'Block attribute should decode to the original HTML.' );
	}

	/**
	 * Test updating image URLs keeps backslashes in classic editor content.
	 *
	 * @group Utils
	 */
	public function test_update_content_image_urls_preserves_backslashes_in_classic_content() {
		$image_id = $this->factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', self::$post_id );

		$content = '<p>Saved in C:\Users\example</p><img src="http://example.com/mediaitem.jpg" alt="" class="wp-image-55" />';

		$post_id = wp_insert_post( wp_slash( array( 'post_content' => $content ) ) );

		update_content_image_urls(
			$post_id,
			array(
				$image_id => array(
					'id'         => 55,
					'source_url' => 'http://example.com/mediaitem.jpg',
				),
			)
		);

		$updated_content = get_post( $post_id )->post_content;

		$this->assertStringContainsString( 'wp-image-' . $image_id, $updated_content, 'Image tag should use the new image ID.' );
		$this->assertStringContainsString( '<p>Saved in C:\Users\example</p>', $updated_content, 'Backslashes should be kept.' );
	}

	/**
	 * Test post_args_allow_list
	 *
	 * @group Utils
	 */
	public function test_post_args_allow_list() {
		$post_args = array(
			'post_title'   => 'Test Title',
			'post_type'    => 'post',
			'post_content' => 'Test Content',
			'post_excerpt' => 'Test Excerpt',
			'link'         => 'https://github.com/10up/distributor/issues/879',
			'dt_source'    => 'https://github.com/10up/distributor/pull/895',
		);

		$expected = array(
			'post_title'   => 'Test Title',
			'post_type'    => 'post',
			'post_content' => 'Test Content',
			'post_excerpt' => 'Test Excerpt',
		);

		$this->assertSame( $expected, post_args_allow_list( $post_args ), 'Allow list for post args should only included expected values.' );
	}
}
