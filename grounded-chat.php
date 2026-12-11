<?php
/**
 * Plugin Name:       Grounded Chat
 * Description:       An AI assistant that answers only from content you choose (retrieval-augmented generation) and cites its sources. Uses the site's AI connector. Adds a chat block that sits inline or opens from a floating button.
 * Version:           0.5.0
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Requires Plugins:  ai
 * Plugin URI:        https://github.com/georgestephanis/grounded-chat
 * Author:            George Stephanis
 * License:           GPL-2.0-or-later
 * Text Domain:       grounded-chat
 *
 * @package Grounded_Chat
 */

defined( 'ABSPATH' ) || exit;

const GROUNDED_CHAT_VERSION = '0.5.0';

require_once __DIR__ . '/includes/sources.php';
require_once __DIR__ . '/includes/jetpack-search.php';
require_once __DIR__ . '/includes/embeddings.php';
require_once __DIR__ . '/includes/ask.php';
require_once __DIR__ . '/includes/settings.php';

add_action(
	'init',
	fn() => register_block_type( __DIR__ . '/build/chat' )
);

// The editor needs the assistant's name and the source list for the block's settings.
add_action(
	'enqueue_block_editor_assets',
	function () {
		$sources = array();
		foreach ( grounded_chat_sources() as $id => $source ) {
			$sources[] = array(
				'value' => $id,
				'label' => $source['label'],
			);
		}
		wp_add_inline_script(
			generate_block_asset_handle( 'grounded-chat/chat', 'editorScript' ),
			'window.groundedChat = ' . wp_json_encode(
				array(
					'name'    => grounded_chat_name(),
					'sources' => $sources,
				)
			) . ';',
			'before'
		);
	}
);
