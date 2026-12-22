<?php
/**
 * Ajax push tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use WP_UnitTest_Factory;

/**
 * Integration tests for \Distributor\PushUI\ajax_push().
 */
class Test_AjaxPush extends WP_UnitTestCase {
	/**
	 * Shared sub-site ID for the tests.
	 *
	 * @var int
	 */
	public static $blog_id = 0;

	/**
	 * Main site's post ID for the tests.
	 *
	 * @var int
	 */
	public static $post_id = 0;

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$blog_id = $factory->blog->create();
		self::$post_id = $factory->post->create(
			array(
				'post_title'    => 'Test suite post title',
				'post_content'  => 'Test suite post content',
				'post_excerpt'  => 'Test suite post excerpt',
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			)
		);
	}

	/**
	 * Tear down shared fixtures.
	 *
	 * Sites are not removed by the test suite's data cleanup, so delete the
	 * sub-site to avoid it leaking into later test classes.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_site( self::$blog_id );
	}

	/**
	 * Test set up.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 1 ); // Set user to super admin for all tests.
	}

	/**
	 * Assert ajax_push() returned an error and did not push the post.
	 *
	 * @param string $expected_code Expected WP_Error code.
	 * @param array  $result        Decoded JSON response.
	 */
	protected function assert_ajax_push_error( $expected_code, $result ) {
		$this->assertIsArray( $result, 'Response should be valid JSON.' );
		$this->assertFalse( $result['success'], 'Push should not be successful.' );
		$this->assertSame( $expected_code, $result['data'][0]['code'], 'Push should fail with the expected error code.' );

		$this->assertEmpty( $this->get_pushed_posts(), 'Post should not be pushed to the destination site.' );
	}

	/**
	 * Get the posts pushed to the destination site.
	 *
	 * @return \WP_Post[] Posts on the sub-site distributed from the shared post.
	 */
	protected function get_pushed_posts() {
		switch_to_blog( self::$blog_id );
		$pushed_posts = get_posts(
			array(
				'post_status' => 'any',
				'meta_key'    => 'dt_original_post_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => self::$post_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		restore_current_blog();

		return $pushed_posts;
	}

	/**
	 * Test pushing via ajax helper to an internal site.
	 */
	public function test_ajax_push() {
		$blog_id = self::$blog_id;
		$this->set_ajax_push_request();

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assertTrue( $result['success'], 'Push should be successful.' );
		$this->assertNotEmpty( $result['data']['results']['internal'], 'Push results should have an internal result' );
		$this->assertEmpty( $result['data']['results']['external'], 'Push results should not have an external result' );

		$internal_results = $result['data']['results']['internal'];
		$this->assertSame( array( $blog_id ), array_keys( $internal_results ), 'Internal results should be keyed by the destination blog ID.' );

		$internal_result = $internal_results[ $blog_id ];
		$this->assertEqualSets( array( 'post_id', 'url', 'date', 'status', 'errors' ), array_keys( $internal_result ), 'Internal result should contain the expected keys.' );
		$this->assertIsInt( $internal_result['post_id'], 'Internal result post_id should be an integer.' );
		$this->assertGreaterThan( 0, $internal_result['post_id'], 'Internal result post_id should be a valid post ID.' );
		$this->assertIsString( $internal_result['url'], 'Internal result url should be a string.' );
		$this->assertNotEmpty( $internal_result['url'], 'Internal result url should not be empty.' );
		$this->assertIsString( $internal_result['date'], 'Internal result date should be a string.' );
		$this->assertSame( 'success', $internal_result['status'], 'Internal result status should be success.' );
		$this->assertSame( array(), $internal_result['errors'], 'Internal result should have no errors.' );
	}

	/**
	 * Test ajax_push() fails with an invalid nonce.
	 */
	public function test_ajax_push_invalid_nonce() {
		$this->set_ajax_push_request( array( 'nonce' => 'invalid-nonce' ) );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assert_ajax_push_error( 'invalid-referral', $result );
	}

	/**
	 * Test ajax_push() fails when the user can not edit the post being pushed.
	 */
	public function test_ajax_push_user_cannot_edit_post() {
		$post_id = self::$post_id;
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $user_id, $args ) use ( $post_id ) {
				if ( 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $post_id ) {
					$caps[] = 'do_not_allow';
				}
				return $caps;
			},
			10,
			4
		);

		$this->assertTrue( current_user_can( \Distributor\Utils\get_syndicatable_capability() ), 'User should pass the syndicatable capabilities check.' );
		$this->assertFalse( current_user_can( 'edit_post', self::$post_id ), 'User should not be able to edit the post.' );

		$this->set_ajax_push_request();

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assert_ajax_push_error( 'insufficient-permissions', $result );
	}

	/**
	 * Test ajax_push() fails when the user lacks the syndicatable capability.
	 */
	public function test_ajax_push_user_lacks_syndicatable_capability() {
		add_filter(
			'dt_syndicatable_capabilities',
			function () {
				return 'do_not_allow';
			}
		);

		$this->assertTrue( current_user_can( 'edit_post', self::$post_id ), 'User should be able to edit the post.' );
		$this->assertFalse( current_user_can( \Distributor\Utils\get_syndicatable_capability() ), 'User should not pass the syndicatable capabilities check.' );

		$this->set_ajax_push_request();

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assert_ajax_push_error( 'insufficient-permissions', $result );
	}

	/**
	 * Test ajax_push() fails when no connection is specified.
	 */
	public function test_ajax_push_no_connection() {
		$this->set_ajax_push_request( array( 'connections' => array() ) );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assert_ajax_push_error( 'no-connection', $result );
	}

	/**
	 * Test ajax_push() fails when the post is not in a distributable status.
	 *
	 * The push menu is not displayed for these statuses, so the handler should
	 * refuse them too.
	 *
	 * @dataProvider data_ajax_push_source_status_not_distributable
	 *
	 * @param string $post_status Status of the post being pushed.
	 */
	public function test_ajax_push_source_status_not_distributable( $post_status ) {
		wp_update_post(
			array(
				'ID'          => self::$post_id,
				'post_status' => $post_status,
			)
		);

		$this->assertNotContains( $post_status, \Distributor\Utils\distributable_post_statuses(), 'Test status should not be distributable.' );

		$this->set_ajax_push_request( array( 'postStatus' => 'publish' ) );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assert_ajax_push_error( 'invalid-post-status', $result );
	}

	/**
	 * Data provider for test_ajax_push_source_status_not_distributable.
	 *
	 * @return array[] Test data.
	 */
	public function data_ajax_push_source_status_not_distributable() {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'private' => array( 'private' ),
		);
	}

	/**
	 * Test ajax_push() fails when the post status is removed from the distributable statuses.
	 */
	public function test_ajax_push_source_status_filtered_out() {
		add_filter(
			'dt_distributable_post_statuses',
			static function () {
				return array( 'pending' );
			}
		);

		$this->assertSame( 'publish', get_post_status( self::$post_id ), 'Post should be published.' );

		$this->set_ajax_push_request();

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assert_ajax_push_error( 'invalid-post-status', $result );
	}

	/**
	 * Test ajax_push() pushes a post in a status filtered in as distributable.
	 */
	public function test_ajax_push_source_status_filtered_in() {
		add_filter(
			'dt_distributable_post_statuses',
			static function () {
				return array( 'publish', 'draft' );
			}
		);

		wp_update_post(
			array(
				'ID'          => self::$post_id,
				'post_status' => 'draft',
			)
		);

		$this->set_ajax_push_request();

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assertTrue( $result['success'], 'Push should be successful.' );
		$this->assertNotEmpty( $this->get_pushed_posts(), 'Post should be pushed to the destination site.' );
	}

	/**
	 * Test ajax_push() pushes an unpublished post as a draft.
	 *
	 * A user who can not publish the post locally should not be able to publish
	 * it on the destination site.
	 *
	 * @dataProvider data_ajax_push_unpublished_source_pushed_as_draft
	 *
	 * @param string $requested_status Status requested in the ajax request.
	 */
	public function test_ajax_push_unpublished_source_pushed_as_draft( $requested_status ) {
		add_filter(
			'dt_distributable_post_statuses',
			static function () {
				return array( 'publish', 'draft' );
			}
		);

		wp_update_post(
			array(
				'ID'          => self::$post_id,
				'post_status' => 'draft',
			)
		);

		$this->set_ajax_push_request( array( 'postStatus' => $requested_status ) );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assertTrue( $result['success'], 'Push should be successful.' );

		$pushed_posts = $this->get_pushed_posts();
		$this->assertCount( 1, $pushed_posts, 'Post should be pushed to the destination site once.' );
		$this->assertSame( 'draft', $pushed_posts[0]->post_status, 'Unpublished post should be pushed as a draft.' );
	}

	/**
	 * Data provider for test_ajax_push_unpublished_source_pushed_as_draft.
	 *
	 * @return array[] Test data.
	 */
	public function data_ajax_push_unpublished_source_pushed_as_draft() {
		return array(
			'publish requested' => array( 'publish' ),
			'draft requested'   => array( 'draft' ),
			'private requested' => array( 'private' ),
		);
	}

	/**
	 * Test ajax_push() uses the requested status when the post is published.
	 *
	 * @dataProvider data_ajax_push_published_source_uses_requested_status
	 *
	 * @param string $requested_status Status requested in the ajax request.
	 * @param string $expected_status  Expected status on the destination site.
	 */
	public function test_ajax_push_published_source_uses_requested_status( $requested_status, $expected_status ) {
		$this->assertSame( 'publish', get_post_status( self::$post_id ), 'Post should be published.' );

		$this->set_ajax_push_request( array( 'postStatus' => $requested_status ) );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assertTrue( $result['success'], 'Push should be successful.' );

		$pushed_posts = $this->get_pushed_posts();
		$this->assertCount( 1, $pushed_posts, 'Post should be pushed to the destination site once.' );
		$this->assertSame( $expected_status, $pushed_posts[0]->post_status, 'Published post should use the requested status.' );
	}

	/**
	 * Data provider for test_ajax_push_published_source_uses_requested_status.
	 *
	 * @return array[] Test data.
	 */
	public function data_ajax_push_published_source_uses_requested_status() {
		return array(
			'publish requested' => array( 'publish', 'publish' ),
			'draft requested'   => array( 'draft', 'draft' ),
		);
	}

	/**
	 * Test ajax_push() checks the user's capabilities on the destination site.
	 *
	 * @dataProvider data_ajax_push_destination_capabilities
	 *
	 * @param string $destination_role Role on the destination site, or an empty string for none.
	 * @param string $requested_status Status requested in the ajax request.
	 * @param bool   $expected         Whether the post should be pushed.
	 */
	public function test_ajax_push_requires_capabilities_on_the_destination( $destination_role, $requested_status, $expected ) {
		$this->log_in_with_roles( 'editor', $destination_role );
		$this->set_ajax_push_request( array( 'postStatus' => $requested_status ) );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assertTrue( $result['success'], 'The request should be handled.' );
		$this->assertSame( $expected ? array( self::$blog_id ) : array(), array_keys( $result['data']['results']['internal'] ), 'Only allowed sites should be in the results.' );
		$this->assertCount( $expected ? 1 : 0, $this->get_pushed_posts(), 'The post should only be pushed when allowed.' );
	}

	/**
	 * Data provider for test_ajax_push_requires_capabilities_on_the_destination.
	 *
	 * @return array[] Test data.
	 */
	public function data_ajax_push_destination_capabilities() {
		return array(
			'draft without a role'     => array( '', 'draft', false ),
			'draft as a contributor'   => array( 'contributor', 'draft', true ),
			'publish as a contributor' => array( 'contributor', 'publish', false ),
			'publish as an author'     => array( 'author', 'publish', true ),
		);
	}

	/**
	 * Test ajax_push() only updates a copy the user can edit on the destination site.
	 *
	 * @dataProvider data_ajax_push_update_capabilities
	 *
	 * @param string $destination_role Role on the destination site.
	 * @param string $expected_title   Expected title of the copy.
	 */
	public function test_ajax_push_requires_editing_the_existing_copy( $destination_role, $expected_title ) {
		$copy_id = $this->create_copy( 'Title of the copy' );

		$this->log_in_with_roles( 'editor', $destination_role );
		$this->set_ajax_push_request();
		$this->call_ajax_push();

		$this->assertSame( $expected_title, get_blog_post( self::$blog_id, $copy_id )->post_title );
	}

	/**
	 * Data provider for test_ajax_push_requires_editing_the_existing_copy.
	 *
	 * @return array[] Test data.
	 */
	public function data_ajax_push_update_capabilities() {
		return array(
			'user who can not edit the copy' => array( 'author', 'Title of the copy' ),
			'user who can edit the copy'     => array( 'editor', 'Test suite post title' ),
		);
	}

	/**
	 * Test who can push to an external connection.
	 *
	 * @dataProvider data_can_push_to_external_connection
	 *
	 * @param string   $role          Role of the user.
	 * @param string[] $allowed_roles Roles selected on the connection.
	 * @param bool     $expected      Whether the user can push.
	 */
	public function test_can_push_to_external_connection( $role, $allowed_roles, $expected ) {
		$connection_id = $this->create_external_connection( $allowed_roles );
		$this->log_in_with_roles( $role );

		$this->assertSame( $expected, \Distributor\PushUI\can_push_to_external_connection( $connection_id ) );
	}

	/**
	 * Data provider for test_can_push_to_external_connection.
	 *
	 * @return array[] Test data.
	 */
	public function data_can_push_to_external_connection() {
		return array(
			'administrator, even when not selected' => array( 'administrator', array( 'author' ), true ),
			'editor, by default'                    => array( 'editor', array(), true ),
			'author, by default'                    => array( 'author', array(), false ),
			'author, when selected'                 => array( 'author', array( 'author' ), true ),
			'editor, when not selected'             => array( 'editor', array( 'author' ), false ),
		);
	}

	/**
	 * Test only published connections can be pushed to.
	 */
	public function test_can_push_to_external_connection_requires_a_published_connection() {
		$connection_id = $this->create_external_connection();
		wp_update_post(
			array(
				'ID'          => $connection_id,
				'post_status' => 'draft',
			)
		);

		$this->assertFalse( \Distributor\PushUI\can_push_to_external_connection( $connection_id ), 'A draft connection should be refused.' );
		$this->assertFalse( \Distributor\PushUI\can_push_to_external_connection( self::$post_id ), 'A post that is not a connection should be refused.' );
	}

	/**
	 * Test ajax_push() does not contact an external connection the user can not push to.
	 */
	public function test_ajax_push_skips_external_connections_the_user_can_not_push_to() {
		$connection_id = $this->create_external_connection( array( 'author' ) );
		$requests      = $this->record_http_requests();
		$this->log_in_with_roles( 'editor' );
		$this->set_external_push_request( $connection_id, 'draft' );

		$result = json_decode( $this->call_ajax_push(), true );

		$this->assertSame( array(), $result['data']['results']['external'], 'The connection should not be in the results.' );
		$this->assertCount( 0, $requests, 'The connection should not be contacted.' );
	}

	/**
	 * Test ajax_push() requires publishing locally to publish on an external site.
	 *
	 * The external site only sees the connection's user, so it can not check
	 * what the user who is pushing may do.
	 */
	public function test_ajax_push_requires_publishing_to_publish_externally() {
		$connection_id = $this->create_external_connection( array( 'contributor' ) );
		$requests      = $this->record_http_requests();
		$this->log_in_with_roles( 'contributor' );
		wp_get_current_user()->add_cap( 'edit_others_posts' );
		wp_get_current_user()->add_cap( 'edit_published_posts' );

		$this->set_external_push_request( $connection_id, 'publish' );
		$result = json_decode( $this->call_ajax_push(), true );
		$this->assertSame( 'fail', $result['data']['results']['external'][ $connection_id ]['status'], 'Publishing should be refused.' );
		$this->assertCount( 0, $requests, 'The connection should not be contacted.' );

		$this->set_external_push_request( $connection_id, 'draft' );
		$this->call_ajax_push();
		$this->assertNotCount( 0, $requests, 'Pushing a draft should be attempted.' );
	}

	/**
	 * Log in as a new user.
	 *
	 * @param string $role             Role on the main site.
	 * @param string $destination_role Role on the sub-site. Default none.
	 */
	protected function log_in_with_roles( $role, $destination_role = '' ) {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		if ( '' !== $destination_role ) {
			add_user_to_blog( self::$blog_id, $user_id, $destination_role );
		}
		wp_set_current_user( $user_id );
	}

	/**
	 * Create a copy of the shared post on the sub-site, owned by the super admin.
	 *
	 * @param string $title Title of the copy.
	 * @return int ID of the copy.
	 */
	protected function create_copy( $title ) {
		switch_to_blog( self::$blog_id );
		$copy_id = self::factory()->post->create(
			array(
				'post_author' => 1,
				'post_title'  => $title,
			)
		);
		restore_current_blog();

		update_post_meta(
			self::$post_id,
			'dt_connection_map',
			array(
				'external' => array(),
				'internal' => array(
					self::$blog_id => array(
						'post_id' => $copy_id,
						'time'    => time(),
					),
				),
			)
		);

		return $copy_id;
	}

	/**
	 * Create an external connection.
	 *
	 * @param string[] $allowed_roles Roles selected on the connection.
	 * @return int Connection ID.
	 */
	protected function create_external_connection( $allowed_roles = array() ) {
		return self::factory()->post->create(
			array(
				'post_type'  => 'dt_ext_connection',
				'meta_input' => array(
					'dt_external_connection_type'          => 'wp',
					'dt_external_connection_url'           => 'https://external.example/wp-json',
					'dt_external_connection_allowed_roles' => $allowed_roles,
				),
			)
		);
	}

	/**
	 * Populate the request superglobals to push to an external connection.
	 *
	 * @param int    $connection_id    Connection ID.
	 * @param string $requested_status Requested status.
	 */
	protected function set_external_push_request( $connection_id, $requested_status ) {
		$this->set_ajax_push_request(
			array(
				'postStatus'  => $requested_status,
				'connections' => array(
					"external{$connection_id}" => array(
						'type'       => 'external',
						'id'         => $connection_id,
						'url'        => 'https://external.example/wp-json',
						'name'       => 'External site',
						'syndicated' => false,
					),
				),
			)
		);
	}

	/**
	 * Record HTTP requests instead of sending them.
	 *
	 * @return \ArrayObject URLs of the requests, updated as they are made.
	 */
	protected function record_http_requests() {
		$requests = new \ArrayObject();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( $requests ) {
				$requests[] = $url;
				return new \WP_Error( 'http_request_failed', 'Requests are not sent in tests.' );
			},
			10,
			3
		);

		return $requests;
	}

	/**
	 * Populate the request superglobals for an ajax_push() request.
	 *
	 * Defaults to a valid push of the shared post to the shared sub-site. The
	 * nonce is generated for the current user, so set the user first.
	 *
	 * @param array $overrides Request values to override the defaults.
	 */
	protected function set_ajax_push_request( $overrides = array() ) {
		$blog_id = self::$blog_id;

		$_POST = array_merge(
			array(
				'nonce'       => wp_create_nonce( 'dt-push' ),
				'postId'      => self::$post_id,
				'postStatus'  => 'draft',
				'connections' => array(
					"internal{$blog_id}" => array(
						'type'       => 'internal',
						'id'         => $blog_id,
						'url'        => get_home_url( $blog_id ),
						'name'       => get_site( $blog_id )->blogname,
						'syndicated' => false,
					),
				),
			),
			$overrides
		);

		$_REQUEST = $_POST;
	}

	/**
	 * Call ajax_push() and return the JSON output.
	 *
	 * Forces wp_doing_ajax() so wp_send_json_*() routes through wp_die(), then
	 * swaps the ajax die handler for one that throws, preventing the `exit`.
	 *
	 * @return string The JSON response body.
	 */
	protected function call_ajax_push() {
		$die_handler = static function () {
			return static function () {
				throw new \WPAjaxDieContinueException( '' );
			};
		};

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );

		ob_start();
		try {
			\Distributor\PushUI\ajax_push();
		} catch ( \WPAjaxDieContinueException $e ) {
			// Expected: wp_die() was called by wp_send_json_*().
			unset( $e );
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );
		}

		return $output;
	}
}
