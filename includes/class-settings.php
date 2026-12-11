<?php
/**
 * Settings page (Settings → Tersora) built with the Settings API.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Registers, renders and sanitizes the plugin settings.
 */
class Settings {

	/** Option name (single array). */
	const OPTION = 'ali_tldr_settings';

	/** Settings API option group. */
	const GROUP = 'ali_tldr_settings_group';

	/** Admin page slug. */
	const PAGE = 'tersora';

	/** Minimum WCAG AA contrast ratio for normal text. */
	const MIN_CONTRAST = 4.5;

	/**
	 * Settings errors already added in this request (prevents duplicates when
	 * WordPress runs the sanitize callback twice on a first save).
	 *
	 * @var string[]
	 */
	private static $added_errors = array();

	/**
	 * Hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Default values for every setting.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'display_mode'       => 'button',
			'placement'          => 'before_content',
			'post_types'         => array( 'post' ),
			'length'             => 'short',
			'format'             => 'paragraph',
			'auto_generate'      => 'off',
			'label'              => __( 'TL;DR', 'tersora' ),
			'text_color'         => '#1e1e1e',
			'box_bg'             => '#f6f7f7',
			'font_style'         => 'normal',
			'font_weight'        => '400',
			'font_size'          => '1em',
			'font_family'        => 'inherit',
			'btn_align'          => 'left',
			'btn_label'          => __( 'TL;DR', 'tersora' ),
			'btn_label_expanded' => __( 'Hide summary', 'tersora' ),
			'btn_bg'             => '#2271b1',
			'btn_color'          => '#ffffff',
			'btn_border'         => '#2271b1',
			'btn_bg_hover'       => '#135e96',
			'btn_color_hover'    => '#ffffff',
			'btn_border_hover'   => '#135e96',
			'btn_radius'         => 4,
			'btn_padding'        => 'medium',
		);
	}

	/**
	 * Allowed values (and their labels) for every select field.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function choices() {
		return array(
			'display_mode'  => array(
				'inline' => __( 'Inline – summary box always visible', 'tersora' ),
				'button' => __( 'Button – summary revealed by a TL;DR button', 'tersora' ),
			),
			'placement'     => array(
				'before_content' => __( 'Before content (right after the title)', 'tersora' ),
				'after_content'  => __( 'After content', 'tersora' ),
				'manual'         => __( 'Manual – block or [ali_tldr_summary] shortcode only', 'tersora' ),
			),
			'length'        => array(
				/* translators: %d: number of words. */
				'short'  => sprintf( __( 'Short (about %d words)', 'tersora' ), Summarizer::LENGTH_WORDS['short'] ),
				/* translators: %d: number of words. */
				'medium' => sprintf( __( 'Medium (about %d words)', 'tersora' ), Summarizer::LENGTH_WORDS['medium'] ),
				/* translators: %d: number of words. */
				'long'   => sprintf( __( 'Long (about %d words)', 'tersora' ), Summarizer::LENGTH_WORDS['long'] ),
			),
			'format'        => array(
				'paragraph' => __( 'Paragraph', 'tersora' ),
				'bullets'   => __( 'Bullet list', 'tersora' ),
			),
			'auto_generate' => array(
				'off'            => __( 'Off', 'tersora' ),
				'publish'        => __( 'Generate when publishing (if summary is missing)', 'tersora' ),
				'publish_update' => __( 'Generate when publishing and when content changes', 'tersora' ),
			),
			'font_style'    => array(
				'normal' => __( 'Normal', 'tersora' ),
				'italic' => __( 'Italic', 'tersora' ),
			),
			'font_weight'   => array(
				'400' => __( '400 – Regular', 'tersora' ),
				'500' => __( '500 – Medium', 'tersora' ),
				'600' => __( '600 – Semi-bold', 'tersora' ),
				'700' => __( '700 – Bold', 'tersora' ),
			),
			'font_family'   => array(
				'inherit' => __( 'Theme font (inherit)', 'tersora' ),
				'system'  => __( 'System sans-serif', 'tersora' ),
				'serif'   => __( 'Serif', 'tersora' ),
				'mono'    => __( 'Monospace', 'tersora' ),
			),
			'btn_align'     => array(
				'left'   => __( 'Left', 'tersora' ),
				'center' => __( 'Center', 'tersora' ),
				'right'  => __( 'Right', 'tersora' ),
			),
			'btn_padding'   => array(
				'small'  => __( 'Small', 'tersora' ),
				'medium' => __( 'Medium', 'tersora' ),
				'large'  => __( 'Large', 'tersora' ),
			),
		);
	}

	/**
	 * Tabs: slug => label. Each tab except Preview is a Settings API "page" of sections.
	 *
	 * @return array<string, string>
	 */
	private function tabs() {
		return array(
			'general' => __( 'General', 'tersora' ),
			'summary' => __( 'Summary style', 'tersora' ),
			'button'  => __( 'Button style', 'tersora' ),
			'preview' => __( 'Preview', 'tersora' ),
		);
	}

	/**
	 * Adds Settings → Tersora.
	 */
	public function add_page() {
		add_options_page(
			__( 'Tersora Settings', 'tersora' ),
			__( 'Tersora', 'tersora' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Registers the setting, sections and fields.
	 */
	public function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);

		$sections = array(
			'general' => array(
				'ali_tldr_display' => __( 'Display', 'tersora' ),
				'ali_tldr_ai'      => __( 'AI summary', 'tersora' ),
			),
			'summary' => array(
				'ali_tldr_summary_style' => __( 'Summary box', 'tersora' ),
			),
			'button'  => array(
				'ali_tldr_button_text'   => __( 'Button text & layout', 'tersora' ),
				'ali_tldr_button_colors' => __( 'Button colors', 'tersora' ),
			),
		);
		foreach ( $sections as $tab => $tab_sections ) {
			foreach ( $tab_sections as $id => $title ) {
				add_settings_section( $id, $title, '__return_false', self::PAGE . '-' . $tab );
			}
		}

		foreach ( $this->fields() as $key => $field ) {
			add_settings_field(
				'ali_tldr_' . $key,
				$field['title'],
				array( $this, 'render_field' ),
				self::PAGE . '-' . $field['tab'],
				$field['section'],
				array_merge(
					$field,
					array(
						'key'       => $key,
						'label_for' => in_array( $field['type'], array( 'checkboxes' ), true ) ? '' : 'ali-tldr-' . $key,
					)
				)
			);
		}
	}

	/**
	 * Field definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function fields() {
		$display = array(
			'tab'     => 'general',
			'section' => 'ali_tldr_display',
		);
		$ai      = array(
			'tab'     => 'general',
			'section' => 'ali_tldr_ai',
		);
		$summary = array(
			'tab'     => 'summary',
			'section' => 'ali_tldr_summary_style',
		);
		$btn     = array(
			'tab'     => 'button',
			'section' => 'ali_tldr_button_text',
		);
		$colors  = array(
			'tab'     => 'button',
			'section' => 'ali_tldr_button_colors',
		);

		return array(
			'display_mode'       => $display + array(
				'title' => __( 'Display mode', 'tersora' ),
				'type'  => 'select',
			),
			'placement'          => $display + array(
				'title' => __( 'Placement', 'tersora' ),
				'type'  => 'select',
				'desc'  => __( 'Also used for the inline box position.', 'tersora' ),
			),
			'post_types'         => $display + array(
				'title' => __( 'Enabled post types', 'tersora' ),
				'type'  => 'checkboxes',
			),
			'length'             => $ai + array(
				'title' => __( 'Summary length', 'tersora' ),
				'type'  => 'select',
				'desc'  => __( 'About 1–2, 3–4 or 5–6 sentences or bullet points. Short posts get a shorter summary, so it is never more than about a third of the post.', 'tersora' ),
			),
			'format'             => $ai + array(
				'title' => __( 'Output format', 'tersora' ),
				'type'  => 'select',
			),
			'auto_generate'      => $ai + array(
				'title' => __( 'Auto-generate summary', 'tersora' ),
				'type'  => 'select',
				'desc'  => __( 'Runs in the background after you save. Summaries you wrote or edited yourself are never replaced.', 'tersora' ),
			),
			'label'              => $summary + array(
				'title' => __( 'Heading label', 'tersora' ),
				'type'  => 'text',
			),
			'text_color'         => $summary + array(
				'title' => __( 'Text color', 'tersora' ),
				'type'  => 'color',
			),
			'box_bg'             => $summary + array(
				'title' => __( 'Background color', 'tersora' ),
				'type'  => 'color',
			),
			'font_style'         => $summary + array(
				'title' => __( 'Font style', 'tersora' ),
				'type'  => 'select',
			),
			'font_weight'        => $summary + array(
				'title' => __( 'Font weight', 'tersora' ),
				'type'  => 'select',
			),
			'font_size'          => $summary + array(
				'title' => __( 'Font size', 'tersora' ),
				'type'  => 'font_size',
				'desc'  => __( 'A number followed by px, rem or em. 1em (the default) matches the size of the post text; 16px or 1rem stays the same in every theme.', 'tersora' ),
			),
			'font_family'        => $summary + array(
				'title' => __( 'Font family', 'tersora' ),
				'type'  => 'select',
				'desc'  => __( 'System fonts only – nothing is loaded from external servers.', 'tersora' ),
			),
			'btn_label'          => $btn + array(
				'title' => __( 'Button label', 'tersora' ),
				'type'  => 'text',
			),
			'btn_label_expanded' => $btn + array(
				'title' => __( 'Expanded label', 'tersora' ),
				'type'  => 'text',
				'desc'  => __( 'Shown on the button while the summary is open.', 'tersora' ),
			),
			'btn_align'          => $btn + array(
				'title' => __( 'Alignment', 'tersora' ),
				'type'  => 'select',
			),
			'btn_radius'         => $btn + array(
				'title' => __( 'Border radius (px)', 'tersora' ),
				'type'  => 'number',
				'min'   => 0,
				'max'   => 50,
			),
			'btn_padding'        => $btn + array(
				'title' => __( 'Padding', 'tersora' ),
				'type'  => 'select',
			),
			'btn_bg'             => $colors + array(
				'title' => __( 'Background', 'tersora' ),
				'type'  => 'color',
			),
			'btn_color'          => $colors + array(
				'title' => __( 'Text', 'tersora' ),
				'type'  => 'color',
			),
			'btn_border'         => $colors + array(
				'title' => __( 'Border', 'tersora' ),
				'type'  => 'color',
			),
			'btn_bg_hover'       => $colors + array(
				'title' => __( 'Background (hover & focus)', 'tersora' ),
				'type'  => 'color',
			),
			'btn_color_hover'    => $colors + array(
				'title' => __( 'Text (hover & focus)', 'tersora' ),
				'type'  => 'color',
			),
			'btn_border_hover'   => $colors + array(
				'title' => __( 'Border (hover & focus)', 'tersora' ),
				'type'  => 'color',
			),
		);
	}

	/**
	 * Public post types an admin can enable (attachments excluded).
	 *
	 * @return array<string, string> name => label
	 */
	private function post_type_options() {
		$options = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$options[ $type->name ] = $type->labels->singular_name;
		}
		return $options;
	}

	/**
	 * Renders one field.
	 *
	 * @param array<string, mixed> $args Field args from add_settings_field().
	 */
	public function render_field( $args ) {
		$settings = ali_tldr_get_settings();
		$defaults = self::defaults();
		$key      = $args['key'];
		$value    = $settings[ $key ];
		$id       = 'ali-tldr-' . $key;
		$name     = self::OPTION . '[' . $key . ']';
		$choices  = self::choices();

		switch ( $args['type'] ) {
			case 'select':
				printf( '<select id="%s" name="%s" data-ali-tldr-key="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( $key ) );
				foreach ( $choices[ $key ] as $option => $label ) {
					// The font stack lets the live preview show the real font without a round trip.
					$stack = 'font_family' === $key ? sprintf( ' data-stack="%s"', esc_attr( ali_tldr_font_stack( $option ) ) ) : '';
					printf(
						'<option value="%s"%s%s>%s</option>',
						esc_attr( $option ),
						selected( (string) $value, (string) $option, false ),
						$stack, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
						esc_html( $label )
					);
				}
				echo '</select>';
				break;

			case 'checkboxes':
				echo '<fieldset><legend class="screen-reader-text">' . esc_html( $args['title'] ) . '</legend>';
				foreach ( $this->post_type_options() as $type => $label ) {
					printf(
						'<label style="display:block"><input type="checkbox" name="%s[]" value="%s"%s /> %s</label>',
						esc_attr( $name ),
						esc_attr( $type ),
						checked( in_array( $type, (array) $value, true ), true, false ),
						esc_html( $label )
					);
				}
				echo '</fieldset>';
				break;

			case 'color':
				// wp-color-picker turns this text field into a picker (see admin.js).
				printf(
					'<input type="text" id="%s" name="%s" value="%s" class="ali-tldr-color-field" data-default-color="%s" data-ali-tldr-key="%s" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $value ),
					esc_attr( $defaults[ $key ] ),
					esc_attr( $key )
				);
				break;

			case 'number':
				printf(
					'<input type="number" id="%s" name="%s" value="%s" min="%d" max="%d" step="1" class="small-text" data-ali-tldr-key="%s" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $value ),
					(int) $args['min'],
					(int) $args['max'],
					esc_attr( $key )
				);
				break;

			case 'font_size':
				printf(
					'<input type="text" id="%s" name="%s" value="%s" class="small-text" data-ali-tldr-key="%s" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $value ),
					esc_attr( $key )
				);
				break;

			default: // text.
				printf(
					'<input type="text" id="%s" name="%s" value="%s" class="regular-text" data-ali-tldr-key="%s" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $value ),
					esc_attr( $key )
				);
		}

		if ( ! empty( $args['desc'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['desc'] ) );
		}
	}

	/**
	 * Sanitizes the whole settings array. Every value is whitelisted;
	 * anything invalid falls back to its default.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ) {
		$defaults = self::defaults();

		if ( ! is_array( $input ) ) {
			return $defaults;
		}

		// "Reset to defaults" button.
		if ( ! empty( $input['_reset'] ) ) {
			$this->add_error( 'ali_tldr_reset', __( 'Settings reset to defaults.', 'tersora' ), 'success' );
			return $defaults;
		}

		/*
		 * WordPress only adds its own "Settings saved." notice when no other notice
		 * exists, so add it here to keep it visible alongside any warnings below.
		 */
		$this->add_error( 'ali_tldr_saved', __( 'Settings saved.', 'tersora' ), 'success' );

		$clean = array();

		// Select fields.
		foreach ( self::choices() as $key => $allowed ) {
			$value         = isset( $input[ $key ] ) ? (string) $input[ $key ] : '';
			$clean[ $key ] = array_key_exists( $value, $allowed ) ? $value : $defaults[ $key ];
		}

		// Post types: unchecked boxes send nothing, so a missing key means "none".
		$types               = isset( $input['post_types'] ) ? array_map( 'sanitize_key', (array) $input['post_types'] ) : array();
		$clean['post_types'] = array_values( array_intersect( $types, array_keys( $this->post_type_options() ) ) );

		// Labels.
		foreach ( array( 'label', 'btn_label', 'btn_label_expanded' ) as $key ) {
			$value         = isset( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '';
			$clean[ $key ] = '' !== $value ? $value : $defaults[ $key ];
		}

		// Colors.
		foreach ( array( 'text_color', 'box_bg', 'btn_bg', 'btn_color', 'btn_border', 'btn_bg_hover', 'btn_color_hover', 'btn_border_hover' ) as $key ) {
			$value         = isset( $input[ $key ] ) ? sanitize_hex_color( $input[ $key ] ) : '';
			$clean[ $key ] = $value ? strtolower( $value ) : $defaults[ $key ];
		}

		// Font size: number + px|rem|em.
		$size = isset( $input['font_size'] ) ? strtolower( trim( (string) $input['font_size'] ) ) : '';
		if ( preg_match( '/^\d+(\.\d+)?(px|rem|em)$/', $size ) ) {
			$clean['font_size'] = $size;
		} else {
			$clean['font_size'] = $defaults['font_size'];
			if ( '' !== $size ) {
				$this->add_error( 'ali_tldr_font_size', __( 'Font size must be a number followed by px, rem or em. The default was used instead.', 'tersora' ), 'warning' );
			}
		}

		// Border radius: 0–50.
		$clean['btn_radius'] = isset( $input['btn_radius'] ) ? min( 50, absint( $input['btn_radius'] ) ) : $defaults['btn_radius'];

		$this->warn_about_contrast( $clean );

		if ( empty( $clean['post_types'] ) ) {
			$this->add_error( 'ali_tldr_no_post_types', __( 'No post types are enabled, so summaries will not appear anywhere.', 'tersora' ), 'warning' );
		}

		// Keep the same key order as the defaults.
		return array_merge( $defaults, $clean );
	}

	/**
	 * Adds a warning for every text/background pair below the WCAG AA ratio.
	 *
	 * @param array<string, mixed> $s Sanitized settings.
	 */
	private function warn_about_contrast( $s ) {
		foreach ( $this->contrast_pairs() as $code => $pair ) {
			$ratio = ali_tldr_contrast_ratio( $s[ $pair['fg'] ], $s[ $pair['bg'] ] );
			if ( $ratio < self::MIN_CONTRAST ) {
				$this->add_error(
					'ali_tldr_contrast_' . $code,
					sprintf(
						/* translators: 1: color pair name, 2: contrast ratio, 3: minimum ratio. */
						__( 'Low contrast for %1$s: %2$s:1 (aim for at least %3$s:1).', 'tersora' ),
						$pair['label'],
						number_format_i18n( $ratio, 2 ),
						number_format_i18n( self::MIN_CONTRAST, 1 )
					),
					'warning'
				);
			}
		}
	}

	/**
	 * Color pairs checked for contrast.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function contrast_pairs() {
		return array(
			'summary'   => array(
				'fg'    => 'text_color',
				'bg'    => 'box_bg',
				'label' => __( 'summary text on its background', 'tersora' ),
			),
			'btn'       => array(
				'fg'    => 'btn_color',
				'bg'    => 'btn_bg',
				'label' => __( 'button text', 'tersora' ),
			),
			'btn_hover' => array(
				'fg'    => 'btn_color_hover',
				'bg'    => 'btn_bg_hover',
				'label' => __( 'button text on hover & focus', 'tersora' ),
			),
		);
	}

	/**
	 * Adds a settings error once per request.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param string $type    error|success|warning|info.
	 */
	private function add_error( $code, $message, $type ) {
		if ( in_array( $code, self::$added_errors, true ) ) {
			return;
		}
		self::$added_errors[] = $code;
		add_settings_error( self::OPTION, $code, $message, $type );
	}

	/**
	 * Whether an AI provider that can generate text is connected.
	 * Neither check makes an API call.
	 *
	 * @return bool
	 */
	public static function ai_available() {
		if ( ! function_exists( 'wp_supports_ai' ) || ! function_exists( 'wp_ai_client_prompt' ) || ! wp_supports_ai() ) {
			return false;
		}
		try {
			return true === wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Loads assets on this settings screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ) {
		if ( 'settings_page_' . self::PAGE !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'ali-tldr-frontend' ); // Registered (with the CSS variables) in Frontend::register_assets().
		wp_enqueue_style( 'ali-tldr-admin', ALI_TLDR_URL . 'assets/css/admin.css', array( 'wp-color-picker', 'ali-tldr-frontend' ), ALI_TLDR_VERSION );

		wp_enqueue_script(
			'ali-tldr-admin',
			ALI_TLDR_URL . 'assets/js/admin.js',
			array( 'wp-color-picker' ),
			ALI_TLDR_VERSION,
			array( 'in_footer' => true )
		);
	}

	/**
	 * Renders the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tabs = $this->tabs();
		// Tab to open after saving; only used to pick a UI tab, never stored.
		$active = isset( $_GET['ali-tldr-tab'] ) ? sanitize_key( wp_unslash( $_GET['ali-tldr-tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'general';
		}
		?>
		<div class="wrap ali-tldr-settings">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php if ( ! self::ai_available() ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php esc_html_e( 'No AI provider is connected, so summaries cannot be generated yet.', 'tersora' ); ?>
						<a href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Connect one under Settings → Connectors.', 'tersora' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<?php /* Tabs are hidden until admin.js runs; without JS every section shows stacked. */ ?>
			<div class="ali-tldr-tabs nav-tab-wrapper" role="tablist" aria-label="<?php esc_attr_e( 'Tersora settings', 'tersora' ); ?>" hidden>
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<button type="button" role="tab" class="nav-tab<?php echo $slug === $active ? ' nav-tab-active' : ''; ?>"
						id="ali-tldr-tab-<?php echo esc_attr( $slug ); ?>"
						data-ali-tldr-tab="<?php echo esc_attr( $slug ); ?>"
						aria-controls="ali-tldr-panel-<?php echo esc_attr( $slug ); ?>"
						aria-selected="<?php echo $slug === $active ? 'true' : 'false'; ?>"
						tabindex="<?php echo $slug === $active ? '0' : '-1'; ?>">
						<?php echo esc_html( $label ); ?>
					</button>
				<?php endforeach; ?>
			</div>

			<form method="post" action="options.php" class="ali-tldr-form">
				<?php settings_fields( self::GROUP ); ?>

				<?php foreach ( $tabs as $slug => $label ) : ?>
					<div class="ali-tldr-panel" id="ali-tldr-panel-<?php echo esc_attr( $slug ); ?>" role="tabpanel"
						aria-labelledby="ali-tldr-tab-<?php echo esc_attr( $slug ); ?>" data-ali-tldr-panel="<?php echo esc_attr( $slug ); ?>">
						<h2 class="ali-tldr-panel__title"><?php echo esc_html( $label ); ?></h2>
						<?php
						if ( 'preview' === $slug ) {
							$this->render_preview();
						} else {
							do_settings_sections( self::PAGE . '-' . $slug );
						}
						?>
					</div>
				<?php endforeach; ?>

				<p class="submit ali-tldr-actions">
					<?php submit_button( __( 'Save Changes', 'tersora' ), 'primary', 'submit', false ); ?>
					<button type="submit" name="<?php echo esc_attr( self::OPTION ); ?>[_reset]" value="1" class="button button-secondary ali-tldr-reset"
						data-confirm="<?php esc_attr_e( 'Reset all Tersora settings to their defaults?', 'tersora' ); ?>">
						<?php esc_html_e( 'Reset to defaults', 'tersora' ); ?>
					</button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Live preview of the inline box and the button (styles update via admin.js).
	 */
	private function render_preview() {
		$s      = ali_tldr_get_settings();
		$sample = __( 'WordPress 7.0 adds a built-in AI Client, so plugins can call any connected AI provider through one API. Site owners manage keys under Settings → Connectors.', 'tersora' );
		?>
		<p class="description"><?php esc_html_e( 'Changes show here instantly. Save to apply them to your site.', 'tersora' ); ?></p>

		<div class="ali-tldr-contrast-warnings" aria-live="polite">
			<?php foreach ( $this->contrast_pairs() as $code => $pair ) : ?>
				<div class="notice notice-warning inline ali-tldr-contrast" data-fg="<?php echo esc_attr( $pair['fg'] ); ?>" data-bg="<?php echo esc_attr( $pair['bg'] ); ?>" hidden>
					<p>
						<?php
						printf(
							/* translators: 1: color pair name, 2: minimum ratio. */
							esc_html__( 'Low contrast for %1$s (aim for at least %2$s:1).', 'tersora' ),
							esc_html( $pair['label'] ),
							esc_html( number_format_i18n( self::MIN_CONTRAST, 1 ) )
						);
						?>
						<strong class="ali-tldr-contrast__ratio"></strong>
					</p>
				</div>
			<?php endforeach; ?>
		</div>

		<div class="ali-tldr-preview">
			<h3><?php esc_html_e( 'Inline mode', 'tersora' ); ?></h3>
			<div class="ali-tldr ali-tldr--inline">
				<div class="ali-tldr__summary">
					<p class="ali-tldr__heading" data-ali-tldr-text="label"><?php echo esc_html( $s['label'] ); ?></p>
					<p><?php echo esc_html( $sample ); ?></p>
				</div>
			</div>

			<h3><?php esc_html_e( 'Button mode', 'tersora' ); ?></h3>
			<div class="ali-tldr ali-tldr--button ali-tldr--align-<?php echo esc_attr( $s['btn_align'] ); ?>">
				<button type="button" class="ali-tldr__toggle" aria-expanded="false" aria-controls="ali-tldr-preview-summary"
					data-label="<?php echo esc_attr( $s['btn_label'] ); ?>" data-label-expanded="<?php echo esc_attr( $s['btn_label_expanded'] ); ?>">
					<?php echo esc_html( $s['btn_label'] ); ?>
				</button>
				<div id="ali-tldr-preview-summary" class="ali-tldr__summary" hidden>
					<p><?php echo esc_html( $sample ); ?></p>
				</div>
			</div>
		</div>
		<?php
	}
}
