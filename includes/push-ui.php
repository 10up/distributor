<?php
/**
 * Push UI functionality
 *
 * @package  distributor
 */

namespace Distributor\PushUI;

use Distributor\EnqueueScript;
use Distributor\Utils;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Setup actions and filters
 *
 * @since 0.8
 * @return void
 */
function setup() {
	add_action(
		'plugins_loaded',
		function () {
			add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_scripts' );
			add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\enqueue_scripts' );
			add_filter( 'amp_dev_mode_element_xpaths', __NAMESPACE__ . '\add_element_xpaths' );
			add_filter( 'script_loader_tag', __NAMESPACE__ . '\add_dev_mode_to_assets', 10, 2 );
			add_action( 'wp_ajax_dt_load_connections', __NAMESPACE__ . '\get_connections' );
			add_action( 'wp_ajax_dt_push', __NAMESPACE__ . '\ajax_push' );
			add_action( 'admin_bar_menu', __NAMESPACE__ . '\menu_button', 999 );
			add_action( 'wp_footer', __NAMESPACE__ . '\menu_content', 10, 1 );
			add_action( 'admin_footer', __NAMESPACE__ . '\menu_content', 10, 1 );
		}
	);
}

/**
 * Check if we're on a syndicatable admin post edit view or single post template.
 *
 * @since   0.8
 * @return  bool
 */
function syndicatable() {
	// Retrieve the current global post, bail if not set.
	$post = get_post();
	if ( empty( $post ) ) {
		return false;
	}

	if ( ! is_user_logged_in() || ! current_user_can( Utils\get_syndicatable_capability() ) ) {
		return false;
	}

	$distributable_post_types = \Distributor\Utils\distributable_post_types();

	/**
	 * Filter the post types that should be available for push.
	 *
	 * Helpful for sites that want to push custom post type content to another site.
	 *
	 * @param array $post_types Post types that are distributable.
	 *
	 * @return array Post types available for push.
	 */
	$distributable_post_types = apply_filters( 'dt_available_push_post_types', $distributable_post_types );

	if ( is_admin() ) {
		global $pagenow;

		if ( 'post.php' !== $pagenow && 'post-new.php' !== $pagenow ) {
			return false;
		}
	} elseif ( ! is_singular( $distributable_post_types ) ) {
			return false;
	}

	// If we're using the classic editor, we need to make sure the post has a distributable status.
	if ( ! Utils\is_using_gutenberg( $post ) && ! in_array( $post->post_status, Utils\distributable_post_statuses(), true ) ) {
		return false;
	}

	$distributable_post_types = array_diff( $distributable_post_types, array( 'dt_ext_connection' ) );
	if ( ! in_array( get_post_type(), $distributable_post_types, true ) ) {
		return false;
	}

	return true;
}

/**
 * Get available connections for use in the Push UI.
 *
 * @return void
 */
