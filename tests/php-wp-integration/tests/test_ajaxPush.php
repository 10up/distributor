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
