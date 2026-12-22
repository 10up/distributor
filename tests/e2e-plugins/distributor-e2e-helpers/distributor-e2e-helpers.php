<?php
/**
 * Plugin Name: Distributor E2E Helpers
 * Description: Test-only helpers for the Distributor E2E suite: data registration for the stored ID specs, REST routes to set up and read state, and loopback request routing. Never install this on a real site.
 *
 * @package distributor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use function Distributor\Utils\get_attachment_id_by_original_data;
use function Distributor\Utils\process_media;

// Register the shortcode.
add_action(
	'init',
	function() {
		add_shortcode(
			'dt_term_shortcode',
			function( $atts ) {
				// Extract attributes and set default values if necessary
				$atts = shortcode_atts(
					array(
						'id' => 0, // Default value if no ID is provided
					),
					$atts,
					'dt_term_shortcode'
				);

				// Use the ID for logic or display
				return 'Selected TERM ID: ' . esc_html( $atts['id'] );
			}
		);
	}
);

add_action(
	'init',
	function() {
		// Network plugins load in alphabetical order, so this one loads before Distributor.
		if ( ! function_exists( 'distributor_register_data' ) ) {
			return;
		}

		$registered_data_with_type = (bool) get_option( 'distributor_registered_data_with_type', false );
		if ( true === $registered_data_with_type ) {
			// Distributor data registration for the related post data stored in post meta.
			distributor_register_data(
				'related_post_data',
				array(
					'location'           => 'post_meta',
					'attributes'         => array(
						'meta_key' => 'related_post_id',
					),
					'type'               => 'post',
				)
			);

			// Distributor data registration for the cover block.
			distributor_register_data(
				'cover_block_data',
				array(
					'location'           => 'post_content',
					'attributes'         => array(
						'block_name'      => 'core/cover',
						'block_attribute' => 'id',
					),
					'type'               => 'media',
				)
			);

			// Distributor data registration for the shortcode.
			distributor_register_data(
				'term_shortcode_data',
				array(
					'location'           => 'post_content',
					'attributes'         => array(
						'shortcode'           => 'dt_term_shortcode',
						'shortcode_attribute' => 'id',
					),
					'type'               => 'term',
				)
			);
		} else {
			// Distributor data registration for the related post data stored in post meta.
			distributor_register_data(
				'related_post_data',
				array(
					'location'           => 'post_meta',
					'attributes'         => array(
						'meta_key' => 'related_post_id',
					),
					'pre_distribute_cb'  => function( $related_post_id ) {
						if ( ! $related_post_id ) {
							return array();
						}

						$post = get_post( $related_post_id );
						if ( ! $post ) {
							return array();
						}

						return array(
							'post_type'    => $post->post_type,
							'post_title'   => $post->post_title,
							'post_status'  => $post->post_status,
							'post_content' => $post->post_content,
						);
					},
					'post_distribute_cb' => function( $extra_data, $source_post_id, $post_data ) {
						if ( ! isset( $extra_data['post_type'] ) && ! isset( $extra_data['post_title'] ) ) {
							return $source_post_id;
						}

						$posts = get_posts(
							array(
								'post_type'              => $extra_data['post_type'],
								'title'                  => $extra_data['post_title'],
								'post_status'            => 'any',
								'fields'                 => 'ids',
								'no_found_rows'          => true,
								'update_post_meta_cache' => false,
								'update_post_term_cache' => false,
								'numberposts'            => 1,
								'orderby'                => 'post_date ID',
								'order'                  => 'ASC',
							)
						);

						if ( ! empty( $posts ) ) {
							return $posts[0];
						}

						// Create the post.
						$post_id = wp_insert_post( $extra_data );

						if ( is_wp_error( $post_id ) ) {
							return;
						}

						return $post_id;
					},
				)
			);

			// Distributor data registration for the cover block.
			distributor_register_data(
				'cover_block_data',
				array(
					'location'           => 'post_content',
					'attributes'         => array(
						'block_name'      => 'core/cover',
						'block_attribute' => [ 'id', 'url' ],
					),
					'pre_distribute_cb'  => function( $data, $post_id ) {
						return distributor_image_pre_distribute_cb( $data['id'] );
					},
					'post_distribute_cb' => function( $extra_data, $source_data, $post_data ) {
						if ( ! isset( $extra_data['image_url'] ) ) {
							return;
						}

						// Do something after sending the data.
						$image_id = distributor_image_post_distribute_cb( $extra_data, $source_data['id'], $post_data );
						return array(
							'id'                         => $image_id,
							'url'                        => wp_get_attachment_image_url( $image_id, 'full' ),
							'inner_content_replacements' => array(
								array(
									'search'  => 'wp-image-' . $source_data['id'],
									'replace' => 'wp-image-' . $image_id,
								),
								array(
									'search'  => $source_data['url'],
									'replace' => wp_get_attachment_image_url( $image_id, 'full' ),
								),
							),
						);
					},
				)
			);

			// Distributor data registration for the shortcode.
			distributor_register_data(
				'term_shortcode_data',
				array(
					'location'           => 'post_content',
					'attributes'         => array(
						'shortcode'           => 'dt_term_shortcode',
						'shortcode_attribute' => 'id',
					),
					'pre_distribute_cb'  => function( $data ) {
						$term = get_term_by( 'id', $data, 'category' );
						if ( ! $term ) {
							return array();
						}

						return array(
							'name'        => $term->name,
							'slug'        => $term->slug,
							'description' => $term->description,
							'taxonomy'    => $term->taxonomy,
						);
					},
					'post_distribute_cb' => function( $extra_data, $source_data, $post_data ) {
						if ( ! isset( $extra_data['name'] ) && ! isset( $extra_data['taxonomy'] ) ) {
							return;
						}

						$existing_term = get_term_by( 'name', $extra_data['name'], $extra_data['taxonomy'] );
						if ( $existing_term ) {
							return $existing_term->term_id;
						}

						// Create the term.
						$term = wp_insert_term(
							$extra_data['name'],
							$extra_data['taxonomy'],
							array(
								'description' => $extra_data['description'],
								'slug'        => $extra_data['slug'],
							)
						);

						if ( is_wp_error( $term ) ) {
							return;
						}

						return $term['term_id'];
					},
				)
			);
		}
	}
);

/**
 * Pre-distribute callback for the cover block data.
 *
 * @param mixed $image_id           Background image ID.
 * @return array{image_url: string} Extra data to be added to the request.
 */