function get_connections() {
	if ( ! check_ajax_referer( 'dt-load-connections', 'loadConnectionsNonce', false ) ) {
		wp_send_json_error();
	}

	if ( empty( $_POST['postId'] ) ) {
		wp_send_json_error();
	}

	$post            = get_post( intval( $_POST['postId'] ) );
	$connection_map  = (array) get_post_meta( $post->ID, 'dt_connection_map', true );
	$dom_connections = array();

	if ( empty( $connection_map['external'] ) ) {
		$connection_map['external'] = array();
	}

	if ( empty( $connection_map['internal'] ) ) {
		$connection_map['internal'] = array();
	}

	if ( ! empty( \Distributor\Connections::factory()->get_registered()['networkblog'] ) ) {
		$sites = \Distributor\InternalConnections\NetworkSiteConnection::get_available_authorized_sites( 'push' );

		foreach ( $sites as $site_array ) {
			if ( in_array( $post->post_type, $site_array['post_types'], true ) ) {
				$connection = new \Distributor\InternalConnections\NetworkSiteConnection( $site_array['site'] );

				$syndicated = false;
				if ( ! empty( $connection_map['internal'][ (int) $connection->site->blog_id ] ) ) {
					switch_to_blog( $connection->site->id );
					$syndicated = get_permalink( $connection_map['internal'][ (int) $connection->site->blog_id ]['post_id'] );
					restore_current_blog();

					if ( empty( $syndicated ) ) {
						$syndicated = true; // In case it was deleted.
					}
				}

				$dom_connections[ 'internal' . $connection->site->blog_id ] = array(
					'type'       => 'internal',
					'id'         => $connection->site->blog_id,
					'url'        => untrailingslashit( preg_replace( '#(https?:\/\/|www\.)#i', '', get_site_url( $connection->site->id ) ) ),
					'name'       => html_entity_decode( $connection->site->blogname, ENT_QUOTES, get_bloginfo( 'charset' ) ),
					'syndicated' => $syndicated,
				);
			}
		}
	}

	$external_connections_query = new \WP_Query(
		array(
			'post_type'      => 'dt_ext_connection',
			/**
			 * Filter the maximum number of external connections to load.
			 *
			 * Modify the maximum number of external connection post types are
			 * queried with requesting the post type.
			 *
			 * @since 2.2.0
			 *
			 * @param int $max_connections The maximum number of external connections to load.
			 * @return int The maximum number of external connections to load.
			 */
			'posts_per_page' => apply_filters( 'dt_external_connections_per_page', 200 ), // This high pagination limit is purposeful.
			'no_found_rows'  => true,
			'post_status'    => 'publish',
		)
	);

	$current_post_type = get_post_type( $post );

	foreach ( $external_connections_query->posts as $external_connection ) {
		$external_connection_type = get_post_meta( $external_connection->ID, 'dt_external_connection_type', true );

		if ( empty( \Distributor\Connections::factory()->get_registered()[ $external_connection_type ] ) ) {
			continue;
		}

		$external_connection_status = get_post_meta( $external_connection->ID, 'dt_external_connections', true );

		if ( empty( $external_connection_status ) ) {
			continue;
		}

		if ( ! empty( $external_connection_status['errors'] ) && ! empty( $external_connection_status['errors']['no_distributor'] ) ) {
			continue;
		}

		if ( ! in_array( $current_post_type, $external_connection_status['can_post'], true ) ) {
			continue;
		}

		if ( ! can_push_to_external_connection( $external_connection->ID ) ) {
			continue;
		}

		$connection = \Distributor\ExternalConnection::instantiate( $external_connection->ID );

		if ( ! is_wp_error( $connection ) ) {
			$syndicated = false;

			if ( ! empty( $connection_map['external'][ (int) $external_connection->ID ] ) ) {
				$post_syndicated = $connection_map['external'][ (int) $external_connection->ID ];
				if ( ! empty( $post_syndicated['post_id'] ) ) {
					$syndicated = sprintf(
						'%1$s/?p=%2$d',
						get_site_url_from_rest_url( $connection->base_url ),
						$post_syndicated['post_id']
					);
				}
			}

			$dom_connections[ 'external' . $connection->id ] = array(
				'type'       => 'external',
				'id'         => $connection->id,
				'url'        => $connection->base_url,
				'name'       => html_entity_decode( $connection->name, ENT_QUOTES, get_bloginfo( 'charset' ) ),
				'syndicated' => $syndicated,
			);
		}
	}

	wp_send_json_success( $dom_connections );
}

/**
 * Determine if the current user can push to an external connection.
 *
 * @since 2.4.0
 *
 * @param int $connection_id External connection post ID.
 * @return bool
 */
function can_push_to_external_connection( $connection_id ) {
	if (
		'dt_ext_connection' !== get_post_type( $connection_id ) ||
		'publish' !== get_post_status( $connection_id )
	) {
		return false;
	}

	// If not admin lets make sure the current user can push to this connection.
	/**
	 * Filter Distributor capabilities allowed to push content.
	 *
	 * @since 1.0.0
	 *
	 * @param string $capability The capability allowed to push content.
	 *
	 * @return string The capability allowed to push content.
	 */
	if ( current_user_can( apply_filters( 'dt_push_capabilities', 'manage_options' ) ) ) {
		return true;
	}

	$allowed_roles = get_post_meta( $connection_id, 'dt_external_connection_allowed_roles', true );
	if ( empty( $allowed_roles ) ) {
		$allowed_roles = array( 'administrator', 'editor' );
	}

	return count( array_intersect( (array) wp_get_current_user()->roles, (array) $allowed_roles ) ) > 0;
}

