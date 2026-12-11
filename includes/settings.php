<?php
/**
 * Settings → Grounded Chat: the assistant's name, the default data source, which post types it
 * answers from, and the notice under the chat.
 *
 * @package Grounded_Chat
 */

defined( 'ABSPATH' ) || exit;

/**
 * The assistant's name, as members see it.
 *
 * @return string
 */
function grounded_chat_name() {
	$name = (string) get_option( 'grounded_chat_name', '' );
	return '' !== $name ? $name : __( 'Assistant', 'grounded-chat' );
}

/**
 * The data source used when a block or caller doesn't pick one.
 *
 * @return string
 */
function grounded_chat_default_source() {
	$sources = grounded_chat_sources();
	$id      = (string) get_option( 'grounded_chat_source', '' );
	return isset( $sources[ $id ] ) ? $id : (string) array_key_first( $sources );
}

/**
 * The short notice shown under every chat.
 *
 * @return string
 */
function grounded_chat_notice() {
	$notice = (string) get_option( 'grounded_chat_notice', '' );
	return '' !== $notice ? $notice : __( "Answers come only from this site's content and can be wrong. Check the sources.", 'grounded-chat' );
}

add_action(
	'admin_init',
	function () {
		$fields = array(
			'grounded_chat_name'   => __( 'Assistant name', 'grounded-chat' ),
			'grounded_chat_source' => __( 'Default data source', 'grounded-chat' ),
			'grounded_chat_notice' => __( 'Notice under the chat', 'grounded-chat' ),
		);
		add_settings_section( 'grounded_chat', '', '__return_null', 'grounded-chat' );
		foreach ( $fields as $option => $label ) {
			register_setting(
				'grounded-chat',
				$option,
				array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				)
			);
			add_settings_field(
				$option,
				$label,
				function () use ( $option ) {
					$value = (string) get_option( $option, '' );
					if ( 'grounded_chat_source' === $option ) {
						echo '<select id="' . esc_attr( $option ) . '" name="' . esc_attr( $option ) . '">';
						foreach ( grounded_chat_sources() as $id => $source ) {
							echo '<option value="' . esc_attr( $id ) . '"' . selected( grounded_chat_default_source(), $id, false ) . '>' . esc_html( $source['label'] ) . '</option>';
						}
						echo '</select><p class="description">' . esc_html__( 'A chat block can pick a different source in its settings.', 'grounded-chat' ) . '</p>';
						return;
					}
					$placeholder = 'grounded_chat_name' === $option ? __( 'Assistant', 'grounded-chat' ) : grounded_chat_notice();
					echo '<input class="regular-text" id="' . esc_attr( $option ) . '" name="' . esc_attr( $option ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
				},
				'grounded-chat',
				'grounded_chat',
				array( 'label_for' => $option )
			);
		}

		register_setting(
			'grounded-chat',
			'grounded_chat_post_types',
			array(
				'type'              => 'array',
				'default'           => array( 'post', 'page' ),
				'sanitize_callback' => fn( $types ) => array_values( array_intersect( (array) $types, grounded_chat_selectable_post_types() ) ),
			)
		);
		add_settings_field(
			'grounded_chat_post_types',
			__( 'Answer from', 'grounded-chat' ),
			function () {
				echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Answer from', 'grounded-chat' ) . '</legend>';
				// The hidden field makes unticking everything save as "none" rather than leave the option alone.
				echo '<input type="hidden" name="grounded_chat_post_types[]" value="">';
				$chosen = grounded_chat_post_types();
				$locked = grounded_chat_locked_post_types();
				foreach ( grounded_chat_selectable_post_types() as $name ) {
					echo '<label><input type="checkbox" name="grounded_chat_post_types[]" value="' . esc_attr( $name ) . '"' . checked( in_array( $name, $chosen, true ), true, false ) . disabled( in_array( $name, $locked, true ), true, false ) . '> ' . esc_html( get_post_type_object( $name )->labels->name ) . '</label><br>';
				}
				echo '<p class="description">' . esc_html__( 'Post types the "Published site content" source answers from. It skips drafts, password-protected posts, and posts the visitor can\'t read (WordPress and Paid Memberships Pro access; other access plugins need the grounded_chat_can_read_post filter).', 'grounded-chat' ) . '</p></fieldset>';
			},
			'grounded-chat',
			'grounded_chat'
		);
	}
);

add_action(
	'admin_menu',
	fn() => add_options_page(
		__( 'Grounded Chat', 'grounded-chat' ),
		__( 'Grounded Chat', 'grounded-chat' ),
		'manage_options',
		'grounded-chat',
		function () {
			echo '<div class="wrap"><h1>' . esc_html__( 'Grounded Chat', 'grounded-chat' ) . '</h1><form method="post" action="options.php">';
			settings_fields( 'grounded-chat' );
			do_settings_sections( 'grounded-chat' );
			submit_button();
			echo '</form></div>';
		}
	)
);
