<?php
/**
 * Global helper functions.
 *
 * @package Tersora
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns the default settings.
 *
 * @return array<string, mixed>
 */
function ali_tldr_get_defaults() {
	return \Tersora\Settings::defaults();
}

/**
 * Returns the saved settings merged over the defaults, so every key always exists.
 *
 * @return array<string, mixed>
 */
function ali_tldr_get_settings() {
	$saved = get_option( \Tersora\Settings::OPTION, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	// Version 0.1.0 saved auto_generate as true/false; true meant "publish and update".
	if ( isset( $saved['auto_generate'] ) && is_bool( $saved['auto_generate'] ) ) {
		$saved['auto_generate'] = $saved['auto_generate'] ? 'publish_update' : 'off';
	}
	return array_merge( ali_tldr_get_defaults(), array_intersect_key( $saved, ali_tldr_get_defaults() ) );
}

/**
 * Generates a summary for a post with AI and saves it to post meta.
 *
 * @param int $post_id Post ID.
 * @return string|WP_Error The summary, or an error.
 */
function ali_tldr_generate_summary( $post_id ) {
	return \Tersora\Summarizer::generate( (int) $post_id );
}

/**
 * Whether summaries are enabled for a post type.
 *
 * @param string $post_type Post type name.
 * @return bool
 */
function ali_tldr_is_enabled_post_type( $post_type ) {
	return in_array( $post_type, (array) ali_tldr_get_settings()['post_types'], true );
}

/**
 * Maps a font family key to a CSS font stack (no web fonts are loaded).
 *
 * @param string $key Font family key.
 * @return string
 */
function ali_tldr_font_stack( $key ) {
	$stacks = array(
		'inherit' => 'inherit',
		'system'  => 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
		'serif'   => 'Georgia, Cambria, "Times New Roman", Times, serif',
		'mono'    => 'ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace',
	);
	return isset( $stacks[ $key ] ) ? $stacks[ $key ] : 'inherit';
}

/**
 * Builds the CSS custom properties for the given settings.
 *
 * Used by the settings preview and the front end.
 * All values are already sanitized on save; they are re-checked here because
 * the output goes straight into a <style> block.
 *
 * @param array<string, mixed> $s Settings (as returned by ali_tldr_get_settings()).
 * @return string Declarations only, e.g. "--ali-tldr-color:#1e1e1e;…".
 */
function ali_tldr_css_vars( $s ) {
	$paddings = array(
		'small'  => '0.25em 0.75em',
		'medium' => '0.5em 1.25em',
		'large'  => '0.75em 1.75em',
	);
	$defaults = ali_tldr_get_defaults();
	$color    = static function ( $key ) use ( $s, $defaults ) {
		$hex = sanitize_hex_color( $s[ $key ] );
		return $hex ? $hex : $defaults[ $key ];
	};

	$vars = array(
		'--ali-tldr-color'            => $color( 'text_color' ),
		'--ali-tldr-bg'               => $color( 'box_bg' ),
		'--ali-tldr-font-style'       => 'italic' === $s['font_style'] ? 'italic' : 'normal',
		'--ali-tldr-font-weight'      => (string) absint( $s['font_weight'] ),
		'--ali-tldr-font-size'        => preg_match( '/^\d+(\.\d+)?(px|rem|em)$/', $s['font_size'] ) ? $s['font_size'] : $defaults['font_size'],
		'--ali-tldr-font-family'      => ali_tldr_font_stack( $s['font_family'] ),
		'--ali-tldr-btn-bg'           => $color( 'btn_bg' ),
		'--ali-tldr-btn-color'        => $color( 'btn_color' ),
		'--ali-tldr-btn-border'       => $color( 'btn_border' ),
		'--ali-tldr-btn-bg-hover'     => $color( 'btn_bg_hover' ),
		'--ali-tldr-btn-color-hover'  => $color( 'btn_color_hover' ),
		'--ali-tldr-btn-border-hover' => $color( 'btn_border_hover' ),
		'--ali-tldr-btn-radius'       => absint( $s['btn_radius'] ) . 'px',
		'--ali-tldr-btn-padding'      => isset( $paddings[ $s['btn_padding'] ] ) ? $paddings[ $s['btn_padding'] ] : $paddings['medium'],
	);

	$css = '';
	foreach ( $vars as $name => $value ) {
		$css .= $name . ':' . $value . ';';
	}
	return $css;
}

/**
 * Returns the WCAG contrast ratio between two hex colors (1 to 21).
 *
 * @param string $hex_a First color, e.g. "#ffffff".
 * @param string $hex_b Second color.
 * @return float
 */
function ali_tldr_contrast_ratio( $hex_a, $hex_b ) {
	$luminance = static function ( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$rgb = array();
		foreach ( array( 0, 2, 4 ) as $i ) {
			$c     = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$rgb[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
	};

	$l1 = $luminance( $hex_a );
	$l2 = $luminance( $hex_b );
	return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
}
