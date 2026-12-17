<?php
/**
 * Model fallback, progress messages and friendly errors, end to end through
 * core's AI Client and the Google provider plugin, with Google's answers
 * faked (no real API calls, no quota used).
 *
 * @package Tersora
 */

/**
 * Model fallback tests.
 */
class Test_Model_Fallback extends WP_UnitTestCase {

	/**
	 * Fake answers per model: list of [ HTTP code, body array ] used in order.
	 *
	 * @var array
	 */
	private $answers = array();

	/**
	 * Models that were asked, in order.
	 *
	 * @var string[]
	 */
	private $calls = array();

	/**
	 * Progress messages seen during the run.
	 *
	 * @var string[]
	 */
	private $progress = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'fake_google' ), 10, 3 );
		if ( ! Tersora\Settings::ai_available() ) {
			$this->markTestSkipped( 'The Google provider plugin is not active in this environment.' );
		}
		delete_option( Tersora\Summarizer::FALLBACK_MODEL_OPTION );
		delete_option( Tersora\Summarizer::SKIP_MODELS_OPTION );
		$this->answers  = array();
		$this->calls    = array();
		$this->progress = array();
		add_action( 'set_transient', array( $this, 'record_progress' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_google' ), 10 );
		remove_action( 'set_transient', array( $this, 'record_progress' ), 10 );
		parent::tear_down();
	}

	/**
	 * Records progress messages as they are saved.
	 *
	 * @param string $transient Name.
	 * @param mixed  $value     Value.
	 */
	public function record_progress( $transient, $value ) {
		if ( 0 === strpos( $transient, 'ali_tldr_progress_' ) ) {
			$this->progress[] = $value;
		}
	}

	/**
	 * Answers Google API requests.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return array|mixed
	 */
	public function fake_google( $pre, $args, $url ) {
		if ( false === strpos( $url, 'generativelanguage.googleapis.com' ) ) {
			return $pre;
		}
		if ( preg_match( '#/models/([^:/?]+):generateContent#', $url, $m ) ) {
			$model         = $m[1];
			$this->calls[] = $model;
			if ( isset( $this->answers[ $model ][0] ) && 'timeout' === $this->answers[ $model ][0] ) {
				array_shift( $this->answers[ $model ] );
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 25000 milliseconds' );
			}
			$answer = isset( $this->answers[ $model ] ) && $this->answers[ $model ]
				? array_shift( $this->answers[ $model ] )
				: array( 503, self::error( 503, 'This model is currently experiencing high demand.', 'UNAVAILABLE' ) );
			return self::response( $answer[0], $answer[1] );
		}
		// The model list.
		$models = array();
		foreach ( array( 'gemini-4-argon', 'gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash', 'gemini-3.5-flash', 'gemini-2.5-pro' ) as $id ) {
			$models[] = array(
				'name'                       => 'models/' . $id,
				'displayName'                => $id,
				'supportedGenerationMethods' => array( 'generateContent' ),
			);
		}
		return self::response( 200, array( 'models' => $models ) );
	}

	private static function response( $code, $body ) {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private static function error( $code, $message, $status ) {
		return array(
			'error' => array(
				'code'    => $code,
				'message' => $message,
				'status'  => $status,
			),
		);
	}

	private static function answer( $text, $finish = 'STOP' ) {
		return array(
			200,
			array(
				'candidates'    => array(
					array(
						'content'      => array(
							'parts' => array(
								array(
									'text'    => 'Thinking about the post…',
									'thought' => true,
								),
								array( 'text' => $text ),
							),
							'role'  => 'model',
						),
						'finishReason' => $finish,
						'index'        => 0,
					),
				),
				'usageMetadata' => array(
					'promptTokenCount'     => 10,
					'candidatesTokenCount' => 10,
					'totalTokenCount'      => 20,
				),
			),
		);
	}

	private function long_post() {
		return self::factory()->post->create(
			array(
				'post_title'   => 'A long post',
				'post_content' => str_repeat( '<p>WordPress plugins add features to a site without changing core code. </p>', 40 ),
			)
		);
	}

	public function test_skips_retired_and_busy_models_and_retries_a_cut_off_answer() {
		$this->answers = array(
			'gemini-3.8-flash' => array( array( 404, self::error( 404, 'This model models/gemini-3.8-flash is no longer available to new users.', 'NOT_FOUND' ) ) ),
			'gemini-3.7-flash' => array( array( 503, self::error( 503, 'This model is currently experiencing high demand.', 'UNAVAILABLE' ) ) ),
			'gemini-3.6-flash' => array( self::answer( 'Plugins add', 'MAX_TOKENS' ), self::answer( 'Plugins add features without changing core code.' ) ),
		);
		$id            = $this->long_post();
		$result        = Tersora\Summarizer::generate( $id );

		$this->assertSame( 'Plugins add features without changing core code.', $result );
		$this->assertSame( array( 'gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash', 'gemini-3.6-flash' ), $this->calls );
		$this->assertSame( 'gemini-3.6-flash', get_option( Tersora\Summarizer::FALLBACK_MODEL_OPTION ) );

		$skips = Tersora\Summarizer::skipped_models();
		$this->assertArrayHasKey( 'gemini-3.8-flash', $skips );
		$this->assertArrayHasKey( 'gemini-3.7-flash', $skips );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS, $skips['gemini-3.8-flash'] ); // Retired: skipped for long.
		$this->assertLessThanOrEqual( time() + 15 * MINUTE_IN_SECONDS, $skips['gemini-3.7-flash'] ); // Busy: 15 minutes.

		$this->assertContains( 'Asking gemini-3.8-flash for a summary…', $this->progress );
		$this->assertContains( 'gemini-3.8-flash is no longer available. Trying gemini-3.7-flash…', $this->progress );
		$this->assertContains( 'gemini-3.7-flash is busy right now. Trying gemini-3.6-flash…', $this->progress );
		$this->assertContains( 'The answer from gemini-3.6-flash was cut off. Asking again with more room…', $this->progress );
		$this->assertSame( '', Tersora\Summarizer::get_progress( $id ), 'Progress is cleared at the end.' );

		// Next time: straight to the model that worked.
		$this->calls   = array();
		$this->answers = array( 'gemini-3.6-flash' => array( self::answer( 'Second summary.' ) ) );
		$this->assertSame( 'Second summary.', Tersora\Summarizer::generate( $id ) );
		$this->assertSame( array( 'gemini-3.6-flash' ), $this->calls );
	}

	public function test_skipped_busy_model_is_not_asked_again() {
		$this->answers = array(
			'gemini-3.8-flash' => array( array( 503, self::error( 503, 'Overloaded.', 'UNAVAILABLE' ) ) ),
			'gemini-3.7-flash' => array( self::answer( 'From flash.' ) ),
		);
		$id            = $this->long_post();
		$this->assertSame( 'From flash.', Tersora\Summarizer::generate( $id ) );

		// Remembered model fails with a busy error: the skipped one is not asked.
		$this->calls   = array();
		$this->answers = array(
			'gemini-3.7-flash' => array( array( 503, self::error( 503, 'Overloaded.', 'UNAVAILABLE' ) ) ),
			'gemini-3.6-flash' => array( self::answer( 'From 3.7.' ) ),
		);
		$this->assertSame( 'From 3.7.', Tersora\Summarizer::generate( $id ) );
		$this->assertSame( array( 'gemini-3.7-flash', 'gemini-3.6-flash' ), $this->calls );
		$this->assertNotContains( 'gemini-3.8-flash', $this->calls );
	}

	public function test_wrong_api_key_stops_at_once_with_a_clear_message() {
		$this->answers = array(
			'gemini-3.8-flash' => array( array( 400, self::error( 400, 'API key not valid. Please pass a valid API key.', 'INVALID_ARGUMENT' ) ) ),
		);
		$result        = Tersora\Summarizer::generate( $this->long_post() );

		$this->assertWPError( $result );
		$this->assertSame( array( 'gemini-3.8-flash' ), $this->calls );
		$this->assertStringContainsString( 'did not accept the API key', $result->get_error_message() );
		$this->assertStringContainsString( 'Details: ', $result->get_error_message() );
	}

	public function test_all_models_busy_or_over_quota() {
		$this->answers = array(
			'gemini-3.7-flash' => array( array( 429, self::error( 429, 'You exceeded your current quota.', 'RESOURCE_EXHAUSTED' ) ) ),
		);
		$result        = Tersora\Summarizer::generate( $this->long_post() );

		$this->assertWPError( $result );
		$this->assertCount( 1 + Tersora\Summarizer::MAX_MODEL_RETRIES, $this->calls );
		$this->assertStringContainsString( 'Tried 5 AI models', $result->get_error_message() );
		$this->assertContains( 'gemini-3.7-flash has reached its usage limit. Trying gemini-3.6-flash…', $this->progress );
	}

	public function test_model_that_does_not_answer_in_time_is_skipped() {
		$this->answers = array(
			'gemini-3.8-flash' => array( 'timeout' ),
			'gemini-3.7-flash' => array( self::answer( 'From flash.' ) ),
		);
		$this->assertSame( 'From flash.', Tersora\Summarizer::generate( $this->long_post() ) );
		$this->assertContains( 'gemini-3.8-flash did not answer in time. Trying gemini-3.7-flash…', $this->progress );
		$this->assertArrayHasKey( 'gemini-3.8-flash', Tersora\Summarizer::skipped_models() );
	}

	public function test_answer_with_no_text_because_of_the_token_cap_is_asked_again() {
		$no_text       = array(
			200,
			array(
				'candidates'    => array(
					array(
						'content'      => array( 'role' => 'model' ),
						'finishReason' => 'MAX_TOKENS',
						'index'        => 0,
					),
				),
				'usageMetadata' => array(
					'promptTokenCount'     => 10,
					'candidatesTokenCount' => 0,
					'totalTokenCount'      => 10,
				),
			),
		);
		$this->answers = array( 'gemini-3.8-flash' => array( $no_text, self::answer( 'Complete.' ) ) );
		$this->assertSame( 'Complete.', Tersora\Summarizer::generate( $this->long_post() ) );
		$this->assertSame( array( 'gemini-3.8-flash', 'gemini-3.8-flash' ), $this->calls );
	}

	public function test_safety_filter_is_explained() {
		$this->answers = array( 'gemini-3.8-flash' => array( self::answer( '', 'SAFETY' ) ) );
		$result        = Tersora\Summarizer::generate( $this->long_post() );

		$this->assertWPError( $result );
		$this->assertSame( 'ali_tldr_filtered', $result->get_error_code() );
	}
}
