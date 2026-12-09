<?php
/**
 * Front end of the chat block. The floating version uses the native popover attribute,
 * so opening and closing needs no JavaScript.
 *
 * @package Grounded_Chat
 *
 * @var array $attributes Block attributes.
 */

defined( 'ABSPATH' ) || exit;

$grounded_chat_name    = grounded_chat_name();
$grounded_chat_popover = 'popover' === $attributes['display'];

if ( ! grounded_chat_can_ask() ) {
	// No floating button for people who can't use it; inline, tell them how to get in.
	if ( ! $grounded_chat_popover && ! is_user_logged_in() ) {
		printf(
			'<p %s><a href="%s">%s</a></p>',
			get_block_wrapper_attributes(), // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped by core.
			esc_url( wp_login_url( get_permalink() ) ),
			/* translators: %s: assistant name. */
			esc_html( sprintf( __( 'Log in to ask %s.', 'grounded-chat' ), $grounded_chat_name ) )
		);
	}
	return;
}

$grounded_chat_id    = wp_unique_id( 'grounded-chat-' );
$grounded_chat_intro = '' !== $attributes['intro'] ? $attributes['intro']
	/* translators: %s: assistant name. */
	: sprintf( __( "Hi, I'm %s. Ask me a question and I'll answer from this site's content, with links to where I found it.", 'grounded-chat' ), $grounded_chat_name );

ob_start();
?>
<div class="grounded-chat__panel"
	data-endpoint="<?php echo esc_url( rest_url( 'wp-abilities/v1/abilities/grounded-chat/ask/run' ) ); ?>"
	data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
	data-source="<?php echo esc_attr( $attributes['source'] ); ?>"
	data-thinking="<?php esc_attr_e( 'Looking that up…', 'grounded-chat' ); ?>"
	data-error="<?php esc_attr_e( 'Sorry, something went wrong. Please try again.', 'grounded-chat' ); ?>"
	data-sources-label="<?php esc_attr_e( 'Sources', 'grounded-chat' ); ?>">
	<div class="grounded-chat__log" role="log" aria-live="polite">
		<p class="grounded-chat__msg is-assistant"><?php echo esc_html( $grounded_chat_intro ); ?></p>
	</div>
	<form class="grounded-chat__form">
		<label class="screen-reader-text" for="<?php echo esc_attr( $grounded_chat_id ); ?>-q">
			<?php
			/* translators: %s: assistant name. */
			echo esc_html( sprintf( __( 'Your question for %s', 'grounded-chat' ), $grounded_chat_name ) );
			?>
		</label>
		<textarea id="<?php echo esc_attr( $grounded_chat_id ); ?>-q" name="question" rows="2" minlength="3" maxlength="500" required placeholder="<?php esc_attr_e( 'Type your question', 'grounded-chat' ); ?>"></textarea>
		<button type="submit"><?php esc_html_e( 'Ask', 'grounded-chat' ); ?></button>
	</form>
	<p class="grounded-chat__notice"><?php echo esc_html( grounded_chat_notice() ); ?></p>
</div>
<?php
$grounded_chat_panel = ob_get_clean();

if ( ! $grounded_chat_popover ) {
	printf( '<div %s>%s</div>', get_block_wrapper_attributes(), $grounded_chat_panel ); // phpcs:ignore WordPress.Security.EscapeOutput -- Built and escaped above.
	return;
}

/* translators: %s: assistant name. */
$grounded_chat_label = sprintf( __( 'Ask %s', 'grounded-chat' ), $grounded_chat_name );
?>
<div <?php echo get_block_wrapper_attributes( array( 'class' => 'is-popover' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped by core. ?>>
	<button type="button" class="grounded-chat__launcher" popovertarget="<?php echo esc_attr( $grounded_chat_id ); ?>">
		<svg aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm0 2v10h2v2l2.5-2H20V6H4zm3 3h10v2H7V9z"/></svg>
		<span><?php echo esc_html( $grounded_chat_label ); ?></span>
	</button>
	<div id="<?php echo esc_attr( $grounded_chat_id ); ?>" popover class="grounded-chat__popover" role="dialog" aria-label="<?php echo esc_attr( $grounded_chat_label ); ?>">
		<div class="grounded-chat__header">
			<span><?php echo esc_html( $grounded_chat_name ); ?></span>
			<button type="button" popovertarget="<?php echo esc_attr( $grounded_chat_id ); ?>" popovertargetaction="hide" aria-label="<?php esc_attr_e( 'Close', 'grounded-chat' ); ?>">&times;</button>
		</div>
		<?php echo $grounded_chat_panel; // phpcs:ignore WordPress.Security.EscapeOutput -- Built and escaped above. ?>
	</div>
</div>
