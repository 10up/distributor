<?php
/**
 * External connection meta box tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use Distributor\Connections;

/**
 * Integration tests for the External Connection details meta box.
 *
 * @group ExternalConnection
 */
class Test_ExternalConnectionCPT extends WP_UnitTestCase {
	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		Connections::factory()->register( '\\' . Test_External_Connection::class );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Tear down.
	 *
	 * The registry is a singleton, so remove the test connection to avoid
	 * leaking it into other tests.
	 */
	public function tear_down() {
		unset( Connections::factory()->connections[ Test_External_Connection::$slug ] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Render the meta box for a connection and return its output.
	 *
	 * @param array $meta Connection meta data.
	 * @return string Meta box output.
	 */
	protected function render_meta_box( $meta = array() ) {
		$connection_id = self::factory()->post->create(
			array(
				'post_type'   => 'dt_ext_connection',
				'post_title'  => 'Test external connection',
				'post_status' => 'publish',
				'meta_input'  => $meta,
			)
		);

		ob_start();
		\Distributor\ExternalConnectionCPT\meta_box_external_connection_details( get_post( $connection_id ) );

		return (string) ob_get_clean();
	}

	/**
	 * Test the meta box explains what a No in the permissions table means.
	 */
	public function test_post_type_permissions_explanation_rendered() {
		$output = $this->render_meta_box(
			array(
				'dt_external_connection_type' => Test_External_Connection::$slug,
				'dt_external_connection_url'  => 'http://example.com/wp-json',
				'dt_external_connections'     => array(
					'can_get'          => array( 'post' ),
					'can_post'         => array( 'post' ),
					'is_authenticated' => 'yes',
				),
			)
		);

		$this->assertStringContainsString( 'Post types permissions', $output, 'Permissions table should be rendered.' );
		$this->assertStringContainsString(
			esc_html__( 'These values come from the external site and from the credentials entered above.', 'distributor' ),
			$output,
			'Meta box should explain where the permission values come from.'
		);
		$this->assertStringContainsString(
			esc_html__( 'A post type shows No when the external site does not have a post type with the same name, when that post type is not publicly queryable, or when the connection user cannot edit and publish it.', 'distributor' ),
			$output,
			'Meta box should list the reasons a post type can show as not allowed.'
		);
		$this->assertStringContainsString(
			esc_html__( 'Both sites also need the show_in_rest setting turned on for content to push and pull.', 'distributor' ),
			$output,
			'Meta box should mention the show_in_rest requirement.'
		);
		$this->assertStringContainsString(
			esc_html__( 'If you registered a post type after saving this connection, update the connection to refresh these values.', 'distributor' ),
			$output,
			'Meta box should explain that the connection needs to be updated.'
		);
	}

	/**
	 * Test the explanation is not rendered when the connection has no status.
	 */
	public function test_post_type_permissions_explanation_hidden_without_status() {
		$output = $this->render_meta_box(
			array(
				'dt_external_connection_type' => Test_External_Connection::$slug,
				'dt_external_connection_url'  => 'http://example.com/wp-json',
			)
		);

		$this->assertStringNotContainsString( 'Post types permissions', $output, 'Permissions table should not be rendered without a connection status.' );
	}
}
