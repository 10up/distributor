<?php
/**
 * Syndicated post UI tests
 *
 * @package distributor
 */

namespace Distributor\IntegrationTests;

use WP_REST_Request;
use WP_UnitTestCase;
use WP_UnitTest_Factory;
use Distributor\SyndicatedPostUI;

/**
 * Integration tests for the syndicated post UI.
 *
 * The tests cover restoring the link on a distributed post, which copies the
 * original post's content into it. A second network site plays the part of
 * the site a post was distributed from.
 *
 * @group SyndicatedPostUI
 */
class Test_SyndicatedPostUI extends WP_UnitTestCase {
	/**
	 * Site the posts are distributed from.
	 *
	 * @var int
	 */
	public static $origin_blog_id = 0;

	/**
	 * Content of the post on the origin site.
	 *
	 * @var string
	 */
	const ORIGIN_CONTENT = 'Content of the private post on the origin site.';

	/**
	 * Content of the post on this site.
	 *
	 * @var string
	 */
	const LOCAL_CONTENT = 'Content of the post on this site.';

	/**
	 * Set up shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Test suite factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$origin_blog_id = $factory->blog->create( array( 'title' => 'Origin site' ) );
	}

	/**
	 * Tear down shared fixtures.
	 *
	 * Sites are not removed by the test suite's data cleanup, so delete the
	 * sub-site to avoid its tables leaking into later test runs.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_site( self::$origin_blog_id );
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( 1 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Create a post on the origin site.
	 *
	 * @param array      $args           Post arguments.
	 * @param array|null $connection_map Connection map recording where the post has been distributed to.
	 * @return int Post ID on the origin site.
	 */
	protected function create_origin_post( $args = array(), $connection_map = null ) {
		switch_to_blog( self::$origin_blog_id );

		$post_id = self::factory()->post->create(
			array_merge(
				array(
					'post_title'   => 'Origin post title',
					'post_content' => self::ORIGIN_CONTENT,
					'post_status'  => 'private',
				),
				$args
			)
		);

		if ( null !== $connection_map ) {
			update_post_meta( $post_id, 'dt_connection_map', $connection_map );
		}

		restore_current_blog();

		return $post_id;
	}

