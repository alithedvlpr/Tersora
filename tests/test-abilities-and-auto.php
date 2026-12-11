<?php
/**
 * Abilities API registration, REST route permissions and auto-generate scheduling.
 *
 * @package Tersora
 */

/**
 * @covers \Tersora\Abilities
 * @covers \Tersora\Auto_Generate
 * @covers \Tersora\Rest
 */
class Test_Ali_Tldr_Abilities_And_Auto extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'ali_tldr_settings' );
		wp_clear_scheduled_hook( Tersora\Auto_Generate::EVENT );
		parent::tear_down();
	}

	public function test_abilities_are_registered() {
		$this->assertTrue( wp_has_ability_category( 'tersora' ) );
		$summarize = wp_get_ability( 'tersora/summarize-post' );
		$get       = wp_get_ability( 'tersora/get-summary' );
		$this->assertInstanceOf( 'WP_Ability', $summarize );
		$this->assertInstanceOf( 'WP_Ability', $get );
		$this->assertTrue( $get->get_meta_item( 'annotations' )['readonly'] );
		$this->assertFalse( $summarize->get_meta_item( 'annotations' )['readonly'] );
	}

	public function test_get_summary_permissions_and_output() {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_ali_tldr_summary', 'Saved.' );

		wp_set_current_user( 0 );
		$this->assertWPError( wp_get_ability( 'tersora/get-summary' )->execute( array( 'post_id' => $id ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$result = wp_get_ability( 'tersora/get-summary' )->execute( array( 'post_id' => $id ) );
		$this->assertSame( 'Saved.', $result['summary'] );
		$this->assertFalse( $result['hidden'] );
	}

	public function test_rest_route_requires_edit_permission() {
		$id = self::factory()->post->create();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'POST', '/tersora/v1/generate' );
		$request->set_param( 'post_id', $id );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}

	/**
	 * Sets the auto-generate mode.
	 *
	 * @param string $mode off|publish|publish_update.
	 */
	private function auto( $mode ) {
		update_option( 'ali_tldr_settings', array_merge( Tersora\Settings::defaults(), array( 'auto_generate' => $mode ) ) );
	}

	/**
	 * A published post with a summary saved exactly as if AI had just generated it.
	 *
	 * @return int Post ID.
	 */
	private function post_with_ai_summary() {
		$this->auto( 'off' );
		$id      = self::factory()->post->create( array( 'post_content' => '<p>Original text of the post.</p>' ) );
		$summary = 'AI summary.';
		update_post_meta( $id, '_ali_tldr_summary', $summary );
		update_post_meta( $id, '_ali_tldr_generated_at', gmdate( 'c' ) );
		update_post_meta( $id, '_ali_tldr_ai_hash', md5( $summary ) );
		update_post_meta( $id, '_ali_tldr_content_hash', Tersora\Summarizer::content_hash( get_post( $id ) ) );
		$this->auto( 'publish_update' );
		return $id;
	}

	/**
	 * Updates a post's content.
	 *
	 * @param int    $id      Post ID.
	 * @param string $content New content.
	 */
	private function update_content( $id, $content ) {
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => $content,
			)
		);
	}

	public function test_first_publish_schedules_generation() {
		$this->auto( 'publish_update' );
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ) );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertTrue( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_nothing_scheduled_when_setting_is_off() {
		$this->auto( 'off' );
		$id = self::factory()->post->create();
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_update_with_changed_text_regenerates_ai_summary() {
		$id = $this->post_with_ai_summary();
		$this->update_content( $id, '<p>Original text of the post, now with a new sentence.</p>' );
		$this->assertTrue( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_update_without_text_change_does_not_regenerate() {
		$id = $this->post_with_ai_summary();
		// Same words, different markup.
		$this->update_content( $id, '<!-- wp:paragraph --><p><strong>Original text of the post.</strong></p><!-- /wp:paragraph -->' );
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_publish_mode_fills_missing_summaries_only() {
		$id = $this->post_with_ai_summary();
		$this->auto( 'publish' );
		$this->update_content( $id, '<p>Completely new text.</p>' );
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ), 'Changed text must not regenerate in publish mode.' );

		delete_post_meta( $id, '_ali_tldr_summary' );
		$this->update_content( $id, '<p>Completely new text, again.</p>' );
		$this->assertTrue( Tersora\Auto_Generate::is_scheduled( $id ), 'A published post without a summary gets one on update.' );
	}

	public function test_old_boolean_setting_still_works() {
		update_option( 'ali_tldr_settings', array( 'auto_generate' => true ) );
		$this->assertSame( 'publish_update', ali_tldr_get_settings()['auto_generate'] );
		update_option( 'ali_tldr_settings', array( 'auto_generate' => false ) );
		$this->assertSame( 'off', ali_tldr_get_settings()['auto_generate'] );
	}

	public function test_summary_edited_by_hand_is_never_replaced() {
		$id = $this->post_with_ai_summary();
		update_post_meta( $id, '_ali_tldr_summary', 'AI summary, polished by the author.' );
		$this->update_content( $id, '<p>Completely new text.</p>' );
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_summary_written_by_hand_is_never_replaced() {
		$this->auto( 'publish_update' );
		$id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta( $id, '_ali_tldr_summary', 'Written by hand.' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->update_content( $id, '<p>Changed text.</p>' );
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_hidden_summary_is_not_regenerated() {
		$id = $this->post_with_ai_summary();
		update_post_meta( $id, '_ali_tldr_hidden', true );
		$this->update_content( $id, '<p>Completely new text.</p>' );
		$this->assertFalse( Tersora\Auto_Generate::is_scheduled( $id ) );
	}

	public function test_job_rechecks_before_calling_ai() {
		$id = $this->post_with_ai_summary();
		$this->update_content( $id, '<p>Completely new text.</p>' );
		// The author edits the summary before the background job runs.
		update_post_meta( $id, '_ali_tldr_summary', 'Edited meanwhile.' );
		( new Tersora\Auto_Generate() )->run( $id );
		$this->assertSame( 'Edited meanwhile.', get_post_meta( $id, '_ali_tldr_summary', true ) );
		$this->assertSame( '', get_post_meta( $id, '_ali_tldr_error', true ) );
	}

	public function test_background_failure_is_stored() {
		$this->auto( 'publish' );
		$id = self::factory()->post->create( array( 'post_content' => 'Too short.' ) );
		( new Tersora\Auto_Generate() )->run( $id );
		$this->assertStringContainsString( 'too short', get_post_meta( $id, '_ali_tldr_error', true ) );
	}

	public function test_job_counts_as_pending_while_it_runs() {
		$this->auto( 'off' );
		$id = self::factory()->post->create( array( 'post_content' => 'Too short.' ) );
		$this->auto( 'publish' ); // Turned on after creating, so nothing is scheduled.
		$pending = null;
		// get_the_title() runs inside the job, after WP-Cron has unscheduled it.
		$spy = function ( $title ) use ( $id, &$pending ) {
			$pending = Tersora\Auto_Generate::is_pending( $id );
			return $title;
		};
		add_filter( 'the_title', $spy );
		( new Tersora\Auto_Generate() )->run( $id );
		remove_filter( 'the_title', $spy );

		$this->assertTrue( $pending );
		$this->assertFalse( Tersora\Auto_Generate::is_pending( $id ) );
	}

	public function test_status_route() {
		$id = $this->post_with_ai_summary();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'GET', '/tersora/v1/status' );
		$request->set_param( 'post_id', $id );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$data = rest_do_request( $request )->get_data();
		$this->assertSame( 'AI summary.', $data['summary'] );
		$this->assertFalse( $data['pending'] );
		$this->assertFalse( $data['stale'] );

		$this->update_content( $id, '<p>Completely new text.</p>' );
		$data = rest_do_request( $request )->get_data();
		$this->assertTrue( $data['pending'] );
		$this->assertTrue( $data['stale'] );
	}

	public function test_status_text_mentions_hand_edits() {
		$id = $this->post_with_ai_summary();
		$this->assertStringNotContainsString( 'edited by hand', Tersora\Meta_Box::status_text( $id ) );
		update_post_meta( $id, '_ali_tldr_summary', 'AI summary, polished.' );
		$this->assertStringContainsString( 'edited by hand', Tersora\Meta_Box::status_text( $id ) );
	}

	public function test_meta_is_registered_for_rest() {
		$keys = get_registered_meta_keys( 'post', 'post' );
		foreach ( array( '_ali_tldr_summary', '_ali_tldr_generated_at', '_ali_tldr_content_hash', '_ali_tldr_hidden' ) as $key ) {
			$this->assertArrayHasKey( $key, $keys );
			$this->assertTrue( (bool) $keys[ $key ]['show_in_rest'] );
		}
	}
}
