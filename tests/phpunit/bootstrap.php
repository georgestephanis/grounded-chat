<?php
/**
 * PHPUnit bootstrap: the WordPress test suite (wp-phpunit) with this plugin loaded.
 *
 * @package Grounded_Chat
 */

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- How wp-phpunit finds its config.
require dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';

$grounded_chat_tests = dirname( __DIR__, 2 ) . '/vendor/wp-phpunit/wp-phpunit';
require $grounded_chat_tests . '/includes/functions.php';
tests_add_filter( 'muplugins_loaded', fn() => require dirname( __DIR__, 2 ) . '/grounded-chat.php' );
require $grounded_chat_tests . '/includes/bootstrap.php';
