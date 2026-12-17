<?php
/**
 * REST routes used by the editor (Generate button and the AI Summary sidebar).
 *
 * POST /wp-json/tersora/v1/generate  { "post_id": 123 }
 * GET  /wp-json/tersora/v1/status?post_id=123
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the generate and status routes.
 */
class Rest {

	/** REST namespace. */
	const ROUTE_NAMESPACE = 'tersora/v1';

	/**
	 * Hooks.
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'can_generate' ),
				'args'                => array(
					'post_id' => array(
						'description' => __( 'ID of the post.', 'tersora' ),
						'type'        => 'integer',
						'minimum'     => 1,
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/progress',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'progress' ),
				'permission_callback' => array( $this, 'can_generate' ),
				'args'                => array(
					'post_id' => array(
						'description' => __( 'ID of the post.', 'tersora' ),
						'type'        => 'integer',
						'minimum'     => 1,
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/generate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'generate' ),
				'permission_callback' => array( $this, 'can_generate' ),
				'args'                => array(
					'post_id' => array(
						'description' => __( 'ID of the post to summarize.', 'tersora' ),
						'type'        => 'integer',
						'minimum'     => 1,
						'required'    => true,
					),
				),
			)
		);
	}

	/**
	 * Current summary state for the block editor sidebar.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function status( $request ) {
		$post = get_post( (int) $request['post_id'] );
		if ( ! $post ) {
			return new \WP_Error( 'ali_tldr_no_post', __( 'Post not found.', 'tersora' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response(
			array(
				'summary'  => (string) get_post_meta( $post->ID, '_ali_tldr_summary', true ),
				'status'   => Meta_Box::status_text( $post->ID ),
				'stale'    => Meta_Box::is_stale( $post ),
				'pending'  => Auto_Generate::is_pending( $post->ID ),
				'error'    => (string) get_post_meta( $post->ID, '_ali_tldr_error', true ),
				'ai_ready' => Settings::ai_available(),
			)
		);
	}

	/**
	 * What a running generation is doing right now, e.g. "Asking … for a
	 * summary…". The editor checks this while it waits for the summary.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function progress( $request ) {
		return rest_ensure_response(
			array( 'message' => Summarizer::get_progress( (int) $request['post_id'] ) )
		);
	}

	/**
	 * Only users who can edit this post may generate its summary.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function can_generate( $request ) {
		$post_id = (int) $request['post_id'];
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to edit the summary of this post.', 'tersora' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Generates and saves the summary.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function generate( $request ) {
		$post_id = (int) $request['post_id'];
		$summary = Summarizer::request( $post_id );

		if ( is_wp_error( $summary ) ) {
			return $summary;
		}

		return rest_ensure_response(
			array(
				'summary'      => $summary,
				'generated_at' => (string) get_post_meta( $post_id, '_ali_tldr_generated_at', true ),
				'status'       => Meta_Box::status_text( $post_id ),
				'note'         => Summarizer::length_note( get_post( $post_id ) ),
			)
		);
	}
}
