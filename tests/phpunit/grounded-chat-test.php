<?php
/**
 * Grounded Chat: sources, retrieval, permissions, limits and rendering.
 * The model calls (rephrased searches and the answer) need a live AI connector, so they aren't tested here, only what the answer's prompt contains.
 *
 * @package Grounded_Chat
 */

/**
 * Tests run against an in-memory source of three fixed documents.
 */
class Grounded_Chat_Test extends WP_UnitTestCase {

	const DOCS = array(
		1 => array(
			'title' => 'Frost and tomatoes',
			'text'  => 'a late frost damages young tomato plants',
		),
		2 => array(
			'title' => 'Tomato care',
			'text'  => 'tomato plants need regular water',
		),
		3 => array(
			'title' => 'Compost tea',
			'text'  => 'tea made from compost feeds the soil',
		),
	);

	/**
	 * Register the test source and sign in as an admin.
	 */
	public function set_up() {
		parent::set_up();
		add_filter(
			'grounded_chat_sources',
			function ( $sources ) {
				$sources['test']   = array(
					'label'  => 'Test',
					'search' => function ( $word ) {
						$found = array();
						foreach ( self::DOCS as $id => $doc ) {
							if ( str_contains( strtolower( $doc['title'] . ' ' . $doc['text'] ), $word ) ) {
								$found[] = $doc + array(
									'id'   => $id,
									'link' => "https://example.org/$id",
								);
							}
						}
						return $found;
					},
				);
				$sources['broken'] = array( 'label' => 'No search callback' );
				return $sources;
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * IDs of the documents retrieved for a question.
	 *
	 * @param string $question The question.
	 * @return int[]
	 */
	private function retrieve( $question ) {
		return wp_list_pluck( grounded_chat_retrieve( grounded_chat_sources()['test'], $question ), 'id' );
	}

	/**
	 * Render the chat block.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	private function render( $attrs = array() ) {
		return render_block(
			array(
				'blockName'    => 'grounded-chat/chat',
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	public function test_sources_include_builtin_and_filtered_and_drop_invalid() {
		$sources = grounded_chat_sources();
		$this->assertArrayHasKey( 'posts', $sources );
		$this->assertArrayHasKey( 'test', $sources );
		$this->assertArrayNotHasKey( 'broken', $sources );
	}

	public function test_best_keyword_overlap_ranks_first() {
		$this->assertSame( array( 1, 2 ), $this->retrieve( 'Why does frost damage my tomato plants?' ) );
	}

	public function test_three_letter_terms_are_searched() {
		$this->assertSame( array( 3 ), $this->retrieve( 'Is tea safe?' ) );
	}

	public function test_retrieve_callback_wins_and_null_falls_back() {
		$source             = grounded_chat_sources()['test'];
		$source['retrieve'] = fn() => array( array( 'id' => 3 ), array( 'id' => 2 ), array( 'id' => 1 ) );
		$this->assertSame( array( 3, 2 ), wp_list_pluck( grounded_chat_retrieve( $source, 'anything', 2 ), 'id' ) );
		$source['retrieve'] = fn() => null;
		$this->assertSame( array( 3 ), wp_list_pluck( grounded_chat_retrieve( $source, 'Is tea safe?' ), 'id' ) );
	}

	public function test_posts_source_falls_back_without_jetpack_search() {
		$this->assertNull( grounded_chat_jetpack_search( 'tomato', 'post' ) );
		$id = self::factory()->post->create( array( 'post_title' => 'Tomato frost' ) );
		$this->assertSame( array( $id ), wp_list_pluck( grounded_chat_retrieve( grounded_chat_sources()['posts'], 'tomato frost' ), 'id' ) );
	}

	public function test_posts_source_uses_only_chosen_public_post_types() {
		$page = self::factory()->post->create(
			array(
				'post_title' => 'Tomato frost',
				'post_type'  => 'page',
			)
		);
		$this->assertSame( array( 'post', 'page' ), grounded_chat_post_types() );
		update_option( 'grounded_chat_post_types', array( 'post' ) );
		$this->assertSame( array(), grounded_chat_retrieve( grounded_chat_sources()['posts'], 'tomato frost' ) );
		update_option( 'grounded_chat_post_types', array( 'page' ) );
		$this->assertSame( array( $page ), wp_list_pluck( grounded_chat_retrieve( grounded_chat_sources()['posts'], 'tomato frost' ), 'id' ) );
		update_option( 'grounded_chat_post_types', array() ); // Nothing ticked: nothing found, not posts.
		self::factory()->post->create( array( 'post_title' => 'Tomato frost' ) );
		$this->assertSame( array(), grounded_chat_retrieve( grounded_chat_sources()['posts'], 'tomato frost' ) );
		update_option( 'grounded_chat_post_types', array( '', 'post', 'attachment', 'nav_menu_item' ) ); // Blank, attachment, not public: dropped.
		$this->assertSame( array( 'post' ), grounded_chat_post_types() );
	}

	public function test_locked_post_types_stay_on() {
		update_option( 'grounded_chat_post_types', array( 'post' ) );
		add_filter( 'grounded_chat_locked_post_types', fn() => array( 'page', 'nav_menu_item' ) ); // Not selectable: ignored.
		$this->assertSame( array( 'post', 'page' ), grounded_chat_post_types() );
	}

	public function test_access_filter_can_hide_a_post() {
		$id = self::factory()->post->create( array( 'post_title' => 'Tomato frost' ) );
		add_filter( 'grounded_chat_can_read_post', fn( $ok, $post ) => $ok && $post->ID !== $id, 10, 2 );
		$this->assertSame( array(), grounded_chat_retrieve( grounded_chat_sources()['posts'], 'tomato frost' ) );
	}

	public function test_logged_out_cannot_ask() {
		wp_set_current_user( 0 );
		$this->assertFalse( grounded_chat_can_ask() );
		$result = wp_get_ability( 'grounded-chat/ask' )->execute( array( 'question' => 'Is tea safe?' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_unknown_source_is_rejected() {
		$result = grounded_chat_ask(
			array(
				'question' => 'x y z',
				'source'   => 'nope',
			)
		);
		$this->assertSame( 'grounded_chat_unknown_source', $result->get_error_code() );
	}

	public function test_no_matches_gets_fixed_reply_without_answer() {
		$result = grounded_chat_ask(
			array(
				'question' => 'xylophone quantum zebra',
				'source'   => 'test',
			)
		);
		$this->assertSame( array(), $result['sources'] );
		$this->assertStringContainsString( "couldn't find", $result['answer'] );
	}

	public function test_later_searches_continue_numbering_and_skip_repeats() {
		$refs = array();
		$doc  = fn( $id ) => array(
			'id'    => $id,
			'title' => "Doc $id",
			'text'  => 'text',
		);
		grounded_chat_add_refs( $refs, array( $doc( 7 ), $doc( 8 ) ) );
		$text = grounded_chat_add_refs( $refs, array( $doc( 8 ), $doc( 9 ) ) );
		$this->assertSame( array( 1, 2, 3 ), wp_list_pluck( $refs, 'n' ) );
		$this->assertSame( "### [3] Doc 9\ntext\n\n", $text );
		$this->assertSame( '', grounded_chat_add_refs( $refs, array( $doc( 7 ) ) ) );
	}

	public function test_guidance_goes_with_the_instructions_not_the_sources() {
		$refs  = array();
		$notes = '';
		$item  = array(
			'id'       => 1,
			'title'    => 'Doc 1',
			'text'     => 'text',
			'guidance' => "Be\ngentle.",
		);
		$text  = grounded_chat_add_refs( $refs, array( $item ), $notes );
		$this->assertSame( "### [1] Doc 1\ntext\n\n", $text );
		$this->assertStringNotContainsString( 'gentle', wp_json_encode( $refs ) );
		$this->assertSame( "Source 1: Be gentle.\n", $notes );
		$item = array_diff_key( array_merge( $item, array( 'id' => 2 ) ), array( 'guidance' => 1 ) );
		grounded_chat_add_refs( $refs, array( $item ), $notes );
		$this->assertSame( "Source 1: Be gentle.\n", $notes );
	}

	public function test_only_cited_sources_are_returned_renumbered() {
		$refs = array_map(
			fn( $n ) => array(
				'n'  => $n,
				'id' => $n * 10,
			),
			array( 1, 2, 3, 4, 5 )
		);
		// Answer and the original ids of its sources, which come back renumbered from 1.
		$cite = function ( $answer ) use ( $refs ) {
			list( $text, $sources ) = grounded_chat_cited( $answer, $refs );
			$this->assertSame( $sources ? range( 1, count( $sources ) ) : array(), wp_list_pluck( $sources, 'n' ) );
			return array( $text, array_map( fn( $id ) => $id / 10, wp_list_pluck( $sources, 'id' ) ) );
		};
		$this->assertSame( array( 'A [1]. B [2][3]. Year 2024.', array( 5, 2, 3 ) ), $cite( 'A [5]. B [2][3]. Year 2024.' ) );
		$this->assertSame( array( 'Both [1, 2]. Again [2].', array( 4, 1 ) ), $cite( 'Both [4, 1]. Again [1].' ) );
		$this->assertSame( array( 'No sources cover this.', array() ), $cite( 'No sources cover this.' ) );
		$this->assertSame( array( 'Range [1, 2, 3], [4]. Year [2024] [9-1] [-].', array( 1, 2, 3, 5 ) ), $cite( 'Range [1-3], [Source 5]. Year [2024] [9-1] [-].' ) );
		$this->assertSame( array( 'Again [1]. Both [1, 2].', array( 3, 4 ) ), $cite( 'Again [3]. Both [4, 3].' ) );
	}

	public function test_uncited_answer_is_asked_for_once_more() {
		$refs = array();
		grounded_chat_add_refs(
			$refs,
			array(
				array(
					'id'    => 1,
					'title' => 'A',
					'text'  => 'a',
				),
			)
		);
		$error = new WP_Error( 'down' );
		$run   = function ( ...$replies ) use ( $refs ) {
			$calls  = 0;
			$result = grounded_chat_cited_answer(
				function () use ( &$calls, $replies ) {
					return $replies[ $calls++ ];
				},
				$refs
			);
			return array( is_wp_error( $result ) ? 'error' : $result[0], $calls );
		};
		$this->assertSame( array( 'Yes [1].', 1 ), $run( 'Yes [1].' ) );
		$this->assertSame( array( 'Yes [1].', 2 ), $run( 'Yes.', 'Yes [1].' ) );
		$this->assertSame( array( 'First.', 2 ), $run( 'First.', 'Second.' ) );
		$this->assertSame( array( 'First.', 2 ), $run( 'First.', $error ) );
		$this->assertSame( array( 'error', 1 ), $run( $error ) );
	}

	public function test_clean_strips_reasoning_and_emphasis_only() {
		$this->assertSame( 'At work, rated 4.5* by bold users', grounded_chat_clean( "<think>hmm</think>\n*At work*, rated 4.5* by **bold** __users__" ) );
	}

	public function test_rate_limit_is_enforced() {
		add_filter( 'grounded_chat_rate_limit', fn() => 1 );
		$ask = array(
			'question' => 'xylophone',
			'source'   => 'test',
		);
		$this->assertIsArray( grounded_chat_ask( $ask ) );
		$this->assertSame( 'grounded_chat_rate_limited', grounded_chat_ask( $ask )->get_error_code() );
	}

	public function test_popover_block_renders_launcher_and_panel() {
		$html = $this->render( array( 'display' => 'popover' ) );
		$this->assertStringContainsString( 'popovertarget=', $html );
		$this->assertStringContainsString( ' popover ', $html );
		$this->assertStringContainsString( 'grounded-chat/ask/run', $html );
	}

	public function test_logged_out_block_shows_login_link_only() {
		wp_set_current_user( 0 );
		$html = $this->render();
		$this->assertStringContainsString( 'wp-login.php', $html );
		$this->assertStringNotContainsString( '<textarea', $html );
	}

	public function test_settings_fall_back_to_defaults() {
		$this->assertSame( 'Assistant', grounded_chat_name() );
		$this->assertSame( 'posts', grounded_chat_default_source() );
		update_option( 'grounded_chat_name', 'Sky' );
		update_option( 'grounded_chat_source', 'test' );
		$this->assertSame( 'Sky', grounded_chat_name() );
		$this->assertSame( 'test', grounded_chat_default_source() );
	}

	/**
	 * Fusion: a post high on both lists beats one that tops only one; null lists are skipped.
	 */
	public function test_fuse_rewards_posts_found_by_both_searches() {
		list( $a, $b, $c ) = self::factory()->post->create_many( 3 );
		$ids               = fn( $posts ) => wp_list_pluck( $posts, 'ID' );
		$keyword           = array_map( 'get_post', array( $a, $b ) );
		$meaning           = array_map( 'get_post', array( $c, $b ) );
		$this->assertSame( array( $b, $a, $c ), $ids( grounded_chat_fuse( $keyword, $meaning ) ) );
		$this->assertSame( array( $a, $b ), $ids( grounded_chat_fuse( $keyword, null ) ) );
	}

	/**
	 * Embeddings stay off until a model is chosen, and a malformed choice reads as off.
	 */
	public function test_embedding_model_is_off_until_chosen() {
		$this->assertSame( 'jetpack', grounded_chat_search_engine() );
		$this->assertNull( grounded_chat_embedding_model() );
		update_option( 'grounded_chat_search_engine', 'embeddings:no-slash' );
		$this->assertNull( grounded_chat_embedding_model() );
		update_option( 'grounded_chat_search_engine', 'keyword' );
		$this->assertNull( grounded_chat_search( 'anything', 'post' ) );
		$this->assertNull( grounded_chat_vector_search( 'anything', 'post' ) );
	}

	/**
	 * Posts the reader can't get don't crowd out ones they can, however many rank higher.
	 */
	public function test_unreadable_matches_do_not_use_up_the_results() {
		$hidden = self::factory()->post->create_many( 5, array( 'post_status' => 'pending' ) );
		$open   = self::factory()->post->create_many( 3 );
		$found  = fn( $keep ) => wp_list_pluck( grounded_chat_first_posts( array_merge( $hidden, $open ), array( 'post' ), 2, $keep ), 'ID' );
		$this->assertSame( array_slice( $open, 0, 2 ), $found( 'grounded_chat_can_read_post' ) );
		$this->assertSame( array_slice( $hidden, 0, 2 ), $found( null ) );
	}

	/**
	 * A stuck embedding server costs one short wait per request, not one long wait per search.
	 */
	public function test_embedding_a_question_times_out_soon_and_stops_after_a_failure() {
		$timeouts = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$timeouts ) {
				$timeouts[] = $args['timeout'];
				return new WP_Error( 'http_request_failed', 'Timed out' );
			},
			10,
			2
		);
		$embed = fn() => wp_remote_post( 'https://example.org/embeddings', array( 'timeout' => 120 ) );
		$stuck = array(
			'provider' => 'test',
			'model'    => 'stuck',
		);
		$this->assertWPError( grounded_chat_embed_question( 'one', $stuck, $embed ) );
		$this->assertWPError( grounded_chat_embed_question( 'two', $stuck, $embed ) );
		$this->assertEquals( array( 5 ), $timeouts, 'One short try.' );

		$embed();
		$this->assertEquals( array( 5, 120 ), $timeouts, 'Other requests keep their own timeout.' );

		$works = fn( $question ) => $question;
		$model = array( 'model' => 'works' ) + $stuck;
		$this->assertSame( 'one', grounded_chat_embed_question( 'one', $model, $works ) );
		$this->assertSame( 'two', grounded_chat_embed_question( 'two', $model, $works ), 'Success is not remembered as failure.' );
	}

	/**
	 * Guidance reaches the model in the system instruction of the real question, not in the prompt text.
	 */
	public function test_asking_sends_guidance_in_the_system_instruction() {
		add_filter( 'grounded_chat_search_queries', '__return_zero' );
		add_filter(
			'grounded_chat_sources',
			function ( $sources ) {
				$sources['guided'] = array(
					'label'  => 'Guided',
					'search' => fn() => array(
						self::DOCS[1] + array(
							'id'       => 1,
							'link'     => 'https://example.org/1',
							'guidance' => 'Mention row covers.',
						),
					),
				);
				return $sources;
			}
		);
		$sent = array();
		add_filter(
			'wp_ai_client_prevent_prompt',
			function ( $prevent, $prompt ) use ( &$sent ) {
				// The builder has no getters, so read its private parts.
				$read   = fn( $from, $name, $of ) => ( new ReflectionProperty( $of, $name ) )->getValue( $from );
				$sdk    = $read( $prompt, 'builder', WP_AI_Client_Builder::class );
				$sent[] = array(
					$read( $sdk, 'modelConfig', get_class( $sdk ) )->getSystemInstruction(),
					wp_json_encode( $read( $sdk, 'messages', get_class( $sdk ) ) ),
				);
				return true;
			},
			10,
			2
		);
		grounded_chat_ask(
			array(
				'question' => 'late frost',
				'source'   => 'guided',
			)
		);
		$this->assertNotEmpty( $sent );
		foreach ( $sent as list( $instruction, $messages ) ) {
			$this->assertStringContainsString( 'Mention row covers.', $instruction );
			$this->assertStringContainsString( 'a late frost damages', $messages );
			$this->assertStringNotContainsString( 'Mention row covers.', $messages );
		}
	}
}
