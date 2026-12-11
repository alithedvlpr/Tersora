<?php
/**
 * Auto-generate a summary when a post is published and, depending on the
 * setting, regenerate it when the text of a published post changes:
 * - off:            never.
 * - publish:        when a published post has no summary yet.
 * - publish_update: also when a published post's text changed since its
 *                   (unedited) AI summary was made.
 *
 * The AI call never runs inside the save request. Saving only schedules a
 * background job (WP-Cron, or Action Scheduler when a plugin provides it).
 *
 * A summary the author wrote or edited by hand is never replaced.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules and runs background generation.
 */
class Auto_Generate {

	/** Background job hook. */
	const EVENT = 'ali_tldr_generate_event';

	/** Action Scheduler group. */
	const GROUP = 'tersora';

	/**
	 * Hooks.
	 */
	public function register_hooks() {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( self::EVENT, array( $this, 'run' ) );
	}

	/**
	 * Schedules generation when a post is published or a published post is
	 * updated, if it needs a (new) summary for the chosen mode.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status (unused: first publish and updates are treated alike).
	 * @param \WP_Post $post       Post.
	 */
	public function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( 'off' === self::mode() || ! ali_tldr_is_enabled_post_type( $post->post_type ) ) {
			return;
		}
		if ( self::needs_summary( $post ) ) {
			self::schedule( $post->ID );
		}
	}

	/**
	 * The auto-generate setting: off, publish or publish_update.
	 *
	 * @return string
	 */
	public static function mode() {
		$settings = ali_tldr_get_settings();
		return (string) $settings['auto_generate'];
	}

	/**
	 * Whether automatic generation should (re)write this post's summary:
	 * - there is no summary yet, or
	 * - (publish_update only) the summary is exactly what AI generated (not
	 *   edited by hand) and the post's text has changed since then.
	 * Never when auto-generate is off or the summary is hidden.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function needs_summary( $post ) {
		$mode = self::mode();
		if ( 'off' === $mode || get_post_meta( $post->ID, '_ali_tldr_hidden', true ) ) {
			return false;
		}
		$summary = (string) get_post_meta( $post->ID, '_ali_tldr_summary', true );
		if ( '' === trim( $summary ) ) {
			return true;
		}
		if ( 'publish_update' !== $mode ) {
			return false;
		}
		// Fingerprint of the summary as AI wrote it. Missing or different means
		// the author wrote or edited it: leave it alone.
		$ai_hash = (string) get_post_meta( $post->ID, '_ali_tldr_ai_hash', true );
		if ( '' === $ai_hash || md5( $summary ) !== $ai_hash ) {
			return false;
		}
		return Meta_Box::is_stale( $post );
	}

	/**
	 * Queues one background generation for a post (never twice).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function schedule( $post_id ) {
		if ( self::is_scheduled( $post_id ) ) {
			return;
		}
		$args = array( (int) $post_id );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::EVENT, $args, self::GROUP );
		} else {
			wp_schedule_single_event( time(), self::EVENT, $args );
		}
	}

	/**
	 * Whether a background generation is waiting for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_scheduled( $post_id ) {
		$args = array( (int) $post_id );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::EVENT, $args, self::GROUP ) ) {
			return true;
		}
		return false !== wp_next_scheduled( self::EVENT, $args );
	}

	/**
	 * Whether a background generation is waiting or running for a post.
	 * WP-Cron removes a job from the schedule before running it, so a running
	 * job is tracked with a short-lived transient.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_pending( $post_id ) {
		return self::is_scheduled( $post_id ) || (bool) get_transient( self::running_key( $post_id ) );
	}

	/**
	 * Transient name that marks a running job.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function running_key( $post_id ) {
		return 'ali_tldr_running_' . (int) $post_id;
	}

	/**
	 * Runs in the background: generates the summary, or stores why it failed
	 * so the editor can show it in the AI Summary box.
	 *
	 * @param int $post_id Post ID.
	 */
	public function run( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		// Check again: the author may have edited the summary, hidden it,
		// unpublished the post or turned auto-generate off since this was scheduled.
		if ( ! $post || 'publish' !== $post->post_status || ! self::needs_summary( $post ) ) {
			return;
		}

		// Expires on its own if the request dies mid-call.
		set_transient( self::running_key( $post_id ), 1, 2 * MINUTE_IN_SECONDS );
		$result = Summarizer::generate( $post_id );
		delete_transient( self::running_key( $post_id ) );

		if ( is_wp_error( $result ) ) {
			if ( 0 !== strpos( (string) $result->get_error_code(), 'ali_tldr_' ) ) {
				$result = Summarizer::provider_error( $result );
			}
			update_post_meta( $post_id, '_ali_tldr_error', wp_slash( $result->get_error_message() ) );
		}
	}
}
