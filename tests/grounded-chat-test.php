<?php
/**
 * Smoke test for Grounded Chat. Local sites only; uses an in-memory test source.
 * Pass "live" to also make one real call to the AI connector.
 *
 * Run from the site root: wp eval-file wp-content/plugins/grounded-chat/tests/grounded-chat-test.php [live]
 */
if ( 'production' === wp_get_environment_type() || ! str_contains( home_url(), 'localhost' ) ) {
	exit( "Refusing to run outside a local site.\n" );
}
$failed = 0;
$ok     = function ( $c, $m ) use ( &$failed ) { $failed += $c ? 0 : 1; echo ( $c ? 'PASS ' : 'FAIL ' ) . $m . "\n"; };
$err    = fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';

$docs = array(
	1 => array( 'title' => 'Frost and tomatoes', 'text' => 'a late frost damages young tomato plants' ),
	2 => array( 'title' => 'Tomato care', 'text' => 'tomato plants need regular water' ),
	3 => array( 'title' => 'Compost tea', 'text' => 'tea made from compost feeds the soil' ),
);
add_filter(
	'grounded_chat_sources',
	function ( $sources ) use ( $docs ) {
		$sources['test'] = array(
			'label'  => 'Test',
			'search' => fn( $word ) => array_values( array_filter( array_map( fn( $id, $d ) => str_contains( strtolower( $d['title'] . ' ' . $d['text'] ), $word ) ? $d + array( 'id' => $id, 'link' => "https://example.test/$id" ) : null, array_keys( $docs ), $docs ) ) ),
		);
		$sources['broken'] = array( 'label' => 'No search callback' );
		return $sources;
	}
);

$ids = fn( $items ) => wp_list_pluck( $items, 'id' );
$s   = grounded_chat_sources();
$ok( isset( $s['posts'], $s['test'] ) && ! isset( $s['broken'] ), 'sources: built-in + filtered, invalid dropped' );
$r = $ids( grounded_chat_retrieve( $s['test'], 'Why does frost damage my tomato plants?' ) );
$ok( array( 1, 2 ) === $r, 'best keyword overlap ranks first: ' . implode( ',', $r ) );
$ok( array( 3 ) === $ids( grounded_chat_retrieve( $s['test'], 'Is tea safe?' ) ), '3-letter terms are searched' );

wp_set_current_user( 0 );
$ok( ! grounded_chat_can_ask() && 'ability_invalid_permissions' === $err( wp_get_ability( 'grounded-chat/ask' )->execute( array( 'question' => 'Is tea safe?' ) ) ), 'logged out: not allowed' );
wp_set_current_user( 1 );
$ok( 'grounded_chat_unknown_source' === $err( grounded_chat_ask( array( 'question' => 'x y z', 'source' => 'nope' ) ) ), 'unknown source rejected' );
$r = grounded_chat_ask( array( 'question' => 'xylophone quantum zebra', 'source' => 'test' ) );
$ok( array() === $r['sources'] && str_contains( $r['answer'], "couldn't find" ), 'no matches: fixed reply, no model call' );

add_filter( 'grounded_chat_rate_limit', fn() => 1 );
$key = 'grounded_chat_rl_1_' . intdiv( time(), HOUR_IN_SECONDS );
delete_transient( $key );
grounded_chat_ask( array( 'question' => 'xylophone', 'source' => 'test' ) );
$ok( 'grounded_chat_rate_limited' === $err( grounded_chat_ask( array( 'question' => 'xylophone', 'source' => 'test' ) ) ), 'rate limit enforced' );
delete_transient( $key );
remove_all_filters( 'grounded_chat_rate_limit' );

$html = render_block( array( 'blockName' => 'grounded-chat/chat', 'attrs' => array( 'display' => 'popover' ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
$ok( str_contains( $html, 'popovertarget=' ) && str_contains( $html, ' popover ' ) && str_contains( $html, 'grounded-chat/ask/run' ), 'popover block renders launcher + panel' );
wp_set_current_user( 0 );
$html = render_block( array( 'blockName' => 'grounded-chat/chat', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
$ok( str_contains( $html, 'wp-login.php' ) && ! str_contains( $html, '<textarea' ), 'inline block logged out: login link only' );
wp_set_current_user( 1 );

if ( in_array( 'live', $args ?? array(), true ) ) {
	$r = grounded_chat_ask( array( 'question' => 'Does frost hurt tomato plants?', 'source' => 'test' ) );
	$ok( ! is_wp_error( $r ) && str_contains( $r['answer'], '[' ), 'live answer cites sources: ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r['answer'] ) );
}

echo $failed ? "$failed FAILED\n" : "All passed\n";
exit( $failed ? 1 : 0 );
