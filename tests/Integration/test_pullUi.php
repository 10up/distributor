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
class Test_PullUi extends WP_UnitTestCase {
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
		unset( $GLOBALS['connection_list_table'] );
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
}
