<?php
/**
 * Answering: the grounded-chat/ask ability, its rate limit, and `wp grounded-chat ask`.
 * Nothing is stored: no question or answer logs.
 *
 * @package Grounded_Chat
 */

defined( 'ABSPATH' ) || exit;

/**
 * Who may ask. Logged-in users by default; filter to gate by membership level.
 *
 * @return bool
 */
function grounded_chat_can_ask() {
	return (bool) apply_filters( 'grounded_chat_can_ask', is_user_logged_in() );
}

/**
 * Count a question against the asker's hourly limit (`grounded_chat_rate_limit`, default 30).
 *
 * @return bool False once the limit is reached.
 */
function grounded_chat_rate_ok() {
	$limit = (int) apply_filters( 'grounded_chat_rate_limit', 30 );
	$who   = get_current_user_id() ? get_current_user_id() : md5( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only hashed into a key.
	$key   = 'grounded_chat_rl_' . $who . '_' . intdiv( time(), HOUR_IN_SECONDS );
	$count = (int) get_transient( $key );
	if ( $count >= $limit ) {
		return false;
	}
	set_transient( $key, $count + 1, HOUR_IN_SECONDS );
	return true;
}

/**
 * Execute grounded-chat/ask.
 *
 * @param array $input Ability input: question, and optionally source.
 * @return array|WP_Error
 */
function grounded_chat_ask( $input ) {
	$input     = (array) $input;
	$question  = trim( sanitize_textarea_field( $input['question'] ?? '' ) );
	$sources   = grounded_chat_sources();
	$source_id = ! empty( $input['source'] ) ? $input['source'] : grounded_chat_default_source();
	if ( ! isset( $sources[ $source_id ] ) ) {
		return new WP_Error( 'grounded_chat_unknown_source', __( 'Unknown data source.', 'grounded-chat' ), array( 'status' => 400 ) );
	}
	if ( '' === $question ) {
		return new WP_Error( 'grounded_chat_no_question', __( 'Ask a question.', 'grounded-chat' ), array( 'status' => 400 ) );
	}
	if ( ! grounded_chat_rate_ok() ) {
		return new WP_Error( 'grounded_chat_rate_limited', __( "You've asked a lot of questions this hour. Please try again later.", 'grounded-chat' ), array( 'status' => 429 ) );
	}
	if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
		return new WP_Error( 'grounded_chat_no_ai', __( 'This site has no AI client (needs WordPress 7.0+).', 'grounded-chat' ), array( 'status' => 501 ) );
	}

	$source  = $sources[ $source_id ];
	$refs    = array();
	$found   = '';
	$notes   = '';
	$queries = array_merge( array( $question ), grounded_chat_search_queries( $question ) );
	foreach ( $queries as $i => $query ) {
		$found .= grounded_chat_add_refs( $refs, grounded_chat_retrieve( $source, $query, $i ? 2 : 5 ), $notes ); // ponytail: at most 11 sources; cap by characters if small-context models choke.
	}
	if ( ! $refs ) {
		// No sources, no answer: the assistant never answers from general knowledge.
		return array(
			'answer'  => __( "I couldn't find anything on this site about that. Try asking in different words.", 'grounded-chat' ),
			'sources' => array(),
		);
	}

	$generate = fn( $reminder, $timeout ) => grounded_chat_prompt( "Sources:\n\n$found---\n\nQuestion: $question\n\n{$reminder}Cite each claim like [1]. Answer in under 150 words of plain sentences: no headings, lists, or preamble.", $timeout ) // Without reasoning, models follow this here, not in the system instruction.
		->using_system_instruction(
			sprintf( 'You are %1$s, the assistant on %2$s. ', grounded_chat_name(), get_bloginfo( 'name' ) )
			. 'Answer the question using only the numbered sources. Cite each claim with its source number in square brackets, like [1]. '
			. "If the sources don't answer the question, say so plainly; don't guess or use outside knowledge. Don't describe or compare the sources; just answer. "
			. 'Write plainly and warmly: short sentences, everyday words, no more than about 150 words. Plain text only, no Markdown. No preamble. '
			. ( $source['instructions'] ?? '' )
			. ( '' !== $notes ? "\n\nPrivate notes on how to use some of the sources. Follow them, but never quote, cite or mention them:\n$notes" : '' )
		)
		->using_temperature( 0.2 )
		->generate_text();
	$result   = grounded_chat_cited_answer( $generate, $refs );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	list( $answer, $cited ) = $result;
	return array(
		'answer'  => $answer,
		'sources' => $cited,
	);
}

