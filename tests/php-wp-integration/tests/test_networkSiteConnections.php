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
	 * Test trashing the original keeps a pushed copy in the trash.
	 *
	 * @see https://github.com/10up/distributor/issues/1109
	 * @dataProvider data_linked_states
	 *
	 * @param bool $unlinked Whether the distributed copy is unlinked from the original.
	 */
	public function test_trashing_original_keeps_pushed_copy_in_trash( $unlinked ) {
		$post_id     = self::$post_id;
		$push_result = self::$connection_obj->push( $post_id );
		$this->assertIsArray( $push_result, 'NetworkSiteConnection::push() should return an array' );
		$copy_id = (int) $push_result['id'];

		// The push screen records the distributed copy on the original.
		update_post_meta(
			$post_id,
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

		$this->assert_copy_stays_in_trash( $post_id, $copy_id, $unlinked );
	}

	/**
	 * Test trashing the original keeps a pulled copy in the trash.
	 *
	 * @see https://github.com/10up/distributor/issues/1109
	 * @dataProvider data_linked_states
	 *
	 * @param bool $unlinked Whether the distributed copy is unlinked from the original.
	 */
	public function test_trashing_original_keeps_pulled_copy_in_trash( $unlinked ) {
		$post_id = self::$post_id;

		switch_to_blog( self::$blog_id );
		$connection_obj = new NetworkSiteConnection( get_site( 1 ) );
		$pull_result    = $connection_obj->pull( array( array( 'remote_post_id' => $post_id ) ) );
		restore_current_blog();

		$this->assertIsArray( $pull_result, 'NetworkSiteConnection::pull() should return an array' );
		$copy_id = (int) $pull_result[0];

		$this->assert_copy_stays_in_trash( $post_id, $copy_id, $unlinked );
	}

	/**
	 * Data provider for
	 *  - test_trashing_original_keeps_pushed_copy_in_trash
	 *  - test_trashing_original_keeps_pulled_copy_in_trash
	 *
	 * @return array[] Data provider.
	 */
	public function data_linked_states() {
		return array(
			'linked copy'   => array( false ),
			'unlinked copy' => array( true ),
		);
	}

	/**
	 * Trashes a distributed copy, then the original, and asserts the copy stays in the trash.
	 *
	 * Restoring the original from the trash must not restore the copy either.
	 *
	 * @param int  $post_id  Original post ID on the main site.
	 * @param int  $copy_id  Distributed copy's post ID on the sub-site.
	 * @param bool $unlinked Whether to unlink the copy from the original first.
	 */
	protected function assert_copy_stays_in_trash( $post_id, $copy_id, $unlinked ) {
		switch_to_blog( self::$blog_id );
		if ( $unlinked ) {
			update_post_meta( $copy_id, 'dt_unlinked', true );
		}
		wp_trash_post( $copy_id );
		$this->assertSame( 'trash', get_post_status( $copy_id ), 'The distributed copy should be in the trash.' );
		restore_current_blog();

		wp_trash_post( $post_id );
		$this->assertSame( 'trash', get_post_status( $post_id ), 'The original should be in the trash.' );

		switch_to_blog( self::$blog_id );
		$this->assertSame( 'trash', get_post_status( $copy_id ), 'Trashing the original should keep the distributed copy in the trash.' );
		restore_current_blog();

		wp_untrash_post( $post_id );

		switch_to_blog( self::$blog_id );
		$this->assertSame( 'trash', get_post_status( $copy_id ), 'Restoring the original should keep the distributed copy in the trash.' );
		restore_current_blog();
	}
}
