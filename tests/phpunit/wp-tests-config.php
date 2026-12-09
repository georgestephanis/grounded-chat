<?php
/**
 * WordPress test-suite config: core from Composer, database in SQLite (no MySQL or Docker).
 * Also read by the suite's separate install process, so the setup here is idempotent.
 *
 * @package Grounded_Chat
 */

$grounded_chat_root = dirname( __DIR__, 2 );
$grounded_chat_tmp  = $grounded_chat_root . '/tests/tmp';

define( 'ABSPATH', $grounded_chat_root . '/vendor/roots/wordpress-no-content/' );
define( 'WP_CONTENT_DIR', $grounded_chat_tmp . '/wp-content' );
define( 'WP_PLUGIN_DIR', $grounded_chat_root . '/vendor/wordpress/plugins' );
define( 'DB_PATH', $grounded_chat_tmp . '/test.sqlite' );

// Write the SQLite drop-in every run: it holds absolute paths, which change if the checkout moves.
if ( ! is_dir( WP_CONTENT_DIR . '/themes' ) ) {
	mkdir( WP_CONTENT_DIR . '/themes', 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Runs before WordPress loads.
}
$grounded_chat_sqlite = WP_PLUGIN_DIR . '/sqlite-database-integration';
file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions -- Runs before WordPress loads.
	WP_CONTENT_DIR . '/db.php',
	str_replace(
		array( '{SQLITE_IMPLEMENTATION_FOLDER_PATH}', '{SQLITE_PLUGIN}' ),
		array( $grounded_chat_sqlite, 'sqlite-database-integration/load.php' ),
		file_get_contents( $grounded_chat_sqlite . '/db.copy' ) // phpcs:ignore WordPress.WP.AlternativeFunctions
	)
);

define( 'DB_NAME', 'wordpress_test' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride

define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WPLANG', '' );
