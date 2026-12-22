<?php
/**
 * Settings tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_UnitTestCase;
use Distributor\Settings;

/**
 * Integration tests for saving settings.
 */
class Test_Settings extends WP_UnitTestCase {
	/**
	 * Submit the network settings form.
	 *
	 * @param string $email Submitted email address.
	 */
	protected function save_network_settings( $email ) {
		$_POST    = array(
			'dt_network_settings' => '1',
			'_wpnonce'            => wp_create_nonce( 'dt-settings-options' ),
			'dt_settings'         => array( 'email' => $email ),
		);
		$_REQUEST = $_POST;

		Settings\handle_network_settings();
	}

	/**
	 * Test network settings can be saved by a super admin.
	 */
	public function test_super_admin_can_save_network_settings() {
		wp_set_current_user( 1 );

		$this->save_network_settings( 'new@example.org' );

		$this->assertSame( 'new@example.org', get_site_option( 'dt_settings' )['email'] );
	}

	/**
	 * Test network settings can not be saved by the administrator of a single site.
	 */
	public function test_site_administrator_can_not_save_network_settings() {
		update_site_option( 'dt_settings', array( 'email' => 'old@example.org' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->save_network_settings( 'new@example.org' );

		$this->assertSame( 'old@example.org', get_site_option( 'dt_settings' )['email'] );
	}

	/**
	 * Test the media setting only accepts the available options.
	 *
	 * @dataProvider data_media_handling
	 *
	 * @param mixed  $submitted Submitted value.
	 * @param string $expected  Expected saved value.
	 */
	public function test_media_handling_only_accepts_known_values( $submitted, $expected ) {
		Settings\register_settings();
		add_option( 'dt_settings', array( 'media_handling' => 'attached' ) );

		update_option( 'dt_settings', array( 'media_handling' => $submitted ) );

		$this->assertSame( $expected, get_option( 'dt_settings' )['media_handling'] );
	}

	/**
	 * Data provider for test_media_handling_only_accepts_known_values.
	 *
	 * @return array[] Test data.
	 */
	public function data_media_handling() {
		return array(
			'featured' => array( 'featured', 'featured' ),
			'attached' => array( 'attached', 'attached' ),
			'unknown'  => array( 'everything', 'featured' ),
			'array'    => array( array( 'attached' ), 'featured' ),
		);
	}
}
