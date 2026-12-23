<?php
/**
 * Subscriptions tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WP_UnitTest_Factory;
use Distributor\Subscriptions;
use Distributor\ExternalConnections\WordPressExternalConnection;

/**
 * Integration tests for subscriptions.
 *
 * A network site plays the part of the remote site, with HTTP requests
 * bridged to its REST API.
 *
 * @group Subscriptions
 */
class Test_Subscriptions extends WP_UnitTestCase {
	use REST_Bridge;

	/**
	 * Remote site ID.
	 *
	 * @var int
	 */
	public static $remote_blog_id = 0;

	/**
	 * User the connection authenticates as on the remote site.
	 *
	 * @var \WP_User
	 */
	public static $remote_user;

	/**
	 * Connection to the remote site.
	 *
	 * @var WordPressExternalConnection
	 */
	protected $connection;

	/**
	 * Notifications sent to subscription targets outside the network, each
	 * with the URL, body and whether unsafe URLs were to be rejected.
	 *
	 * @var array[]
	 */
	protected $target_notifications = array();

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$remote_blog_id = $factory->blog->create( array( 'title' => 'Remote site' ) );

		self::$remote_user = $factory->user->create_and_get( array( 'role' => 'administrator' ) );
		add_user_to_blog( self::$remote_blog_id, self::$remote_user->ID, 'administrator' );
	}

	/**
	 * Tear down shared fixtures.
	 *
	 * Sites are not removed by the test suite's data cleanup, so delete the
	 * sub-site to avoid its tables leaking into later test runs.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_site( self::$remote_blog_id );
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 1 );
		$this->start_rest_bridge();

		$password         = $this->create_application_password( self::$remote_user->ID );
		$this->connection = $this->create_bridged_connection( self::$remote_blog_id, self::$remote_user->user_login, $password );
	}

	/**
	 * Create a post on the main site.
	 *
	 * @return int Post ID.
	 */
	protected function create_local_post() {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Source post title',
				'post_content' => 'Source post content',
			)
		);
	}

	/**
	 * Create a post on the remote site.
	 *
	 * @return int Remote post ID.
	 */
	protected function create_remote_post() {
		switch_to_blog( self::$remote_blog_id );
		$post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Remote post title',
				'post_content' => 'Remote post content',
				'post_author'  => self::$remote_user->ID,
			)
		);
		restore_current_blog();

		return $post_id;
	}

	/**
	 * Get a post from the remote site.
	 *
	 * @param int $post_id Remote post ID.
	 * @return \WP_Post|null Remote post.
	 */
	protected function get_remote_post( $post_id ) {
		switch_to_blog( self::$remote_blog_id );
		$post = get_post( $post_id );
		restore_current_blog();

		return $post;
	}

	/**
	 * Get post meta from the remote site.
	 *
	 * @param int    $post_id Remote post ID.
	 * @param string $key     Meta key.
	 * @return mixed Meta value.
	 */
	protected function get_remote_post_meta( $post_id, $key ) {
		switch_to_blog( self::$remote_blog_id );
		$value = get_post_meta( $post_id, $key, true );
		restore_current_blog();

		return $value;
	}

	/**
	 * Push a local post to the remote site, subscribing the remote copy to it.
	 *
	 * @param int $post_id Local post ID.
	 * @return int Remote post ID.
	 */
	protected function push_to_remote( $post_id ) {
		$result = $this->connection->push( $post_id );
		$this->assertIsArray( $result, 'Push should succeed.' );
		$this->assertCount( 1, get_post_meta( $post_id, 'dt_subscriptions', true ), 'Local post should have a subscription.' );

		return $result['id'];
	}

	/**
	 * Pull a remote post and subscribe the local copy to it, as the pull screen does.
	 *
	 * @param int $remote_post_id Remote post ID.
	 * @return int Local post ID.
	 */
	protected function pull_from_remote( $remote_post_id ) {
		$result = $this->connection->pull(
			array(
				array(
					'remote_post_id' => $remote_post_id,
					'post_type'      => 'post',
				),
			)
		);
		$this->assertIsInt( $result[0] ?? null, 'Pull should succeed.' );

		Subscriptions\create_remote_subscription( $this->connection, $remote_post_id, $result[0] );

		return $result[0];
	}

	/**
	 * Record notifications sent to subscription targets outside the network.
	 *
	 * The REST bridge fails the test on a request to an unknown site, so these
	 * notifications are answered before they reach it.
	 *
	 * Requests are intercepted before WordPress validates the URL, so nothing
	 * is blocked here. Instead each notification records whether WordPress was
	 * asked to reject unsafe URLs, as `wp_safe_remote_post()` does.
	 */
	protected function record_target_notifications() {
		$this->target_notifications = array();
		add_filter( 'pre_http_request', array( $this, 'record_target_notification' ), 9, 3 );
	}

	/**
	 * Record a notification sent to a subscription target outside the network.
	 *
	 * @param false|array|\WP_Error $preempt Preempted response.
	 * @param array                 $args    HTTP request arguments.
	 * @param string                $url     Request URL.
	 * @return false|array|\WP_Error Response, unchanged if the request is not a notification.
	 */
	public function record_target_notification( $preempt, $args, $url ) {
		if ( ! str_ends_with( $url, '/wp/v2/dt_subscription/receive' ) || $this->parse_bridged_url( $url ) ) {
			return $preempt;
		}

		$this->target_notifications[] = array(
			'url'                => $url,
			'body'               => $args['body'],
			'reject_unsafe_urls' => ! empty( $args['reject_unsafe_urls'] ),
		);

		return $this->bridged_response( 200, '' );
	}

	/**
	 * Get the only notification sent to a subscription target outside the network.
	 *
	 * @param string $target_url Subscription target URL.
	 * @return array Notification, with the URL, body and whether unsafe URLs were to be rejected.
	 */
	protected function get_target_notification( $target_url ) {
		$this->assertCount( 1, $this->target_notifications, 'A single notification should be sent.' );
		$this->assertSame( untrailingslashit( $target_url ) . '/wp/v2/dt_subscription/receive', $this->target_notifications[0]['url'], 'The notification should be sent to the subscription target.' );

		return $this->target_notifications[0];
	}

	/**
	 * Create a contributor's draft and subscribe a target URL to it via the REST API.
	 *
	 * Any user able to edit a post can subscribe a URL of their choosing to
	 * it. The contributor is left as the current user.
	 *
	 * @param string $target_url Subscription target URL.
	 * @return int Post ID.
	 */
	protected function create_contributor_post_with_subscription( $target_url ) {
		global $wp_rest_server;

		$contributor_id = self::factory()->user->create( array( 'role' => 'contributor' ) );
		wp_set_current_user( $contributor_id );

		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Contributor post title',
				'post_status' => 'draft',
				'post_author' => $contributor_id,
			)
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/dt_subscription' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id'        => $post_id,
					'remote_post_id' => 1,
					'signature'      => 'contributor-signature',
					'target_url'     => $target_url,
				)
			)
		);

		// Initialize a fresh REST server so routes are registered for this request.
		$wp_rest_server = null;
		$response       = rest_do_request( $request );
		$wp_rest_server = null;

		$this->assertSame( 201, $response->get_status(), 'The contributor should be able to create the subscription.' );

		return $post_id;
	}

	/**
	 * Create an external connection to a site outside the network, as
	 * configured by an administrator.
	 *
	 * @param string $connection_url External connection URL.
	 * @return int External connection ID.
	 */
	protected function create_external_connection( $connection_url ) {
		return self::factory()->post->create(
			array(
				'post_type'   => 'dt_ext_connection',
				'post_status' => 'publish',
				'meta_input'  => array(
					'dt_external_connection_type' => 'wp',
					'dt_external_connection_url'  => $connection_url,
				),
			)
		);
	}

	/**
	 * Test creating a local subscription for a post a remote post subscribes to.
	 */
	public function test_create_subscription() {
		$post_id = $this->create_local_post();
		update_post_meta( $post_id, 'dt_subscriptions', array( 'sig' => 5 ) );

		$subscription_id = Subscriptions\create_subscription( $post_id, 2, 'http://test.com', '12345' );

		$subscription = get_post( $subscription_id );
		$this->assertSame( 'dt_subscription', $subscription->post_type, 'Subscription post should be created.' );
		$this->assertSame( $post_id, $subscription->post_parent, 'Subscription should be a child of the post.' );
		$this->assertSame( (string) $post_id, get_post_meta( $subscription_id, 'dt_subscription_post_id', true ), 'Subscription should record the post ID.' );
		$this->assertSame( '12345', get_post_meta( $subscription_id, 'dt_subscription_signature', true ), 'Subscription should record the signature.' );
		$this->assertSame( '2', get_post_meta( $subscription_id, 'dt_subscription_remote_post_id', true ), 'Subscription should record the remote post ID.' );
		$this->assertSame( 'http://test.com', get_post_meta( $subscription_id, 'dt_subscription_target_url', true ), 'Subscription should record the target URL.' );

		$this->assertSame(
			array(
				'sig'          => 5,
				md5( '12345' ) => $subscription_id,
			),
			get_post_meta( $post_id, 'dt_subscriptions', true ),
			'Subscription should be added to the post, keyed by the signature hash.'
		);
	}

	/**
	 * Test deleting a local subscription given a signature.
	 */
	public function test_delete_subscription_local() {
		$post_id         = $this->create_local_post();
		$kept_id         = Subscriptions\create_subscription( $post_id, 3, 'http://test.com', 'kept' );
		$subscription_id = Subscriptions\create_subscription( $post_id, 2, 'http://test.com', 'signature' );

		Subscriptions\delete_subscription( $post_id, 'signature' );

		$this->assertNull( get_post( $subscription_id ), 'Subscription post should be deleted.' );
		$this->assertSame( array( md5( 'kept' ) => $kept_id ), get_post_meta( $post_id, 'dt_subscriptions', true ), 'Only the matching subscription should be removed.' );
	}

	/**
	 * Test creating a subscription on the remote site for a pulled post.
	 */
	public function test_create_remote_subscription() {
		$remote_post_id = $this->create_remote_post();
		$local_post_id  = $this->pull_from_remote( $remote_post_id );

		$signature = get_post_meta( $local_post_id, 'dt_subscription_signature', true );
		$this->assertNotEmpty( $signature, 'Pulled post should store the subscription signature.' );

		$remote_subscriptions = $this->get_remote_post_meta( $remote_post_id, 'dt_subscriptions' );
		$this->assertIsArray( $remote_subscriptions, 'Remote post should have subscriptions.' );
		$this->assertArrayHasKey( md5( $signature ), $remote_subscriptions, 'Remote subscription should be keyed by the signature hash.' );

		$subscription_id = $remote_subscriptions[ md5( $signature ) ];
		$this->assertSame( (string) $local_post_id, $this->get_remote_post_meta( $subscription_id, 'dt_subscription_remote_post_id' ), 'Remote subscription should map to the pulled post.' );
		$this->assertSame( untrailingslashit( home_url() ) . '/wp-json', $this->get_remote_post_meta( $subscription_id, 'dt_subscription_target_url' ), 'Remote subscription should target this site.' );
	}

	/**
	 * Test deleting a post subscribed to by a remote post notifies the remote post.
	 */
	public function test_delete_subscribed_post() {
		$post_id         = $this->create_local_post();
		$remote_post_id  = $this->push_to_remote( $post_id );
		$subscription_id = current( get_post_meta( $post_id, 'dt_subscriptions', true ) );

		wp_delete_post( $post_id, true );

		$this->assertNull( get_post( $subscription_id ), 'Local subscription should be deleted.' );
		$this->assertSame( '1', $this->get_remote_post_meta( $remote_post_id, 'dt_original_post_deleted' ), 'Remote post should be told the original was deleted.' );
	}

	/**
	 * Test deleting a post subscribing to a remote post deletes the remote subscription.
	 */
	public function test_delete_subscribing_post() {
		$remote_post_id = $this->create_remote_post();
		$local_post_id  = $this->pull_from_remote( $remote_post_id );

		$remote_subscriptions = $this->get_remote_post_meta( $remote_post_id, 'dt_subscriptions' );
		$subscription_id      = current( $remote_subscriptions );
		$this->assertNotNull( $this->get_remote_post( $subscription_id ), 'Remote subscription should exist.' );

		wp_delete_post( $local_post_id, true );

		$this->assertNull( $this->get_remote_post( $subscription_id ), 'Remote subscription should be deleted.' );
		$this->assertSame( array(), $this->get_remote_post_meta( $remote_post_id, 'dt_subscriptions' ), 'Subscription should be removed from the remote post.' );
	}

	/**
	 * Test no notifications are sent for a post without subscriptions.
	 */
	public function test_send_notifications_none() {
		$post_id = $this->create_local_post();

		Subscriptions\send_notifications( $post_id );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$this->assertSame( array(), $this->bridged_requests, 'No requests should be made.' );
	}

	/**
	 * Test updating a post sends the update to subscribed remote posts.
	 */
	public function test_send_notifications_remote_post_exists() {
		$post_id         = $this->create_local_post();
		$remote_post_id  = $this->push_to_remote( $post_id );
		$subscriptions   = get_post_meta( $post_id, 'dt_subscriptions', true );
		$subscription_id = current( $subscriptions );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_title'   => 'Updated title',
				'post_content' => 'Updated content',
			)
		);

		$remote_post = $this->get_remote_post( $remote_post_id );
		$this->assertSame( 'Updated title', $remote_post->post_title, 'Remote post title should be updated.' );
		$this->assertSame( 'Updated content', $remote_post->post_content, 'Remote post content should be updated.' );

		$this->assertSame( $subscriptions, get_post_meta( $post_id, 'dt_subscriptions', true ), 'Subscription should be kept.' );
		$this->assertNotNull( get_post( $subscription_id ), 'Subscription post should be kept.' );
	}

	/**
	 * Record a push to an external connection, as the push screen does.
	 *
	 * @param int   $post_id  Local post ID.
	 * @param int[] $external Remote post IDs, keyed by external connection ID.
	 * @return array Connection map.
	 */
	protected function set_connection_map( $post_id, $external ) {
		$connection_map = array(
			'internal' => array(),
			'external' => array(),
		);

		foreach ( $external as $connection_id => $remote_post_id ) {
			$connection_map['external'][ $connection_id ] = array(
				'post_id' => $remote_post_id,
				'time'    => time(),
			);
		}

		update_post_meta( $post_id, 'dt_connection_map', $connection_map );

		return $connection_map;
	}

	/**
	 * Test a post can be distributed again after its remote copy was deleted.
	 */
	public function test_send_notifications_deleted_remote_post_can_be_distributed_again() {
		$post_id         = $this->create_local_post();
		$remote_post_id  = $this->push_to_remote( $post_id );
		$subscription_id = current( get_post_meta( $post_id, 'dt_subscriptions', true ) );

		// A different site can have a post with the same ID.
		$other_connection_id = $this->create_external_connection( 'https://other-site.test/wp-json' );
		$connection_map      = $this->set_connection_map(
			$post_id,
			array(
				$other_connection_id  => $remote_post_id,
				$this->connection->id => $remote_post_id,
			)
		);

		switch_to_blog( self::$remote_blog_id );
		wp_delete_post( $remote_post_id, true );
		restore_current_blog();

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$this->assertNull( get_post( $subscription_id ), 'Subscription post should be deleted.' );
		$this->assertSame( array(), get_post_meta( $post_id, 'dt_subscriptions', true ), 'Subscription should be removed from the post.' );

		unset( $connection_map['external'][ $this->connection->id ] );
		$this->assertSame( $connection_map, get_post_meta( $post_id, 'dt_connection_map', true ), 'Only the connection the remote post was deleted from should be removed.' );

		$new_remote_post_id = $this->push_to_remote( $post_id );
		$this->assertSame( 'Updated title', $this->get_remote_post( $new_remote_post_id )->post_title, 'The post should be distributed again.' );
	}

	/**
	 * Test a connection is kept unless the remote site confirms the remote post was deleted.
	 *
	 * @dataProvider data_unconfirmed_deletions
	 *
	 * @param callable $change_remote_post Changes the remote post, given its ID.
	 */
	public function test_send_notifications_keeps_connection_without_confirmed_deletion( $change_remote_post ) {
		$post_id        = $this->create_local_post();
		$remote_post_id = $this->push_to_remote( $post_id );
		$subscriptions  = get_post_meta( $post_id, 'dt_subscriptions', true );
		$connection_map = $this->set_connection_map( $post_id, array( $this->connection->id => $remote_post_id ) );

		switch_to_blog( self::$remote_blog_id );
		$change_remote_post( $remote_post_id );
		restore_current_blog();

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$this->assertSame( $subscriptions, get_post_meta( $post_id, 'dt_subscriptions', true ), 'Subscription should be kept.' );
		$this->assertSame( $connection_map, get_post_meta( $post_id, 'dt_connection_map', true ), 'Connection should be kept.' );
	}

	/**
	 * Data provider for test_send_notifications_keeps_connection_without_confirmed_deletion().
	 *
	 * @return array[] Test data.
	 */
	public function data_unconfirmed_deletions() {
		return array(
			'invalid signature'          => array(
				static function ( $remote_post_id ) {
					update_post_meta( $remote_post_id, 'dt_subscription_signature', 'different-signature' );
				},
			),
			'trashed, invalid signature' => array(
				static function ( $remote_post_id ) {
					update_post_meta( $remote_post_id, 'dt_subscription_signature', 'different-signature' );
					wp_trash_post( $remote_post_id );
				},
			),
			'deleted, no credentials'    => array(
				static function ( $remote_post_id ) {
					wp_delete_post( $remote_post_id, true );
					\WP_Application_Passwords::delete_all_application_passwords( self::$remote_user->ID );
				},
			),
		);
	}

	/**
	 * Test a subscription is deleted when the remote site reports the remote post was deleted.
	 *
	 * The remote response is faked: a request for a deleted post fails the
	 * receive endpoint's signature check, as the signature is deleted with the
	 * post, so the endpoint does not currently report the deletion.
	 */
	public function test_send_notifications_remote_post_deleted() {
		$post_id         = $this->create_local_post();
		$remote_post_id  = $this->push_to_remote( $post_id );
		$subscription_id = current( get_post_meta( $post_id, 'dt_subscriptions', true ) );
		$this->set_connection_map( $post_id, array( $this->connection->id => $remote_post_id ) );

		add_filter(
			'rest_pre_dispatch',
			static function ( $result, $server, $request ) {
				if ( '/wp/v2/dt_subscription/receive' !== $request->get_route() ) {
					return $result;
				}

				return new WP_REST_Response( null, 404, array( 'X-Distributor-Post-Deleted' => 'yes' ) );
			},
			10,
			3
		);

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$this->assertNull( get_post( $subscription_id ), 'Subscription post should be deleted.' );
		$this->assertSame( array(), get_post_meta( $post_id, 'dt_subscriptions', true ), 'Subscription should be removed from the post.' );
		$this->assertSame( array(), get_post_meta( $post_id, 'dt_connection_map', true )['external'], 'Connection should be removed from the post.' );
	}

	/**
	 * Test updating a post rejects unsafe URLs when notifying a target supplied via the REST API.
	 *
	 * @dataProvider data_internal_target_urls
	 *
	 * @param string $target_url Subscription target URL.
	 */
	public function test_send_notifications_rejects_unsafe_urls_for_rest_supplied_target( $target_url ) {
		$this->record_target_notifications();
		$post_id = $this->create_contributor_post_with_subscription( $target_url );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$notification = $this->get_target_notification( $target_url );
		$this->assertFalse( wp_http_validate_url( $notification['url'] ), 'WordPress should consider the notification URL unsafe.' );
		$this->assertTrue( $notification['reject_unsafe_urls'], 'The notification should be sent with unsafe URLs rejected.' );
	}

	/**
	 * Test deleting a post rejects unsafe URLs when notifying a target supplied via the REST API.
	 *
	 * @dataProvider data_internal_target_urls
	 *
	 * @param string $target_url Subscription target URL.
	 */
	public function test_delete_subscriptions_rejects_unsafe_urls_for_rest_supplied_target( $target_url ) {
		$this->record_target_notifications();
		$post_id = $this->create_contributor_post_with_subscription( $target_url );

		wp_delete_post( $post_id, true );

		$notification = $this->get_target_notification( $target_url );
		$this->assertTrue( $notification['body']['original_deleted'], 'The notification should report the original post was deleted.' );
		$this->assertFalse( wp_http_validate_url( $notification['url'] ), 'WordPress should consider the notification URL unsafe.' );
		$this->assertTrue( $notification['reject_unsafe_urls'], 'The notification should be sent with unsafe URLs rejected.' );
	}

	/**
	 * Data provider for:
	 * - test_send_notifications_rejects_unsafe_urls_for_rest_supplied_target
	 * - test_delete_subscriptions_rejects_unsafe_urls_for_rest_supplied_target
	 *
	 * The targets are IP addresses so validating them does not look up a host name.
	 *
	 * @return array[] Test data.
	 */
	public function data_internal_target_urls() {
		return array(
			'private address and port'        => array( 'http://10.0.0.5:6379' ),
			'private address'                 => array( 'http://192.168.1.10/wp-json' ),
			'loopback address'                => array( 'http://127.0.0.1' ),
			'loopback address and port'       => array( 'http://127.0.0.1:9999/wp-json' ),
			'unsafe port on a public address' => array( 'http://93.184.216.34:6379/wp-json' ),
		);
	}

	/**
	 * Test updating a post notifies an external connection's URL without rejecting unsafe URLs.
	 *
	 * Connections are configured by an administrator and may be on a private
	 * network, so are trusted as the push to the connection is.
	 *
	 * @dataProvider data_send_notifications_allows_external_connection_url
	 *
	 * @param string $connection_url External connection URL.
	 * @param string $target_url     Subscription target URL.
	 */
	public function test_send_notifications_allows_external_connection_url( $connection_url, $target_url ) {
		$this->record_target_notifications();
		$this->create_external_connection( $connection_url );
		$post_id = $this->create_local_post();
		Subscriptions\create_subscription( $post_id, 1, $target_url, 'connection-signature' );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$notification = $this->get_target_notification( $target_url );
		$this->assertFalse( $notification['reject_unsafe_urls'], 'The notification should be sent without rejecting unsafe URLs.' );
	}

	/**
	 * Data provider for test_send_notifications_allows_external_connection_url.
	 *
	 * @return array[] Test data.
	 */
	public function data_send_notifications_allows_external_connection_url() {
		return array(
			'matching URL'                      => array( 'http://10.0.0.5/wp-json', 'http://10.0.0.5/wp-json' ),
			'matching URL on an unsafe port'    => array( 'http://10.0.0.5:8888/wp-json', 'http://10.0.0.5:8888/wp-json' ),
			'connection URL has trailing slash' => array( 'http://10.0.0.5/wp-json/', 'http://10.0.0.5/wp-json' ),
			'target URL has trailing slash'     => array( 'http://10.0.0.5/wp-json', 'http://10.0.0.5/wp-json/' ),
			'plain permalinks connection URL'   => array( 'http://10.0.0.5/?rest_route=/', 'http://10.0.0.5/?rest_route=' ),
		);
	}

	/**
	 * Test deleting a post notifies an external connection's URL without rejecting unsafe URLs.
	 */
	public function test_delete_subscriptions_allows_external_connection_url() {
		$this->record_target_notifications();
		$this->create_external_connection( 'http://10.0.0.5/wp-json' );
		$post_id = $this->create_local_post();
		Subscriptions\create_subscription( $post_id, 1, 'http://10.0.0.5/wp-json', 'connection-signature' );

		wp_delete_post( $post_id, true );

		$notification = $this->get_target_notification( 'http://10.0.0.5/wp-json' );
		$this->assertTrue( $notification['body']['original_deleted'], 'The notification should report the original post was deleted.' );
		$this->assertFalse( $notification['reject_unsafe_urls'], 'The notification should be sent without rejecting unsafe URLs.' );
	}

	/**
	 * Test a target supplied via the REST API is not trusted for resembling an external connection's URL.
	 *
	 * The database commonly ignores case and accents when comparing strings,
	 * so a different URL, including a different host name, can match the URL
	 * of an external connection.
	 *
	 * @dataProvider data_send_notifications_rejects_unsafe_urls_for_external_connection_lookalike
	 *
	 * @param string $connection_url External connection URL.
	 * @param string $target_url     Subscription target URL resembling the connection's.
	 */
	public function test_send_notifications_rejects_unsafe_urls_for_external_connection_lookalike( $connection_url, $target_url ) {
		$this->record_target_notifications();
		$this->create_external_connection( $connection_url );
		$post_id = $this->create_contributor_post_with_subscription( $target_url );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Updated title',
			)
		);

		$notification = $this->get_target_notification( $target_url );
		$this->assertTrue( $notification['reject_unsafe_urls'], 'The notification should be sent with unsafe URLs rejected.' );
	}

	/**
	 * Data provider for test_send_notifications_rejects_unsafe_urls_for_external_connection_lookalike.
	 *
	 * @return array[] Test data.
	 */
	public function data_send_notifications_rejects_unsafe_urls_for_external_connection_lookalike() {
		return array(
			'accented host name'       => array( 'http://distributor.test/wp-json', 'http://distributór.test/wp-json' ),
			'accented path'            => array( 'http://10.0.0.5/wp-json', 'http://10.0.0.5/wp-jsön' ),
			'path in a different case' => array( 'http://10.0.0.5/wp-json', 'http://10.0.0.5/WP-JSON' ),
		);
	}
}
