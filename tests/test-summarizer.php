<?php
/**
 * Summarizer (prompt building, output cleaning, error paths).
 *
 * The success test fakes the provider's HTTP response, so no credits are spent.
 *
 * @package Tersora
 */

/**
 * @covers \Tersora\Summarizer
 */
class Test_Ali_Tldr_Summarizer extends WP_UnitTestCase {

	/**
	 * A post long enough to summarize.
	 *
	 * @return int
	 */
	private function long_post() {
		return self::factory()->post->create(
			array(
				'post_title'   => 'Long post',
				'post_content' => str_repeat( '<!-- wp:paragraph --><p>WordPress 7.0 ships an AI Client that plugins can use without handling keys.</p><!-- /wp:paragraph -->', 6 ),
			)
		);
	}

	public function test_too_short() {
		$id     = self::factory()->post->create( array( 'post_content' => 'Hi.' ) );
		$result = Tersora\Summarizer::generate( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'ali_tldr_too_short', $result->get_error_code() );
	}

	public function test_missing_post() {
		$this->assertSame( 'ali_tldr_no_post', Tersora\Summarizer::generate( 999999 )->get_error_code() );
	}

	public function test_prevent_prompt_filter_is_respected() {
		add_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		$result = Tersora\Summarizer::generate( $this->long_post() );
		remove_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		$this->assertWPError( $result );
		$this->assertSame( 'ali_tldr_no_ai', $result->get_error_code() );
	}

	public function test_request_rate_limit_only_after_ai_call() {
		$id = self::factory()->post->create( array( 'post_content' => 'Hi.' ) );
		Tersora\Summarizer::request( $id );
		// Our own error (too short) made no AI call: no lock.
		$this->assertFalse( get_transient( 'ali_tldr_lock_' . $id ) );

		set_transient( 'ali_tldr_lock_' . $id, time() + 30, 30 );
		$this->assertSame( 'ali_tldr_rate_limited', Tersora\Summarizer::request( $id )->get_error_code() );
	}

	public function test_prepare_text_strips_markup_and_own_output() {
		$id = self::factory()->post->create(
			array(
				'post_title'   => 'Title',
				'post_content' => '<p>Fish &amp; chips</p>[ali_tldr_summary]<!-- wp:tersora/summary /-->',
			)
		);
		update_post_meta( $id, '_ali_tldr_summary', 'OLD SUMMARY' );
		$text = Tersora\Summarizer::prepare_text( get_post( $id ) );
		$this->assertSame( "Title\n\nFish & chips", $text );
	}

	public function test_clean_output() {
		$this->assertSame( 'Plain.', Tersora\Summarizer::clean_output( 'TL;DR: "Plain."' ) );
		$this->assertSame( "- One\n- Two\n- Three", Tersora\Summarizer::clean_output( "* **One**\n• Two\n- Three" ) );
		// A repeated post title as the first line is removed.
		$this->assertSame( 'The summary.', Tersora\Summarizer::clean_output( "**Hello world!**\n\nThe summary.", 'Hello world!' ) );
		$this->assertSame( "Hello world!\nThe summary.", Tersora\Summarizer::clean_output( "Hello world!\nThe summary.", 'Another title' ) );
	}

	public function test_system_instruction_follows_settings() {
		$s           = array_merge(
			Tersora\Settings::defaults(),
			array(
				'length' => 'medium',
				'format' => 'bullets',
			)
		);
		$instruction = Tersora\Summarizer::system_instruction( $s );
		$this->assertStringContainsString( '"- "', $instruction );
		$this->assertStringContainsString( '3 to 4 bullet points, about 60 words', $instruction );

		$s['format'] = 'paragraph';
		$s['length'] = 'long';
		$this->assertStringContainsString( '5 to 6 sentences, about 100 words', Tersora\Summarizer::system_instruction( $s ) );
	}

