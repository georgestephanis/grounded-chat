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
 *             // Each item: id, title, text (what the model reads), link, and optionally citation and
 *             // guidance (private notes to the model on using this item; never shown or cited).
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
					$posts = grounded_chat_search( $question, grounded_chat_post_types(), $limit * 3, 'grounded_chat_can_read_post' ); // Extra because Jetpack counts posts this user can't read.
					// Keyword chosen, or nothing from Jetpack or embeddings (off, not indexed): null falls back to keyword search.
					return $posts ? array_slice( grounded_chat_post_items( $posts ), 0, $limit ) : null;
				},
			),
		)
	);
	return array_filter( $sources, fn( $source ) => is_callable( $source['search'] ?? null ) );
}

/**
 * Post types an admin may pick for the built-in source: public ones, except attachments
 * (they're never 'publish').
 *
 * @return string[]
 */
function grounded_chat_selectable_post_types() {
	return array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
}

/**
 * Post types the built-in source answers from: Settings → Grounded Chat, default posts and pages.
 * A type that later stops being selectable drops out.
 *
 * @return string[]
 */
function grounded_chat_post_types() {
	$types = array_merge( (array) get_option( 'grounded_chat_post_types', array( 'post', 'page' ) ), grounded_chat_locked_post_types() );
	return array_values( array_intersect( grounded_chat_selectable_post_types(), $types ) );
}

/**
 * Post types that are always on: ticked and greyed out in Settings, so they can't be turned off.
 *
 * @return string[]
 */
function grounded_chat_locked_post_types() {
	return (array) apply_filters( 'grounded_chat_locked_post_types', array() );
}

/**
 * The built-in source: published content of the chosen post types that the current user can read.
 *
 * @param string $word  Keyword.
 * @param int    $limit Most results.
 * @return array
 */
function grounded_chat_search_posts( $word, $limit ) {
	$types = grounded_chat_post_types();
	$posts = get_posts(
		array(
			'post_type'        => $types ? $types : 'none', // None ticked: find nothing (an empty array would mean 'post').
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
 * Whether the built-in source may answer the current user from a post.
 *
 * @param WP_Post $post Post.
 * @return bool
 */
function grounded_chat_can_read_post( $post ) {
	// Members-only content must never reach the model for someone who can't read it.
	$ok = 'publish' === $post->post_status && '' === $post->post_password && current_user_can( 'read_post', $post->ID )
		&& ( ! function_exists( 'pmpro_has_membership_access' ) || pmpro_has_membership_access( $post->ID, get_current_user_id() ) );
	/**
	 * Whether the current user may get answers from this post. Other access plugins
	 * (forums, courses, memberships besides PMPro) should return false here for posts they gate.
	 */
	return (bool) apply_filters( 'grounded_chat_can_read_post', $ok, $post );
}

/**
 * Turn posts into source items, dropping any the current user can't read.
 *
 * @param WP_Post[] $posts Posts.
 * @return array
 */
function grounded_chat_post_items( $posts ) {
	$posts = array_filter( $posts, 'grounded_chat_can_read_post' );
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
 * with a 'retrieve' function (the built-in posts source uses Jetpack Search and embeddings
 * when they're on) skip this and rank the whole question.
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