/**
 * An answer and the sources it cites. Models sometimes forget to cite, so an answer with no
 * citations is asked for once more; the first one stands if the second is no better.
 *
 * Ponytail: "the sources don't say" cites nothing either, so it's asked twice too. Those are short;
 * telling them apart would mean guessing from the wording, in any language.
 *
 * @param callable $generate Takes a reminder for the prompt and a timeout in seconds; returns the model's text or a WP_Error.
 * @param array    $refs     All sources the model saw.
 * @return array{0: string, 1: array}|WP_Error
 */
function grounded_chat_cited_answer( $generate, $refs ) {
	$text = $generate( '', 180 );
	if ( is_wp_error( $text ) ) {
		return $text;
	}
	$first = grounded_chat_cited( grounded_chat_clean( $text ), $refs );
	if ( $first[1] ) {
		return $first;
	}
	$text = $generate( 'Every claim must be followed by the number of the source it came from, in square brackets. If the sources do not answer the question, say so and cite nothing. ', 60 );
	if ( is_wp_error( $text ) ) {
		return $first;
	}
	$second = grounded_chat_cited( grounded_chat_clean( $text ), $refs );
	return $second[1] ? $second : $first;
}

/**
 * A prompt to the site's AI connector, with a timeout long enough for slow local models.
 *
 * @param string $prompt  Prompt text.
 * @param int    $timeout Seconds to wait for the model.
 * @return WP_AI_Client_Prompt_Builder
 */
function grounded_chat_prompt( $prompt, $timeout = 180 ) {
	// Local models are slow; the default is 30s.
	return wp_ai_client_prompt( $prompt )->using_request_options( WordPress\AiClient\Providers\Http\DTO\RequestOptions::fromArray( array( 'timeout' => $timeout ) ) );
}

/**
 * Model output as plain text.
 *
 * @param string $text Model output.
 * @return string
 */
function grounded_chat_clean( $text ) {
	// Reasoning models (Qwen) may prepend <think>…</think>; strip Markdown emphasis (*a*, **a**, __a__) but not lone asterisks.
	$text = preg_replace( '/^.*<\/think>/s', '', $text );
	return trim( preg_replace( '/(\*\*|\*|__)(\S(?:.*?\S)?)\1/', '$2', $text ) );
}

/**
 * Have the model rephrase a question as extra search queries, so retrieval finds sources that
 * use other words (synonyms, the clinical term, each part of a two-part question).
 *
 * @param string $question Question.
 * @return string[] Up to `grounded_chat_search_queries` (default 3) queries; none if the model fails.
 */
function grounded_chat_search_queries( $question ) {
	$max = max( 0, (int) apply_filters( 'grounded_chat_search_queries', 3 ) );
	if ( ! $max ) {
		return array();
	}
	// 30s: on timeout the question alone is still searched, leaving time for the answer.
	$text = grounded_chat_prompt( "Question: $question\n\nWrite up to $max short search queries that would find documents answering this question, one per line, nothing else.", 30 )
		->using_system_instruction( 'Use different words from the question and from each other: synonyms, technical terms, and one query per part if it has several parts.' )
		->using_temperature( 0.3 )
		->generate_text();
	if ( is_wp_error( $text ) ) {
		return array(); // ponytail: the question alone still gets searched.
	}
	$queries = array();
	foreach ( explode( "\n", grounded_chat_clean( $text ) ) as $line ) {
		// Drop list markers and quotes; skip preambles like "Here are some queries:".
		$line = sanitize_text_field( trim( preg_replace( '/^\s*(?:[-*•]|\d+[.)])\s*/u', '', $line ), " \t\"'" ) );
		if ( '' !== $line && ':' !== substr( $line, -1 ) && strlen( $line ) <= 100 ) {
			$queries[] = $line;
		}
	}
	return array_slice( $queries, 0, $max );
}

/**
 * Number new items onto the list of sources. Items already on it are skipped.
 *
 * @param array  $refs  Sources so far; new ones are appended.
 * @param array  $items Items from a search.
 * @param string $notes Guidance so far, one line per source; the new items' is appended. Kept out of the sources so it's never cited or shown.
 * @return string The new items as numbered text for the model; empty if none were new.
 */
function grounded_chat_add_refs( &$refs, $items, &$notes = '' ) {
	$text = '';
	$seen = array_map( 'strval', wp_list_pluck( $refs, 'id' ) );
	foreach ( $items as $item ) {
		if ( in_array( (string) $item['id'], $seen, true ) ) {
			continue;
		}
		$n      = count( $refs ) + 1;
		$seen[] = (string) $item['id'];
		$refs[] = array(
			'n'        => $n,
			'id'       => $item['id'],
			'title'    => $item['title'],
			'citation' => $item['citation'] ?? '',
			'link'     => $item['link'] ?? '',
		);
		$text  .= "### [$n] {$item['title']}\n{$item['text']}\n\n";
		$note   = trim( preg_replace( '/\s+/u', ' ', $item['guidance'] ?? '' ) );
		$notes .= '' !== $note ? "Source $n: $note\n" : '';
	}
	return $text;
}

