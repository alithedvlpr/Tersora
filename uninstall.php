<?php
/**
 * Runs when the plugin is deleted from Plugins → Installed Plugins.
 * Removes the settings and all Tersora post meta.
 *
 * @package Tersora
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'ali_tldr_settings' );
delete_option( 'ali_tldr_fallback_model' );
delete_option( 'ali_tldr_model_skips' );

foreach ( array( '_ali_tldr_summary', '_ali_tldr_generated_at', '_ali_tldr_content_hash', '_ali_tldr_hidden', '_ali_tldr_error', '_ali_tldr_ai_hash' ) as $ali_tldr_meta_key ) {
	delete_post_meta_by_key( $ali_tldr_meta_key );
}

// Background generations still waiting to run.
wp_clear_scheduled_hook( 'ali_tldr_generate_event' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'ali_tldr_generate_event', array(), 'tersora' );
}
