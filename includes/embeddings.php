<?php
/**
 * Meaning-based search: embeddings from the AI plugin's embeddings module, fused with keyword
 * search so a question finds content that uses other words ("hot flashes" → "vasomotor").
 *
 * Off until an admin picks an embedding model under Settings → Grounded Chat → Search. The AI
 * plugin then keeps the chosen post types' vectors current in the background (its own table, WP-Cron).
 *
 * @package Grounded_Chat
 */

use WordPress\AI\Embeddings\Sync\Embedding_Sync;
use WordPress\AI\Embeddings\Vector_Ranker;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

defined( 'ABSPATH' ) || exit;

const GROUNDED_CHAT_EMBEDDING_CONSUMER = 'grounded-chat';

/**
 * The search the built-in source uses: 'keyword' (WordPress), 'jetpack' (default; keyword when
 * the module is off), or 'embeddings:provider/model'.
 *
 * @return string
 */
function grounded_chat_search_engine() {
	return (string) get_option( 'grounded_chat_search_engine', 'jetpack' );
}

/**
 * The chosen embedding model.
 *
 * @return array{provider: string, model: string}|null Null when off or the AI plugin is missing.
 */
function grounded_chat_embedding_model() {
	// Stored as "embeddings:provider/model". Provider IDs are slugs; model IDs may contain slashes.
	$engine = grounded_chat_search_engine();
	$parts  = explode( '/', substr( $engine, strlen( 'embeddings:' ) ), 2 );
	if ( ! str_starts_with( $engine, 'embeddings:' ) || 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] || ! function_exists( 'WordPress\AI\register_embedding_consumer' ) ) {
		return null;
	}
	return array(
		'provider' => $parts[0],
		'model'    => $parts[1],
	);
}

/**
 * Embedding models the site's connectors offer, as "embeddings:provider/model" => "Provider: Model".
 * Can call each connector's API, so only use it on the settings screen.
 *
 * @return array<string, string>
 */
function grounded_chat_embedding_models() {
	if ( ! class_exists( AiClient::class ) ) {
		return array();
	}
	$choices = array();
	try {
		$found = AiClient::defaultRegistry()->findModelsMetadataForSupport( new ModelRequirements( array( CapabilityEnum::embeddingGeneration() ), array() ) );
	} catch ( Throwable $e ) {
		return array(); // A connector that can't list its models offers none.
	}
	foreach ( $found as $provider ) {
		foreach ( $provider->getModels() as $model ) {
			$choices[ 'embeddings:' . $provider->getProvider()->getId() . '/' . $model->getId() ] = $provider->getProvider()->getName() . ': ' . $model->getName();
		}
	}
	return $choices;
}

/**
 * Post types to embed: the built-in source's, plus any a custom source adds with
 * `grounded_chat_embedding_post_types`.
 *
 * @return string[]
 */
function grounded_chat_embedding_post_types() {
	return array_values( array_unique( (array) apply_filters( 'grounded_chat_embedding_post_types', grounded_chat_post_types() ) ) );
}

// Register before init:20, when the AI plugin starts sync for its consumers. Post types exist by now.
add_action(
	'init',
	function () {
		$model = grounded_chat_embedding_model();
		$types = grounded_chat_embedding_post_types();
		if ( $model && $types ) {
			WordPress\AI\register_embedding_consumer( GROUNDED_CHAT_EMBEDDING_CONSUMER, $model + array( 'objects' => array( 'post' => $types ) ) );
		}
	},
	16
);

// Changing the model or the post types needs a backfill. Settings save after init, when the consumer
// still has the old config, so flag it and start on the next request.
foreach ( array( 'grounded_chat_search_engine', 'grounded_chat_post_types' ) as $grounded_chat_option ) {
	add_action( "update_option_$grounded_chat_option", fn() => update_option( 'grounded_chat_embedding_backfill', 1 ) );
	add_action( "add_option_$grounded_chat_option", fn() => update_option( 'grounded_chat_embedding_backfill', 1 ) );
}
add_action(
	'init',
	function () {
		if ( get_option( 'grounded_chat_embedding_backfill' ) && grounded_chat_embedding_model() && Embedding_Sync::start_backfill( GROUNDED_CHAT_EMBEDDING_CONSUMER ) ) {
			delete_option( 'grounded_chat_embedding_backfill' );
		}
	},
	21
);

/**
 * Embed a question while someone waits for the answer: a short timeout, and after one failure no
 * more tries in this request. Each question is embedded up to 4 times (its rephrasings too), and
 * providers allow a minute or more per call, so a stuck server would otherwise hold up the answer.
 *
 * Background indexing doesn't come through here and keeps the provider's own timeout.
 *
 * @param string                                 $question Question.
 * @param array{provider: string, model: string} $model    Embedding model.
 * @param callable|null                          $embed    Embedding function. Default the AI plugin's; tests pass their own.
 * @return \WordPress\AiClient\Results\DTO\EmbeddingResult|WP_Error
 */
function grounded_chat_embed_question( $question, $model, $embed = null ) {
	static $failed = array(); // Errors by model, for this request only.
	$key           = implode( '/', $model );
	if ( isset( $failed[ $key ] ) ) {
		return $failed[ $key ];
	}
	$seconds = (float) apply_filters( 'grounded_chat_embedding_timeout', 5, $model );
	$limit   = function ( $args ) use ( $seconds ) {
		$args['timeout'] = min( (float) $args['timeout'], $seconds );
		return $args;
	};
	// The AI plugin's function takes no timeout, so cap the HTTP requests it makes during this call.
	add_filter( 'http_request_args', $limit, PHP_INT_MAX );
	try {
		$result = ( $embed ?? 'WordPress\AI\generate_embeddings' )( $question, $model );
	} finally {
		remove_filter( 'http_request_args', $limit, PHP_INT_MAX );
	}
	if ( is_wp_error( $result ) ) {
		$failed[ $key ] = $result;
	}
	return $result;
}