/**
 * Handle ajax pushing
 *
 * @since  0.8
 * @return void
 */
function ajax_push() {
	if ( ! check_ajax_referer( 'dt-push', 'nonce', false ) ) {
		wp_send_json_error( new \WP_Error( 'invalid-referral', __( 'Invalid Ajax referer.', 'distributor' ) ) );
	}

	if ( ! current_user_can( Utils\get_syndicatable_capability() ) ) {
		wp_send_json_error( new \WP_Error( 'insufficient-permissions', __( 'You do not have permission to push this post.', 'distributor' ) ) );
	}

	if ( empty( $_POST['postId'] ) || ! is_numeric( $_POST['postId'] ) ) {
		wp_send_json_error( new \WP_Error( 'no-post-id', __( 'No post ID provided.', 'distributor' ) ) );
	}

	if ( ! current_user_can( 'edit_post', intval( $_POST['postId'] ) ) ) {
		wp_send_json_error( new \WP_Error( 'insufficient-permissions', __( 'You do not have permission to push this post.', 'distributor' ) ) );
	}

	$push_post = get_post( intval( $_POST['postId'] ) );

	if ( ! in_array( $push_post->post_status, Utils\distributable_post_statuses(), true ) ) {
		wp_send_json_error( new \WP_Error( 'invalid-post-status', __( 'This post is not in a status that can be distributed.', 'distributor' ) ) );
	}

	if ( empty( $_POST['connections'] ) ) {
		wp_send_json_error( new \WP_Error( 'no-connection', __( 'No connection provided.', 'distributor' ) ) );
	}

	$push_post_status = 'publish';

	if ( ! empty( $_POST['postStatus'] ) ) {
		$push_post_status = sanitize_key( wp_unslash( $_POST['postStatus'] ) );
	}

	/*
	 * Distributable posts that have not been published are pushed as a draft.
	 *
	 * Distributor does not require the capability to publish posts, so a user
	 * who can not publish a post locally must not be able to publish it on the
	 * destination site.
	 *
	 * Only published posts are distributable by default, so this applies to
	 * sites filtering additional statuses in via `dt_distributable_post_statuses`.
	 */
	if ( 'publish' !== $push_post->post_status ) {
		$push_post_status = 'draft';
	}

	$connections = array_filter( array_map( 'distributor_sanitize_connection', wp_unslash( $_POST['connections'] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- distributor_sanitize_connection() sanitizes each connection.

	$connection_map = get_post_meta( intval( $_POST['postId'] ), 'dt_connection_map', true );
	if ( empty( $connection_map ) ) {
		$connection_map = array();
	}

	if ( empty( $connection_map['external'] ) ) {
		$connection_map['external'] = array();
	}

	if ( empty( $connection_map['internal'] ) ) {
		$connection_map['internal'] = array();
	}

	$external_push_results = array();
	$internal_push_results = array();
	$post_type_object      = get_post_type_object( get_post_type( intval( $_POST['postId'] ) ) );

	foreach ( $connections as $connection ) {
		if ( 'external' === $connection['type'] ) {
			if ( ! can_push_to_external_connection( $connection['id'] ) ) {
				continue;
			}

			// Only users who can publish locally may push a published, scheduled or private post.
			if ( in_array( $push_post_status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $post_type_object->cap->publish_posts ) ) {
				$external_push_results[ (int) $connection['id'] ] = array(
					'date'   => gmdate( 'F j, Y g:i a' ),
					'status' => 'fail',
					'errors' => array( __( 'Sorry, you are not allowed to publish posts in this post type.', 'distributor' ) ),
				);
				continue;
			}

			$external_connection_type = get_post_meta( $connection['id'], 'dt_external_connection_type', true );
			$external_connection_url  = get_post_meta( $connection['id'], 'dt_external_connection_url', true );
			$external_connection_auth = get_post_meta( $connection['id'], 'dt_external_connection_auth', true );

			if ( empty( $external_connection_auth ) ) {
				$external_connection_auth = array();
			}

			if ( ! empty( $external_connection_type ) && ! empty( $external_connection_url ) ) {
				$external_connection_class = \Distributor\Connections::factory()->get_registered()[ $external_connection_type ];

				$auth_handler_class = $external_connection_class::$auth_handler_class;
				$auth_handler       = new $auth_handler_class( $external_connection_auth );

				$external_connection = new $external_connection_class( get_the_title( $connection['id'] ), $external_connection_url, $connection['id'], $auth_handler );

				$push_args = array();

				if ( ! empty( $connection_map['external'][ (int) $connection['id'] ] ) && ! empty( $connection_map['external'][ (int) $connection['id'] ]['post_id'] ) ) {
					$push_args['remote_post_id'] = (int) $connection_map['external'][ (int) $connection['id'] ]['post_id'];
				}

				$push_args['post_status'] = $push_post_status;

				$remote_post = $external_connection->push( intval( $_POST['postId'] ), $push_args );

				/**
				 * Record the external connection id's remote post id for this local post
				 */

				if ( ! is_wp_error( $remote_post ) ) {
					$connection_map['external'][ (int) $connection['id'] ] = array(
						'post_id' => (int) $remote_post['id'],
						'time'    => time(),
					);

					$external_push_results[ (int) $connection['id'] ] = array(
						'post_id' => (int) $remote_post['id'],
						'date'    => gmdate( 'F j, Y g:i a' ),
						'status'  => 'success',
						'url'     => sprintf(
							'%1$s/?p=%2$d',
							get_site_url_from_rest_url( $external_connection_url ),
							(int) $remote_post['id']
						),
						'errors'  => empty( $remote_post['push-errors'] ) ? array() : $remote_post['push-errors'],
					);

					$external_connection->log_sync( array( (int) $remote_post['id'] => absint( wp_unslash( $_POST['postId'] ) ) ) );
				} else {
					$external_push_results[ (int) $connection['id'] ] = array(
						'date'   => gmdate( 'F j, Y g:i a' ),
						'status' => 'fail',
						'errors' => array( $remote_post->get_error_message() ),
					);
				}
			}
		} else {
			$internal_connection = new \Distributor\InternalConnections\NetworkSiteConnection( get_site( $connection['id'] ) );
			$push_args           = array();

			if ( ! empty( $connection_map['internal'][ (int) $connection['id'] ] ) && ! empty( $connection_map['internal'][ (int) $connection['id'] ]['post_id'] ) ) {
				$push_args['remote_post_id'] = (int) $connection_map['internal'][ (int) $connection['id'] ]['post_id'];
			}

			$push_args['post_status'] = $push_post_status;

			if ( get_current_blog_id() === $connection['id'] ) {
				// Unable to push to current blog.
				continue;
			}

			if ( ! is_super_admin() ) {
				$post_type = get_post_type( intval( $_POST['postId'] ) );
				// For users other than super admins, check permissions on destination site.
				switch_to_blog( $connection['id'] );

				$post_type_object = get_post_type_object( $post_type );

				if ( ! empty( $push_args['remote_post_id'] ) ) {
					if ( ! current_user_can( 'edit_post', $push_args['remote_post_id'] ) ) {
						restore_current_blog();
						continue;
					}
				} elseif ( 'draft' === $push_args['post_status'] ) {
					if ( ! current_user_can( $post_type_object->cap->create_posts ) ) {
						restore_current_blog();
						continue;
					}
				} elseif ( ! current_user_can( $post_type_object->cap->publish_posts ) ) {
					restore_current_blog();
					continue;
				}

				restore_current_blog();
			}

			$remote_post = $internal_connection->push( intval( $_POST['postId'] ), $push_args );

			/**
			 * Record the internal connection id's remote post id for this local post
			 */
			if ( ! is_wp_error( $remote_post ) ) {
				$origin_site = get_current_blog_id();
				switch_to_blog( intval( $connection['id'] ) );
				$remote_url = get_permalink( $remote_post['id'] );
				$internal_connection->log_sync( array( $_POST['postId'] => $remote_post['id'] ), $origin_site );
				restore_current_blog();

				$connection_map['internal'][ (int) $connection['id'] ] = array(
					'post_id' => (int) $remote_post['id'],
					'time'    => time(),
				);

				$internal_push_results[ (int) $connection['id'] ] = array(
					'post_id' => (int) $remote_post['id'],
					'url'     => esc_url_raw( $remote_url ),
					'date'    => gmdate( 'F j, Y g:i a' ),
					'status'  => 'success',
					'errors'  => empty( $remote_post['push-errors'] ) ? array() : $remote_post['push-errors'],
				);
			} else {
				$internal_push_results[ (int) $connection['id'] ] = array(
					'errors' => array( $remote_post->get_error_message() ),
					'date'   => gmdate( 'F j, Y g:i a' ),
					'status' => 'fail',
				);
			}
		}
	}

	update_post_meta( intval( $_POST['postId'] ), 'dt_connection_map', $connection_map );

	wp_send_json_success(
		array(
			'results' => array(
				'internal' => $internal_push_results,
				'external' => $external_push_results,
			),
		)
	);
}

/**
 * Enqueue scripts/styles for push
 *
 * @param  string $hook WP hook.
 * @since  0.8
 * @return void
 */
function enqueue_scripts( $hook ) { //phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
	if ( ! syndicatable() ) {
		return;
	}

	$push_script   = new EnqueueScript( 'dt-push', 'push.min' );
	$localize_data = array(
		'nonce'                => wp_create_nonce( 'dt-push' ),
		'loadConnectionsNonce' => wp_create_nonce( 'dt-load-connections' ),
		'postId'               => (int) get_the_ID(),
		'postTitle'            => get_the_title(),
		'postStatus'           => get_post_status(),
		'ajaxurl'              => esc_url( admin_url( 'admin-ajax.php' ) ),

		/**
		 * Filter whether front end ajax requests should use xhrFields credentials:true.
		 *
		 * Front end ajax requests may require xhrFields with credentials when the front end and
		 * back end domains do not match. This filter lets themes opt in.
		 * See {@link https://vip.wordpress.com/documentation/handling-frontend-file-uploads/#handling-ajax-requests}
		 *
		 * @since 1.0.0
		 *
		 * @param bool $use_xhr Whether front end ajax requests should use xhrFields credentials:true.
		 *
		 * @return bool Whether front end ajax requests should use xhrFields credentials:true.
		 */
		'usexhr'               => apply_filters( 'dt_ajax_requires_with_credentials', false ),
	);

	$push_script
		->load_in_footer()
		->register_localize_data( 'dt', $localize_data )
		->register_translations()
		->enqueue();

	wp_enqueue_style(
		'dt-push',
		plugins_url( '/dist/css/push.min.css', __DIR__ ),
		array(),
		$push_script->get_version()
	);
}

/**
 * Add the elements we want amp dev mode added to
 *
 * @param string[] $xpaths Current array of element paths.
 * @return array<mixed>
 */
function add_element_xpaths( $xpaths = array() ) {
	if ( ! syndicatable() ) {
		return $xpaths;
	}

	$ids = array(
		'dt-push-css',
		'dt-push-js',
		'dt-push-js-extra',
	);

	foreach ( $ids as $id ) {
		$xpaths[] = sprintf( '//*[ @id = "%s" ]', $id );
	}

	return $xpaths;
}

/**
 * Add the amp dev mode to assets we need for distribution to work
 *
 * @param string $tag The `<script>` tag for the enqueued script.
 * @param string $handle The script's registered handle.
 * @return string
 */
function add_dev_mode_to_assets( $tag, $handle ) {
	if ( is_admin() || ! syndicatable() || ! function_exists( 'amp_is_request' ) || ! amp_is_request() ) {
		return $tag;
	}

	$script_handles = array(
		'jquery',
		'jquery-core',
		'underscore',
	);

	if ( in_array( $handle, $script_handles, true ) ) {
		$tag = preg_replace(
			'/(?<=<script)(?=\s|>)/i',
			' data-ampdevmode',
			$tag
		);
	}

	return $tag;
}

/**
 * Let's setup our distributor menu in the toolbar
 *
 * @param object $wp_admin_bar Admin bar object.
 * @since  0.8
 * @return void
 */
function menu_button( $wp_admin_bar ) {
	if ( ! syndicatable() ) {
		return;
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'distributor',
			'title' => esc_html__( 'Distributor', 'distributor' ),
			'href'  => '#',
		)
	);

	$wp_admin_bar->add_node(
		array(
			'parent' => 'distributor',
			'id'     => 'distributor-placeholder',
			'title'  => esc_html__( 'Distributor', 'distributor' ),
			'href'   => '#',
		)
	);
}

/**
 * Get Site URL from REST URL.
 * We can not assume the REST API prefix is wp-json because it can be changed to
 * a custom prefix.
 *
 * @param string $rest_url REST URL. Eg: domain.com/wp-json.
 *
 * @return string Site URL.
 */
function get_site_url_from_rest_url( $rest_url ) {
	$_url = explode( '/', untrailingslashit( $rest_url ) );

	if ( count( $_url ) < 2 ) {
		return $rest_url;
	}

	array_pop( $_url );
	$url = implode( '/', $_url );

	if ( false === strpos( $url, 'http' ) ) {
		$url = '//' . $url;
	}

	return $url;
}

/**
 * Build distributor push menu dropdown HTML
 *
 * @since 0.8
 * @return void
 */
function menu_content() {
	global $post;

	if ( ! syndicatable() ) {
		return;
	}

	$unlinked              = (bool) get_post_meta( $post->ID, 'dt_unlinked', true );
	$original_blog_id      = get_post_meta( $post->ID, 'dt_original_blog_id', true );
	$original_post_id      = get_post_meta( $post->ID, 'dt_original_post_id', true );
	$original_post_deleted = get_post_meta( $post->ID, 'dt_original_post_deleted', true );

	if ( ! empty( $original_blog_id ) && ! empty( $original_post_id ) && ! $unlinked && is_multisite() ) {
		switch_to_blog( $original_blog_id );
		$post_url  = get_permalink( $original_post_id );
		$site_url  = home_url();
		$blog_name = get_bloginfo( 'name' );
		restore_current_blog();

		$post_type_object = get_post_type_object( $post->post_type );

		?>
		<div id="distributor-push-wrapper">
			<div class="inner">
				<p class="syndicated-notice">
					<?php /* translators: %s: post type name */ ?>

					<?php
					printf(
						/* translators: 1) Distributor post type singular name, 2) Source of content. */
						esc_html__( 'This %1$s was distributed from %2$s.', 'distributor' ),
						esc_html( strtolower( $post_type_object->labels->singular_name ) ),
						'<a href="' . esc_url( $site_url ) . '">' . esc_html( $blog_name ) . '</a>'
					);

					if ( $original_post_deleted ) {
						echo ' '; // Ensure whitespace between sentences.
						printf(
							/* translators: 1: post type name */
							esc_html__( 'However, the origin %1$s has been deleted.', 'distributor' ),
							esc_html( strtolower( $post_type_object->labels->singular_name ) )
						);
					} elseif ( ! empty( $post_url ) ) {
						?>
						<a href="<?php echo esc_url( $post_url ); ?>" target="_blank">
							<?php
							echo wp_kses_post(
								sprintf(
									/* translators: 1) Distributor post type singular name. */
									__( 'View the origin %1$s.', 'distributor' ),
									esc_html( strtolower( $post_type_object->labels->singular_name ) ),
								)
							);
							?>
						</a>
						<?php
					}
					?>
				</p>
			</div>
		</div>
		<?php
	} else {
		if ( function_exists( 'amp_is_request' ) && amp_is_request() && ! is_admin() ) {
			include DT_PLUGIN_PATH . 'templates/show-connections-amp.php';
			include DT_PLUGIN_PATH . 'templates/add-connection-amp.php';
		} else {
			include DT_PLUGIN_PATH . 'templates/show-connections.php';
			include DT_PLUGIN_PATH . 'templates/add-connection.php';
		}
		?>

		<div id="distributor-push-wrapper">
			<div class="inner">
				<div class="loader-item">
					<div class="loader-col-8">
						<div class="loader-row border">
							<div class="loader-col-12 big odd"></div>
							<div class="loader-col-12 big"></div>
						</div>
					</div>
					<div class="loader-col-4">
						<div class="loader-row">
							<div class="loader-col-12 odd bottom"></div>
							<div class="loader-col-12 big odd"></div>
						</div>
					</div>
				</div>
				<div class="loader-messages messages">
					<div class="dt-error">
						<?php esc_html_e( 'There was an issue loading connections.', 'distributor' ); ?>
						<ul class="details"></ul>
					</div>
				</div>
			</div>
		</div>

		<?php
	}
}
