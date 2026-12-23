<?php
/**
 * Subscription functionality
 *
 * @package  distributor
 */

namespace Distributor\Subscriptions;

use Distributor\ExternalConnection;
use Distributor\Utils;

/**
 * Setup actions and filters
 *
 * @since 1.0
 */
function setup() {
	add_action(
		'plugins_loaded',
		function () {
			add_action( 'init', __NAMESPACE__ . '\register_cpt' );
			add_action( 'wp_after_insert_post', __NAMESPACE__ . '\send_notifications', 99 );
			add_action( 'before_delete_post', __NAMESPACE__ . '\delete_subscriptions' );
		}
	);
}

/**
 * Create a subscription locally for a post.
 *
 * @param  int    $post_id Post ID.
 * @param  int    $remote_post_id Remote post ID.
 * @param  string $target_url Target URL.
 * @param  string $signature Auth signature.
 * @since  1.0
 * @return int|WP_Error
 */
function create_subscription( $post_id, $remote_post_id, $target_url, $signature ) {
	$subscription_id = wp_insert_post(
		array(
			'post_type'   => 'dt_subscription',
			'post_status' => 'publish',
			'post_title'  => 'Subscription ' . $post_id . ' ' . time(),
			'post_parent' => $post_id,
		)
	);

	update_post_meta( $subscription_id, 'dt_subscription_post_id', (int) $post_id );
	update_post_meta( $subscription_id, 'dt_subscription_signature', sanitize_text_field( $signature ) );
	update_post_meta( $subscription_id, 'dt_subscription_remote_post_id', (int) $remote_post_id );
	update_post_meta( $subscription_id, 'dt_subscription_target_url', esc_url_raw( $target_url ) );

	$subscriptions = get_post_meta( $post_id, 'dt_subscriptions', true );

	if ( empty( $subscriptions ) ) {
		$subscriptions = [];
	}

	/**
	 * We set the key as a hash like this so we can look it up easily for deletion later. We
	 * use the hash to conceal the signature in case an editor is exposed to the meta key
	 */
	$subscriptions[ md5( $signature ) ] = (int) $subscription_id;

	update_post_meta( $post_id, 'dt_subscriptions', $subscriptions );

	return $subscription_id;
}

/**
 * Generate random signature hash
 *
 * @since  1.0
 * @return string
 */
function generate_signature() {
	return wp_generate_password( 26, false, false );
}

/**
 * Create a remote subscription for a post. This is done by sending an HTTP request to the original
 * post's site
 *
 * @param ExternalConnection $connection External connection object.
 * @param int                $remote_post_id Remote post ID.
 * @param int                $post_id Post ID.
 * @since 1.0
 */
function create_remote_subscription( ExternalConnection $connection, $remote_post_id, $post_id ) {

	/**
	 * What is a signature? Why do we need it?
	 *
	 * For a post that is distributed, for each distributed post, we create a subscription (CPT) to keep track
	 * of the copy. Attached to each subscription is a unique signature. When a post is updated, we check for subscriptions.
	 * If subscriptions exist, we grab the signature for each subscription and send the update to the remote copy along
	 * with the signature. The signature is a pass code of sorts. The subscription signature must match the copied post's
	 * signature otherwise the update is not authorized.
	 *
	 * You might be wondering why we don't just use HTTP Basic Auth or OAuth since we've already set that up.
	 * That won't work for pulls. If I create an external connection and pull from that external connection, the
	 * remote post does not have auth credentials for my site (whereas with push it would).
	 */
	$signature = generate_signature();

	update_post_meta( $post_id, 'dt_subscription_signature', sanitize_text_field( $signature ) );

	$post_body = [
		'post_id'        => (int) $remote_post_id,
		'remote_post_id' => (int) $post_id,
		'target_url'     => untrailingslashit( home_url() ) . '/wp-json',
		'signature'      => $signature,
	];

	$url = untrailingslashit( $connection->base_url ) . '/' . $connection::$namespace . '/dt_subscription';

	wp_remote_post(
		$url,
		$connection->auth_handler->format_post_args(
			array(
				// phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout
				'timeout'  => 5,
				'blocking' => \Distributor\Utils\is_dt_debug(),
				'body'     => $post_body,
			)
		)
	);
}

