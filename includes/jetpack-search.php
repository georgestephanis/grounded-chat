<?php
/**
 * Jetpack Search compatibility: when the Jetpack Search module is on, rank the whole
 * question with Elasticsearch (BM25 and stemming) instead of counting keyword hits.
 *
 * @package Grounded_Chat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Find posts for a question with Jetpack Search. Sources can call this from 'retrieve'.
 *
 * Only ranks: the caller must still drop anything the current user may not read
 * (status, password, membership).
 * Text a site puts in the jetpack-search-meta0…9 post meta is searched too (Jetpack
 * copies it into all_content), so a source can index fields that aren't in the content.
 *
 * @param string          $question   Question.
 * @param string|string[] $post_types Post types to search.
 * @param int             $size       Most results.
 * @return WP_Post[]|null Posts, best first; null if Jetpack Search isn't available or fails.
 */
function grounded_chat_jetpack_search( $question, $post_types, $size = 20 ) {
	$search = 'Automattic\Jetpack\Search\Classic_Search';
	if ( ! class_exists( $search ) || ! class_exists( 'Automattic\Jetpack\Search\Module_Control' ) || ! ( new Automattic\Jetpack\Search\Module_Control() )->is_active() ) {
		return null;
	}
	// The index has an analysed field per supported language (stemming etc.), and .default for the rest.
	$lang     = substr( get_locale(), 0, 2 );
	$lang     = in_array( $lang, $search::$analyzed_langs, true ) ? $lang : 'default';
	$response = $search::instance()->search(
		array(
			'query'                 => array(
				'bool' => array(
					'must'   => array(
						'multi_match' => array(
							'query'  => $question,
							'fields' => array( "title.$lang^3", "excerpt.$lang^2", "content.$lang", "all_content.$lang" ),
						),
					),
					'filter' => array( array( 'terms' => array( 'post_type' => array_values( (array) $post_types ) ) ) ),
				),
			),
			'fields'                => array( 'post_id' ),
			'size'                  => (int) $size,
			'authenticated_request' => true, // Also works on sites that need a login.
		)
	);
	if ( is_wp_error( $response ) || ! isset( $response['results']['hits'] ) ) {
		return null;
	}
	$posts = array_map( fn( $hit ) => get_post( (int) ( (array) $hit['fields']['post_id'] )[0] ), $response['results']['hits'] );
	// The index can lag behind edits (deleted posts, changed types), so re-check what it returns.
	return array_values( array_filter( $posts, fn( $post ) => $post && in_array( $post->post_type, (array) $post_types, true ) ) );
}
