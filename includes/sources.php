<?php
/**
 * Data sources: where answers come from, and keyword retrieval across them.
 *
 * @package Grounded_Chat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registered data sources, keyed by ID.
 *
 * Add one with the `grounded_chat_sources` filter:
 *
 *     add_filter( 'grounded_chat_sources', function ( $sources ) {
 *         $sources['my-library'] = array(
 *             'label'        => 'My library',
 *             // Keyword search for one word. Return only what the current user may read.
 *             // Each item: id, title, text (what the model reads), link, and optionally citation.
 *             'search'       => fn( string $word, int $limit ) => array(),
 *             // Optional topic rules added to the model's instructions.
 *             'instructions' => 'No medical advice.',
 *         );
 *         return $sources;
 *     } );
 *
 * @return array<string, array>
 */
function grounded_chat_sources() {
	$sources = apply_filters(
		'grounded_chat_sources',
		array(
			'posts' => array(
				'label'    => __( 'Published site content', 'grounded-chat' ),
				'search'   => 'grounded_chat_search_posts',
				'retrieve' => function ( $question, $limit ) {
					$posts = grounded_chat_jetpack_search( $question, grounded_chat_post_types(), $limit * 3 ); // Room for posts this user can't read.
					return null === $posts ? null : array_slice( grounded_chat_post_items( $posts ), 0, $limit );
				},
			),
		)
	);
	return array_filter( $sources, fn( $source ) => is_callable( $source['search'] ?? null ) );
}

/**
 * Post types the built-in source answers from: Settings → Grounded Chat, default posts and pages.
 * Only public types count, so a type that's turned off or made private later drops out.
 *
 * @return string[]
 */
function grounded_chat_post_types() {
	$types = (array) get_option( 'grounded_chat_post_types', array( 'post', 'page' ) );
	return array_values( array_intersect( $types, get_post_types( array( 'public' => true ) ) ) );
}

/**
 * The built-in source: published content of the chosen post types that the current user can read.
 *
 * @param string $word  Keyword.
 * @param int    $limit Most results.
 * @return array
 */
function grounded_chat_search_posts( $word, $limit ) {
	$posts = get_posts(
		array(
			'post_type'        => grounded_chat_post_types() ? grounded_chat_post_types() : 'none', // None ticked: find nothing.
			'post_status'      => 'publish',
			'has_password'     => false,
			's'                => $word,
			'posts_per_page'   => $limit,
			'suppress_filters' => false, // Lets membership plugins filter search.
		)
	);
	return grounded_chat_post_items( $posts );
}

/**
 * Turn posts into source items, dropping any the current user can't read.
 *
 * @param WP_Post[] $posts Posts.
 * @return array
 */
function grounded_chat_post_items( $posts ) {
	// Members-only content must never reach the model for someone who can't read it.
	$posts = array_filter(
		$posts,
		fn( $post ) => 'publish' === $post->post_status && '' === $post->post_password
			&& ( ! function_exists( 'pmpro_has_membership_access' ) || pmpro_has_membership_access( $post->ID, get_current_user_id() ) )
	);
	return array_map(
		fn( $post ) => array(
			'id'    => $post->ID,
			'title' => get_the_title( $post ),
			'text'  => mb_substr( trim( wp_strip_all_tags( '' !== $post->post_excerpt ? $post->post_excerpt : do_blocks( strip_shortcodes( $post->post_content ) ) ) ), 0, 2000 ),
			'link'  => get_permalink( $post ),
		),
		array_values( $posts )
	);
}

/**
 * Find the items most relevant to a question. Core search ANDs every word, so a whole
 * question rarely matches; instead search each meaningful word and rank by how many hit.
 *
 * Keyword overlap only (ponytail), no stemming ("sleeping" won't find "sleep"). Sources
 * with a 'retrieve' function (the built-in posts source uses Jetpack Search when it's on)
 * skip this and rank the whole question.
 *
 * @param array  $source   Source definition.
 * @param string $question Question.
 * @param int    $limit    Most items to return.
 * @return array Items, best match first.
 */
function grounded_chat_retrieve( $source, $question, $limit = 5 ) {
	$found = is_callable( $source['retrieve'] ?? null ) ? call_user_func( $source['retrieve'], $question, $limit ) : null;
	if ( is_array( $found ) ) {
		return array_slice( $found, 0, $limit );
	}

	$stop  = array( 'about', 'after', 'also', 'and', 'are', 'but', 'can', 'did', 'does', 'for', 'from', 'get', 'had', 'has', 'have', 'help', 'how', 'into', 'its', 'more', 'not', 'our', 'should', 'that', 'the', 'their', 'there', 'they', 'this', 'was', 'what', 'when', 'where', 'which', 'who', 'why', 'will', 'with', 'would', 'you', 'your' );
	$words = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $question ), -1, PREG_SPLIT_NO_EMPTY );
	$words = array_slice( array_values( array_unique( array_diff( array_filter( $words, fn( $w ) => mb_strlen( $w ) > 2 ), $stop ) ) ), 0, 8 );

	$scores = array();
	$items  = array();
	foreach ( $words as $word ) {
		foreach ( (array) call_user_func( $source['search'], $word, 20 ) as $item ) {
			$key            = (string) $item['id'];
			$scores[ $key ] = ( $scores[ $key ] ?? 0 ) + 1;
			$items[ $key ]  = $item;
		}
	}
	arsort( $scores ); // Stable in PHP 8, so ties keep search order.
	return array_map( fn( $key ) => $items[ $key ], array_slice( array_keys( $scores ), 0, $limit ) );
}