/**
 * Delete a remote subscription by sending an HTTP request to the dt_subscription/delete endpoint
 *
 * @param ExternalConnection $connection External connection object.
 * @param  int                $remote_post_id Remote post ID.
 * @param  int                $post_id Post ID.
 * @since 1.0
 */
function delete_remote_subscription( ExternalConnection $connection, $remote_post_id, $post_id ) {
	$signature = get_post_meta( $post_id, 'dt_subscription_signature', true );

	$post_body = [
		'post_id'   => (int) $remote_post_id,
		'signature' => $signature,
	];

	wp_remote_request(
		untrailingslashit( $connection->base_url ) . '/' . $connection::$namespace . '/dt_subscription/delete',
		array(
			// phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout
			'timeout'  => 5,
			'method'   => 'DELETE',
			'blocking' => \Distributor\Utils\is_dt_debug(),
			'body'     => $post_body,
		)
	);

	delete_post_meta( $post_id, 'dt_subscription_signature' );
}

/**
 * Delete a local subscription for a post given a signature
 *
 * @param int    $post_id Post ID.
 * @param string $signature Auth signature.
 * @since 1.0
 */
function delete_subscription( $post_id, $signature ) {
	$subscriptions = get_post_meta( $post_id, 'dt_subscriptions', true );

	$subscription_id = $subscriptions[ md5( $signature ) ];

	unset( $subscriptions[ md5( $signature ) ] );

	wp_delete_post( $subscription_id, true );

	update_post_meta( $post_id, 'dt_subscriptions', $subscriptions );
}

/**
 * Delete subscriptions, both remotely and locally
 *
 * @param int $post_id Post ID.
 * @since 1.0
 */
function delete_subscriptions( $post_id ) {
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$original_source_id = get_post_meta( $post_id, 'dt_original_source_id', true );
	$original_post_id   = get_post_meta( $post_id, 'dt_original_post_id', true );
	$subscriptions      = get_post_meta( $post_id, 'dt_subscriptions', true );

	if ( ! empty( $original_source_id ) && ! empty( $original_post_id ) ) {
		// This case happens if a post is deleted that is subscribing to a remote post
		$connection = \Distributor\ExternalConnection::instantiate( $original_source_id );

		if ( ! is_wp_error( $connection ) ) {
			delete_remote_subscription( $connection, $original_post_id, $post_id );
		}
	} elseif ( ! empty( $subscriptions ) ) {
		// This case happens if a post is deleted that is being subscribed to
		foreach ( $subscriptions as $subscription_id ) {
			$signature      = get_post_meta( $subscription_id, 'dt_subscription_signature', true );
			$remote_post_id = get_post_meta( $subscription_id, 'dt_subscription_remote_post_id', true );
			$target_url     = get_post_meta( $subscription_id, 'dt_subscription_target_url', true );

			wp_delete_post( $subscription_id, true );

			if ( empty( $signature ) || empty( $remote_post_id ) || empty( $target_url ) ) {
				continue;
			}

			// We need to ensure any remote post is unlinked to this post
			send_to_subscription_target(
				$target_url,
				[
					// phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout
					'timeout'  => 5,
					'blocking' => \Distributor\Utils\is_dt_debug(),
					'headers'  => array(
						'X-Distributor-Version' => DT_VERSION,
					),
					'body'     => [
						'post_id'          => $remote_post_id,
						'signature'        => $signature,
						'original_deleted' => true,
					],
				]
			);
		}
	}
}

/**
 * Determine if a URL is the URL of a configured external connection.
 *
 * @since 2.4.0
 *
 * @param string $url URL to check.
 * @return bool
 */
