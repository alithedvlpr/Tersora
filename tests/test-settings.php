<?php
/**
 * Settings sanitization.
 *
 * @package Tersora
 */

/**
 * @covers \Tersora\Settings
 */
class Test_Ali_Tldr_Settings extends WP_UnitTestCase {

	/**
	 * Sanitizes input with the plugin's callback.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	private function sanitize( $input ) {
		return ( new Tersora\Settings() )->sanitize( $input );
	}

	public function test_non_array_returns_defaults() {
		$this->assertSame( Tersora\Settings::defaults(), $this->sanitize( 'nope' ) );
	}

	public function test_reset_returns_defaults() {
		$this->assertSame(
			Tersora\Settings::defaults(),
			$this->sanitize(
				array(
					'_reset' => '1',
					'btn_bg' => '#000000',
				)
			)
		);
	}

	public function test_valid_values_are_kept() {
		$clean = $this->sanitize(
			array(
				'display_mode' => 'inline',
				'placement'    => 'manual',
				'post_types'   => array( 'post', 'page' ),
				'btn_bg'       => '#ABCDEF',
				'font_size'    => '1.25REM',
				'btn_radius'   => '12',
				'label'        => 'Short version',
			)
		);
		$this->assertSame( 'inline', $clean['display_mode'] );
		$this->assertSame( 'manual', $clean['placement'] );
		$this->assertSame( array( 'post', 'page' ), $clean['post_types'] );
		$this->assertSame( '#abcdef', $clean['btn_bg'] );
		$this->assertSame( '1.25rem', $clean['font_size'] );
		$this->assertSame( 12, $clean['btn_radius'] );
		$this->assertSame( 'Short version', $clean['label'] );
	}

	public function test_invalid_values_fall_back_to_defaults() {
		$defaults = Tersora\Settings::defaults();
		$clean    = $this->sanitize(
			array(
				'display_mode' => 'popup',
				'font_weight'  => '900',
				'btn_bg'       => 'red; background:url(x)',
				'font_size'    => '12pt',
				'btn_radius'   => '999',
				'label'        => '<script>alert(1)</script>',
				'post_types'   => array( 'post', 'not_a_type' ),
			)
		);
		$this->assertSame( $defaults['display_mode'], $clean['display_mode'] );
		$this->assertSame( $defaults['font_weight'], $clean['font_weight'] );
		$this->assertSame( $defaults['btn_bg'], $clean['btn_bg'] );
		$this->assertSame( $defaults['font_size'], $clean['font_size'] );
		$this->assertSame( 50, $clean['btn_radius'] );
		$this->assertSame( $defaults['label'], $clean['label'] );
		$this->assertSame( array( 'post' ), $clean['post_types'] );
	}

	public function test_unchecked_boxes_mean_off() {
		$clean = $this->sanitize( array( 'display_mode' => 'button' ) );
		$this->assertSame( 'off', $clean['auto_generate'] );
		$this->assertSame( 'off', $this->sanitize( array( 'auto_generate' => '1' ) )['auto_generate'] );
		$this->assertSame( 'publish', $this->sanitize( array( 'auto_generate' => 'publish' ) )['auto_generate'] );
		$this->assertSame( array(), $clean['post_types'] );
	}

	public function test_output_has_exactly_the_default_keys() {
		$clean = $this->sanitize( array( 'unknown' => 'x' ) );
		$this->assertSame( array_keys( Tersora\Settings::defaults() ), array_keys( $clean ) );
	}

	public function test_contrast_ratio() {
		$this->assertEqualsWithDelta( 21.0, ali_tldr_contrast_ratio( '#000000', '#ffffff' ), 0.01 );
		$this->assertEqualsWithDelta( 1.0, ali_tldr_contrast_ratio( '#777777', '#777777' ), 0.01 );
	}
}
