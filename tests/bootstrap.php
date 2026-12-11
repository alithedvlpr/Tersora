<?php
/**
 * PHPUnit bootstrap. Run with wp-env: `npm run test:php` (see readme.txt).
 *
 * @package Tersora
 */

$ali_tldr_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $ali_tldr_tests_dir ) {
	$ali_tldr_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

require_once dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $ali_tldr_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/tersora.php';
	}
);

require $ali_tldr_tests_dir . '/includes/bootstrap.php';
// The settings sanitizer reports notices with add_settings_error(), an admin function.
require_once ABSPATH . 'wp-admin/includes/template.php';