function is_external_connection_url( $url ) {
	$urls = array( untrailingslashit( $url ), trailingslashit( $url ) );

	$connections = new \WP_Query(
		array(
			'post_type'              => 'dt_ext_connection',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => 20,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => 'dt_external_connection_url',
					'value'   => $urls,
					'compare' => 'IN',
				),
			),
		)
	);

	/*
	 * The database comparison follows the column's collation, which commonly
	 * ignores case and accents, so it can match a different host name. Only
	 * treat the URL as a connection's if it is an exact match.
	 */
	foreach ( $connections->posts as $connection_id ) {
		if ( in_array( get_post_meta( $connection_id, 'dt_external_connection_url', true ), $urls, true ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Send a request to a subscription's receive endpoint.
 *
 * @since 2.4.0
 *
 * @param string $target_url Subscription target URL.
 * @param array  $args       Request arguments.
 * @return array|\WP_Error The response or WP_Error on failure.
 */
function send_to_subscription_target( $target_url, $args ) {
	$url = untrailingslashit( $target_url ) . '/wp/v2/dt_subscription/receive';

	if ( is_external_connection_url( $target_url ) ) {
		return wp_remote_post( $url, $args );
	}

	return wp_safe_remote_post( $url, $args );
}

/**
 * Get the ID of the external connection a post was pushed to.
 *
 * Post IDs are only unique within a site, so the connection's URL needs to
 * match the subscription's target URL too.
 *
 * @since x.x.x
 *
 * @param int    $post_id        Post ID.
 * @param int    $remote_post_id Remote post ID.
 * @param string $target_url     Subscription target URL.
 * @return int External connection ID, 0 if the post was not pushed to a known connection.
 */
function get_pushed_connection_id( $post_id, $remote_post_id, $target_url ) {
	$connection_map = get_post_meta( $post_id, 'dt_connection_map', true );

	if ( empty( $connection_map['external'] ) || ! is_array( $connection_map['external'] ) ) {
		return 0;
	}

	foreach ( $connection_map['external'] as $connection_id => $remote_post ) {
		if ( empty( $remote_post['post_id'] ) || (int) $remote_post['post_id'] !== (int) $remote_post_id ) {
			continue;
		}

		$connection_url = get_post_meta( $connection_id, 'dt_external_connection_url', true );

		if ( ! empty( $connection_url ) && untrailingslashit( $connection_url ) === untrailingslashit( $target_url ) ) {
			return (int) $connection_id;
		}
	}

	return 0;
}

/**
 * Send notifications on post update to each subscription for that post
 *
 * @param  int|WP_Post $post Post ID or WP_Post, depending on which action the method is hooked to.
 * @since  1.0
 */
function send_notifications( $post ) {
	$post    = get_post( $post );
	$post_id = $post->ID;

	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$subscriptions = get_post_meta( $post_id, 'dt_subscriptions', true );

	if ( empty( $subscriptions ) ) {
		return;
	}

	$post = get_post( $post_id );

	$update_subscriptions = false;

	foreach ( $subscriptions as $subscription_key => $subscription_id ) {
		$signature      = get_post_meta( $subscription_id, 'dt_subscription_signature', true );
		$remote_post_id = get_post_meta( $subscription_id, 'dt_subscription_remote_post_id', true );
		$target_url     = get_post_meta( $subscription_id, 'dt_subscription_target_url', true );

		if ( empty( $signature ) || empty( $remote_post_id ) || empty( $target_url ) ) {
			continue;
		}

		$post_body = [
			'post_id'   => $remote_post_id,
			'signature' => $signature,
			'post_data' => [
				'title'                  => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
				'slug'                   => $post->post_name,
				'post_type'              => $post->post_type,
				'content'                => Utils\get_processed_content( $post->post_content ),
				'excerpt'                => $post->post_excerpt,
				'distributor_media'      => \Distributor\Utils\prepare_media( $post_id ),
				'distributor_terms'      => \Distributor\Utils\prepare_taxonomy_terms( $post_id, array( 'show_in_rest' => true ) ),
				'distributor_meta'       => \Distributor\Utils\prepare_meta( $post_id ),
				'distributor_extra_data' => \Distributor\Utils\prepare_extra_data( $post_id ),
			],
		];

		if ( \Distributor\Utils\is_using_gutenberg( $post ) ) {
			if ( \Distributor\Utils\dt_use_block_editor_for_post_type( $post->post_type ) ) {
				$post_body['post_data']['distributor_raw_content'] = $post->post_content;
			}
		}

		/**
		 * Filter the timeout used when calling `\Distributor\Subscriptions\send_notifications`
		 *
		 * @param int     $timeout The timeout to use for the remote post. Default `5`.
		 * @param WP_Post $post    The post object
		 *
		 * @return int The timeout to use for the remote post.
		 */
		$request_timeout = apply_filters( 'dt_subscription_post_timeout', 5, $post );

		/**
		 * Filter the arguments sent to the remote server during a subscription update.
		 *
		 * @since 1.3.0
		 *
		 * @param  array   $post_body The request body to send.
		 * @param  WP_Post $post      The WP_Post that is being pushed.
		 *
		 * @return array The request body to send.
		 */
		$post_body = apply_filters( 'dt_subscription_post_args', $post_body, $post );

		$post_arguments = [
			'timeout' => $request_timeout,
			'body'    => wp_json_encode( $post_body ),
			'headers' => [
				'Content-Type'          => 'application/json',
				'X-Distributor-Version' => DT_VERSION,
			],
		];

		$request = send_to_subscription_target( $target_url, $post_arguments );

		if ( ! is_wp_error( $request ) ) {
			$response_code = wp_remote_retrieve_response_code( $request );
			$headers       = wp_remote_retrieve_headers( $request );
			$connection_id = get_pushed_connection_id( $post_id, $remote_post_id, $target_url );
			$post_deleted  = 404 === $response_code && ! empty( $headers['X-Distributor-Post-Deleted'] );

			/*
			 * The signature is deleted along with the remote post, so the remote site rejects
			 * the request instead of reporting the deletion. It does the same for any invalid
			 * signature, so use the connection's credentials to check if the post still exists.
			 */
			if ( 403 === $response_code && $connection_id ) {
				$connection   = \Distributor\ExternalConnection::instantiate( $connection_id );
				$post_deleted = ! is_wp_error( $connection ) && $connection->is_remote_post_deleted( $remote_post_id, $post->post_type );
			}

			if ( $post_deleted ) {
				/**
				 * Post on receiving end has been deleted.
				 */
				unset( $subscriptions[ $subscription_key ] );

				$update_subscriptions = true;

				wp_delete_post( $subscription_id, true );

				// Allow the post to be distributed to the connection again.
				if ( $connection_id ) {
					$connection_map = get_post_meta( $post_id, 'dt_connection_map', true );
					unset( $connection_map['external'][ $connection_id ] );
					update_post_meta( $post_id, 'dt_connection_map', $connection_map );
				}
			}
		}
	}

	if ( $update_subscriptions ) {
		update_post_meta( $post_id, 'dt_subscriptions', $subscriptions );
	}
}

/**
 * Create subscription post type
 *
 * @since  1.0
 */
function register_cpt() {
	$args = array(
		'label'                 => esc_html__( 'Distributor Subscription', 'distributor' ),
		'public'                => \Distributor\Utils\is_dt_debug(),
		'query_var'             => false,
		'rewrite'               => false,
		'capability_type'       => 'post',
		'hierarchical'          => false,
		'supports'              => ( \Distributor\Utils\is_dt_debug() ) ? [ 'custom-fields' ] : [],
		'has_archive'           => false,
		'show_in_rest'          => true,
		'rest_controller_class' => 'Distributor\\API\\SubscriptionsController',
	);

	register_post_type( 'dt_subscription', $args );
}
