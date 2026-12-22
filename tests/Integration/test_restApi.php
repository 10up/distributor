<?php
/**
 * REST API tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WP_UnitTest_Factory;

/**
 * Integration tests for the REST API used by external connections.
 */
class Test_RestApi extends WP_UnitTestCase {
	/**
	 * User IDs, keyed by role.
	 *
	 * @var int[]
	 */
	public static $users = array();

	/**
	 * ID of a published post by the author, with meta.
	 *
	 * @var int
	 */
	public static $author_post_id = 0;

	/**
	 * ID of a published post by the editor.
	 *
	 * @var int
	 */
	public static $editor_post_id = 0;

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		foreach ( array( 'editor', 'author', 'contributor', 'subscriber' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}

		self::$author_post_id = $factory->post->create(
			array(
				'post_author' => self::$users['author'],
				'post_title'  => 'Post by the author',
				'meta_input'  => array(
					'visible_meta'              => 'visible',
					'dt_subscription_signature' => 'secret',
				),
			)
		);
		self::$editor_post_id = $factory->post->create(
			array(
				'post_author' => self::$users['editor'],
				'post_title'  => 'Post by the editor',
			)
		);
	}

	/**
	 * Set the current user by role.
	 *
	 * @param string $role Role, or an empty string to log out.
	 */
	protected function log_in_as( $role ) {
		wp_set_current_user( '' === $role ? 0 : self::$users[ $role ] );
	}