function distributor_image_pre_distribute_cb( $image_id ) {
	if ( ! $image_id ) {
		return array();
	}

	$image_url = wp_get_attachment_image_url( $image_id, 'full' );
	return array(
		'image_url' => $image_url,
	);
}

/**
 * Post-distribute callback for the cover block data.
 *
 * @param array $extra_data  Extra data related to the image.
 * @param mixed $source_data Source data.
 * @param array $post_data   Post data.
 * @return bool|int
 */
function distributor_image_post_distribute_cb( $extra_data, $source_data, $post_data ) {
	if ( ! isset( $extra_data['image_url'] ) ) {
		return;
	}

	$source_image_url = $extra_data['image_url'];
	$source_image_id  = $source_data;

	// Check if the media is already existing on the site. If it is, return the media ID.
	$image_id = get_attachment_id_by_original_data( $source_image_id, $source_image_url );

	if ( ! $image_id ) {
		$image_id = process_media( $source_image_url, 0, [] );
		update_post_meta( $image_id, 'dt_original_media_id', wp_slash( $source_image_id ) );
		update_post_meta( $image_id, 'dt_original_media_url', wp_slash( $source_image_url ) );
	}

	return $image_id;
}

/**
 * Sends requests for the test site's own address to the web server container.
 *
 * External connections between the two network sites request
 * http://localhost:<port>, the address the browser uses. Inside the containers
 * nothing listens on that port, so connect to the web server directly. The URL
 * and Host header stay the same.
 */
