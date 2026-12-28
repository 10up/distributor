<?php
/**
 * Network Site Connections tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use WP_UnitTest_Factory;
use Distributor\InternalConnections\NetworkSiteConnection;

/**
 * Integration tests for Network Site Connections.
 */
class Test_NetworkSiteConnections extends WP_UnitTestCase {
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
	 * Connection object to sub site.
	 *
	 * @var NetworkSiteConnection
	 */
	public static $connection_obj;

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

		self::$connection_obj = new NetworkSiteConnection( get_site( self::$blog_id ) );
	}

	/**
	 * Tear down shared fixtures.
	 *
	 * Sites are not removed by the test suite's data cleanup, so delete the
	 * sub-site to avoid its tables leaking into later test runs.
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
	 * Test pushing to an internal site.
	 */
	public function test_push() {
		$now         = time();
		$push_result = self::$connection_obj->push( self::$post_id );
		$this->assertIsArray( $push_result, 'NetworkSiteConnection::push() should return an array' );

		$source_permalink = get_permalink( self::$post_id );

		switch_to_blog( self::$blog_id );
		$pushed_post_id = $push_result['id'];

		$this->assertSame( self::$post_id, (int) get_post_meta( $pushed_post_id, 'dt_original_post_id', true ), 'Original post ID should be stored in post meta.' );
		$this->assertSame( 1, (int) get_post_meta( $pushed_post_id, 'dt_original_blog_id', true ), 'Original blog ID should be stored in post meta.' );
		$this->assertSame( $source_permalink, get_post_meta( $pushed_post_id, 'dt_original_post_url', true ), 'Original post permalink should be stored in post meta.' );
		$this->assertGreaterThanOrEqual( $now, (int) get_post_meta( $pushed_post_id, 'dt_syndicate_time', true ), 'Syndication time should be stored in post meta.' );
	}

	/**
	 * Test pulling from an internal site.
	 */
	public function test_pull() {
		$now              = time();
		$source_permalink = get_permalink( self::$post_id );
		switch_to_blog( self::$blog_id );
		$connection_obj = new NetworkSiteConnection( get_site( 1 ) );

		$pull_result = $connection_obj->pull( array( array( 'remote_post_id' => self::$post_id ) ) );
		$this->assertIsArray( $pull_result, 'NetworkSiteConnection::pull() should return an array' );

		$pulled_post_id = $pull_result[0];

		$this->assertSame( self::$post_id, (int) get_post_meta( $pulled_post_id, 'dt_original_post_id', true ), 'Original post ID should be stored in post meta.' );
		$this->assertSame( 1, (int) get_post_meta( $pulled_post_id, 'dt_original_blog_id', true ), 'Original blog ID should be stored in post meta.' );
		$this->assertSame( $source_permalink, get_post_meta( $pulled_post_id, 'dt_original_post_url', true ), 'Original post permalink should be stored in post meta.' );
		$this->assertGreaterThanOrEqual( $now, (int) get_post_meta( $pulled_post_id, 'dt_syndicate_time', true ), 'Syndication time should be stored in post meta.' );
	}

	/**
	 * Verifies that when passed no id the request can still return items
	 */
	public function test_remote_get_empty_id() {
		// Result will include the sample Hello World! post.
		$result = self::$connection_obj->remote_get();

		$this->assertSame( 1, $result['total_items'], '::remote_get() should return results with empty arguments.' );
		$this->assertCount( 1, $result['items'], '::remote_get() should return one item.' );
		$this->assertInstanceOf( 'WP_Post', $result['items'][0], 'items[0] should be a WP_Post object.' );
	}

	/**
	 * Verifies that the remote_get method returns an array containing source post data.
	 *
	 * @dataProvider data_remote_get
	 *
	 * @param string $compare  The post data item to compare.
	 * @param mixed  $expected The expected result data if it differs from the source post. Optional, default null.
	 */
	public function test_remote_get( $compare, $expected = null ) {
		$source_post_id = self::$post_id;
		$source_post    = get_post( $source_post_id, ARRAY_A );
		if ( null === $expected ) {
			$expected = $source_post[ $compare ];
		}

		switch_to_blog( self::$blog_id );
		$connection_obj = new NetworkSiteConnection( get_site( 1 ) );
		$result         = $connection_obj->remote_get( array( 'id' => $source_post_id ) );

		$this->assertSame( $expected, $result[ $compare ], "Remote get is returning unexpected `{$compare}`." );
	}

	/**
	 * Data provider for test_remote_get.
	 *
	 * @return array[] Data provider.
	 */
	public function data_remote_get() {
		return array(
			'title'   => array( 'post_title' ),
			'content' => array( 'post_content', "<p>Test suite post content</p>\n" ),
			'excerpt' => array( 'post_excerpt' ),
			'slug'    => array( 'post_name' ),
			'type'    => array( 'post_type' ),
		);
	}

	/**
	 * Test meta data is pushed correctly.
	 *
	 * @dataProvider data_meta_data
	 *
	 * @param mixed  $meta_value The meta value to test.
	 * @param string $type_assertion The assertion method to use for testing type. Default assertIsString.
	 */
	public function test_meta_data_push( $meta_value, $type_assertion = 'assertIsString' ) {
		$post_id = self::$post_id;
		add_post_meta( $post_id, 'test_meta', $meta_value );
		$push_result = self::$connection_obj->push( $post_id );
		$this->assertIsArray( $push_result, 'NetworkSiteConnection::push() should return an array' );

		switch_to_blog( self::$blog_id );
		$pushed_post_id = $push_result['id'];

		$pushed_meta = get_post_meta( $pushed_post_id, 'test_meta', true );
		$this->$type_assertion( $pushed_meta, 'Pushed meta is of unexpected type.' );
		$this->assertSame( $meta_value, $pushed_meta, 'Pushed meta is of unexpected value.' );
	}

	/**
	 * Test meta data is pulled correctly.
	 *
	 * @dataProvider data_meta_data
	 *
	 * @param mixed  $meta_value The meta value to test.
	 * @param string $type_assertion The assertion method to use for testing type. Default assertIsString.
	 */
	public function test_meta_data_pull( $meta_value, $type_assertion = 'assertIsString' ) {
		$post_id = self::$post_id;
		add_post_meta( $post_id, 'test_meta', $meta_value );
		switch_to_blog( self::$blog_id );
		$connection_obj = new NetworkSiteConnection( get_site( 1 ) );

		$pull_result = $connection_obj->pull( array( array( 'remote_post_id' => $post_id ) ) );
		$this->assertIsArray( $pull_result, 'NetworkSiteConnection::pull() should return an array' );

		$pulled_post_id = $pull_result[0];

		$pushed_meta = get_post_meta( $pulled_post_id, 'test_meta', true );
		$this->$type_assertion( $pushed_meta, 'Pushed meta is of unexpected type.' );
		$this->assertSame( $meta_value, $pushed_meta, 'Pushed meta is of unexpected value.' );
	}

	/**
	 * Data provider for
	 *  - test_meta_data_push
	 *  - test_meta_data_pull
	 *
	 * @return array[] Data provider.
	 */
	public function data_meta_data() {
		return array(
			'string'                        => array( 'string' ),
			'array'                         => array( array( 'pens' => 'pencils' ), 'assertIsArray' ),
			'serialized-data-shaped-string' => array( 'a:1:{s:1:"a";i:1;}' ),
			'serialized-data-shaped-array'  => array( array( array( 'a:1:{s:1:"a";i:1;}' ) ), 'assertIsArray' ),
		);
	}

	/**
	 * Distribute a post to the sub-site.
	 *
	 * @param array $args      Origin post arguments.
	 * @param array $copy_args Arguments for the copy, pushed as published by default.
	 * @return int[] Origin and copy post IDs.
	 */
	protected function distribute_post( $args = array(), $copy_args = array() ) {
		$post_id = self::factory()->post->create( $args );
		$copy_id = self::$connection_obj->push( $post_id )['id'];

		update_post_meta( $post_id, 'dt_connection_map', array( 'internal' => array( self::$blog_id => array( 'post_id' => $copy_id ) ) ) );

		if ( $copy_args ) {
			switch_to_blog( self::$blog_id );
			wp_update_post( array_merge( array( 'ID' => $copy_id ), $copy_args ) );
			restore_current_blog();
		}

		return array( $post_id, $copy_id );
	}

	/**
	 * Get a post from the sub-site.
	 *
	 * @param int $copy_id Post ID on the sub-site.
	 * @return \WP_Post Post.
	 */
	protected function get_copy( $copy_id ) {
		switch_to_blog( self::$blog_id );
		$copy = get_post( $copy_id );
		restore_current_blog();

		return $copy;
	}

	/**
	 * A copy's status must only follow the origin's when the filter is enabled.
	 */
	public function test_status_is_not_distributed_by_default() {
		list( $post_id, $copy_id ) = $this->distribute_post();

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 'publish', $this->get_copy( $copy_id )->post_status, 'Unpublishing should not be distributed.' );

		wp_trash_post( $post_id );
		$this->assertSame( 'publish', $this->get_copy( $copy_id )->post_status, 'Trashing should not be distributed.' );
	}

	/**
	 * A copy must follow the origin through status changes, including the trash.
	 */
	public function test_status_changes_are_distributed() {
		add_filter( 'dt_distribute_post_status', '__return_true' );
		list( $post_id, $copy_id ) = $this->distribute_post();

		foreach ( array( 'draft', 'private', 'pending', 'publish' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => $status,
				)
			);
			$this->assertSame( $status, $this->get_copy( $copy_id )->post_status );
		}

		wp_trash_post( $post_id );
		$this->assertSame( 'trash', $this->get_copy( $copy_id )->post_status, 'Trashing should be distributed.' );

		wp_untrash_post( $post_id );
		$this->assertSame( 'draft', $this->get_copy( $copy_id )->post_status, 'Restoring should be distributed.' );
		$this->assertSame( get_post( $post_id )->post_name, $this->get_copy( $copy_id )->post_name, 'The slug should be restored.' );
	}

	/**
	 * Saving, or trashing, the origin must not publish a copy kept as a draft.
	 */
	public function test_unchanged_status_is_not_distributed() {
		add_filter( 'dt_distribute_post_status', '__return_true' );
		list( $post_id, $copy_id ) = $this->distribute_post( array(), array( 'post_status' => 'draft' ) );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'New title',
			)
		);

		$copy = $this->get_copy( $copy_id );
		$this->assertSame( 'New title', $copy->post_title, 'The update should be distributed.' );
		$this->assertSame( 'draft', $copy->post_status, 'The status should not be distributed.' );

		$statuses = array();
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( &$statuses, $copy_id ) {
				if ( get_current_blog_id() === self::$blog_id && $copy_id === $post->ID ) {
					$statuses[] = $new_status;
				}
			},
			10,
			3
		);

		wp_trash_post( $post_id );
		$this->assertNotContains( 'publish', $statuses, 'Trashing should never publish the copy.' );
		$this->assertSame( 'trash', $this->get_copy( $copy_id )->post_status );
	}

	/**
	 * Scheduling the origin must schedule the copy rather than publish it.
	 *
	 * @dataProvider data_copy_statuses
	 *
	 * @param string $copy_status Copy's status before the origin is scheduled.
	 */
	public function test_scheduling_is_distributed( $copy_status ) {
		add_filter( 'dt_distribute_post_status', '__return_true' );
		list( $post_id, $copy_id ) = $this->distribute_post( array( 'post_status' => 'draft' ) );

		switch_to_blog( self::$blog_id );
		update_option( 'timezone_string', 'America/New_York' );
		// Drafts that were never published have no date in GMT.
		$GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->posts,
			array(
				'post_status'   => $copy_status,
				'post_date_gmt' => 'draft' === $copy_status ? '0000-00-00 00:00:00' : '2020-01-01 00:00:00',
			),
			array( 'ID' => $copy_id )
		);
		clean_post_cache( $copy_id );
		restore_current_blog();

		foreach ( array( '+2 days', '+3 days' ) as $date ) {
			$date_gmt = gmdate( 'Y-m-d H:i:s', strtotime( $date ) );
			wp_update_post(
				array(
					'ID'            => $post_id,
					'post_status'   => 'future',
					'post_date'     => $date_gmt,
					'post_date_gmt' => $date_gmt,
					'edit_date'     => true,
				)
			);

			$copy = $this->get_copy( $copy_id );
			$this->assertSame( 'future', $copy->post_status, 'The copy should be scheduled.' );
			$this->assertSame( $date_gmt, $copy->post_date_gmt, 'The copy should have the same date.' );

			switch_to_blog( self::$blog_id );
			$this->assertSame( get_date_from_gmt( $date_gmt ), $copy->post_date, 'The local date should use the time zone of the copy.' );
			restore_current_blog();
		}

		$now = gmdate( 'Y-m-d H:i:s', time() - 60 );
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_status'   => 'publish',
				'post_date'     => $now,
				'post_date_gmt' => $now,
				'edit_date'     => true,
			)
		);
		$this->assertSame( 'publish', $this->get_copy( $copy_id )->post_status, 'Publishing early should publish the copy.' );
	}

	/**
	 * Data provider for test_scheduling_is_distributed.
	 *
	 * @return array[]
	 */
	public function data_copy_statuses() {
		return array(
			'draft copy'     => array( 'draft' ),
			'published copy' => array( 'publish' ),
		);
	}

	/**
	 * A user who can't publish on the copy's site must not publish the copy by publishing the
	 * origin, whoever the copy's author is.
	 *
	 * @dataProvider data_copy_author_roles
	 *
	 * @param string $author_role Role of the copy's author on the copy's site.
	 */
	public function test_status_is_not_distributed_without_permission( $author_role ) {
		add_filter( 'dt_distribute_post_status', '__return_true' );

		$user_id   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$author_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_user_to_blog( self::$blog_id, $user_id, 'contributor' );
		add_user_to_blog( self::$blog_id, $author_id, $author_role );

		list( $post_id, $copy_id ) = $this->distribute_post(
			array(
				'post_status' => 'draft',
				'post_author' => $author_id,
			),
			array( 'post_status' => 'draft' )
		);
		$this->assertSame( $author_id, (int) $this->get_copy( $copy_id )->post_author );

		wp_set_current_user( $user_id );
		wp_publish_post( $post_id );

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'draft', $this->get_copy( $copy_id )->post_status );
	}

	/**
	 * Data provider for test_status_is_not_distributed_without_permission.
	 *
	 * @return array[]
	 */
	public function data_copy_author_roles() {
		return array(
			'contributor' => array( 'contributor' ),
			'editor'      => array( 'editor' ),
		);
	}
}
