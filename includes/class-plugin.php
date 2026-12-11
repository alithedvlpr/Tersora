<?php
/**
 * Main plugin class: wires all hooks.
 *
 * @package Tersora
 */

namespace Tersora;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the plugin.
 */
final class Plugin {

	/**
	 * Single instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings handler.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Returns the single instance, creating it on first call.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers hooks.
	 */
	private function __construct() {
		$this->settings = new Settings();
		$this->settings->register_hooks();

		( new Meta_Box() )->register_hooks();
		( new Rest() )->register_hooks();
		( new Frontend() )->register_hooks();
		( new Abilities() )->register_hooks();
		( new Auto_Generate() )->register_hooks();

		add_filter( 'plugin_action_links_' . plugin_basename( ALI_TLDR_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Activation: store the defaults once, autoloaded (needed on every front-end page).
	 */
	public static function activate() {
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', true );
		}
	}

	/**
	 * Deactivation: cancel queued background generations.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Auto_Generate::EVENT );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Auto_Generate::EVENT, array(), Auto_Generate::GROUP );
		}
	}

	/**
	 * Adds a "Settings" link to the plugin row on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . Settings::PAGE );
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'tersora' ) )
		);
		return $links;
	}
}