	public function test_short_posts_get_a_shorter_summary() {
		$words = static function ( $n ) {
			return trim( str_repeat( 'word ', $n ) );
		};
		// Summary target must fit in about a third of the post.
		$this->assertSame( 'short', Tersora\Summarizer::effective_length( 'long', $words( 90 ) ) );
		$this->assertSame( 'medium', Tersora\Summarizer::effective_length( 'long', $words( 200 ) ) );
		$this->assertSame( 'long', Tersora\Summarizer::effective_length( 'long', $words( 300 ) ) );
		$this->assertSame( 'medium', Tersora\Summarizer::effective_length( 'medium', $words( 1000 ) ) );
		$this->assertSame( 'short', Tersora\Summarizer::effective_length( 'short', $words( 50 ) ), 'Short is the smallest.' );
		$this->assertSame( 'short', Tersora\Summarizer::effective_length( 'unknown', $words( 1000 ) ) );
		// Text without spaces (e.g. Japanese) is estimated from its length in characters.
		$this->assertSame( 'long', Tersora\Summarizer::effective_length( 'long', str_repeat( '日本語の文章です。', 250 ) ) );
	}

	public function test_retired_or_unknown_model_is_detected() {
		$retired = new WP_Error( 'x', 'Not Found (404) - This model models/gemini-4-argon is no longer available to new users.', array( 'status' => 404 ) );
		$this->assertTrue( Tersora\Summarizer::is_model_unavailable( $retired ) );
		$this->assertTrue( Tersora\Summarizer::is_model_unavailable( new WP_Error( 'x', 'The model `old-model` does not exist.', array( 'status' => 400 ) ) ) );

		// Other failures must not trigger a retry with other models.
		$this->assertFalse( Tersora\Summarizer::is_model_unavailable( new WP_Error( 'x', 'Quota exceeded.', array( 'status' => 429 ) ) ) );
		$this->assertFalse( Tersora\Summarizer::is_model_unavailable( new WP_Error( 'x', 'API key not valid.', array( 'status' => 400 ) ) ) );
		$this->assertFalse( Tersora\Summarizer::is_model_unavailable( 'A summary.' ) );
	}

	public function test_fallback_tries_cheap_models_first() {
		$this->assertSame(
			array( 'gemini-4-flash-lite', 'gemini-4-flash', 'gemini-4-carbon', 'gemini-4-pro' ),
			Tersora\Summarizer::cheapest_first( array( 'gemini-4-pro', 'gemini-4-carbon', 'gemini-4-flash', 'gemini-4-flash-lite' ) )
		);
		$this->assertSame(
			array( 'gemini-3.5-flash', 'gemma-4-31b-it', 'gemini-2.5-pro', 'gemini-3.1-flash-image', 'lyria-4' ),
			Tersora\Summarizer::cheapest_first( array( 'gemini-3.1-flash-image', 'lyria-4', 'gemini-2.5-pro', 'gemma-4-31b-it', 'gemini-3.5-flash' ) )
		);
		$this->assertTrue( Tersora\Summarizer::is_quota_error( new WP_Error( 'x', 'Quota exceeded.', array( 'status' => 429 ) ) ) );
		$this->assertFalse( Tersora\Summarizer::is_quota_error( new WP_Error( 'x', 'Not Found.', array( 'status' => 404 ) ) ) );
		$this->assertTrue( Tersora\Summarizer::is_busy( new WP_Error( 'x', 'This model is currently experiencing high demand.', array( 'status' => 503 ) ) ) );
		$this->assertFalse( Tersora\Summarizer::is_busy( new WP_Error( 'x', 'Quota exceeded.', array( 'status' => 429 ) ) ) );
	}

	public function test_provider_error_is_shortened() {
		$error = Tersora\Summarizer::provider_error( new WP_Error( 'x', "Quota exceeded.\nLong details\nMore", array( 'status' => 429 ) ) );
		$this->assertSame( 'ali_tldr_provider_error', $error->get_error_code() );
		$this->assertSame( 429, $error->get_error_data()['status'] );
		$this->assertStringNotContainsString( 'Long details', $error->get_error_message() );
	}

