<?php
/**
 * Plugin Name:       Tersora – AI Post Summaries
 * Plugin URI:        https://wordpress.org/plugins/tersora/
 * Description:       AI-generated TL;DR summaries for posts, shown inline or behind a "TL;DR" button. Built on the WordPress AI Client.
 * Version:           0.1.0
 * Requires at least: 7.0
 * Requires PHP:      7.4
 * Author:            Imran Ali
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tersora
 * Domain Path:       /languages
 *
 * @package Tersora
 */

defined( 'ABSPATH' ) || exit;

define( 'ALI_TLDR_VERSION', '0.1.0' );
define( 'ALI_TLDR_FILE', __FILE__ );
define( 'ALI_TLDR_PATH', plugin_dir_path( __FILE__ ) );
define( 'ALI_TLDR_URL', plugin_dir_url( __FILE__ ) );

require_once ALI_TLDR_PATH . 'includes/functions.php';
require_once ALI_TLDR_PATH . 'includes/class-settings.php';
require_once ALI_TLDR_PATH . 'includes/class-summarizer.php';
require_once ALI_TLDR_PATH . 'includes/class-rest.php';
require_once ALI_TLDR_PATH . 'includes/class-meta-box.php';
require_once ALI_TLDR_PATH . 'includes/class-frontend.php';
require_once ALI_TLDR_PATH . 'includes/class-abilities.php';
require_once ALI_TLDR_PATH . 'includes/class-auto-generate.php';
require_once ALI_TLDR_PATH . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'Tersora\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Tersora\\Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Tersora\\Plugin', 'instance' ) );
