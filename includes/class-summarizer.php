<?php
/**
 * Generates summaries with the WordPress AI Client.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the prompt, calls the AI Client and stores the result in post meta.
 */
class Summarizer {

	/** Maximum characters of post text sent to the AI (controls cost). */
	const MAX_CHARS = 12000;

	/** Output token cap for the one retry after an answer was cut off. */
	const RETRY_MAX_TOKENS = 8192;

	/** Minimum characters of post text worth summarizing. */
	const MIN_CHARS = 300;

	/** Option holding the model that wrote the last summary; tried first next time. */
	const FALLBACK_MODEL_OPTION = 'ali_tldr_fallback_model';

	/** Option holding models to skip for a while (busy, out of quota, retired). */
	const SKIP_MODELS_OPTION = 'ali_tldr_model_skips';

	/** Most other models to try after the first one failed. */
	const MAX_MODEL_RETRIES = 4;

	/** How long to skip a model that was busy or out of quota (seconds). */
	const SKIP_BUSY = 15 * MINUTE_IN_SECONDS;

	/** How long to skip a model the provider says is gone (seconds). */
	const SKIP_RETIRED = 30 * DAY_IN_SECONDS;

	/**
	 * Most seconds one generation may take in all, including trying other
	 * models. Web servers often end requests after 60 seconds.
	 */
	const TIME_BUDGET = 50;

	/** Most seconds to wait for one model's answer. */
	const MODEL_TIMEOUT = 25;

	/** Fewest seconds worth starting another request with. */
	const MIN_TIMEOUT = 8;

	/**
	 * When the current generation must stop trying (Unix time), or 0.
	 *
	 * @var float
	 */
	private static $deadline = 0.0;

	/** Seconds between requested generations for the same post. */
	const RATE_LIMIT = 30;

	/**
	 * Target summary size in words for each length setting. A summary is also
	 * kept to about a third of the post, so short posts get a shorter summary.
	 */
	const LENGTH_WORDS = array(
		'short'  => 30,
		'medium' => 60,
		'long'   => 100,
	);

	/**
	 * True while post content is being rendered for summarizing, so Tersora's
	 * own output (shortcode, block, content filter) can skip itself and the
	 * old summary is never fed back into the prompt.
	 *
	 * @var bool
	 */
	private static $preparing = false;

	/**
	 * Whether post content is currently being rendered for summarizing.
	 *
	 * @return bool
	 */
	public static function is_preparing() {
		return self::$preparing;
	}

	/**
	 * Generates a summary on behalf of a person (editor button, Abilities API):
	 * rate-limited per post, and long provider errors are shortened.
	 * Callers must check the edit_post capability first.
	 *
	 * @param int $post_id Post ID.
	 * @return string|\WP_Error The summary, or an error.
	 */
	public static function request( $post_id ) {
		$post_id = (int) $post_id;
		$lock    = 'ali_tldr_lock_' . $post_id;

		// Simple rate limit: one generation per post per RATE_LIMIT seconds.
		$locked_until = (int) get_transient( $lock );
		if ( $locked_until > time() ) {
			return new \WP_Error(
				'ali_tldr_rate_limited',
				sprintf(
					/* translators: %d: number of seconds. */
					_n( 'Please wait %d second before generating again.', 'Please wait %d seconds before generating again.', $locked_until - time(), 'tersora' ),
					$locked_until - time()
				),
				array( 'status' => 429 )
			);
		}
		set_transient( $lock, time() + self::RATE_LIMIT, self::RATE_LIMIT );

		$summary = self::generate( $post_id );

		if ( is_wp_error( $summary ) ) {
			// Our own checks (too short, no provider…) made no AI call, so don't
			// make the user wait before trying again.
			if ( in_array( $summary->get_error_code(), array( 'ali_tldr_no_post', 'ali_tldr_post_type', 'ali_tldr_too_short', 'ali_tldr_no_ai' ), true ) ) {
				delete_transient( $lock );
			}
			return self::provider_error( $summary );
		}

		return $summary;
	}