	public function test_provider_errors_are_explained_in_plain_words() {
		$cases = array(
			'busy right now'             => new WP_Error( 'x', 'High demand.', array( 'status' => 503 ) ),
			'usage limit was reached'    => new WP_Error( 'x', 'Too Many Requests.', array( 'status' => 429 ) ),
			'did not accept the API key' => new WP_Error( 'x', 'Unauthorized.', array( 'status' => 401 ) ),
			'no credit or billing'       => new WP_Error( 'x', 'Your credit balance is too low.', array( 'status' => 400 ) ),
			'no longer available'        => new WP_Error( 'x', 'Model not found.', array( 'status' => 404 ) ),
			'temporary problem'          => new WP_Error( 'x', 'Internal error.', array( 'status' => 500 ) ),
			'could not be reached'       => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out.' ),
		);
		foreach ( $cases as $expected => $error ) {
			$this->assertStringContainsString( $expected, Tersora\Summarizer::provider_error( $error )->get_error_message() );
		}
		// Our own errors pass through unchanged.
		$own = new WP_Error( 'ali_tldr_too_short', 'Too short.' );
		$this->assertSame( $own, Tersora\Summarizer::provider_error( $own ) );
	}

	public function test_length_note_explains_a_shorter_summary() {
		update_option( 'ali_tldr_settings', array_merge( ali_tldr_get_settings(), array( 'length' => 'medium' ) ) );
		$short = self::factory()->post->create( array( 'post_content' => str_repeat( 'Word ', 120 ) ) );
		$long  = self::factory()->post->create( array( 'post_content' => str_repeat( 'Word ', 400 ) ) );

		$this->assertStringContainsString( 'about 30 words instead of 60', Tersora\Summarizer::length_note( get_post( $short ) ) );
		$this->assertSame( '', Tersora\Summarizer::length_note( get_post( $long ) ) );
	}

	public function test_generate_saves_meta_with_faked_provider() {
		$fake = static function ( $pre, $args, $url ) {
			$body = false === strpos( $url, ':generateContent' )
				? array(
					'models' => array(
						array(
							'name'                       => 'models/gemini-3.5-flash',
							'supportedGenerationMethods' => array( 'generateContent' ),
						),
					),
				)
				: array(
					'candidates'    => array(
						array(
							'content'      => array(
								// Gemini sometimes splits one answer into several parts.
								'parts' => array( array( 'text' => 'Summary: "Fake sum' ), array( 'text' => 'mary."' ) ),
								'role'  => 'model',
							),
							'finishReason' => 'STOP',
							'index'        => 0,
						),
					),
					'usageMetadata' => array(
						'promptTokenCount'     => 1,
						'candidatesTokenCount' => 1,
						'totalTokenCount'      => 2,
					),
				);
			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => wp_json_encode( $body ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $fake, 10, 3 );
		if ( ! Tersora\Settings::ai_available() ) {
			remove_filter( 'pre_http_request', $fake, 10 );
			$this->markTestSkipped( 'No AI provider connected in this environment.' );
		}
		$id     = $this->long_post();
		$result = Tersora\Summarizer::generate( $id );
		remove_filter( 'pre_http_request', $fake, 10 );

		$this->assertSame( 'Fake summary.', $result );
		$this->assertSame( 'Fake summary.', get_post_meta( $id, '_ali_tldr_summary', true ) );
		$this->assertNotEmpty( get_post_meta( $id, '_ali_tldr_generated_at', true ) );
		$this->assertSame( md5( 'Fake summary.' ), get_post_meta( $id, '_ali_tldr_ai_hash', true ) );
		$this->assertSame( Tersora\Summarizer::content_hash( get_post( $id ) ), get_post_meta( $id, '_ali_tldr_content_hash', true ) );
		$this->assertFalse( Tersora\Meta_Box::is_stale( get_post( $id ) ) );

		// Adding the TL;DR block changes the markup but not the text.
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<!-- wp:tersora/summary /-->' . get_post( $id )->post_content,
			)
		);
		$this->assertFalse( Tersora\Meta_Box::is_stale( get_post( $id ) ) );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => get_post( $id )->post_content . '<p>New paragraph.</p>',
			)
		);
		$this->assertTrue( Tersora\Meta_Box::is_stale( get_post( $id ) ) );
	}
}
