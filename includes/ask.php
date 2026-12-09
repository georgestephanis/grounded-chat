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
	$context = '';
	foreach ( grounded_chat_retrieve( $source, $question ) as $item ) {
		$n        = count( $refs ) + 1;
		$refs[]   = array(
			'n'        => $n,
			'id'       => $item['id'],
			'title'    => $item['title'],
			'citation' => $item['citation'] ?? '',
			'link'     => $item['link'] ?? '',
		);
		$context .= "### [$n] {$item['title']}\n{$item['text']}\n\n";
	}
	if ( ! $refs ) {
		// No sources, no model call: the assistant never answers from general knowledge.
		return array(
			'answer'  => __( "I couldn't find anything on this site about that. Try asking in different words.", 'grounded-chat' ),
			'sources' => array(),
		);
	}

	$answer = wp_ai_client_prompt( "Sources:\n\n$context---\n\nQuestion: $question" )
		->using_system_instruction(
			sprintf( 'You are %1$s, the assistant on %2$s. ', grounded_chat_name(), get_bloginfo( 'name' ) )
			. 'Answer the question using only the numbered sources. Cite each claim with its source number in square brackets, like [1]. '
			. "If the sources don't answer the question, say so plainly; don't guess or use outside knowledge. Don't describe or compare the sources; just answer. "
			. 'Write plainly and warmly: short sentences, everyday words, no more than about 150 words. Plain text only, no Markdown. No preamble. '
			. ( $source['instructions'] ?? '' )
		)
		->using_temperature( 0.2 )
		->using_request_options( WordPress\AiClient\Providers\Http\DTO\RequestOptions::fromArray( array( 'timeout' => 180 ) ) ) // Local models are slow; the default is 30s.
		->generate_text();
	if ( is_wp_error( $answer ) ) {
		return $answer;
	}
	return array(
		// Reasoning models (Qwen) may prepend <think>…</think>; strip stray Markdown emphasis.
		'answer'  => trim( str_replace( array( '**', '__' ), '', preg_replace( '/^.*<\/think>/s', '', $answer ) ) ),
		'sources' => $refs,
	);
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
			'description'         => __( 'Answers a question only from one of the site\'s data sources (RAG): finds matching items, has the site\'s AI connector answer from them with [n] citations, and returns the answer and its sources. Nothing is logged.', 'grounded-chat' ),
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
