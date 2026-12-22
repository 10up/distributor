<?php
/**
 * Network site lifecycle tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use WP_UnitTest_Factory;
use Distributor\InternalConnections\NetworkSiteConnection;

/**
 * Integration tests for keeping posts distributed within a network in sync.
 */
class Test_NetworkSiteLifecycle extends WP_UnitTestCase {
	/**
	 * Sub-site IDs for the tests.
	 *
	 * @var int[]
	 */
	public static $blog_ids = array();

	/**
	 * Main site's post ID for the tests.
	 *
	 * @var int
	 */
	protected $post_id = 0;

	/**
	 * IDs of the post's copies, keyed by site ID.
	 *
	 * @var int[]
	 */
	protected $copies = array();

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$blog_ids = $factory->blog->create_many( 2 );
	}

	/**
	 * Tear down shared fixtures.
	 *
	 * Sites are not removed by the test suite's data cleanup, so delete the
	 * sub-sites to avoid them leaking into later test classes.
	 */
	public static function wpTearDownAfterClass() {
		array_map( 'wp_delete_site', self::$blog_ids );
	}

	/**
	 * Test set up.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 1 ); // Set user to super admin for all tests.
	}

	/**
	 * Distribute a post to both sub-sites, as the push menu does.
	 *
	 * @param array $meta Meta of the post.
	 */
	protected function distribute_post( $meta = array() ) {
		$this->post_id = self::factory()->post->create(
			array(
				'post_title' => 'Original title',
				'meta_input' => $meta,
			)
		);

		$connection_map = array(
			'external' => array(),
			'internal' => array(),
		);
		foreach ( self::$blog_ids as $blog_id ) {
			$connection               = new NetworkSiteConnection( get_site( $blog_id ) );
			$this->copies[ $blog_id ] = $connection->push( $this->post_id )['id'];

			$connection_map['internal'][ $blog_id ] = array(
				'post_id' => $this->copies[ $blog_id ],
				'time'    => time(),
			);
		}

		update_post_meta( $this->post_id, 'dt_connection_map', $connection_map );
	}

	/**
	 * Get meta of a copy.
	 *
	 * @param int    $blog_id  Site ID.
	 * @param string $meta_key Meta key.
	 * @return mixed Meta value.
	 */
	protected function get_copy_meta( $blog_id, $meta_key ) {
		switch_to_blog( $blog_id );
		$value = get_post_meta( $this->copies[ $blog_id ], $meta_key, true );
		restore_current_blog();

		return $value;
	}

	/**
	 * Test editing the original updates linked copies and leaves unlinked copies alone.
	 */
	public function test_editing_the_original_updates_linked_copies_only() {
		$this->distribute_post();
		list( $linked, $unlinked ) = self::$blog_ids;

		switch_to_blog( $unlinked );
		update_post_meta( $this->copies[ $unlinked ], 'dt_unlinked', true );
		restore_current_blog();

		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'Updated title',
			)
		);

		$this->assertSame( 'Updated title', get_blog_post( $linked, $this->copies[ $linked ] )->post_title, 'A linked copy should be updated.' );
		$this->assertSame( 'Original title', get_blog_post( $unlinked, $this->copies[ $unlinked ] )->post_title, 'An unlinked copy should keep its content.' );
	}

	/**
	 * Test the status of a copy is not changed when the original is edited.
	 */
	public function test_editing_the_original_keeps_the_status_of_a_copy() {
		$this->distribute_post();
		$blog_id = self::$blog_ids[0];

		switch_to_blog( $blog_id );
		wp_update_post(
			array(
				'ID'          => $this->copies[ $blog_id ],
				'post_status' => 'draft',
			)
		);
		restore_current_blog();

		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'Updated title',
			)
		);

		$copy = get_blog_post( $blog_id, $this->copies[ $blog_id ] );
		$this->assertSame( 'Updated title', $copy->post_title, 'The copy should be updated.' );
		$this->assertSame( 'draft', $copy->post_status, 'The copy should stay a draft.' );
	}

	/**
	 * Test meta Distributor uses to track a post is not copied to other sites.
	 */
	public function test_tracking_meta_is_not_copied() {
		$this->distribute_post(
			array(
				'custom_meta'               => 'copied',
				'dt_unlinked'               => '1',
				'dt_subscriptions'          => array( 'hash' => 10 ),
				'dt_subscription_signature' => 'secret',
			)
		);

		// Edit the post so it is distributed again, now that it has a connection map.
		wp_update_post( array( 'ID' => $this->post_id ) );

		$blog_id = self::$blog_ids[0];
		$this->assertSame( 'copied', $this->get_copy_meta( $blog_id, 'custom_meta' ), 'Other meta should be copied.' );
		foreach ( array( 'dt_unlinked', 'dt_subscriptions', 'dt_subscription_signature', 'dt_connection_map' ) as $meta_key ) {
			$this->assertSame( '', $this->get_copy_meta( $blog_id, $meta_key ), "`{$meta_key}` should not be copied." );
		}
	}

	/**
	 * Test copies are told when the original is trashed, and again when it is restored.
	 */
	public function test_trashing_and_restoring_the_original_is_recorded_on_copies() {
		$this->distribute_post();
		$blog_id = self::$blog_ids[0];

		wp_trash_post( $this->post_id );
		$this->assertSame( '1', $this->get_copy_meta( $blog_id, 'dt_original_post_deleted' ), 'The copy should record that the original is gone.' );

		wp_untrash_post( $this->post_id );
		$this->assertSame( '', $this->get_copy_meta( $blog_id, 'dt_original_post_deleted' ), 'The copy should record that the original is back.' );
	}

	/**
	 * Test copies survive the original being deleted.
	 */
	public function test_deleting_the_original_keeps_copies() {
		$this->distribute_post();
		$blog_id = self::$blog_ids[0];

		wp_delete_post( $this->post_id, true );

		$this->assertSame( 'publish', get_blog_post( $blog_id, $this->copies[ $blog_id ] )->post_status, 'The copy should stay published.' );
		$this->assertSame( '1', $this->get_copy_meta( $blog_id, 'dt_original_post_deleted' ), 'The copy should record that the original is gone.' );
	}

	/**
	 * Test deleting a copy lets the original be distributed to that site again.
	 */
	public function test_deleting_a_copy_removes_it_from_the_original() {
		$this->distribute_post();
		list( $deleted, $kept ) = self::$blog_ids;

		switch_to_blog( $deleted );
		wp_delete_post( $this->copies[ $deleted ], true );
		restore_current_blog();

		$connection_map = get_post_meta( $this->post_id, 'dt_connection_map', true );
		$this->assertSame( array( $kept ), array_keys( $connection_map['internal'] ), 'Only the deleted copy should be removed.' );
	}

	/**
	 * Test a user is only offered the sites, and post types, they can create content in.
	 */
	public function test_authorized_sites_are_limited_to_the_users_capabilities() {
		list( $contributor_site, $subscriber_site ) = self::$blog_ids;

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_user_to_blog( $contributor_site, $user_id, 'contributor' );
		add_user_to_blog( $subscriber_site, $user_id, 'subscriber' );
		wp_set_current_user( $user_id );

		$sites = NetworkSiteConnection::get_available_authorized_sites( 'push' );

		$this->assertSame( array( $contributor_site ), array_map( 'intval', wp_list_pluck( wp_list_pluck( $sites, 'site' ), 'blog_id' ) ), 'Only sites where the user can create content should be offered.' );
		$this->assertContains( 'post', $sites[0]['post_types'], 'Post types the user can create should be offered.' );
		$this->assertNotContains( 'page', $sites[0]['post_types'], 'Post types the user can not create should not be offered.' );
	}
}