	/**
	 * Turns an AI provider error into a message people understand, followed
	 * by the first line of the provider's own message for details.
	 * Our own errors (codes starting with ali_tldr_) are returned as they are.
	 *
	 * @param \WP_Error $error Error from the AI Client.
	 * @return \WP_Error
	 */
	public static function provider_error( $error ) {
		if ( 0 === strpos( (string) $error->get_error_code(), 'ali_tldr_' ) ) {
			return $error;
		}
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 0;
		$message = strtolower( $error->get_error_message() );

		if ( self::is_model_unavailable( $error ) ) {
			$text = __( 'The AI model is no longer available from the provider.', 'tersora' );
		} elseif ( self::is_network_error( $error ) ) {
			$text = __( 'The AI provider did not answer in time (it may be very busy) or could not be reached. Please try again in a few minutes.', 'tersora' );
		} elseif ( self::is_busy( $error ) ) {
			$text = __( 'The AI model is busy right now (high demand at the provider). Please try again in a few minutes.', 'tersora' );
		} elseif ( 429 === $status ) {
			$text = __( 'The AI provider’s usage limit was reached: too many requests in a short time, or no quota or credit left. Wait a minute and try again, or check your plan and billing with the provider.', 'tersora' );
		} elseif ( 402 === $status || preg_match( '/billing|credit balance|insufficient.?funds|payment/', $message ) ) {
			$text = __( 'The AI provider account has no credit or billing set up. Check your plan with the provider.', 'tersora' );
		} elseif ( 401 === $status || ( in_array( $status, array( 400, 403 ), true ) && preg_match( '/api.?key|unauthori|authenticat|permission|credential/', $message ) ) ) {
			$text = __( 'The AI provider did not accept the API key. Check it under Settings → Connectors.', 'tersora' );
		} elseif ( $status >= 500 ) {
			$text = __( 'The AI provider had a temporary problem. Please try again in a few minutes.', 'tersora' );
		} else {
			$text = __( 'The AI provider returned an error.', 'tersora' );
		}

		return new \WP_Error(
			'ali_tldr_provider_error',
			trim( $text . ' ' . self::error_details( $error ) ),
			array(
				'status'        => $status ? $status : 502,
				'provider_code' => $error->get_error_code(),
			)
		);
	}