	/**
	 * Create an unlinked post on this site claiming to be distributed from the origin site.
	 *
	 * The meta recording where a post came from is not protected, so any user
	 * able to edit a post can add it through the custom fields panel.
	 *
	 * @param int   $origin_post_id Post ID on the origin site.
	 * @param array $args           Post arguments.
	 * @return int Post ID.
	 */
	protected function create_unlinked_post( $origin_post_id, $args = array() ) {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_title'   => 'Local post title',
					'post_content' => self::LOCAL_CONTENT,
					'post_status'  => 'draft',
					'meta_input'   => array(
						'dt_original_blog_id' => self::$origin_blog_id,
						'dt_original_post_id' => $origin_post_id,
						'dt_unlinked'         => true,
					),
				),
				$args
			)
		);
	}

	/**
	 * Build the connection map an origin post has once it is distributed to this site.
	 *
	 * @param int $post_id Post ID on this site.
	 * @return array Connection map.
	 */
	protected function get_connection_map( $post_id ) {
		return array(
			'internal' => array(
				get_current_blog_id() => array(
					'post_id' => $post_id,
					'time'    => time(),
				),
			),
			'external' => array(),
		);
	}

	/**
	 * Record on the origin post where it has been distributed to.
	 *
	 * @param int   $origin_post_id Post ID on the origin site.
	 * @param mixed $connection_map Connection map, built before switching sites so it records this site.
	 */
	protected function set_origin_connection_map( $origin_post_id, $connection_map ) {
		switch_to_blog( self::$origin_blog_id );
		update_post_meta( $origin_post_id, 'dt_connection_map', $connection_map );
		restore_current_blog();
	}

	/**
	 * Request the link action for a post, as the admin screen does.
	 *
	 * The handler redirects and exits once it has restored the link, so the
	 * redirect is intercepted to return control to the test.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $nonce   Nonce to send, null for a valid one.
	 * @return bool Whether the handler redirected, which it only does after restoring the link.
	 */
	protected function request_link( $post_id, $nonce = null ) {
		return $this->request_action( 'link', $post_id, $nonce );
	}

	/**
	 * Request the unlink action for a post, as the admin screen does.
	 *
	 * @param int         $post_id Post ID.
	 * @param string|null $nonce   Nonce to send, null for a valid one.
	 * @return bool Whether the handler redirected, which it only does after unlinking the post.
	 */
	protected function request_unlink( $post_id, $nonce = null ) {
		return $this->request_action( 'unlink', $post_id, $nonce );
	}

	/**
	 * Request a link or unlink action for a post, as the admin screen does.
	 *
	 * The handler redirects and exits once it has made its change, so the
	 * redirect is intercepted to return control to the test.
	 *
	 * @param string      $action  Action to request, `link` or `unlink`.
	 * @param int         $post_id Post ID.
	 * @param string|null $nonce   Nonce to send, null for a valid one.
	 * @return bool Whether the handler redirected, which it only does after making its change.
	 */
	protected function request_action( $action, $post_id, $nonce = null ) {
		$_GET = array(
			'action'   => $action,
			'post'     => $post_id,
			'_wpnonce' => null === $nonce ? wp_create_nonce( $action . '-post_' . $post_id ) : $nonce,
		);

		$redirected    = false;
		$stop_redirect = static function () {
			throw new \WPDieException( 'Redirected.' );
		};

		add_filter( 'wp_redirect', $stop_redirect );

		try {
			if ( 'link' === $action ) {
				SyndicatedPostUI\link();
			} else {
				SyndicatedPostUI\unlink();
			}
		} catch ( \WPDieException $e ) {
			$redirected = true;
			unset( $e );
		} finally {
			remove_filter( 'wp_redirect', $stop_redirect );
		}

		return $redirected;
	}

	/**
	 * Create a post on this site linked to a post on the origin site.
	 *
	 * @param int   $origin_post_id Post ID on the origin site.
	 * @param array $meta           Meta to add to or override the defaults with.
	 * @return int Post ID.
	 */
	protected function create_linked_post( $origin_post_id, $meta = array() ) {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Local post title',
				'post_content' => self::LOCAL_CONTENT,
				'meta_input'   => array_merge(
					array(
						'dt_original_blog_id' => self::$origin_blog_id,
						'dt_original_post_id' => $origin_post_id,
					),
					$meta
				),
			)
		);
	}

	/**
	 * Create a post on this site linked to a post on a site outside the network.
	 *
	 * @param array $meta Meta to add to or override the defaults with.
	 * @return int Post ID.
	 */
	protected function create_externally_linked_post( $meta = array() ) {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Local post title',
				'post_content' => self::LOCAL_CONTENT,
				'post_excerpt' => 'Local post excerpt',
				'meta_input'   => array_merge(
					array(
						'dt_original_source_id' => 7,
						'dt_original_post_id'   => 12,
					),
					$meta
				),
			)
		);
	}

	/**
	 * Assert a post was left unlinked and untouched.
	 *
	 * @param int $post_id Post ID.
	 */
	protected function assert_post_not_linked( $post_id ) {
		$this->assertSame( '1', get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should still be unlinked.' );
		$this->assertSame( self::LOCAL_CONTENT, get_post( $post_id )->post_content, 'The post content should not change.' );
		$this->assertStringNotContainsString( self::ORIGIN_CONTENT, get_post( $post_id )->post_content, 'The post should not contain the origin post content.' );
	}

	/**
	 * Test the link is not restored for a post the original does not link to.
	 *
	 * The post's own meta is the only record of where it came from, so a user
	 * able to edit a post could otherwise name any post on any site in the
	 * network and have its content copied into their own post.
	 *
	 * @dataProvider data_link_refuses_post_the_original_does_not_link_to
	 *
	 * @param callable $get_connection_map Callback returning the origin post's connection map, given the local post ID.
	 */
	public function test_link_refuses_post_the_original_does_not_link_to( $get_connection_map ) {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_unlinked_post( $origin_post_id );

		$this->set_origin_connection_map( $origin_post_id, $get_connection_map( $post_id ) );

		$redirected = $this->request_link( $post_id );

		$this->assertFalse( $redirected, 'The link should not be restored.' );
		$this->assert_post_not_linked( $post_id );
	}

	/**
	 * Data provider for test_link_refuses_post_the_original_does_not_link_to.
	 *
	 * @return array[] Test data.
	 */
	public function data_link_refuses_post_the_original_does_not_link_to() {
		return array(
			'no connection map'                  => array(
				static function () {
					return '';
				},
			),
			'empty connection map'               => array(
				static function () {
					return array();
				},
			),
			'distributed to no internal sites'   => array(
				static function () {
					return array(
						'internal' => array(),
						'external' => array(),
					);
				},
			),
			'distributed to another site'        => array(
				static function ( $post_id ) {
					return array(
						'internal' => array(
							get_current_blog_id() + 100 => array(
								'post_id' => $post_id,
								'time'    => time(),
							),
						),
					);
				},
			),
			'distributed to another post here'   => array(
				static function ( $post_id ) {
					return array(
						'internal' => array(
							get_current_blog_id() => array(
								'post_id' => $post_id + 100,
								'time'    => time(),
							),
						),
					);
				},
			),
			'distributed over a connection only' => array(
				static function ( $post_id ) {
					return array(
						'external' => array(
							1 => array(
								'post_id' => $post_id,
								'time'    => time(),
							),
						),
					);
				},
			),
		);
	}

	/**
	 * Test the link is not restored for a post naming an origin that can not be read.
	 *
	 * @dataProvider data_link_refuses_post_with_an_invalid_origin
	 *
	 * @param array $meta Origin meta to store on the post.
	 */
	public function test_link_refuses_post_with_an_invalid_origin( $meta ) {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_unlinked_post( $origin_post_id );

		$this->set_origin_connection_map( $origin_post_id, $this->get_connection_map( $post_id ) );

		foreach ( $meta as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}

		$redirected = $this->request_link( $post_id );

		$this->assertFalse( $redirected, 'The link should not be restored.' );
		$this->assert_post_not_linked( $post_id );
	}

	/**
	 * Data provider for test_link_refuses_post_with_an_invalid_origin.
	 *
	 * @return array[] Test data.
	 */
	public function data_link_refuses_post_with_an_invalid_origin() {
		return array(
			'no origin site'      => array( array( 'dt_original_blog_id' => null ) ),
			'empty origin site'   => array( array( 'dt_original_blog_id' => 0 ) ),
			'unknown origin site' => array( array( 'dt_original_blog_id' => 99999 ) ),
			'no origin post'      => array( array( 'dt_original_post_id' => null ) ),
			'empty origin post'   => array( array( 'dt_original_post_id' => 0 ) ),
		);
	}

	/**
	 * Test the link is not restored without a valid nonce.
	 */
	public function test_link_refuses_an_invalid_nonce() {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_unlinked_post( $origin_post_id );

		$this->set_origin_connection_map( $origin_post_id, $this->get_connection_map( $post_id ) );

		$redirected = $this->request_link( $post_id, 'not-the-nonce' );

		$this->assertFalse( $redirected, 'The link should not be restored.' );
		$this->assert_post_not_linked( $post_id );
	}

	/**
	 * Test the link is not restored by a user who can not edit the post.
	 */
	public function test_link_refuses_a_user_who_can_not_edit_the_post() {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_unlinked_post( $origin_post_id );

		$this->set_origin_connection_map( $origin_post_id, $this->get_connection_map( $post_id ) );

		// A subscriber of this site, who can not edit the post.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$redirected = $this->request_link( $post_id );

		$this->assertFalse( $redirected, 'The link should not be restored.' );
		$this->assert_post_not_linked( $post_id );
	}

	/**
	 * Test the link is restored on a post the original links to.
	 */
	public function test_link_restores_a_distributed_post() {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_unlinked_post( $origin_post_id );

		$this->set_origin_connection_map( $origin_post_id, $this->get_connection_map( $post_id ) );

		$redirected = $this->request_link( $post_id );

		$this->assertTrue( $redirected, 'The link should be restored.' );
		$this->assertEmpty( get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should no longer be unlinked.' );
		// The pushed content is run through the content filters, so is not identical to the original's.
		$this->assertStringContainsString( self::ORIGIN_CONTENT, get_post( $post_id )->post_content, 'The post should be updated from the original.' );
	}

	/**
	 * Test the link is restored on a post received over an external connection.
	 *
	 * Posts from an external connection apply an update saved while they were
	 * unlinked, rather than reading the original, so are not checked against
	 * a site on the network.
	 */
	public function test_link_restores_an_externally_distributed_post() {
		$post_id = $this->create_unlinked_post(
			0,
			array(
				'meta_input' => array(
					'dt_original_source_id'  => 7,
					'dt_original_post_id'    => 12,
					'dt_unlinked'            => true,
					'dt_subscription_update' => array(
						'post_title'   => 'Updated title',
						'post_content' => 'Updated content',
						'post_excerpt' => 'Updated excerpt',
						'meta'         => null,
						'terms'        => null,
						'media'        => null,
					),
				),
			)
		);

		$redirected = $this->request_link( $post_id );

		$this->assertTrue( $redirected, 'The link should be restored.' );
		$this->assertEmpty( get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should no longer be unlinked.' );
		$this->assertSame( 'Updated content', get_post( $post_id )->post_content, 'The saved update should be applied.' );
	}

	/**
	 * Test whether an original post links to a post on this site.
	 *
	 * @dataProvider data_original_links_to_post
	 *
	 * @param callable $get_connection_map Callback returning the origin post's connection map, given the local post ID.
	 * @param bool     $expected           Whether the original should be found to link to the post.
	 */
	public function test_original_links_to_post( $get_connection_map, $expected ) {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_unlinked_post( $origin_post_id );

		$this->set_origin_connection_map( $origin_post_id, $get_connection_map( $post_id ) );

		$this->assertSame( $expected, SyndicatedPostUI\original_links_to_post( $post_id ) );
	}

	/**
	 * Data provider for test_original_links_to_post.
	 *
	 * @return array[] Test data.
	 */
	public function data_original_links_to_post() {
		return array(
			'distributed to this post'         => array(
				static function ( $post_id ) {
					return array(
						'internal' => array(
							get_current_blog_id() => array(
								'post_id' => $post_id,
								'time'    => time(),
							),
						),
					);
				},
				true,
			),
			'distributed to this post as text' => array(
				static function ( $post_id ) {
					return array(
						'internal' => array(
							get_current_blog_id() => array(
								'post_id' => (string) $post_id,
								'time'    => time(),
							),
						),
					);
				},
				true,
			),
			'distributed to several sites'     => array(
				static function ( $post_id ) {
					return array(
						'internal' => array(
							get_current_blog_id() + 100 => array(
								'post_id' => $post_id + 50,
								'time'    => time(),
							),
							get_current_blog_id()       => array(
								'post_id' => $post_id,
								'time'    => time(),
							),
						),
					);
				},
				true,
			),
			'distributed to another post'      => array(
				static function ( $post_id ) {
					return array(
						'internal' => array(
							get_current_blog_id() => array(
								'post_id' => $post_id + 100,
								'time'    => time(),
							),
						),
					);
				},
				false,
			),
			'no connection map'                => array(
				static function () {
					return '';
				},
				false,
			),
		);
	}

	/**
	 * Test unlinking a post from the edit screen records it as unlinked.
	 */
	public function test_unlink_records_the_post_as_unlinked() {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_linked_post( $origin_post_id );

		$this->assertSame( '', get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should start out linked.' );

		$redirected = $this->request_unlink( $post_id );

		$this->assertTrue( $redirected, 'The request should be accepted.' );
		$this->assertSame( '1', get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should be recorded as unlinked.' );
	}

	/**
	 * Test restoring the link from the edit screen records it as linked.
	 */
	public function test_link_records_the_post_as_linked() {
		$origin_post_id = $this->create_origin_post();
		$post_id        = $this->create_linked_post( $origin_post_id, array( 'dt_unlinked' => true ) );
		$this->set_origin_connection_map( $origin_post_id, $this->get_connection_map( $post_id ) );

		$this->assertSame( '1', get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should start out unlinked.' );

		$redirected = $this->request_link( $post_id );

		$this->assertTrue( $redirected, 'The request should be accepted.' );
		$this->assertSame( '', get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should no longer be recorded as unlinked.' );
	}

	/**
	 * Test restoring the link applies an update received while the post was unlinked.
	 *
	 * An update from a site outside the network arrives at the subscription
	 * receive endpoint, which stores it rather than applying it while the post
	 * is unlinked. This test stores the update by hand in place of that
	 * request, then restores the link.
	 */
	public function test_link_applies_a_subscription_update_received_while_unlinked() {
		$post_id = $this->create_externally_linked_post();

		$this->assertTrue( $this->request_unlink( $post_id ), 'The post should be unlinked.' );

		// The update the receive endpoint stores while a post is unlinked.
		update_post_meta(
			$post_id,
			'dt_subscription_update',
			array(
				'post_title'   => 'Updated title',
				'post_content' => 'Updated content',
				'post_excerpt' => 'Updated excerpt',
				'meta'         => null,
				'terms'        => null,
				'media'        => null,
			)
		);

		$this->assertSame( self::LOCAL_CONTENT, get_post( $post_id )->post_content, 'The post should not change while it is unlinked.' );

		$this->assertTrue( $this->request_link( $post_id ), 'The link should be restored.' );

		$post = get_post( $post_id );

		$this->assertSame( '', get_post_meta( $post_id, 'dt_unlinked', true ), 'The post should no longer be recorded as unlinked.' );
		$this->assertSame( 'Updated title', $post->post_title, 'The stored title should be applied.' );
		$this->assertSame( 'Updated content', $post->post_content, 'The stored content should be applied.' );
		$this->assertSame( 'Updated excerpt', $post->post_excerpt, 'The stored excerpt should be applied.' );
	}

	/**
	 * Restoring a link must apply the origin's status, but never trash the post.
	 *
	 * @dataProvider data_link_applies_status
	 *
	 * @param string $status   Origin's status.
	 * @param string $expected Expected status of the relinked post.
	 */
	public function test_link_applies_status_from_an_external_update( $status, $expected ) {
		$post_id = $this->create_externally_linked_post();
		$this->request_unlink( $post_id );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		update_post_meta(
			$post_id,
			'dt_subscription_update',
			array(
				'post_title'    => 'Updated title',
				'post_content'  => 'Updated content',
				'post_excerpt'  => 'Updated excerpt',
				'post_status'   => $status,
				'post_date_gmt' => '2020-01-01 00:00:00',
				'meta'          => null,
				'terms'         => null,
				'media'         => null,
			)
		);

		$this->assertTrue( $this->request_link( $post_id ), 'The link should be restored.' );
		$this->assertSame( $expected, get_post_status( $post_id ) );
	}

	/**
	 * Restoring a link within a network must apply the origin's status, but never trash the post.
	 *
	 * @dataProvider data_link_applies_status
	 *
	 * @param string $status   Origin's status.
	 * @param string $expected Expected status of the relinked post.
	 */
	public function test_link_applies_status_from_the_network( $status, $expected ) {
		add_filter( 'dt_distribute_post_status', '__return_true' );

		$origin_post_id = $this->create_origin_post( array( 'post_status' => $status ) );
		$post_id        = $this->create_unlinked_post( $origin_post_id, array( 'post_status' => 'publish' ) );
		$this->set_origin_connection_map( $origin_post_id, $this->get_connection_map( $post_id ) );

		$this->assertTrue( $this->request_link( $post_id ), 'The link should be restored.' );
		$this->assertSame( $expected, get_post_status( $post_id ) );
	}

	/**
	 * Data provider for the tests of statuses applied when restoring a link.
	 *
	 * @return array[]
	 */
	public function data_link_applies_status() {
		return array(
			'draft' => array( 'draft', 'draft' ),
			'trash' => array( 'trash', 'publish' ),
		);
	}

	/**
	 * Test restoring the link to an external post keeps backslashes from the saved update.
	 *
	 * An update received while the post is unlinked is stored in meta, then
	 * applied when the link is restored. Backslashes, including the JSON unicode
	 * escapes in block attributes, must survive both saves.
	 */
	public function test_link_preserves_backslashes_in_saved_external_update() {
		$content = '<!-- wp:paragraph {"placeholder":"\u003cem\u003eExample\u003c/em\u003e"} -->' . "\n"
			. '<p>Saved in C:\Users\example</p>' . "\n"
			. '<!-- /wp:paragraph -->';

		$post_id = $this->create_externally_linked_post(
			array(
				'dt_unlinked'               => true,
				'dt_subscription_signature' => 'the-signature',
			)
		);

		$request = new WP_REST_Request( 'POST', '/wp/v2/dt_subscription/receive' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'post_id'   => $post_id,
					'signature' => 'the-signature',
					'post_data' => array(
						'title'            => 'Title with a \ backslash',
						'content'          => $content,
						'excerpt'          => 'Excerpt with \n literal',
						'distributor_meta' => array( 'file_path' => array( 'C:\Users\example' ) ),
					),
				)
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( array( 'updated' => false ), $response->get_data(), 'The update should be saved without being applied.' );
		$this->assertSame( self::LOCAL_CONTENT, get_post( $post_id )->post_content, 'The unlinked post should not change.' );

		$this->assertTrue( $this->request_link( $post_id ), 'The link should be restored.' );

		$post = get_post( $post_id );
		$this->assertSame( 'Title with a \ backslash', $post->post_title, 'The title should keep backslashes.' );
		$this->assertSame( $content, $post->post_content, 'The content should keep backslashes.' );
		$this->assertSame( 'Excerpt with \n literal', $post->post_excerpt, 'The excerpt should keep backslashes.' );
		$this->assertSame( 'C:\Users\example', get_post_meta( $post_id, 'file_path', true ), 'The meta should keep backslashes.' );
	}
}