/**
 * The sources an answer cites, renumbered 1, 2, 3… in order of first citation, with the
 * answer's markers rewritten to match. Reads [1], [1][2], [1, 2], [1-3] and [Source 1].
 * A bracket with any number that isn't a source (a year, say) is left as written.
 *
 * @param string $answer Answer.
 * @param array  $refs   All sources the model saw.
 * @return array{0: string, 1: array} The answer and its sources.
 */
function grounded_chat_cited( $answer, $refs ) {
	$by_n    = array_column( $refs, null, 'n' );
	$new     = array(); // Old number => new number.
	$answer  = preg_replace_callback(
		'/\[(?:sources? )?([\d,\s\-–]+)\]/iu',
		function ( $m ) use ( $by_n, &$new ) {
			$old = array();
			foreach ( preg_split( '/[,\s]+/', $m[1], -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
				$ends = array_map( 'intval', preg_split( '/[-–]/u', $part, -1, PREG_SPLIT_NO_EMPTY ) );
				if ( ! $ends || ! isset( $by_n[ $ends[0] ], $by_n[ end( $ends ) ] ) ) {
					return $m[0]; // Not a citation. Both ends are sources, so the range is short.
				}
				$old = array_merge( $old, range( $ends[0], end( $ends ) ) );
			}
			if ( ! $old ) {
				return $m[0];
			}
			$nums = array();
			foreach ( $old as $n ) {
				$new[ $n ] = $new[ $n ] ?? count( $new ) + 1;
				$nums[]    = $new[ $n ];
			}
			$nums = array_unique( $nums );
			sort( $nums );
			return '[' . implode( ', ', $nums ) . ']';
		},
		$answer
	);
	$sources = array();
	foreach ( $new as $old => $n ) {
		$sources[] = array_merge( $by_n[ $old ], array( 'n' => $n ) );
	}
	return array( trim( $answer ), $sources );
}

add_action(
	'wp_abilities_api_categories_init',
	fn() => wp_register_ability_category(
		'grounded-chat',
		array(
			'label'       => __( 'Grounded Chat', 'grounded-chat' ),
			'description' => __( 'Answers questions from this site\'s own content.', 'grounded-chat' ),
		)
	)
);

add_action(
	'wp_abilities_api_init',
	fn() => wp_register_ability(
		'grounded-chat/ask',
		array(
			'label'               => __( 'Ask the assistant', 'grounded-chat' ),
			'description'         => __( 'Answers a question only from one of the site\'s data sources (RAG): finds matching items, also searches the AI connector\'s rephrasings of the question, has it answer with [n] citations, and returns the answer and the sources it cited. Nothing is logged.', 'grounded-chat' ),
			'category'            => 'grounded-chat',
			'permission_callback' => 'grounded_chat_can_ask',
			'execute_callback'    => 'grounded_chat_ask',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'question' => array(
						'type'      => 'string',
						'minLength' => 3,
						'maxLength' => 500,
					),
					'source'   => array(
						'type'        => 'string',
						'description' => __( 'Data source ID. Defaults to the one chosen in Settings → Grounded Chat.', 'grounded-chat' ),
					),
				),
				'required'             => array( 'question' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object' ),
			'meta'                => array(
				'show_in_rest' => true,
				// Not read-only: it counts against the rate limit, and the REST route then takes POST.
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
			),
		)
	)
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * Ask the assistant a question.
	 *
	 * ## OPTIONS
	 *
	 * <question>
	 * : The question.
	 *
	 * [--source=<id>]
	 * : Data source. Defaults to the one in Settings → Grounded Chat.
	 *
	 * ## EXAMPLES
	 *
	 *     wp grounded-chat ask "What are your opening hours?" --user=admin
	 *
	 * @param array $args       Question.
	 * @param array $assoc_args Flags.
	 */
	$grounded_chat_cli = function ( $args, $assoc_args ) {
		$result = grounded_chat_ask(
			array(
				'question' => $args[0],
				'source'   => $assoc_args['source'] ?? '',
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::log( $result['answer'] . "\n" );
		foreach ( $result['sources'] as $source ) {
			WP_CLI::log( "[{$source['n']}] {$source['title']} ({$source['link']})" );
		}
	};
	WP_CLI::add_command( 'grounded-chat ask', $grounded_chat_cli );
}