add_action(
	'http_api_curl',
	function ( $handle, $parsed_args, $url ) {
		$port = wp_parse_url( network_home_url(), PHP_URL_PORT );

		if ( $port && wp_parse_url( $url, PHP_URL_PORT ) === $port ) {
			curl_setopt( $handle, CURLOPT_CONNECT_TO, array( "localhost:{$port}:wordpress:80" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- there is no core API for this option.
		}
	},
	10,
	3
);

// Answers Twitter embed lookups, so embeds work without calling Twitter.
add_filter(
	'pre_http_request',
	function ( $response, $parsed_args, $url ) {
		if ( ! in_array( wp_parse_url( $url, PHP_URL_HOST ), array( 'publish.twitter.com', 'publish.x.com' ), true ) ) {
			return $response;
		}

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'version' => '1.0',
					'type'    => 'rich',
					'html'    => '<blockquote class="twitter-tweet">Mocked tweet</blockquote>',
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

/** Options the specs may read and set. */
const DISTRIBUTOR_E2E_OPTIONS = array( 'distributor_registered_data_with_type', 'dt_settings', 'dt_sync_log' );

add_action(
	'rest_api_init',
	function () {
		$permission_callback = function () {
			return current_user_can( 'manage_options' );
		};

		// Saves an external connection through the plugin's own save handler.
		register_rest_route(
			'distributor-e2e/v1',
			'/connections',
			array(
				'methods'             => 'POST',
				'permission_callback' => $permission_callback,
				'callback'            => function ( WP_REST_Request $request ) {
					$existing = get_posts(
						array(
							'post_type'   => 'dt_ext_connection',
							'title'       => $request['title'],
							'fields'      => 'ids',
							'numberposts' => 1,
						)
					);

					// The fields the connection screen submits.
					$_POST['dt_external_connection_details']       = wp_create_nonce( 'dt_external_connection_details_action' );
					$_POST['dt_external_connection_type']          = 'wp';
					$_POST['dt_external_connection_allowed_roles'] = array( 'administrator', 'editor' );
					$_POST['dt_external_connection_url']           = wp_slash( $request['url'] );
					$_POST['dt_external_connection_auth']          = wp_slash(
						array(
							'username' => 'admin',
							'password' => 'password',
						)
					);

					$id = wp_insert_post(
						array(
							'ID'          => $existing[0] ?? 0,
							'post_type'   => 'dt_ext_connection',
							'post_status' => 'publish',
							'post_title'  => wp_slash( $request['title'] ),
						)
					);

					return array(
						'id'     => $id,
						'status' => get_post_meta( $id, 'dt_external_connections', true ),
					);
				},
			)
		);

		// Reads a post as stored, including the protected meta the REST API leaves out.
		register_rest_route(
			'distributor-e2e/v1',
			'/posts/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $permission_callback,
					'callback'            => function ( WP_REST_Request $request ) {
						$post = get_post( $request['id'] );

						if ( ! $post ) {
							return new WP_Error( 'not_found', 'Post not found.', array( 'status' => 404 ) );
						}

						return array(
							'blog_id'    => get_current_blog_id(),
							'title'      => $post->post_title,
							'content'    => $post->post_content,
							'status'     => $post->post_status,
							'meta'       => array_map(
								function ( $values ) {
									return maybe_unserialize( $values[0] );
								},
								get_post_meta( $post->ID )
							),
							'categories' => wp_get_post_categories( $post->ID, array( 'fields' => 'names' ) ),
							'tags'       => wp_get_post_tags( $post->ID, array( 'fields' => 'names' ) ),
						);
					},
				),
				// Sets post meta.
				array(
					'methods'             => 'POST',
					'permission_callback' => $permission_callback,
					'callback'            => function ( WP_REST_Request $request ) {
						foreach ( $request['meta'] as $key => $value ) {
							update_post_meta( $request['id'], $key, wp_slash( $value ) );
						}

						return true;
					},
				),
			)
		);

		register_rest_route(
			'distributor-e2e/v1',
			'/options/(?P<name>\w+)',
			array(
				'args' => array(
					'name' => array( 'enum' => DISTRIBUTOR_E2E_OPTIONS ),
				),
				array(
					'methods'             => 'GET',
					'permission_callback' => $permission_callback,
					'callback'            => function ( WP_REST_Request $request ) {
						return array( 'value' => get_option( $request['name'], null ) );
					},
				),
				// Sets an option, or deletes it when the value is null.
				array(
					'methods'             => 'POST',
					'permission_callback' => $permission_callback,
					'callback'            => function ( WP_REST_Request $request ) {
						if ( null === $request['value'] ) {
							delete_option( $request['name'] );
						} else {
							update_option( $request['name'], $request['value'] );
						}

						return true;
					},
				),
			)
		);
	}
);