/**
 * Find posts whose meaning is closest to a question. Sources can call this from 'retrieve'.
 *
 * Only ranks: the caller must still drop anything the current user may not read. Pass that check as
 * $keep too, so posts it drops don't use up $size.
 *
 * ponytail: scores every stored chunk in PHP on each call; fine to ~10–20k chunks. Past that, use
 * a native vector index (MariaDB 11.7+ VECTOR) behind the same function.
 *
 * @param string          $question   Question.
 * @param string|string[] $post_types Post types to search.
 * @param int             $size       Most results.
 * @param callable|null   $keep       Gets a WP_Post; return false to leave it out. Default keeps all.
 * @return WP_Post[]|null Posts, best first; null when off, not indexed yet, or the provider fails.
 */
function grounded_chat_vector_search( $question, $post_types, $size = 20, $keep = null ) {
	$model = grounded_chat_embedding_model();
	if ( ! $model ) {
		return null;
	}
	$result = grounded_chat_embed_question( $question, $model );
	if ( is_wp_error( $result ) || ! $result->getEmbeddings() ) {
		return null; // Provider down or paused: keyword search still runs.
	}

	$post_types = (array) $post_types;
	$vectors    = array();
	$owners     = array();
	try {
		foreach ( Embedding_Sync::instance()->get_repository()->iterate( $model['provider'], $model['model'], 'post' ) as $record ) {
			if ( in_array( $record->get_object_subtype(), $post_types, true ) ) {
				$vectors[ $record->get_id() ] = $record->get_vector();
				$owners[ $record->get_id() ]  = $record->get_object_id();
			}
		}
		$ranked = $vectors ? Vector_Ranker::rank( $result->getEmbeddings()[0]->getValues(), $vectors ) : array();
	} catch ( Throwable $e ) {
		return null; // Unreadable table, or vectors of another size (the model changed its dimensions).
	}
	if ( ! $vectors ) {
		return null; // Nothing indexed yet: let keyword search answer.
	}

	// A nearest neighbour always exists, so drop weak ones or off-topic questions would always get "sources".
	$min = (float) apply_filters( 'grounded_chat_embedding_min_score', 0.3, $model );
	$ids = array();
	foreach ( $ranked as $row => $score ) {
		if ( $score < $min ) {
			break;
		}
		$ids[ $owners[ $row ] ] = $owners[ $row ]; // Once per post, where its best chunk ranks.
	}
	return grounded_chat_first_posts( $ids, $post_types, $size, $keep );
}

/**
 * The first posts from a ranked list of IDs that are of the right type and pass a check.
 *
 * @param int[]         $ids        Post IDs, best first.
 * @param string[]      $post_types Post types.
 * @param int           $size       Most results.
 * @param callable|null $keep       Gets a WP_Post; return false to leave it out. Null keeps all.
 * @return WP_Post[]
 */
function grounded_chat_first_posts( $ids, $post_types, $size, $keep = null ) {
	_prime_post_caches( array_values( $ids ), false );
	$posts = array();
	foreach ( $ids as $id ) {
		if ( count( $posts ) >= $size ) {
			break;
		}
		$post = get_post( $id );
		if ( $post && in_array( $post->post_type, $post_types, true ) && ( ! $keep || $keep( $post ) ) ) {
			$posts[] = $post;
		}
	}
	return $posts;
}

/**
 * Merge ranked lists of posts with reciprocal rank fusion: each list adds 1 / (60 + rank) to a
 * post's score. A post near the top of both lists wins; one list alone still counts.
 *
 * @param array ...$lists Lists of WP_Post, best first. Null lists are skipped.
 * @return WP_Post[] Best first.
 */
function grounded_chat_fuse( ...$lists ) {
	$scores = array();
	$posts  = array();
	foreach ( $lists as $list ) {
		foreach ( array_values( (array) $list ) as $rank => $post ) {
			$scores[ $post->ID ] = ( $scores[ $post->ID ] ?? 0 ) + 1 / ( 61 + $rank );
			$posts[ $post->ID ]  = $post;
		}
	}
	arsort( $scores ); // Stable, so ties keep the first list's order.
	return array_values( array_map( fn( $id ) => $posts[ $id ], array_keys( $scores ) ) );
}

/**
 * Find posts for a question with the search chosen in Settings: Jetpack Search, or embeddings
 * fused with Jetpack Search when that's on too. Sources can call this from 'retrieve'.
 *
 * Only ranks: the caller must still drop anything the current user may not read.
 *
 * @param string          $question   Question.
 * @param string|string[] $post_types Post types to search.
 * @param int             $size       Most results.
 * @param callable|null   $keep       Gets a WP_Post; return false to leave it out. Default keeps all.
 * @return WP_Post[]|null Posts, best first; null for keyword search, or if nothing chosen is available.
 */
function grounded_chat_search( $question, $post_types, $size = 20, $keep = null ) {
	if ( 'keyword' === grounded_chat_search_engine() ) {
		return null;
	}
	$keyword = grounded_chat_jetpack_search( $question, $post_types, $size );
	$meaning = grounded_chat_vector_search( $question, $post_types, $size, $keep ); // Null unless embeddings are chosen.
	if ( null === $keyword && null === $meaning ) {
		return null;
	}
	$posts = grounded_chat_fuse( $keyword, $meaning );
	return array_slice( $keep ? array_values( array_filter( $posts, $keep ) ) : $posts, 0, $size );
}
