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

	/** Minimum characters of post text worth summarizing. */
	const MIN_CHARS = 300;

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
			if ( 0 === strpos( (string) $summary->get_error_code(), 'ali_tldr_' ) ) {
				delete_transient( $lock );
				return $summary;
			}
			return self::provider_error( $summary );
		}

		return $summary;
	}

	/**
	 * Wraps an AI provider error in a short message.
	 * Provider messages can be many lines long (quota details, retry hints).
	 *
	 * @param \WP_Error $error Error from the AI Client.
	 * @return \WP_Error
	 */
	public static function provider_error( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && ! empty( $data['status'] ) ? (int) $data['status'] : 502;

		$lines  = preg_split( '/\R/', trim( $error->get_error_message() ) );
		$detail = wp_html_excerpt( (string) $lines[0], 300, '…' );

		return new \WP_Error(
			'ali_tldr_provider_error',
			sprintf(
				/* translators: %s: error message from the AI provider. */
				__( 'The AI provider returned an error: %s', 'tersora' ),
				$detail
			),
			array(
				'status'        => $status,
				'provider_code' => $error->get_error_code(),
			)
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

		// A long summary of a short post would be as long as the post itself.
		$settings['length'] = self::effective_length( $settings['length'], $text );

		$builder = wp_ai_client_prompt( $text );

		/**
		 * Filters the preferred AI models, best first, e.g. array( 'gemini-4-carbon' ).
		 *
		 * Empty by default, so the provider picks its own model. Preferences that
		 * don't match an available model are ignored, so this never breaks generation.
		 *
		 * @param string[] $models Model IDs.
		 */
		$models = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'ali_tldr_model_preferences', array() ) ) ) );
		if ( $models ) {
			$builder = $builder->using_model_preference( ...$models );
		}

		// This check makes no API call. It is also false when a site owner
		// blocks AI with the wp_ai_client_prevent_prompt filter.
		if ( true !== $builder->is_supported_for_text_generation() ) {
			return new \WP_Error(
				'ali_tldr_no_ai',
				__( 'AI text generation is not available. Connect a provider under Settings → Connectors, or check whether AI is disabled on this site.', 'tersora' ),
				array( 'status' => 503 )
			);
		}

		$result = $builder
			->using_system_instruction( self::system_instruction( $settings ) )
			->using_temperature( 0.3 )
			->using_max_tokens( self::max_tokens( $settings['length'] ) )
			->generate_text_result();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$summary = self::clean_output( self::result_text( $result ) );
		if ( '' === $summary ) {
			return new \WP_Error( 'ali_tldr_empty', __( 'The AI provider returned an empty summary. Please try again.', 'tersora' ), array( 'status' => 502 ) );
		}

		// update_post_meta() unslashes its value, so slash it first to keep backslashes.
		update_post_meta( $post->ID, '_ali_tldr_summary', wp_slash( $summary ) );
		update_post_meta( $post->ID, '_ali_tldr_generated_at', gmdate( 'c' ) );
		update_post_meta( $post->ID, '_ali_tldr_content_hash', md5( $text ) );
		update_post_meta( $post->ID, '_ali_tldr_ai_hash', md5( $summary ) ); // Tells later edits by hand apart from AI output.
		delete_post_meta( $post->ID, '_ali_tldr_error' );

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
	 * Output token cap per length.
	 *
	 * @param string $length short|medium|long.
	 * @return int
	 */
	private static function max_tokens( $length ) {
		$caps = array(
			'short'  => 200,
			'medium' => 300,
			'long'   => 400,
		);
		return isset( $caps[ $length ] ) ? $caps[ $length ] : 300;
	}

	/**
	 * Tidies the model output: plain text, normalized bullets, no stray
	 * "TL;DR:" prefix or wrapping quotes.
	 *
	 * @param string $text Raw output.
	 * @return string
	 */
	public static function clean_output( $text ) {
		$text = sanitize_textarea_field( $text );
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
