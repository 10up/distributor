<?php
/**
 * Pull UI tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use WP_UnitTest_Factory;
use Distributor\InternalConnections\NetworkSiteConnection;
use Distributor\ExternalConnections\WordPressExternalConnection;
use Distributor\Authentications\WordPressBasicAuth;

/**
 * Integration tests for \Distributor\PullUI.
 */
class PullUiTest extends WP_UnitTestCase {
	use REST_Bridge;

	/**
	 * Sub-site the user is authorized to pull from.
	 *
	 * @var int
	 */
	public static $authorized_blog_id = 0;

	/**
	 * Sub-site the user is not authorized to pull from.
	 *
	 * @var int
	 */
	public static $unauthorized_blog_id = 0;

	/**
	 * Private post on the unauthorized sub-site.
	 *
	 * @var int
	 */
	public static $unauthorized_post_id = 0;

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$authorized_blog_id   = $factory->blog->create();
		self::$unauthorized_blog_id = $factory->blog->create();

		switch_to_blog( self::$unauthorized_blog_id );
		self::$unauthorized_post_id = $factory->post->create(
			array(
				'post_title'   => 'Unauthorized site private post',
				'post_content' => 'Unauthorized site private content',
				'post_status'  => 'private',
			)
		);
		restore_current_blog();
	}

	/**
	 * Tear down shared fixtures.
	 *
	 * Sites are not removed by the test suite's data cleanup, so delete the
	 * sub-sites to avoid them leaking into later test classes.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_site( self::$authorized_blog_id );
		wp_delete_site( self::$unauthorized_blog_id );
	}

	/**
	 * Test set up.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 1 ); // Set user to super admin for all tests.
	}

	/**
	 * Test tear down.
	 */
	public function tear_down() {
		unset( $GLOBALS['connection_list_table'], $GLOBALS['connection_now'] );
		remove_all_filters( 'pull_posts_per_page' );
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Test get_authorized_internal_connection() returns a connection the user is authorized for.
	 */
	public function test_get_authorized_internal_connection() {
		$connections = $this->set_up_pull_screen( '', array( self::$authorized_blog_id ) );

		$connection = \Distributor\PullUI\get_authorized_internal_connection( self::$authorized_blog_id );

		$this->assertSame( $connections[0], $connection, 'The authorized site\'s connection should be returned.' );
	}

	/**
	 * Test get_authorized_internal_connection() rejects a site the user is not authorized for.
	 */
	public function test_get_authorized_internal_connection_unauthorized_site() {
		$this->set_up_pull_screen( '', array( self::$authorized_blog_id ) );

		$connection = \Distributor\PullUI\get_authorized_internal_connection( self::$unauthorized_blog_id );

		$this->assertFalse( $connection, 'An unauthorized site should not return a connection.' );
	}

	/**
	 * Test get_authorized_internal_connection() rejects a site when there are no connections.
	 */
	public function test_get_authorized_internal_connection_no_connections() {
		$this->set_up_pull_screen( '' );

		$connection = \Distributor\PullUI\get_authorized_internal_connection( self::$authorized_blog_id );

		$this->assertFalse( $connection, 'No connection should be returned when none are authorized.' );
	}

	/**
	 * Test get_authorized_internal_connection() ignores external connections.
	 *
	 * External connections are keyed by post ID, which may collide with a site ID.
	 */
	public function test_get_authorized_internal_connection_ignores_external_connections() {
		$external = new WordPressExternalConnection(
			'Test external connection',
			'https://example.org/wp-json',
			self::$unauthorized_blog_id,
			new WordPressBasicAuth( array() )
		);

		$this->set_up_pull_screen( '', array(), array( $external ) );

		$connection = \Distributor\PullUI\get_authorized_internal_connection( self::$unauthorized_blog_id );

		$this->assertFalse( $connection, 'An external connection should not satisfy an internal site ID.' );
	}

	/**
	 * Test get_authorized_internal_connection() accepts a site ID passed as a string.
	 *
	 * Site IDs reach the function from the query string.
	 */
	public function test_get_authorized_internal_connection_string_blog_id() {
		$connections = $this->set_up_pull_screen( '', array( self::$authorized_blog_id ) );

		$connection = \Distributor\PullUI\get_authorized_internal_connection( (string) self::$authorized_blog_id );

		$this->assertSame( $connections[0], $connection, 'A site ID passed as a string should be matched.' );
	}

	/**
	 * Test process_actions() does not pull from a site the user is not authorized for.
	 *
	 * @dataProvider data_process_actions_syndicate_unauthorized_site
	 *
	 * @param string $action Pull screen action.
	 */
	public function test_process_actions_syndicate_unauthorized_site( $action ) {
		$this->set_up_pull_screen( $action, array( self::$authorized_blog_id ) );
		$this->set_up_pull_request(
			array(
				'action'         => $action,
				'connection_id'  => self::$unauthorized_blog_id,
				'pull_post_type' => 'post',
			)
		);

		$this->call_process_actions();

		$this->assertEmpty(
			$this->get_pulled_posts( self::$unauthorized_blog_id ),
			'No post should be pulled from the unauthorized site.'
		);
	}

	/**
	 * Data provider for test_process_actions_syndicate_unauthorized_site.
	 *
	 * @return array[] Test data.
	 */
	public function data_process_actions_syndicate_unauthorized_site() {
		return array(
			'syndicate'      => array( 'syndicate' ),
			'bulk-syndicate' => array( 'bulk-syndicate' ),
		);
	}

	/**
	 * Test process_actions() does not log a sync for a site the user is not authorized for.
	 *
	 * @dataProvider data_process_actions_log_sync_unauthorized_site
	 *
	 * @param string $action Pull screen action.
	 */
	public function test_process_actions_log_sync_unauthorized_site( $action ) {
		$this->set_up_pull_screen( $action, array( self::$authorized_blog_id ) );
		$this->set_up_pull_request(
			array(
				'action'        => $action,
				'connection_id' => self::$unauthorized_blog_id,
			)
		);

		$this->call_process_actions();

		$this->assertFalse(
			get_option( 'dt_sync_log' ),
			'No sync should be logged for the unauthorized site.'
		);
	}

	/**
	 * Data provider for test_process_actions_log_sync_unauthorized_site.
	 *
	 * @return array[] Test data.
	 */
	public function data_process_actions_log_sync_unauthorized_site() {
		return array(
			'skip'        => array( 'skip' ),
			'bulk-skip'   => array( 'bulk-skip' ),
			'unskip'      => array( 'unskip' ),
			'bulk-unskip' => array( 'bulk-unskip' ),
		);
	}

	/**
	 * Call process_actions() and return once it has finished handling the action.
	 *
	 * A handled action ends in a cookie and a redirect, which the test suite
	 * converts to an exception because the suite has already produced output.
	 * Swallowing it lets the test assert on what the action did, and prevents
	 * the `exit` that follows the redirect from ending the test run.
	 */
	protected function call_process_actions() {
		try {
			\Distributor\PullUI\process_actions();
		} catch ( \PHPUnit\Framework\Error\Warning $e ) {
			unset( $e );
		}
	}

	/**
	 * Populate the pull screen globals.
	 *
	 * `WP_List_Table` is only loaded on admin screens, so the list table is
	 * replaced with a double exposing the members `process_actions()` uses.
	 *
	 * @param string $action              Action the list table should report.
	 * @param array  $authorized_blog_ids Sites the user is authorized to pull from.
	 * @param array  $extra_connections   Further connection objects for the screen.
	 * @return array The connection objects on the screen.
	 */
	protected function set_up_pull_screen( $action, $authorized_blog_ids = array(), $extra_connections = array() ) {
		$connections = array();

		foreach ( $authorized_blog_ids as $blog_id ) {
			$connections[] = new NetworkSiteConnection( get_site( $blog_id ) );
		}

		$connections = array_merge( $connections, $extra_connections );

		$GLOBALS['connection_list_table'] = new class( $connections, $action ) {
			/**
			 * Connections available on the pull screen.
			 *
			 * @var array
			 */
			public $connection_objects;

			/**
			 * Action the list table reports.
			 *
			 * @var string
			 */
			protected $action;

			/**
			 * Set up the double.
			 *
			 * @param array  $connection_objects Connections available on the pull screen.
			 * @param string $action             Action the list table reports.
			 */
			public function __construct( $connection_objects, $action ) {
				$this->connection_objects = $connection_objects;
				$this->action             = $action;
			}

			/**
			 * Get the current action.
			 *
			 * @return string
			 */
			public function current_action() {
				return $this->action;
			}
		};

		return $connections;
	}

	/**
	 * Populate the request superglobals for a pull screen action.
	 *
	 * Defaults to a valid request for the shared unauthorized post. The nonce is
	 * generated for the current user, so set the user first.
	 *
	 * @param array $overrides Request values to override the defaults.
	 */
	protected function set_up_pull_request( $overrides = array() ) {
		$_GET = array_merge(
			array(
				'page'            => 'pull',
				'connection_type' => 'internal',
				'post'            => array( self::$unauthorized_post_id ),
				'_wpnonce'        => wp_create_nonce( 'bulk-distributor_page_pull' ),
			),
			$overrides
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_REQUEST = $_GET;
	}

	/**
	 * Get the posts pulled from a site.
	 *
	 * @param int $blog_id Site the posts were pulled from.
	 * @return int[] Post IDs.
	 */
	protected function get_pulled_posts( $blog_id ) {
		return get_posts(
			array(
				'post_status' => 'any',
				'meta_key'    => 'dt_original_blog_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $blog_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'      => 'ids',
			)
		);
	}

	/**
	 * Create posts on a site and return their IDs.
	 *
	 * @param int $blog_id Site to create the posts on.
	 * @param int $count   Number of posts to create.
	 * @return int[] Post IDs.
	 */
	protected function create_remote_posts( $blog_id, $count ) {
		switch_to_blog( $blog_id );
		$post_ids = self::factory()->post->create_many( $count, array( 'post_status' => 'publish' ) );
		restore_current_blog();

		return $post_ids;
	}

	/**
	 * Set up the pull screen globals and return a list table for the request.
	 *
	 * @param int    $blog_id  Site the posts are pulled from.
	 * @param string $status   View being requested.
	 * @param int    $paged    Page number.
	 * @param int    $per_page Items per page.
	 * @return \Distributor\PullListTable
	 */
	protected function set_up_list_table( $blog_id, $status, $paged = 1, $per_page = 5 ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$connection                 = new NetworkSiteConnection( get_site( $blog_id ) );
		$connection->pull_post_type = 'post';
		$GLOBALS['connection_now']  = $connection;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test request.
		$_GET = array(
			'page'   => 'pull',
			'status' => $status,
			'paged'  => $paged,
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test request.
		$_REQUEST = $_GET;

		add_filter(
			'pull_posts_per_page',
			static function () use ( $per_page ) {
				return $per_page;
			}
		);

		return new \Distributor\PullListTable();
	}

	/**
	 * Test the pulled view counts every logged post and paginates.
	 */
	public function test_pulled_view_paginates() {
		$remote_ids = $this->create_remote_posts( self::$authorized_blog_id, 12 );
		$sync_log   = array();

		foreach ( $remote_ids as $index => $remote_id ) {
			$sync_log[ $remote_id ] = 1000 + $index;
		}

		update_option( 'dt_sync_log', array( self::$authorized_blog_id => $sync_log ) );

		$table = $this->set_up_list_table( self::$authorized_blog_id, 'pulled' );
		$table->prepare_items();

		$this->assertSame( 12, (int) $table->get_pagination_arg( 'total_items' ), 'All pulled items should be counted.' );
		$this->assertSame( 3, (int) $table->get_pagination_arg( 'total_pages' ), 'The pulled view should have three pages.' );
		$this->assertCount( 5, $table->items, 'The first page should hold one page of items.' );

		$first_page = wp_list_pluck( $table->items, 'ID' );

		$this->assertSame( array_slice( array_reverse( $remote_ids ), 0, 5 ), $first_page, 'The newest entries should be listed first.' );

		$_GET['paged']     = 2;
		$_REQUEST['paged'] = 2;

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertCount( 5, $table->items, 'The second page should hold one page of items.' );
		$this->assertEmpty( array_intersect( $first_page, wp_list_pluck( $table->items, 'ID' ) ), 'The second page should not repeat the first page.' );
	}

	/**
	 * Test the skipped view counts every logged post and paginates.
	 */
	public function test_skipped_view_paginates() {
		$remote_ids = $this->create_remote_posts( self::$authorized_blog_id, 12 );
		$sync_log   = array();

		foreach ( $remote_ids as $remote_id ) {
			$sync_log[ $remote_id ] = false;
		}

		update_option( 'dt_sync_log', array( self::$authorized_blog_id => $sync_log ) );

		$table = $this->set_up_list_table( self::$authorized_blog_id, 'skipped' );
		$table->prepare_items();

		$this->assertSame( 12, (int) $table->get_pagination_arg( 'total_items' ), 'All skipped items should be counted.' );
		$this->assertSame( 3, (int) $table->get_pagination_arg( 'total_pages' ), 'The skipped view should have three pages.' );
		$this->assertCount( 5, $table->items, 'The first page should hold one page of items.' );

		$first_page = wp_list_pluck( $table->items, 'ID' );

		$this->assertSame( array_slice( array_reverse( $remote_ids ), 0, 5 ), $first_page, 'The newest entries should be listed first.' );

		$_GET['paged']     = 2;
		$_REQUEST['paged'] = 2;

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertCount( 5, $table->items, 'The second page should hold one page of items.' );
		$this->assertEmpty( array_intersect( $first_page, wp_list_pluck( $table->items, 'ID' ) ), 'The second page should not repeat the first page.' );
	}

	/**
	 * Test the pulled and skipped totals respect the post type filter and search.
	 *
	 * @dataProvider data_filtered_views
	 *
	 * @param string $status View being requested.
	 */
	public function test_filtered_view_total( $status ) {
		$post_ids = $this->create_remote_posts( self::$authorized_blog_id, 7 );

		switch_to_blog( self::$authorized_blog_id );
		$page_ids = self::factory()->post->create_many(
			6,
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		wp_update_post(
			array(
				'ID'         => $post_ids[0],
				'post_title' => 'Findable',
			)
		);
		restore_current_blog();

		$sync_log = array();

		foreach ( array_merge( $post_ids, $page_ids ) as $remote_id ) {
			$sync_log[ $remote_id ] = 'skipped' === $status ? false : 1000 + $remote_id;
		}

		update_option( 'dt_sync_log', array( self::$authorized_blog_id => $sync_log ) );

		$table = $this->set_up_list_table( self::$authorized_blog_id, $status, 2 );
		$table->prepare_items();

		$this->assertSame( 7, (int) $table->get_pagination_arg( 'total_items' ), 'Only the selected post type should be counted.' );
		$this->assertCount( 2, $table->items, 'The last page should hold the remaining posts.' );

		$_GET['paged']     = 1;
		$_REQUEST['paged'] = 1;
		$_GET['s']         = 'Findable';

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertSame( 1, (int) $table->get_pagination_arg( 'total_items' ), 'Only search matches should be counted.' );
		$this->assertSame( array( $post_ids[0] ), wp_list_pluck( $table->items, 'ID' ), 'The match should be on the first page.' );

		switch_to_blog( self::$authorized_blog_id );
		$term = self::factory()->category->create_and_get();
		wp_set_post_categories( $post_ids[1], array( $term->term_id ) );
		restore_current_blog();

		unset( $_GET['s'] );
		$connection                      = $GLOBALS['connection_now'];
		$connection->pull_taxonomy_terms = array(
			'category' => array(
				'label'      => 'Categories',
				'post_types' => array( 'post' ),
				'items'      => array(),
			),
		);
		$connection->pull_taxonomy_term  = array( 'category' => $term->slug );

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertSame( 1, (int) $table->get_pagination_arg( 'total_items' ), 'Only posts in the category should be counted.' );
	}

	/**
	 * Data provider for test_filtered_view_total.
	 *
	 * @return array[] Test data.
	 */
	public function data_filtered_views() {
		return array(
			'pulled'  => array( 'pulled' ),
			'skipped' => array( 'skipped' ),
		);
	}

	/**
	 * Test an empty pulled view lists nothing instead of every remote post.
	 */
	public function test_empty_pulled_view() {
		$this->create_remote_posts( self::$authorized_blog_id, 3 );

		$table = $this->set_up_list_table( self::$authorized_blog_id, 'pulled' );
		$table->prepare_items();

		$this->assertSame( 0, (int) $table->get_pagination_arg( 'total_items' ), 'Nothing was pulled.' );
		$this->assertEmpty( $table->items, 'No remote post should be listed.' );
	}

	/**
	 * Test the new view keeps using the remote total.
	 */
	public function test_new_view_uses_remote_total() {
		$this->create_remote_posts( self::$authorized_blog_id, 7 );

		switch_to_blog( self::$authorized_blog_id );
		$expected_total = (int) wp_count_posts( 'post' )->publish;
		restore_current_blog();

		$table = $this->set_up_list_table( self::$authorized_blog_id, 'new' );
		$table->prepare_items();

		$this->assertSame( $expected_total, (int) $table->get_pagination_arg( 'total_items' ), 'The remote total should be used for new items.' );
		$this->assertSame( (int) ceil( $expected_total / 5 ), (int) $table->get_pagination_arg( 'total_pages' ), 'The page count should come from the remote total.' );
		$this->assertCount( 5, $table->items, 'The first page should hold one page of items.' );
	}

	/**
	 * Test the pulled view paginates for an external connection.
	 *
	 * @dataProvider data_external_sync_log_sizes
	 *
	 * @param int $missing Logged posts that no longer exist on the remote.
	 */
	public function test_external_pulled_view_paginates( $missing ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$remote_ids = $this->create_remote_posts( self::$authorized_blog_id, 7 );

		// The oldest entry belongs on the last page even when it is sticky.
		switch_to_blog( self::$authorized_blog_id );
		stick_post( $remote_ids[0] );
		restore_current_blog();
		$user_id = get_current_user_id();
		add_user_to_blog( self::$authorized_blog_id, $user_id, 'administrator' );

		$this->start_rest_bridge();
		$connection                 = $this->create_bridged_connection(
			self::$authorized_blog_id,
			get_userdata( $user_id )->user_login,
			$this->create_application_password( $user_id )
		);
		$connection->pull_post_type = 'post';
		$GLOBALS['connection_now']  = $connection;

		$logged_ids = $missing ? array_merge( range( 100000, 99999 + $missing ), $remote_ids ) : $remote_ids;

		update_post_meta( $connection->id, 'dt_sync_log', array_fill_keys( $logged_ids, 1000 ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test request.
		$_GET = array(
			'page'   => 'pull',
			'status' => 'pulled',
			'paged'  => 2,
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test request.
		$_REQUEST = $_GET;

		add_filter( 'pull_posts_per_page', static fn() => 5 );

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertNull( $table->pull_error, 'The remote request should succeed.' );
		$this->assertSame( 7, (int) $table->get_pagination_arg( 'total_items' ), 'The remote should report all pulled posts.' );
		$this->assertSame( array( $remote_ids[1], $remote_ids[0] ), array_map( 'intval', wp_list_pluck( $table->items, 'ID' ) ), 'The second page should hold the oldest entries.' );

		$_GET['paged']     = 1;
		$_REQUEST['paged'] = 1;

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertSame( array_reverse( array_slice( $remote_ids, 2 ) ), array_map( 'intval', wp_list_pluck( $table->items, 'ID' ) ), 'A sticky post should not be added to the first page.' );
	}

	/**
	 * Data provider for test_external_pulled_view_paginates.
	 *
	 * @return array[] Test data.
	 */
	public function data_external_sync_log_sizes() {
		return array(
			'short log'                    => array( 0 ),
			'log longer than input limits' => array( 1100 ),
		);
	}

	/**
	 * Test a body already encoded by a filter is sent unchanged.
	 */
	public function test_external_request_keeps_encoded_body() {
		$this->start_rest_bridge();
		$connection = $this->create_bridged_connection( self::$authorized_blog_id, 'user', 'password' );
		$sent       = null;

		add_filter(
			'dt_auth_format_post_args',
			static function ( $args ) {
				$args['body'] = 'encoded=by-filter';
				return $args;
			}
		);
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args ) use ( &$sent ) {
				$sent = $args;
				return new \WP_Error( 'distributor_test_stop', 'Stop.' );
			},
			1,
			2
		);

		$connection->remote_get( array( 'post__in' => array( 1 ) ) );

		$this->assertSame( 'encoded=by-filter', $sent['body'], 'The body should not be encoded twice.' );
		$this->assertArrayNotHasKey( 'Content-Type', $sent['headers'], 'The content type belongs to whoever encoded the body.' );
	}

	/**
	 * Test a content type or header string set by a filter is left alone.
	 *
	 * @dataProvider data_filtered_headers
	 *
	 * @param array|string $headers Headers set by the filter.
	 */
	public function test_external_request_keeps_filtered_headers( $headers ) {
		$this->start_rest_bridge();
		$connection = $this->create_bridged_connection( self::$authorized_blog_id, 'user', 'password' );
		$sent       = null;

		add_filter(
			'dt_auth_format_post_args',
			static function ( $args ) use ( $headers ) {
				$args['headers'] = $headers;
				return $args;
			}
		);
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args ) use ( &$sent ) {
				$sent = $args;
				return new \WP_Error( 'distributor_test_stop', 'Stop.' );
			},
			1,
			2
		);

		$connection->remote_get( array( 'post__in' => array( 1 ) ) );

		$this->assertSame( $headers, $sent['headers'], 'The headers should not be changed.' );
		$this->assertIsArray( $sent['body'], 'The body should stay form data.' );
	}

	/**
	 * Data provider for test_external_request_keeps_filtered_headers.
	 *
	 * @return array[] Test data.
	 */
	public function data_filtered_headers() {
		return array(
			'own content type' => array( array( 'content-type' => 'application/x-www-form-urlencoded' ) ),
			'header string'    => array( 'X-Custom: 1' ),
		);
	}

	/**
	 * Test a remote error is reported without reading the failed response.
	 */
	public function test_remote_error_sets_pull_error() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$connection = new class( get_site( self::$authorized_blog_id ) ) extends NetworkSiteConnection {
			/**
			 * Return a remote error for every request.
			 *
			 * @param array $args          Remote get arguments.
			 * @param array $new_post_args New post arguments.
			 * @return \WP_Error
			 */
			public function remote_get( $args = array(), $new_post_args = array() ) {
				return new \WP_Error( 'distributor_test_error', 'Remote request failed.' );
			}
		};

		$connection->pull_post_type = 'post';
		$GLOBALS['connection_now']  = $connection;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test request.
		$_GET = array(
			'page'   => 'pull',
			'status' => 'new',
			'paged'  => 1,
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test request.
		$_REQUEST = $_GET;

		$table = new \Distributor\PullListTable();
		$table->prepare_items();

		$this->assertSame( array( 'Remote request failed.' ), $table->pull_error, 'The remote error should be stored for display.' );
		$this->assertSame( 0, (int) $table->get_pagination_arg( 'total_items' ), 'A failed request should not paginate.' );
		$this->assertEmpty( $table->items, 'A failed request should not add items.' );
	}
}