	/**
	 * Create a post via the REST API as an external connection does.
	 *
	 * @param string $route Route of the post type.
	 * @return WP_REST_Response Response.
	 */
	protected function receive_push( $route = '/wp/v2/posts' ) {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params(
			array(
				'title'                          => 'Pushed post',
				'content'                        => 'Pushed content',
				'status'                         => 'draft',
				'distributor_original_source_id' => 5,
				'distributor_remote_post_id'     => 123,
				'distributor_original_post_url'  => 'https://origin.example/post/',
				'distributor_signature'          => 'signature',
				'distributor_meta'               => array(
					'pushed_meta' => array( 'pushed value' ),
					'dt_unlinked' => array( '1' ),
				),
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * List posts available to pull.
	 *
	 * @param array $params Request parameters.
	 * @return WP_REST_Response Response.
	 */
	protected function list_pull_content( $params = array() ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/distributor/list-pull-content' );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Test a push received from a user who can publish is processed.
	 */
	public function test_push_from_a_publisher_is_processed() {
		$this->log_in_as( 'author' );

		$response = $this->receive_push();
		$this->assertSame( 201, $response->get_status(), 'Post should be created.' );
		$post_id = $response->get_data()['id'];

		$this->assertSame( '123', get_post_meta( $post_id, 'dt_original_post_id', true ), 'Original post ID should be stored.' );
		$this->assertSame( '5', get_post_meta( $post_id, 'dt_original_source_id', true ), 'Connection ID should be stored.' );
		$this->assertSame( 'https://origin.example/post/', get_post_meta( $post_id, 'dt_original_post_url', true ), 'Original URL should be stored.' );
		$this->assertSame( 'signature', get_post_meta( $post_id, 'dt_subscription_signature', true ), 'Subscription signature should be stored.' );
		$this->assertSame( 'pushed value', get_post_meta( $post_id, 'pushed_meta', true ), 'Pushed meta should be stored.' );
		$this->assertSame( '', get_post_meta( $post_id, 'dt_unlinked', true ), 'Meta Distributor manages should not be accepted from the origin.' );
	}

	/**
	 * Test the Distributor fields are ignored for a user who can not publish the post type.
	 *
	 * @dataProvider data_push_from_a_user_who_can_not_publish
	 *
	 * @param string   $role       Role of the user.
	 * @param string[] $extra_caps Capabilities the user has on top of the role.
	 * @param string   $route      Route of the post type.
	 */
	public function test_push_from_a_user_who_can_not_publish_is_ignored( $role, $extra_caps, $route ) {
		$this->log_in_as( $role );
		foreach ( $extra_caps as $cap ) {
			wp_get_current_user()->add_cap( $cap );
		}

		$response = $this->receive_push( $route );
		$this->assertSame( 201, $response->get_status(), 'Post should be created as for any other REST request.' );

		$meta = get_post_meta( $response->get_data()['id'] );
		$this->assertArrayNotHasKey( 'pushed_meta', $meta, 'Pushed meta should be ignored.' );
		$this->assertEmpty( preg_grep( '/^dt_/', array_keys( $meta ) ), 'The post should not be marked as distributed.' );
	}

	/**
	 * Data provider for test_push_from_a_user_who_can_not_publish_is_ignored.
	 *
	 * @return array[] Test data.
	 */
	public function data_push_from_a_user_who_can_not_publish() {
		return array(
			'post from a contributor'                     => array( 'contributor', array(), '/wp/v2/posts' ),
			'page from a user who can only publish posts' => array( 'author', array( 'edit_pages' ), '/wp/v2/pages' ),
		);
	}

	/**
	 * Test the fields sent to other sites are only readable by users who can edit the post.
	 *
	 * @dataProvider data_fields_for_other_sites
	 *
	 * @param string $role     Role of the user.
	 * @param bool   $expected Whether the user can read the fields.
	 */
	public function test_fields_for_other_sites_require_editing_the_post( $role, $expected ) {
		$this->log_in_as( $role );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . self::$author_post_id ) );
		$this->assertSame( 200, $response->get_status(), 'The published post should be readable.' );
		$data = $response->get_data();

		if ( ! $expected ) {
			$this->assertFalse( $data['distributor_meta'], 'Meta should not be exposed.' );
			$this->assertFalse( $data['distributor_terms'], 'Terms should not be exposed.' );
			$this->assertFalse( $data['distributor_media'], 'Media should not be exposed.' );
			return;
		}

		$this->assertSame( array( 'visible' ), $data['distributor_meta']['visible_meta'], 'Meta should be included.' );
		$this->assertArrayNotHasKey( 'dt_subscription_signature', $data['distributor_meta'], 'The subscription signature should never be sent.' );
		$this->assertIsArray( $data['distributor_terms'], 'Terms should be included.' );
		$this->assertIsArray( $data['distributor_media'], 'Media should be included.' );
	}

	/**
	 * Data provider for test_fields_for_other_sites_require_editing_the_post.
	 *
	 * @return array[] Test data.
	 */
	public function data_fields_for_other_sites() {
		return array(
			'logged out'                       => array( '', false ),
			'user who can not edit the post'   => array( 'contributor', false ),
			'author of the post'               => array( 'author', true ),
			'user who can edit others\' posts' => array( 'editor', true ),
		);
	}

	/**
	 * Test the list of content to pull is refused to users who can not edit posts.
	 *
	 * @dataProvider data_list_pull_content_refused
	 *
	 * @param string $role   Role of the user.
	 * @param int    $status Expected response status.
	 */
	public function test_list_pull_content_requires_editing_posts( $role, $status ) {
		$this->log_in_as( $role );

		$this->assertSame( $status, $this->list_pull_content()->get_status() );
	}

	/**
	 * Data provider for test_list_pull_content_requires_editing_posts.
	 *
	 * @return array[] Test data.
	 */
	public function data_list_pull_content_refused() {
		return array(
			'logged out' => array( '', 401 ),
			'subscriber' => array( 'subscriber', 403 ),
		);
	}

	/**
	 * Test the list of content to pull only includes posts the user can edit.
	 */
	public function test_list_pull_content_only_includes_editable_posts() {
		$this->log_in_as( 'author' );
		$response = $this->list_pull_content();
		$this->assertSame( 200, $response->get_status(), 'An author should be able to list posts.' );
		$this->assertSame( array( self::$author_post_id ), wp_list_pluck( $response->get_data(), 'ID' ), 'An author should only see their own posts.' );

		$this->log_in_as( 'editor' );
		$this->assertEqualSets(
			array( self::$author_post_id, self::$editor_post_id ),
			wp_list_pluck( $this->list_pull_content()->get_data(), 'ID' ),
			'An editor should see all posts.'
		);
	}

	/**
	 * Test excluded posts are left out even when they are also included.
	 *
	 * The pull screen sends both to hide content that is already pulled or skipped.
	 */
	public function test_list_pull_content_exclude_takes_precedence_over_include() {
		$this->log_in_as( 'editor' );

		$response = $this->list_pull_content(
			array(
				'include' => array( self::$author_post_id, self::$editor_post_id ),
				'exclude' => array( self::$editor_post_id ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Request parameter.
			)
		);

		$this->assertSame( array( self::$author_post_id ), wp_list_pluck( $response->get_data(), 'ID' ) );
	}

	/**
	 * Test the post types a connection can pull and push depend on the connection's user.
	 *
	 * @dataProvider data_post_types_permissions
	 *
	 * @param string $role             Role of the user.
	 * @param bool   $can_get          Whether posts can be pulled.
	 * @param bool   $can_post         Whether posts can be pushed.
	 * @param string $is_authenticated Expected authentication status.
	 */
	public function test_post_types_permissions( $role, $can_get, $can_post, $is_authenticated ) {
		$this->log_in_as( $role );

		$data = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/distributor/post-types-permissions' ) )->get_data();

		$this->assertSame( $can_get, in_array( 'post', $data['can_get'], true ), 'Pulling posts should require editing posts.' );
		$this->assertSame( $can_post, in_array( 'post', $data['can_post'], true ), 'Pushing posts should require publishing posts.' );
		$this->assertSame( $is_authenticated, $data['is_authenticated'], 'The authentication status should be reported.' );
	}

	/**
	 * Data provider for test_post_types_permissions.
	 *
	 * @return array[] Test data.
	 */
	public function data_post_types_permissions() {
		return array(
			'logged out'  => array( '', false, false, 'no' ),
			'subscriber'  => array( 'subscriber', false, false, 'yes' ),
			'contributor' => array( 'contributor', true, false, 'yes' ),
			'author'      => array( 'author', true, true, 'yes' ),
		);
	}
}