	/**
	 * "Details: …" with the first line of the provider's message (shortened).
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	private static function error_details( $error ) {
		$lines  = preg_split( '/\R/', trim( $error->get_error_message() ) );
		$detail = wp_html_excerpt( (string) $lines[0], 200, '…' );
		if ( '' === $detail ) {
			return '';
		}
		/* translators: %s: error message from the AI provider. */
		return sprintf( __( 'Details: %s', 'tersora' ), $detail );
	}

	/**
	 * Explains when a short post got a shorter summary than the setting asks
	 * for (a summary is kept to about a third of the post).
	 *
	 * @param \WP_Post $post Post.
	 * @return string Empty when the chosen length was used.
	 */
	public static function length_note( $post ) {
		$settings = ali_tldr_get_settings();
		$text     = self::prepare_text( $post );
		$used     = self::effective_length( $settings['length'], $text );
		if ( $used === $settings['length'] || ! isset( self::LENGTH_WORDS[ $settings['length'] ] ) ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number of words in the post, 2: words in the summary, 3: words set in the settings, 4: words a post needs for that. */
			__( 'This post has about %1$d words, so the summary was kept to about %2$d words instead of %3$d (a summary is at most about a third of the post). Posts of about %4$d words or more get the length from the settings.', 'tersora' ),
			self::word_count( $text ),
			self::LENGTH_WORDS[ $used ],
			self::LENGTH_WORDS[ $settings['length'] ],
			3 * self::LENGTH_WORDS[ $settings['length'] ]
		);
	}

	/**
	 * Generates a summary for a post and saves it to post meta.
	 * No capability check or rate limit: see request() for that.
	 *
	 * @param int $post_id Post ID.
	 * @return string|\WP_Error The summary, or an error.
	 */
	public static function generate( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'ali_tldr_no_post', __( 'Post not found.', 'tersora' ), array( 'status' => 404 ) );
		}

		$settings = ali_tldr_get_settings();
		if ( ! ali_tldr_is_enabled_post_type( $post->post_type ) ) {
			return new \WP_Error( 'ali_tldr_post_type', __( 'Summaries are not enabled for this post type.', 'tersora' ), array( 'status' => 400 ) );
		}

		$text = self::prepare_text( $post );
		if ( mb_strlen( $text ) < self::MIN_CHARS ) {
			return new \WP_Error(
				'ali_tldr_too_short',
				sprintf(
					/* translators: %d: minimum number of characters. */
					__( 'This post is too short to summarize. Save at least %d characters of text first.', 'tersora' ),
					self::MIN_CHARS
				),
				array( 'status' => 400 )
			);
		}

		self::progress( $post->ID, __( 'Preparing the post text…', 'tersora' ) );

		// A long summary of a short post would be as long as the post itself.
		$settings['length'] = self::effective_length( $settings['length'], $text );

		/**
		 * Filters the preferred AI models, best first, e.g. array( 'gemini-4-carbon' ).
		 *
		 * Empty by default: then small, fast models are tried first. Preferences
		 * that don't match an available model are ignored, so this never breaks
		 * generation. If a preferred model fails, the others are still tried.
		 *
		 * @param string[] $models Model IDs.
		 */
		$models = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'ali_tldr_model_preferences', array() ) ) ) );

		// This check makes no API call. It is also false when a site owner
		// blocks AI with the wp_ai_client_prevent_prompt filter.
		if ( true !== self::builder( $text, $settings, $models, self::max_tokens( $settings['length'] ) )->is_supported_for_text_generation() ) {
			self::progress( $post->ID, '' );
			return new \WP_Error(
				'ali_tldr_no_ai',
				__( 'AI text generation is not available. Connect a provider under Settings → Connectors, or check whether AI is disabled on this site.', 'tersora' ),
				array( 'status' => 503 )
			);
		}

		$result = self::generate_with_models( $post->ID, $text, $settings, $models );
		if ( is_wp_error( $result ) ) {
			self::progress( $post->ID, '' );
			return $result;
		}

		$summary = self::clean_output( self::result_text( $result ), wp_strip_all_tags( get_the_title( $post ) ) );
		if ( '' === $summary ) {
			self::progress( $post->ID, '' );
			return new \WP_Error( 'ali_tldr_empty', __( 'The AI provider returned an empty summary. Please try again.', 'tersora' ), array( 'status' => 502 ) );
		}

		// update_post_meta() unslashes its value, so slash it first to keep backslashes.
		update_post_meta( $post->ID, '_ali_tldr_summary', wp_slash( $summary ) );
		update_post_meta( $post->ID, '_ali_tldr_generated_at', gmdate( 'c' ) );
		update_post_meta( $post->ID, '_ali_tldr_content_hash', md5( $text ) );
		update_post_meta( $post->ID, '_ali_tldr_ai_hash', md5( $summary ) ); // Tells later edits by hand apart from AI output.
		delete_post_meta( $post->ID, '_ali_tldr_error' );
		self::progress( $post->ID, '' );

		/**
		 * Fires after a summary has been generated and saved.
		 *
		 * @param int    $post_id Post ID.
		 * @param string $summary The summary.
		 */
		do_action( 'ali_tldr_summary_generated', $post->ID, $summary );

		return $summary;
	}

	/**
	 * Builds the AI request for a post's text.
	 *
	 * @param string   $text     Title and text of the post.
	 * @param array    $settings Plugin settings.
	 * @param string[] $models     Preferred model IDs, best first. Empty lets the provider choose.
	 * @param int      $max_tokens Output token cap.
	 * @return \WP_AI_Client_Prompt_Builder
	 */
	private static function builder( $text, $settings, $models, $max_tokens ) {
		$builder = wp_ai_client_prompt( $text );
		if ( $models ) {
			$builder = $builder->using_model_preference( ...$models );
		}
		$timeout = self::request_timeout();
		if ( $timeout && class_exists( '\\WordPress\\AiClient\\Providers\\Http\\DTO\\RequestOptions' ) ) {
			$options = new \WordPress\AiClient\Providers\Http\DTO\RequestOptions();
			$options->setTimeout( (float) $timeout );
			$builder = $builder->using_request_options( $options );
		}
		return $builder
			->using_system_instruction( self::system_instruction( $settings ) )
			->using_temperature( 0.3 )
			->using_max_tokens( $max_tokens );
	}

	/**
	 * Seconds to wait for the next answer: up to MODEL_TIMEOUT, less when the
	 * time budget is nearly used up. 0 when no generation is running.
	 *
	 * @return int
	 */
	private static function request_timeout() {
		if ( ! self::$deadline ) {
			return 0;
		}
		return (int) max( 1, min( self::MODEL_TIMEOUT, floor( self::$deadline - microtime( true ) ) ) );
	}

	/**
	 * Whether there is enough time left to ask another model.
	 *
	 * @return bool
	 */
	private static function has_time_left() {
		return ! self::$deadline || self::$deadline - microtime( true ) >= self::MIN_TIMEOUT;
	}

	/**
	 * Makes sure an answer was not cut off by the token cap. "Thinking" models
	 * (e.g. Gemini Flash) spend part of the cap on hidden reasoning, so a
	 * cut-off answer is asked for once more with a much higher cap. Never
	 * returns a cut-off answer: that would be saved as a broken summary.
	 *
	 * @param int      $post_id  Post ID (for progress messages).
	 * @param mixed    $result   Result of generate_text_result().
	 * @param string   $text     Title and text of the post.
	 * @param array    $settings Plugin settings.
	 * @param string[] $models   Model IDs used for the request.
	 * @param string   $model_id Model name for messages; empty if unknown.
	 * @return object|\WP_Error
	 */
	private static function complete_answer( $post_id, $result, $text, $settings, $models, $model_id ) {
		if ( self::is_filtered( $result ) ) {
			return new \WP_Error(
				'ali_tldr_filtered',
				__( 'The AI provider declined to summarize this post (its safety filter blocked the answer). You can write the summary yourself.', 'tersora' ),
				array( 'status' => 422 )
			);
		}
		if ( ! self::is_cut_off( $result ) ) {
			return $result;
		}
		if ( ! self::has_time_left() ) {
			return self::cut_off_error();
		}
		if ( '' !== $model_id ) {
			/* translators: %s: AI model name. */
			$message = sprintf( __( 'The answer from %s was cut off. Asking again with more room…', 'tersora' ), $model_id );
		} else {
			$message = __( 'The answer was cut off. Asking again with more room…', 'tersora' );
		}
		self::progress( $post_id, $message );
		$result = self::builder( $text, $settings, $models, self::RETRY_MAX_TOKENS )->generate_text_result();
		return self::is_cut_off( $result ) ? self::cut_off_error() : $result;
	}

	/**
	 * Error for an answer that stopped before the summary was finished.
	 *
	 * @return \WP_Error
	 */
	private static function cut_off_error() {
		return new \WP_Error(
			'ali_tldr_cut_off',
			__( 'The AI model stopped before the summary was finished. Please try again.', 'tersora' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Whether the provider's safety filter stopped the answer.
	 *
	 * @param mixed $result Result of generate_text_result().
	 * @return bool
	 */
	private static function is_filtered( $result ) {
		if ( is_wp_error( $result ) || ! is_object( $result ) || ! method_exists( $result, 'getCandidates' ) ) {
			return false;
		}
		$candidates = $result->getCandidates();
		return ! empty( $candidates ) && $candidates[0]->getFinishReason()->isContentFilter();
	}

	/**
	 * Whether the answer stopped because it reached the token cap.
	 *
	 * @param mixed $result Result of generate_text_result().
	 * @return bool
	 */
	private static function is_cut_off( $result ) {
		// Core reports an answer that used up the cap with no text at all as an error.
		if ( is_wp_error( $result ) && '_token_limit_reached' === substr( (string) $result->get_error_code(), -20 ) ) {
			return true;
		}
		if ( is_wp_error( $result ) || ! is_object( $result ) || ! method_exists( $result, 'getCandidates' ) ) {
			return false;
		}
		$candidates = $result->getCandidates();
		return ! empty( $candidates ) && $candidates[0]->getFinishReason()->isLength();
	}

	/**
	 * Whether a failed request means the chosen model is gone or unknown,
	 * for example "404 Not Found" or "model is no longer available".
	 *
	 * @param mixed $result Result of generate_text_result().
	 * @return bool
	 */
	public static function is_model_unavailable( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		$data   = $result->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		if ( 404 === $status ) {
			return true;
		}
		$message = strtolower( $result->get_error_message() );
		return in_array( $status, array( 400, 403, 410 ), true )
			&& false !== strpos( $message, 'model' )
			&& 1 === preg_match( '/no longer available|not found|not available|not supported|does not exist|deprecated|retired|decommissioned/', $message );
	}

	/**
	 * Asks the AI for the summary, trying the connected provider's models one
	 * by one until one works:
	 * 1. models from the ali_tldr_model_preferences filter,
	 * 2. the model that wrote the last summary,
	 * 3. the provider's other models, small, fast and cheap ones first
	 *    (a short summary needs no large model).
	 * Models that were busy or out of quota in the last 15 minutes, or that the
	 * provider said are gone, are skipped. Stops at the first error that another
	 * model can't fix (e.g. a wrong API key).
	 *
	 * @param int      $post_id  Post ID (for progress messages).
	 * @param string   $text     Title and text of the post.
	 * @param array    $settings Plugin settings.
	 * @param string[] $prefs    Preferred model IDs from the filter.
	 * @return object|\WP_Error Result from the first model that works, or an error.
	 */
	private static function generate_with_models( $post_id, $text, $settings, $prefs ) {
		$queue          = self::models_to_try( $prefs );
		$cap            = self::max_tokens( $settings['length'] );
		self::$deadline = microtime( true ) + self::TIME_BUDGET;
		$result         = self::try_models( $post_id, $text, $settings, $prefs, $queue, $cap );
		self::$deadline = 0.0;
		return $result;
	}

	/**
	 * The loop of generate_with_models().
	 *
	 * @param int      $post_id  Post ID (for progress messages).
	 * @param string   $text     Title and text of the post.
	 * @param array    $settings Plugin settings.
	 * @param string[] $prefs    Preferred model IDs from the filter.
	 * @param string[] $queue    Models to try, best first.
	 * @param int      $cap      Output token cap.
	 * @return object|\WP_Error
	 */
	private static function try_models( $post_id, $text, $settings, $prefs, $queue, $cap ) {

		// The model list is unknown (older AI Client): let the provider pick.
		if ( ! $queue ) {
			self::progress( $post_id, __( 'Asking the AI provider for a summary…', 'tersora' ) );
			$result = self::builder( $text, $settings, $prefs, $cap )->generate_text_result();
			$result = self::complete_answer( $post_id, $result, $text, $settings, $prefs, '' );
			return is_wp_error( $result ) ? self::provider_error( $result ) : $result;
		}

		$queue  = array_slice( $queue, 0, 1 + self::MAX_MODEL_RETRIES );
		$failed = array();
		foreach ( $queue as $i => $model_id ) {
			if ( 0 === $i ) {
				/* translators: %s: AI model name. */
				self::progress( $post_id, sprintf( __( 'Asking %s for a summary…', 'tersora' ), $model_id ) );
			}
			$result = self::builder( $text, $settings, array( $model_id ), $cap )->generate_text_result();
			$result = self::complete_answer( $post_id, $result, $text, $settings, array( $model_id ), $model_id );

			if ( ! is_wp_error( $result ) ) {
				if ( get_option( self::FALLBACK_MODEL_OPTION ) !== $model_id ) {
					update_option( self::FALLBACK_MODEL_OPTION, $model_id, false );
				}
				return $result;
			}

			$reason = self::retry_reason( $result );
			if ( '' === $reason ) {
				return self::provider_error( $result ); // E.g. a wrong API key: other models won't help.
			}
			self::skip_model( $model_id, 'retired' === $reason ? self::SKIP_RETIRED : self::SKIP_BUSY );
			if ( get_option( self::FALLBACK_MODEL_OPTION ) === $model_id ) {
				delete_option( self::FALLBACK_MODEL_OPTION );
			}
			$failed[] = $result;

			if ( ! isset( $queue[ $i + 1 ] ) || ! self::has_time_left() ) {
				break;
			}
			self::progress( $post_id, self::retry_message( $reason, $model_id, $queue[ $i + 1 ] ) );
		}

		$last = end( $failed );
		if ( count( $failed ) < 2 ) {
			return self::provider_error( $last );
		}
		$friendly = self::provider_error( $last );
		return new \WP_Error(
			'ali_tldr_provider_error',
			sprintf(
				/* translators: 1: number of AI models, 2: details of the last error. */
				__( 'Tried %1$d AI models, but none could write the summary: they were busy, too slow, over their usage limit or no longer available. Please try again in a few minutes. %2$s', 'tersora' ),
				count( $failed ),
				self::error_details( $last )
			),
			$friendly->get_error_data()
		);
	}

	/**
	 * The models to try, best first, without models that are skipped for now.
	 * Empty when the AI Client can't list models.
	 *
	 * @param string[] $prefs Preferred model IDs from the filter.
	 * @return string[]
	 */
	private static function models_to_try( $prefs ) {
		$available = self::text_model_ids();
		if ( ! $available ) {
			return array();
		}
		$order = array_merge(
			array_values( array_intersect( $prefs, $available ) ),
			array( (string) get_option( self::FALLBACK_MODEL_OPTION, '' ) ),
			self::cheapest_first( $available )
		);
		$order = array_values( array_unique( array_filter( $order ) ) );
		$order = array_values( array_intersect( $order, $available ) );

		$skips  = self::skipped_models();
		$usable = array_values(
			array_filter(
				$order,
				static function ( $id ) use ( $skips ) {
					return ! isset( $skips[ $id ] );
				}
			)
		);
		// If every model is skipped, try them anyway: the provider may have recovered.
		return $usable ? $usable : $order;
	}

	/**
	 * Models to skip for now: model ID => time until which to skip it.
	 *
	 * @return array<string,int>
	 */
	public static function skipped_models() {
		$skips = get_option( self::SKIP_MODELS_OPTION, array() );
		$now   = time();
		return array_filter(
			is_array( $skips ) ? $skips : array(),
			static function ( $until ) use ( $now ) {
				return (int) $until > $now;
			}
		);
	}

	/**
	 * Skips a model for a while.
	 *
	 * @param string $model_id Model ID.
	 * @param int    $seconds  How long.
	 */
	private static function skip_model( $model_id, $seconds ) {
		$skips              = self::skipped_models();
		$skips[ $model_id ] = time() + (int) $seconds;
		update_option( self::SKIP_MODELS_OPTION, $skips, false );
	}

	/**
	 * Why another model might work after this error: 'retired', 'slow',
	 * 'busy' or 'quota'. Empty when trying another model won't help.
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	public static function retry_reason( $error ) {
		if ( self::is_model_unavailable( $error ) ) {
			return 'retired';
		}
		if ( self::is_network_error( $error ) ) {
			return 'slow';
		}
		if ( self::is_busy( $error ) || 'ali_tldr_cut_off' === $error->get_error_code() ) {
			return 'busy';
		}
		if ( self::is_quota_error( $error ) ) {
			return 'quota';
		}
		return '';
	}

	/**
	 * Progress message shown while moving on to the next model.
	 *
	 * @param string $reason 'retired', 'slow', 'busy' or 'quota'.
	 * @param string $failed Model that failed.
	 * @param string $next   Model tried next.
	 * @return string
	 */
	private static function retry_message( $reason, $failed, $next ) {
		if ( 'retired' === $reason ) {
			/* translators: 1: AI model that failed, 2: AI model tried next. */
			return sprintf( __( '%1$s is no longer available. Trying %2$s…', 'tersora' ), $failed, $next );
		}
		if ( 'slow' === $reason ) {
			/* translators: 1: AI model that failed, 2: AI model tried next. */
			return sprintf( __( '%1$s did not answer in time. Trying %2$s…', 'tersora' ), $failed, $next );
		}
		if ( 'quota' === $reason ) {
			/* translators: 1: AI model that failed, 2: AI model tried next. */
			return sprintf( __( '%1$s has reached its usage limit. Trying %2$s…', 'tersora' ), $failed, $next );
		}
		/* translators: 1: AI model that failed, 2: AI model tried next. */
		return sprintf( __( '%1$s is busy right now. Trying %2$s…', 'tersora' ), $failed, $next );
	}

	/**
	 * Saves a progress message for the editor ("Asking … for a summary…").
	 * The editor reads it every second or two while it waits. Empty clears it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $message Message.
	 */
	public static function progress( $post_id, $message ) {
		$key = 'ali_tldr_progress_' . (int) $post_id;
		if ( '' === $message ) {
			delete_transient( $key );
			return;
		}
		set_transient( $key, $message, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * The current progress message for a post, if a generation is running.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function get_progress( $post_id ) {
		return (string) get_transient( 'ali_tldr_progress_' . (int) $post_id );
	}

	/**
	 * Whether the model is overloaded for now (HTTP 503, or 529 "overloaded").
	 *
	 * @param mixed $result Result of generate_text_result().
	 * @return bool
	 */
	public static function is_busy( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		$data = $result->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) && in_array( (int) $data['status'], array( 503, 529 ), true );
	}

	/**
	 * Whether the request got no answer: timed out or could not connect.
	 * Core reports these with status 503 and a code ending in _network_error.
	 *
	 * @param mixed $result Result of generate_text_result().
	 * @return bool
	 */
	public static function is_network_error( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		$code = (string) $result->get_error_code();
		return '_network_error' === substr( $code, -14 ) || 'http_request_failed' === $code
			|| 1 === preg_match( '/timed? ?out|curl error|could not resolve/i', $result->get_error_message() );
	}

	/**
	 * Whether a failed request hit a quota or rate limit (HTTP 429).
	 *
	 * @param mixed $result Result of generate_text_result().
	 * @return bool
	 */
	public static function is_quota_error( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		$data = $result->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) && 429 === (int) $data['status'];
	}

	/**
	 * Orders model IDs so small, fast, cheap models come first ("lite", "mini",
	 * "haiku", then "flash") and large ones last.
	 * A summary needs no large model, and cheap models usually have the most
	 * quota (free tiers often have none for large models). Models made for
	 * images, music, speech and the like come after all others. Otherwise
	 * keeps the provider's order.
	 *
	 * @param string[] $ids Model IDs.
	 * @return string[]
	 */
	public static function cheapest_first( $ids ) {
		$rank  = static function ( $id ) {
			$id = strtolower( $id );
			if ( preg_match( '/image|imagen|banana|lyria|music|veo|video|tts|speech|audio|transcribe|whisper|embed|robotics|computer-use|deep-research|antigravity|customtools|realtime|live/', $id ) ) {
				return 4; // Built for something else than writing text.
			}
			if ( preg_match( '/(^|[^a-z])(lite|mini|nano|haiku|small)([^a-z]|$)/', $id ) ) {
				return 0; // Smallest and fastest.
			}
			if ( preg_match( '/(^|[^a-z])(flash|fast|turbo)([^a-z]|$)/', $id ) ) {
				return 1;
			}
			if ( preg_match( '/(^|[^a-z])(pro|opus|ultra|large)([^a-z]|$)/', $id ) ) {
				return 3;
			}
			return 2;
		};
		$keyed = array();
		foreach ( array_values( $ids ) as $i => $id ) {
			$keyed[] = array( $rank( $id ), $i, $id );
		}
		sort( $keyed ); // By rank, then original position.
		return array_column( $keyed, 2 );
	}

	/**
	 * IDs of the text-generation models the connected providers offer, in the
	 * order core considers them.
	 *
	 * @return string[]
	 */
	private static function text_model_ids() {
		if ( ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			return array();
		}
		$ids = array();
		try {
			$requirements = new \WordPress\AiClient\Providers\Models\DTO\ModelRequirements(
				array( \WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration() ),
				array()
			);
			foreach ( \WordPress\AiClient\AiClient::defaultRegistry()->findModelsMetadataForSupport( $requirements ) as $provider_models ) {
				foreach ( $provider_models->getModels() as $metadata ) {
					$ids[] = (string) $metadata->getId();
				}
			}
		} catch ( \Throwable $e ) {
			return array();
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}


	/**
	 * Joins all text of the first answer. Some providers (e.g. Gemini) send one
	 * answer in several pieces; core's generate_text() returns only the first
	 * piece, which can cut a summary off after a word or two.
	 *
	 * @param object $result \WordPress\AiClient\Results\DTO\GenerativeAiResult.
	 * @return string
	 */
	public static function result_text( $result ) {
		$candidates = $result->getCandidates();
		if ( empty( $candidates ) ) {
			return '';
		}
		$text = '';
		foreach ( $candidates[0]->getMessage()->getParts() as $part ) {
			// Skip the model's "thinking" output; keep only the answer itself.
			if ( $part->getChannel()->isContent() && null !== $part->getText() ) {
				$text .= $part->getText();
			}
		}
		return $text;
	}

	/**
	 * Fingerprint of the post's text, used to tell whether it changed since the
	 * summary was generated. Based on the cleaned text, so markup-only changes
	 * (or adding the TL;DR block) don't count as a change.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function content_hash( $post ) {
		return md5( self::prepare_text( $post ) );
	}

	/**
	 * Turns post content into plain text: renders blocks, removes shortcodes
	 * and HTML, collapses whitespace and caps the length.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function prepare_text( $post ) {
		self::$preparing = true;
		$html            = do_blocks( $post->post_content );
		self::$preparing = false;

		$text = wp_strip_all_tags( strip_shortcodes( $html ) );
		$text = html_entity_decode( $text, ENT_QUOTES, get_bloginfo( 'charset' ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		$text = mb_substr( $text, 0, self::MAX_CHARS );

		$title = wp_strip_all_tags( get_the_title( $post ) );
		return '' !== $title && '' !== $text ? $title . "\n\n" . $text : $text;
	}

	/**
	 * Approximate number of words in a text. Languages written without spaces
	 * (Chinese, Japanese, Thai…) are estimated from their length in characters.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function word_count( $text ) {
		$words = count( preg_split( '/\s+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY ) );
		return (int) max( $words, floor( mb_strlen( $text ) / 6 ) );
	}

	/**
	 * The length to actually use for a post: the chosen length, stepped down
	 * until its word target fits in about a third of the post. Short is the
	 * smallest.
	 *
	 * @param string $length Chosen length: short, medium or long.
	 * @param string $text   Post text, as sent to the AI.
	 * @return string
	 */
	public static function effective_length( $length, $text ) {
		$lengths = array_keys( self::LENGTH_WORDS );
		if ( ! isset( self::LENGTH_WORDS[ $length ] ) ) {
			return 'short';
		}
		$max_words = (int) floor( self::word_count( $text ) / 3 );
		while ( 'short' !== $length && self::LENGTH_WORDS[ $length ] > $max_words ) {
			$length = $lengths[ array_search( $length, $lengths, true ) - 1 ];
		}
		return $length;
	}

	/**
	 * System instruction built from the length and format settings.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return string
	 */
	public static function system_instruction( $settings ) {
		$bullets = 'bullets' === $settings['format'];

		$key    = isset( self::LENGTH_WORDS[ $settings['length'] ] ) ? $settings['length'] : 'short';
		$counts = array(
			'short'  => $bullets ? '2 short bullet points' : '1 to 2 sentences',
			'medium' => $bullets ? '3 to 4 bullet points' : '3 to 4 sentences',
			'long'   => $bullets ? '5 to 6 bullet points' : '5 to 6 sentences',
		);
		$length = $counts[ $key ] . ', about ' . self::LENGTH_WORDS[ $key ] . ' words in total';

		$format = $bullets
			? 'Put each bullet point on its own line, starting with "- ".'
			: 'Write it as a single paragraph.';

		$instruction = 'You summarize blog posts. The first line of the input is the post title; the rest is the post text. '
			. 'Write a TL;DR of ' . $length . ', in the same language as the post. '
			. $format . ' '
			. 'Never pad the summary: if the post says little, write less. '
			. 'Use only facts from the post. Do not start with phrases like "This article" or "TL;DR:". '
			. 'Plain text only: no Markdown, no headings, no bold, no quotation marks around the summary.';

		/**
		 * Filters the system instruction sent to the AI model.
		 *
		 * @param string               $instruction System instruction.
		 * @param array<string, mixed> $settings    Plugin settings.
		 */
		return (string) apply_filters( 'ali_tldr_system_instruction', $instruction, $settings );
	}

	/**
	 * Output token cap per length. The summary itself needs far fewer tokens
	 * (the prompt sets its length); the rest is room for "thinking" models,
	 * which count hidden reasoning against this cap.
	 *
	 * @param string $length short|medium|long.
	 * @return int
	 */
	private static function max_tokens( $length ) {
		$caps = array(
			'short'  => 1024,
			'medium' => 1536,
			'long'   => 2048,
		);
		return isset( $caps[ $length ] ) ? $caps[ $length ] : 1536;
	}

	/**
	 * Tidies the model output: plain text, normalized bullets, no stray
	 * "TL;DR:" prefix or wrapping quotes.
	 *
	 * @param string $text  AI output.
	 * @param string $title Post title: removed when the AI repeats it as a first line.
	 * @return string
	 */
	public static function clean_output( $text, $title = '' ) {
		$text = sanitize_textarea_field( $text );

		// Some models start with the post title as a heading line: drop it.
		$lines = preg_split( '/\R/u', trim( $text ), 2 );
		$plain = static function ( $line ) {
			return mb_strtolower( trim( (string) preg_replace( '/[#*_"“”:.!?\s]+/u', ' ', $line ) ) );
		};
		if ( '' !== $title && isset( $lines[1] ) && $plain( $lines[0] ) === $plain( $title ) ) {
			$text = $lines[1];
		}

		$text = (string) preg_replace( '/^\s*(TL;?DR|Summary)\s*[:\-–]\s*/iu', '', $text );
		// Remove quotes wrapped around the whole summary (Unicode-safe, unlike trim()).
		$text = (string) preg_replace( '/^\s*["“”„«»]+|["“”«»]+\s*$/u', '', $text );

		// Normalize "* item", "• item" and "**bold**" Markdown to plain "- item".
		$text = (string) preg_replace( '/^\s*[\-\*•]\s+/mu', '- ', $text );
		$text = str_replace( '**', '', $text );
		$text = (string) preg_replace( "/\n{3,}/", "\n\n", $text );

		return trim( $text );
	}
}
