<?php
/**
 * Front-end rendering.
 *
 * @package Tersora
 */

/**
 * @covers \Tersora\Frontend
 */
class Test_Ali_Tldr_Frontend extends WP_UnitTestCase {

	/**
	 * Test post ID.
	 *
	 * @var int
	 */
	private $post_id;

	public function set_up() {
		parent::set_up();
		$this->post_id = self::factory()->post->create( array( 'post_content' => '<p>Body text.</p>' ) );
		update_post_meta( $this->post_id, '_ali_tldr_summary', "First line <b>bold</b>\n- Point one\n- Point two" );
		update_post_meta( $this->post_id, '_ali_tldr_generated_at', gmdate( 'c' ) );
	}

	public function tear_down() {
		delete_option( 'ali_tldr_settings' );
		wp_reset_query(); // phpcs:ignore WordPress.WP.DiscouragedFunctions.wp_reset_query_wp_reset_query -- view_post() replaces the main query, so restore it.
		parent::tear_down();
	}

	/**
	 * Saves settings over the defaults.
	 *
	 * @param array $changes Changed values.
	 */
	private function settings( $changes ) {
		update_option( 'ali_tldr_settings', array_merge( Tersora\Settings::defaults(), $changes ) );
	}

	/**
	 * Makes the test post the main single-post query, inside the loop.
	 */
	private function view_post() {
		$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $this->post_id ) );
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		$GLOBALS['wp_query']->the_post();
	}

	public function test_format_summary_escapes_and_builds_lists() {
		$html = Tersora\Frontend::format_summary( "Hello <b>x</b>\n- One\n- Two\nAfter\n* Not a bullet" );
		$this->assertSame( '<p>Hello &lt;b&gt;x&lt;/b&gt;</p><ul><li>One</li><li>Two</li></ul><p>After</p><p>* Not a bullet</p>', $html );
	}

	public function test_button_mode_markup() {
		$this->settings(
			array(
				'display_mode' => 'button',
				'btn_align'    => 'center',
			)
		);
		$html = Tersora\Frontend::render( $this->post_id );
		$this->assertStringContainsString( 'class="ali-tldr ali-tldr--button ali-tldr--align-center"', $html );
		$this->assertStringContainsString( 'aria-expanded="false"', $html );
		$this->assertStringContainsString( 'aria-controls="ali-tldr-' . $this->post_id . '"', $html );
		$this->assertStringContainsString( ' hidden>', $html );
		$this->assertStringNotContainsString( 'AI-generated', $html );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_inline_mode_markup() {
		$this->settings(
			array(
				'display_mode' => 'inline',
				'label'        => 'In short',
			)
		);
		$html = Tersora\Frontend::render( $this->post_id );
		$this->assertStringContainsString( 'ali-tldr--inline', $html );
		$this->assertStringContainsString( '<p class="ali-tldr__heading">In short</p>', $html );
		$this->assertStringNotContainsString( '<button', $html );
	}

	public function test_ids_are_unique_when_rendered_twice() {
		$first  = Tersora\Frontend::render( $this->post_id );
		$second = Tersora\Frontend::render( $this->post_id );
		$this->assertNotSame( $first, $second );
		$this->assertStringContainsString( 'ali-tldr-' . $this->post_id . '-', $second );
	}

	public function test_hidden_or_empty_renders_nothing() {
		update_post_meta( $this->post_id, '_ali_tldr_hidden', true );
		$this->assertSame( '', Tersora\Frontend::render( $this->post_id ) );
		delete_post_meta( $this->post_id, '_ali_tldr_hidden' );
		delete_post_meta( $this->post_id, '_ali_tldr_summary' );
		$this->assertSame( '', Tersora\Frontend::render( $this->post_id ) );
	}

	public function test_draft_summary_not_shown_to_visitors() {
		wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_status' => 'draft',
			)
		);
		wp_set_current_user( 0 );
		$this->assertSame( '', Tersora\Frontend::render( $this->post_id ) );
	}

	public function test_content_filter_placements() {
		$filter = array( new Tersora\Frontend(), 'filter_content' );

		$this->settings( array( 'placement' => 'before_content' ) );
		$this->view_post();
		$this->assertStringStartsWith( '<div class="ali-tldr', call_user_func( $filter, '<p>Body</p>' ) );

		$this->settings( array( 'placement' => 'after_content' ) );
		$this->assertStringStartsWith( '<p>Body</p><div class="ali-tldr', call_user_func( $filter, '<p>Body</p>' ) );

		$this->settings( array( 'placement' => 'manual' ) );
		$this->assertSame( '<p>Body</p>', call_user_func( $filter, '<p>Body</p>' ) );
	}

	public function test_content_filter_skips_when_placed_by_hand() {
		$this->settings( array( 'placement' => 'before_content' ) );
		$this->view_post();
		$content = '<p>Intro</p>' . Tersora\Frontend::render( $this->post_id );
		$this->assertSame( $content, ( new Tersora\Frontend() )->filter_content( $content ) );
	}

	public function test_content_filter_ignores_disabled_post_type() {
		$this->settings( array( 'post_types' => array( 'page' ) ) );
		$this->view_post();
		$this->assertSame( '<p>Body</p>', ( new Tersora\Frontend() )->filter_content( '<p>Body</p>' ) );
	}

	public function test_shortcode() {
		$html = do_shortcode( '[ali_tldr_summary id="' . $this->post_id . '"]' );
		$this->assertStringContainsString( 'Point one', $html );
	}

	public function test_block_is_registered_and_renders() {
		$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( 'tersora/summary' ) );
		$block = new WP_Block(
			array(
				'blockName' => 'tersora/summary',
				'attrs'     => array(),
			),
			array( 'postId' => $this->post_id )
		);
		$html  = $block->render();
		$this->assertStringContainsString( 'wp-block-tersora-summary', $html );
		$this->assertStringContainsString( 'Point two', $html );
	}

	public function test_css_vars() {
		$css = ali_tldr_css_vars( array_merge( Tersora\Settings::defaults(), array( 'btn_bg' => '#123456' ) ) );
		$this->assertStringContainsString( '--ali-tldr-btn-bg:#123456', $css );
	}
}
