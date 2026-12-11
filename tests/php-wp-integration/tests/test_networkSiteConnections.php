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
	 * Test a filter can change the post type used on the destination site.
	 */
	public function test_push_maps_post_type() {
		$page_id = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Mapped page title',
			)
		);

		$map_post_type = function ( $post_body ) {
			if ( isset( $post_body['post_type'] ) && 'page' === $post_body['post_type'] ) {
				$post_body['post_type'] = 'post';
			}

			return $post_body;
		};
		add_filter( 'dt_push_post_args', $map_post_type );

		try {
			$push_result = self::$connection_obj->push( $page_id );
		} finally {
			remove_filter( 'dt_push_post_args', $map_post_type );
		}

		$this->assertIsArray( $push_result, 'NetworkSiteConnection::push() should return an array' );

		switch_to_blog( self::$blog_id );
		$pushed_post = get_post( $push_result['id'] );
		restore_current_blog();

		$this->assertSame( 'Mapped page title', $pushed_post->post_title, 'Pushed post should have the source title.' );
		$this->assertSame( 'post', $pushed_post->post_type, 'Pushed post should use the mapped post type.' );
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
}
