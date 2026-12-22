<?php
/**
 * External connection admin tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WPAjaxDieContinueException;
use WPAjaxDieStopException;
use WP_Ajax_UnitTestCase;
use WP_UnitTest_Factory;

/**
 * Integration tests for saving and checking external connections in the admin.
 */
class Test_ConnectionAdmin extends WP_Ajax_UnitTestCase {
	use REST_Bridge;

	/**
	 * Sub-site ID, used as the external site.
	 *
	 * @var int
	 */
	public static $remote_blog_id = 0;

	/**
	 * Connection post ID.
	 *
	 * @var int
	 */
	public static $connection_id = 0;

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$remote_blog_id = $factory->blog->create();
		self::$connection_id  = $factory->post->create(
			array(
				'post_type'   => 'dt_ext_connection',
				'post_title'  => 'Connection',
				'post_author' => 1,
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
		wp_delete_site( self::$remote_blog_id );
	}

	/**
	 * Test set up.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 1 );
		$this->start_rest_bridge();
	}

	/**
	 * Test tear down.
	 */
	public function tear_down() {
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Save the connection from its edit screen.
	 *
	 * @param array $auth Submitted credentials.
	 */
	protected function save_connection( $auth ) {
		$_POST = array(
			'dt_external_connection_details' => wp_create_nonce( 'dt_external_connection_details_action' ),
			'dt_external_connection_type'    => 'wp',
			'dt_external_connection_url'     => get_rest_url( self::$remote_blog_id ),
			'dt_external_connection_auth'    => $auth,
		);

		wp_update_post( array( 'ID' => self::$connection_id ) );
	}

	/**
	 * Ask Distributor to check a connection.
	 *
	 * Runs the ajax action directly, as `_handleAjax()` also runs `admin_init`,
	 * where core may request update information.
	 *
	 * @param string $url URL to check.
	 * @return array Decoded response.
	 */
	protected function verify_connection( $url ) {
		$_POST    = array(
			'nonce'      => wp_create_nonce( 'dt-verify-ext-conn' ),
			'url'        => $url,
			'type'       => 'wp',
			'endpointId' => self::$connection_id,
		);
		$_REQUEST = $_POST;

		$this->_last_response = '';
		ob_start(); // Closed by the die handler.
		try {
			do_action( 'wp_ajax_dt_verify_external_connection' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core action.
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
			// Expected: the handler ends the request.
			unset( $e );
		}

		return json_decode( $this->_last_response, true );
	}

	/**
	 * Test the password is stored encoded with the username, and never on its own.
	 */
	public function test_saving_a_connection_stores_encoded_credentials() {
		$this->save_connection(
			array(
				'username' => 'remote-user',
				'password' => 'remote-password',
			)
		);

		$this->assertSame(
			array(
				'username'       => 'remote-user',
				'base64_encoded' => base64_encode( 'remote-user:remote-password' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			),
			get_post_meta( self::$connection_id, 'dt_external_connection_auth', true )
		);
	}

	/**
	 * Test the stored password is kept when the form is saved without changing it.
	 *
	 * The password field is disabled until the user chooses to change it, so
	 * only the username is submitted.
	 */
	public function test_saving_a_connection_without_a_password_keeps_the_stored_one() {
		$auth = array(
			'username'       => 'remote-user',
			'base64_encoded' => base64_encode( 'remote-user:remote-password' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
		update_post_meta( self::$connection_id, 'dt_external_connection_auth', $auth );

		$this->save_connection( array( 'username' => 'remote-user' ) );

		$this->assertSame( $auth, get_post_meta( self::$connection_id, 'dt_external_connection_auth', true ) );
	}

	/**
	 * Test a user without access to connections can not use them to make requests.
	 */
	public function test_checking_a_connection_requires_access_to_it() {
		$url = get_rest_url( self::$remote_blog_id );
		update_post_meta( self::$connection_id, 'dt_external_connection_url', $url );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->verify_connection( $url );

		$this->assertFalse( $response['success'], 'The check should be refused.' );
		$this->assertSame( array(), $this->bridged_requests, 'No request should be made.' );
	}

	/**
	 * Test stored credentials are only sent to another URL for users who can edit the connection.
	 */
	public function test_checking_another_url_requires_editing_the_connection() {
		$url = get_rest_url( self::$remote_blog_id );
		update_post_meta( self::$connection_id, 'dt_external_connection_url', $url );

		// Let the user read the connection, but not edit it.
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $cap_user_id, $args ) use ( $user_id ) {
				$is_connection = isset( $args[0] ) && self::$connection_id === (int) $args[0];
				return 'read_post' === $cap && $is_connection && $user_id === (int) $cap_user_id ? array( 'read' ) : $caps;
			},
			10,
			4
		);
		wp_set_current_user( $user_id );

		$response = $this->verify_connection( get_rest_url( 1 ) );
		$this->assertFalse( $response['success'], 'Checking another URL should be refused.' );
		$this->assertSame( array(), $this->bridged_requests, 'No request should be made.' );

		$response = $this->verify_connection( $url );
		$this->assertTrue( $response['success'], 'Checking the connection\'s own URL should be allowed.' );
		$this->assertNotEmpty( $this->bridged_requests, 'The connection should be checked.' );
	}
}
