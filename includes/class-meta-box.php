<?php
/**
 * "AI Summary" meta box and post meta.
 *
 * A classic meta box works in both the block editor and the classic editor.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Registers post meta and renders/saves the editor meta box.
 */
class Meta_Box {

	/** Nonce action and field name. */
	const NONCE = 'ali_tldr_meta_box';

	/**
	 * Hooks.
	 */
	public function register_hooks() {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'add_meta_boxes', array( $this, 'add' ), 10, 1 );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_panel' ) );
	}

	/**
	 * Registers the four post meta keys on every enabled post type.
	 */
	public function register_meta() {
		$keys = array(
			'_ali_tldr_summary'      => array(
				'type'              => 'string',
				'description'       => __( 'AI-generated TL;DR summary.', 'tersora' ),
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'_ali_tldr_generated_at' => array(
				'type'              => 'string',
				'description'       => __( 'When the summary was generated (ISO 8601, UTC).', 'tersora' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'_ali_tldr_content_hash' => array(
				'type'              => 'string',
				'description'       => __( 'MD5 of the post content when the summary was generated.', 'tersora' ),
				'sanitize_callback' => 'sanitize_key',
			),
			'_ali_tldr_hidden'       => array(
				'type'        => 'boolean',
				'description' => __( 'Hide the summary on this post.', 'tersora' ),
			),
		);

		foreach ( (array) ali_tldr_get_settings()['post_types'] as $post_type ) {
			foreach ( $keys as $key => $args ) {
				register_post_meta(
					$post_type,
					$key,
					array_merge(
						$args,
						array(
							'single'        => true,
							'show_in_rest'  => true,
							'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
								return current_user_can( 'edit_post', $post_id );
							},
						)
					)
				);
			}
		}
	}

	/**
	 * Adds the meta box to enabled post types.
	 *
	 * @param string $post_type Current post type.
	 */
	public function add( $post_type ) {
		if ( ! ali_tldr_is_enabled_post_type( $post_type ) ) {
			return;
		}
		add_meta_box(
			'ali-tldr-meta-box',
			__( 'AI Summary (TL;DR)', 'tersora' ),
			array( $this, 'render' ),
			$post_type,
			'side',
			'default',
			// The block editor uses the AI Summary panel (editor-panel.js) instead.
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Status line shown under the summary ("Generated on …").
	 *
	 * @param int $post_id Post ID.
	 * @return string Plain text (escape on output).
	 */
	public static function status_text( $post_id ) {
		$summary      = (string) get_post_meta( $post_id, '_ali_tldr_summary', true );
		$generated_at = (string) get_post_meta( $post_id, '_ali_tldr_generated_at', true );

		if ( '' === $summary ) {
			return __( 'No summary yet.', 'tersora' );
		}
		$timestamp = '' !== $generated_at ? strtotime( $generated_at ) : false;
		if ( ! $timestamp ) {
			return __( 'Summary written manually.', 'tersora' );
		}
		$date    = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
		$ai_hash = (string) get_post_meta( $post_id, '_ali_tldr_ai_hash', true );
		if ( '' !== $ai_hash && md5( $summary ) !== $ai_hash ) {
			return sprintf(
				/* translators: %s: date and time. */
				__( 'Generated on %s, then edited by hand. Auto-generate won\'t replace it.', 'tersora' ),
				$date
			);
		}
		return sprintf(
			/* translators: %s: date and time. */
			__( 'Generated on %s', 'tersora' ),
			$date
		);
	}

	/**
	 * Whether the post content changed since the summary was generated.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function is_stale( $post ) {
		$hash = (string) get_post_meta( $post->ID, '_ali_tldr_content_hash', true );
		return '' !== $hash
			&& '' !== (string) get_post_meta( $post->ID, '_ali_tldr_summary', true )
			&& Summarizer::content_hash( $post ) !== $hash;
	}

	/**
	 * Renders the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 */
	public function render( $post ) {
		$summary   = (string) get_post_meta( $post->ID, '_ali_tldr_summary', true );
		$hidden    = (bool) get_post_meta( $post->ID, '_ali_tldr_hidden', true );
		$ai_ready  = Settings::ai_available();
		$btn_label = '' === $summary ? __( 'Generate summary', 'tersora' ) : __( 'Regenerate summary', 'tersora' );

		wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
		?>
		<input type="hidden" name="ali_tldr_summary_loaded" value="<?php echo esc_attr( md5( trim( $summary ) ) ); ?>" />
		<div class="ali-tldr-meta" data-post-id="<?php echo esc_attr( $post->ID ); ?>">
			<p>
				<label for="ali-tldr-summary" class="screen-reader-text"><?php esc_html_e( 'Summary', 'tersora' ); ?></label>
				<textarea id="ali-tldr-summary" name="ali_tldr_summary" rows="7" class="widefat"
					placeholder="<?php esc_attr_e( 'Generate a summary with AI, or write your own.', 'tersora' ); ?>"><?php echo esc_textarea( $summary ); ?></textarea>
			</p>

			<p class="ali-tldr-meta__status description" role="status" aria-live="polite"><?php echo esc_html( self::status_text( $post->ID ) ); ?></p>

			<?php if ( Auto_Generate::is_pending( $post->ID ) ) : ?>
				<p class="ali-tldr-meta__pending description"><?php esc_html_e( 'A new summary is being generated in the background. Reload this screen in a minute to see it.', 'tersora' ); ?></p>
			<?php endif; ?>

			<?php
			$auto_error = (string) get_post_meta( $post->ID, '_ali_tldr_error', true );
			if ( '' !== $auto_error ) :
				?>
				<div class="ali-tldr-meta__auto-error notice notice-warning inline"><p>
					<?php
					/* translators: %s: error message. */
					echo esc_html( sprintf( __( 'Automatic generation failed: %s', 'tersora' ), $auto_error ) );
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( self::is_stale( $post ) ) : ?>
				<p class="ali-tldr-meta__stale description"><strong><?php esc_html_e( 'The post has changed since this summary was generated. Regenerate it?', 'tersora' ); ?></strong></p>
			<?php endif; ?>

			<div class="ali-tldr-meta__error notice notice-error inline" hidden><p></p></div>
			<div class="ali-tldr-meta__note notice notice-info inline" hidden><p></p></div>

			<p>
				<button type="button" class="button ali-tldr-meta__generate"<?php disabled( ! $ai_ready ); ?>><?php echo esc_html( $btn_label ); ?></button>
				<span class="spinner" style="float:none;margin-top:4px"></span>
			</p>

			<?php if ( $ai_ready ) : ?>
				<p class="description"><?php esc_html_e( 'Uses the last saved version of the post. You can edit the result before publishing.', 'tersora' ); ?></p>
			<?php elseif ( current_user_can( 'manage_options' ) ) : ?>
				<p class="description">
					<?php esc_html_e( 'No AI provider is connected.', 'tersora' ); ?>
					<a href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Connect one under Settings → Connectors.', 'tersora' ); ?></a>
				</p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'No AI provider is connected. Ask a site administrator to connect one.', 'tersora' ); ?></p>
			<?php endif; ?>

			<p>
				<label>
					<input type="checkbox" name="ali_tldr_hidden" value="1"<?php checked( $hidden ); ?> />
					<?php esc_html_e( 'Hide summary on this post', 'tersora' ); ?>
				</label>
			</p>
		</div>
		<?php
	}

	/**
	 * Saves the textarea and checkbox when the post is saved.
	 *
	 * In the block editor this runs on the separate request WordPress sends
	 * for classic meta boxes right after the post itself is saved.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function save( $post_id, $post ) {
		if ( ! isset( $_POST[ self::NONCE . '_nonce' ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! ali_tldr_is_enabled_post_type( $post->post_type ) ) {
			return;
		}

		$summary = isset( $_POST['ali_tldr_summary'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ali_tldr_summary'] ) ) : '';
		$summary = trim( str_replace( "\r\n", "\n", $summary ) ); // Browsers send textarea newlines as \r\n.
		$loaded  = isset( $_POST['ali_tldr_summary_loaded'] ) ? sanitize_key( wp_unslash( $_POST['ali_tldr_summary_loaded'] ) ) : '';

		// Only write if the author changed the text since the screen loaded, so
		// nothing saved meanwhile (e.g. by background generation after
		// publishing) is overwritten by the old, untouched value.
		if ( md5( $summary ) !== $loaded ) {
			if ( '' === $summary ) {
				delete_post_meta( $post_id, '_ali_tldr_summary' );
				delete_post_meta( $post_id, '_ali_tldr_generated_at' );
				delete_post_meta( $post_id, '_ali_tldr_content_hash' );
			} elseif ( get_post_meta( $post_id, '_ali_tldr_summary', true ) !== $summary ) {
				// Edited by hand: keep "generated on" and the content hash as they are.
				update_post_meta( $post_id, '_ali_tldr_summary', wp_slash( $summary ) );
				delete_post_meta( $post_id, '_ali_tldr_error' );
			}
		}

		if ( ! empty( $_POST['ali_tldr_hidden'] ) ) {
			update_post_meta( $post_id, '_ali_tldr_hidden', true );
		} else {
			delete_post_meta( $post_id, '_ali_tldr_hidden' );
		}
	}

	/**
	 * Loads the meta box script on edit screens of enabled post types only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || $screen->is_block_editor() || ! ali_tldr_is_enabled_post_type( $screen->post_type ) ) {
			return; // The block editor uses enqueue_panel() instead.
		}

		wp_enqueue_script(
			'ali-tldr-meta-box',
			ALI_TLDR_URL . 'assets/js/meta-box.js',
			array( 'wp-api-fetch' ),
			ALI_TLDR_VERSION,
			array( 'in_footer' => true )
		);
		wp_add_inline_script(
			'ali-tldr-meta-box',
			'window.aliTldrMetaBox = ' . wp_json_encode(
				array(
					'path'         => '/' . Rest::ROUTE_NAMESPACE . '/generate',
					'progressPath' => '/' . Rest::ROUTE_NAMESPACE . '/progress',
					'i18n'         => array(
						'generating'   => __( 'Generating summary…', 'tersora' ),
						'regenerate'   => __( 'Regenerate summary', 'tersora' ),
						'confirm'      => __( 'Replace the current summary with a new AI summary?', 'tersora' ),
						'genericError' => __( 'Could not generate the summary. Please try again.', 'tersora' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Block editor: the "AI Summary" panel in the Post settings sidebar.
	 * Only on edit screens of enabled post types (not the Site Editor).
	 */
	public function enqueue_panel() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! ali_tldr_is_enabled_post_type( $screen->post_type ) ) {
			return;
		}

		wp_enqueue_script(
			'ali-tldr-editor-panel',
			ALI_TLDR_URL . 'assets/js/editor-panel.js',
			array( 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-core-data', 'wp-api-fetch', 'wp-i18n', 'wp-preferences' ),
			ALI_TLDR_VERSION,
			array( 'in_footer' => true )
		);
		wp_add_inline_script(
			'ali-tldr-editor-panel',
			'window.aliTldrPanel = ' . wp_json_encode(
				array(
					// Only administrators can change connectors.
					'connectorsUrl' => current_user_can( 'manage_options' ) ? admin_url( 'options-connectors.php' ) : '',
				)
			) . ';',
			'before'
		);
		wp_set_script_translations( 'ali-tldr-editor-panel', 'tersora', ALI_TLDR_PATH . 'languages' );

		wp_enqueue_style( 'ali-tldr-editor-panel', ALI_TLDR_URL . 'assets/css/editor-panel.css', array( 'wp-components' ), ALI_TLDR_VERSION );
	}
}
