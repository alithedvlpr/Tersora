<?php
/**
 * Front-end output: the_content filter, shortcode, styles and script.
 *
 * The front end only displays the summary saved in post meta. It never calls AI.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the summary box (inline) or the TL;DR button (button mode).
 */
class Frontend {

	/** Shortcode tag. */
	const SHORTCODE = 'ali_tldr_summary';

	/** Block name. */
	const BLOCK = 'tersora/summary';

	/**
	 * How many times each post's summary was rendered on this page (keeps HTML ids unique).
	 *
	 * @var array<int, int>
	 */
	private static $rendered = array();

	/**
	 * Hooks.
	 */
	public function register_hooks() {
		add_action( 'init', array( $this, 'register_assets' ) );
		add_action( 'init', array( $this, 'register_block' ), 11 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue' ) );
		// Priority 20: after blocks (9), wpautop (10) and shortcodes (11), so
		// wpautop can't wrap the button in a <p>, and a summary placed by hand
		// is already rendered when we look for it.
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
	}

	/**
	 * Registers (does not load) the stylesheet and script. The settings are
	 * attached to the stylesheet as CSS variables, so wherever it loads
	 * (front end, block editor, settings preview) it has the saved styles.
	 */
	public function register_assets() {
		wp_register_style( 'ali-tldr-frontend', ALI_TLDR_URL . 'assets/css/frontend.css', array(), ALI_TLDR_VERSION );
		wp_add_inline_style( 'ali-tldr-frontend', '.ali-tldr{' . ali_tldr_css_vars( ali_tldr_get_settings() ) . '}' );
		wp_register_script(
			'ali-tldr-frontend',
			ALI_TLDR_URL . 'assets/js/frontend.js',
			array(),
			ALI_TLDR_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Registers the dynamic "TL;DR Summary" block (manual placement, e.g. under
	 * the Post Title block in a block theme template).
	 */
	public function register_block() {
		$block = register_block_type( ALI_TLDR_PATH . 'blocks/summary' );
		if ( $block && ! empty( $block->editor_script_handles ) ) {
			foreach ( $block->editor_script_handles as $handle ) {
				wp_set_script_translations( $handle, 'tersora', ALI_TLDR_PATH . 'languages' );
			}
		}
	}

	/**
	 * Whether the block is in the block theme template being shown
	 * (not in the post content, which the_content checks separately).
	 *
	 * @return bool
	 */
	private static function template_has_block() {
		global $_wp_current_template_content;
		return is_string( $_wp_current_template_content )
			&& false !== strpos( $_wp_current_template_content, '<!-- wp:' . self::BLOCK );
	}

	/**
	 * Loads assets in <head> on single posts that will show a summary, so the
	 * box is styled from the first paint. render() also enqueues as a fallback
	 * (e.g. a shortcode in a widget), in which case styles print in the footer.
	 */
	public function maybe_enqueue() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || ! self::has_visible_summary( $post->ID ) ) {
			return;
		}
		$settings = ali_tldr_get_settings();
		$auto     = 'manual' !== $settings['placement'] && ali_tldr_is_enabled_post_type( $post->post_type );
		if ( $auto || has_shortcode( $post->post_content, self::SHORTCODE ) || has_block( self::BLOCK, $post ) || self::template_has_block() ) {
			self::enqueue( $settings );
		}
	}

	/**
	 * Enqueues the stylesheet (with the settings as CSS variables) and,
	 * in button mode, the toggle script.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function enqueue( $settings ) {
		wp_enqueue_style( 'ali-tldr-frontend' );
		if ( 'button' === $settings['display_mode'] ) {
			wp_enqueue_script( 'ali-tldr-frontend' );
		}
	}

	/**
	 * Whether a post has a summary that may be shown.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_visible_summary( $post_id ) {
		return '' !== trim( (string) get_post_meta( $post_id, '_ali_tldr_summary', true ) )
			&& ! get_post_meta( $post_id, '_ali_tldr_hidden', true );
	}

	/**
	 * Adds the summary before or after the content of the main single post.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function filter_content( $content ) {
		if ( Summarizer::is_preparing() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post_id = get_the_ID();
		// Only the post this page is about (not e.g. a "related posts" list).
		if ( ! $post_id || get_queried_object_id() !== $post_id || post_password_required( $post_id ) ) {
			return $content;
		}

		$settings = ali_tldr_get_settings();
		if ( 'manual' === $settings['placement'] || ! ali_tldr_is_enabled_post_type( get_post_type( $post_id ) ) ) {
			return $content;
		}

		// The author placed it by hand (shortcode or block already rendered in
		// the content, or the block in the theme template); don't show it twice.
		if ( false !== strpos( $content, 'class="ali-tldr ali-tldr--' ) || self::template_has_block() ) {
			return $content;
		}

		$html = self::render( $post_id );
		if ( '' === $html ) {
			return $content;
		}
		return 'after_content' === $settings['placement'] ? $content . $html : $html . $content;
	}

	/**
	 * [ali_tldr_summary] or [ali_tldr_summary id="123"].
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		if ( Summarizer::is_preparing() ) {
			return '';
		}
		$atts    = shortcode_atts( array( 'id' => 0 ), $atts, self::SHORTCODE );
		$post_id = absint( $atts['id'] ) ? absint( $atts['id'] ) : get_the_ID();
		return $post_id ? self::render( $post_id ) : '';
	}

	/**
	 * Builds the summary HTML for a post ('' if there is nothing to show).
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function render( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! self::has_visible_summary( $post->ID ) ) {
			return '';
		}
		// Never reveal the summary of a post the visitor can't read.
		if ( ! is_post_publicly_viewable( $post ) && ! current_user_can( 'read_post', $post->ID ) ) {
			return '';
		}
		if ( post_password_required( $post ) ) {
			return '';
		}

		$settings = ali_tldr_get_settings();
		self::enqueue( $settings );

		self::$rendered[ $post->ID ] = isset( self::$rendered[ $post->ID ] ) ? self::$rendered[ $post->ID ] + 1 : 1;
		$id                          = 'ali-tldr-' . $post->ID . ( self::$rendered[ $post->ID ] > 1 ? '-' . self::$rendered[ $post->ID ] : '' );

		$body = self::format_summary( (string) get_post_meta( $post->ID, '_ali_tldr_summary', true ) );

		if ( 'button' === $settings['display_mode'] ) {
			$html = sprintf(
				'<div class="ali-tldr ali-tldr--button ali-tldr--align-%1$s">'
					. '<button type="button" class="ali-tldr__toggle" aria-expanded="false" aria-controls="%2$s" data-label="%3$s" data-label-expanded="%4$s">%3$s</button>'
					. '<div id="%2$s" class="ali-tldr__summary" hidden>%5$s</div>'
				. '</div>',
				esc_attr( $settings['btn_align'] ),
				esc_attr( $id ),
				esc_attr( $settings['btn_label'] ),
				esc_attr( $settings['btn_label_expanded'] ),
				$body // Built from escaped parts above and in format_summary().
			);
		} else {
			$html = sprintf(
				'<div class="ali-tldr ali-tldr--inline" id="%1$s">'
					. '<div class="ali-tldr__summary" role="note" aria-label="%2$s">'
						. '<p class="ali-tldr__heading">%3$s</p>%4$s'
					. '</div>'
				. '</div>',
				esc_attr( $id ),
				esc_attr__( 'Summary', 'tersora' ),
				esc_html( $settings['label'] ),
				$body
			);
		}

		/**
		 * Filters the summary HTML.
		 *
		 * @param string $html    HTML.
		 * @param int    $post_id Post ID.
		 */
		return (string) apply_filters( 'ali_tldr_summary_html', $html, $post->ID );
	}

	/**
	 * Turns the plain-text summary into HTML: lines starting with "- " become
	 * a bulleted list, other lines become paragraphs. Every line is escaped.
	 *
	 * @param string $summary Plain text.
	 * @return string
	 */
	public static function format_summary( $summary ) {
		$html  = '';
		$items = array();

		$flush = static function () use ( &$items, &$html ) {
			if ( $items ) {
				$html .= '<ul>' . implode( '', $items ) . '</ul>';
				$items = array();
			}
		};

		foreach ( preg_split( '/\R/', trim( $summary ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				$flush();
				continue;
			}
			if ( preg_match( '/^-\s+(.+)$/u', $line, $m ) ) {
				$items[] = '<li>' . esc_html( $m[1] ) . '</li>';
				continue;
			}
			$flush();
			$html .= '<p>' . esc_html( $line ) . '</p>';
		}
		$flush();

		return $html;
	}
}
