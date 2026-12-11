<?php
/**
 * Abilities API registration.
 *
 * Makes Tersora's features callable from PHP (wp_get_ability()), JavaScript,
 * the REST API (/wp-json/wp-abilities/v1/…) and AI agents via the MCP Adapter.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the "tersora" category and its abilities.
 */
class Abilities {

	/** Ability category slug. */
	const CATEGORY = 'tersora';

	/**
	 * Hooks. Does nothing on sites without the Abilities API.
	 */
	public function register_hooks() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the ability category.
	 */
	public function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Tersora', 'tersora' ),
				'description' => __( 'AI summaries (TL;DR) for posts.', 'tersora' ),
			)
		);
	}

	/**
	 * Registers the abilities.
	 */
	public function register_abilities() {
		$post_id_input = array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of the post.', 'tersora' ),
				),
			),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);

		wp_register_ability(
			'tersora/summarize-post',
			array(
				'label'               => __( 'Summarize post', 'tersora' ),
				'description'         => __( 'Generates a TL;DR summary of a post with the site\'s AI provider and saves it to the post, replacing any existing summary. Returns the summary text. Limited to one generation per post every 30 seconds.', 'tersora' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $post_id_input,
				'output_schema'       => array(
					'type'        => 'string',
					'description' => __( 'The saved summary (plain text; lines starting with "- " are bullet points).', 'tersora' ),
				),
				'execute_callback'    => array( $this, 'summarize_post' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'meta'                => array(
					'public'       => true,
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true, // Replaces the existing summary.
						'idempotent'  => false, // Each run is a new AI call with a new result.
					),
				),
			)
		);

		wp_register_ability(
			'tersora/get-summary',
			array(
				'label'               => __( 'Get post summary', 'tersora' ),
				'description'         => __( 'Returns the saved TL;DR summary of a post and its status, without calling AI.', 'tersora' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $post_id_input,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'summary'      => array(
							'type'        => 'string',
							'description' => __( 'The summary text (empty if none).', 'tersora' ),
						),
						'generated_at' => array(
							'type'        => 'string',
							'description' => __( 'When AI generated it (ISO 8601), empty if written by hand or missing.', 'tersora' ),
						),
						'hidden'       => array(
							'type'        => 'boolean',
							'description' => __( 'Whether the summary is hidden on the post.', 'tersora' ),
						),
						'stale'        => array(
							'type'        => 'boolean',
							'description' => __( 'Whether the post changed after the summary was generated.', 'tersora' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'get_summary' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'meta'                => array(
					'public'       => true,
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Permission: the current user can edit the post.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return bool
	 */
	public function can_edit_post( $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Execute: generate and save the summary.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return string|\WP_Error
	 */
	public function summarize_post( $input ) {
		return Summarizer::request( (int) $input['post_id'] );
	}

	/**
	 * Execute: read the saved summary.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_summary( $input ) {
		$post = get_post( (int) $input['post_id'] );
		if ( ! $post ) {
			return new \WP_Error( 'ali_tldr_no_post', __( 'Post not found.', 'tersora' ), array( 'status' => 404 ) );
		}
		return array(
			'summary'      => (string) get_post_meta( $post->ID, '_ali_tldr_summary', true ),
			'generated_at' => (string) get_post_meta( $post->ID, '_ali_tldr_generated_at', true ),
			'hidden'       => (bool) get_post_meta( $post->ID, '_ali_tldr_hidden', true ),
			'stale'        => Meta_Box::is_stale( $post ),
		);
	}
}
