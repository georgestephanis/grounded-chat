# Grounded Chat

Requires WordPress 7.0+ (AI Client and Abilities API) with an AI connector configured, PHP 8.1+, and the [AI plugin](https://wordpress.org/plugins/ai/) (`Requires Plugins: ai`, so WordPress offers to install it).


A chat assistant that answers only from this site's content (RAG). For each question it has the site's AI connector (WordPress AI Client) rephrase the question as a few extra searches, looks up content matching the question and each rephrasing, and sends all the matches to the model as numbered sources. It returns an answer with `[n]` citations and links to only the sources the answer cites, renumbered 1, 2, 3… in the order it cites them. If an answer cites nothing, it asks the model once more and keeps the first answer if the second doesn't cite anything either. If nothing matches, it says so and never asks the model for an answer. Nothing is logged.

## Settings

**Settings → Grounded Chat**: the assistant's name, the default data source, which post types the built-in source answers from (default posts and pages; any public post type can be ticked), the notice shown under the chat box, and **Search**: Keyword (count matching words), Jetpack Search (the default; keyword while the module is off), or an embedding model (see below).

## Block

**Chat** (`grounded-chat/chat`). Settings: data source, display, and opening message.

- **Inline**: a chat box inside a post or page. Logged-out visitors see a login link instead.
- **Floating button**: a button in the bottom corner that opens the chat in a popover. Put it in a template part (for example the footer) in the Site Editor so it shows on every page. Logged-out visitors don't see it.

Theme colours come from CSS variables, set in `theme.json` under `styles.blocks["grounded-chat/chat"].css`: `--grounded-chat-brand`, `--grounded-chat-on-brand`, `--grounded-chat-accent`, `--grounded-chat-on-accent`, `--grounded-chat-surface`.

## Data sources

Built in: `posts` (published content of the post types ticked in Settings, default posts and pages; respects Paid Memberships Pro access when it is active). Add your own with a filter:

```php
add_filter( 'grounded_chat_sources', function ( $sources ) {
	$sources['my-source'] = array(
		'label'        => 'My content',
		// Return what the current user may read: id, title, text, link (empty if it has no page of its own), optional citation and guidance.
		'search'       => fn( string $word, int $limit ) => my_search( $word, $limit ),
		// Optional: rank the whole question with a real search engine. Return null to fall back to 'search'.
		'retrieve'     => fn( string $question, int $limit ) => null,
		'instructions' => 'Optional extra rules for the system prompt.',
	);
	return $sources;
} );
```

The search function is called once per meaningful word of the question. Results are ranked by how many words they match, and the top 5 are used. Only return what the current user may read: the results go straight into the model's prompt.

`guidance` is a private note to the model on how to use that item ("Suggest talking to HR first"). It goes with the instructions instead of the sources, and the chat never lists it. A model can still give away what it's told, so don't put secrets in it.

If the source has a `retrieve` function, it gets the whole question first and its results are used as they are. When it returns `null` (say, the search service is down), the word-by-word search runs instead.

## Jetpack Search

If the Jetpack Search module is on and **Search** is Jetpack Search (the default), the built-in posts source ranks the whole question with it (Elasticsearch: relevance ranking and stemming) instead of counting keyword matches. Without it, nothing changes.

Your own sources can use it too. `grounded_chat_jetpack_search( $question, $post_types, $size )` returns matching posts, best first, or `null` when Jetpack Search isn't available. It only ranks results, so remove anything the current user can't read:

```php
'retrieve' => function ( $question, $limit ) {
	$posts = grounded_chat_jetpack_search( $question, 'my_post_type', $limit * 3 );
	if ( null === $posts ) {
		return null; // Falls back to 'search'.
	}
	$posts = array_filter( $posts, fn( $post ) => my_user_can_read( $post ) );
	return array_map( 'my_item', array_slice( array_values( $posts ), 0, $limit ) );
},
```

Jetpack also indexes the `jetpack-search-meta0` to `jetpack-search-meta9` post meta as searchable text. Copy fields you want searched (summaries, taxonomy names) into one of them when a post is saved.

## Embeddings

Off by default. Pick an embedding model under **Settings → Grounded Chat → Search** (the list shows the embedding models your AI connectors offer). Grounded Chat then registers itself with the AI plugin's embeddings module, which indexes the published posts of the ticked post types in the background. The settings field shows progress (Indexed: X of Y) and any provider error. Changing the model or the post types starts a new backfill.

Each question is then also embedded and compared with the stored vectors, so it finds content that uses different words from the question. When Jetpack Search is on too, the two result lists are merged (reciprocal rank fusion): a post both searches found ranks above one only one of them found.

For your own sources:

- `grounded_chat_search( $question, $post_types, $size, $keep )`: whatever Search is set to (Jetpack, or embeddings merged with Jetpack). `null` when Search is Keyword or nothing chosen is available.
- `grounded_chat_vector_search( $question, $post_types, $size, $keep )`: embeddings only. `null` when no model is chosen, nothing is indexed yet, or the provider fails.
- `grounded_chat_fuse( ...$lists )`: merge ranked post lists yourself. `null` lists are skipped.

Like `grounded_chat_jetpack_search()`, these only rank results: remove anything the current user can't read. `$keep` (optional) is a function that gets each post and returns whether to keep it. Pass your access check there too, so posts it drops don't use up `$size`. Add your post types to the index with the `grounded_chat_embedding_post_types` filter.

Indexing runs on WP-Cron. To drive it by hand: `wp ai embeddings sync status|run|backfill|cancel|reset`.

## Filters

- `grounded_chat_sources`: register data sources (see above).
- `grounded_chat_can_ask`: who may ask. Defaults to logged-in users; hook it for membership gating.
- `grounded_chat_locked_post_types`: post types the built-in source always answers from. They show ticked and greyed out in Settings.
- `grounded_chat_can_read_post`: `( bool $ok, WP_Post $post )`, whether the current user may get answers from a post in the built-in source. WordPress and Paid Memberships Pro access are already checked; other access plugins (forums, courses, other memberships) should return false for posts they gate.
- `grounded_chat_rate_limit`: questions per user (or per IP) per hour. Default 30.
- `grounded_chat_embedding_post_types`: post types to embed. Defaults to the ones ticked in Settings.
- `grounded_chat_embedding_min_score`: `( float $min, array $model )`, the lowest cosine similarity that counts as a match. Default 0.3; tune it per model, since scores aren't comparable between models.
- `grounded_chat_embedding_timeout`: `( float $seconds, array $model )`, how long to wait for a question to be embedded. Default 5. After one failure, the rest of that question uses keyword search only. Background indexing keeps the provider's own timeout.
- `grounded_chat_search_queries`: how many rephrased searches to run alongside the question. Default 3; `0` skips the extra model call.

## API and CLI

- Ability `grounded-chat/ask` (input `question`, optional `source`). REST: `POST /wp-json/wp-abilities/v1/abilities/grounded-chat/ask/run` with `{"input":{"question":"…"}}`.
- `wp grounded-chat ask "What are your opening hours?" [--source=<id>]`

## Development

The block source is in `src/chat/` (JSX and SCSS) and builds to `build/chat/`, which WordPress loads. `build/` is committed so the plugin works straight from a git checkout; CI fails if it is out of date.

```bash
npm install && composer install
npm run build        # or: npm start (rebuild on change)
npm run lint         # eslint, stylelint, phpcs (WPCS)
npm run format       # prettier for JS; composer format runs phpcbf
npm test             # Jest (front-end script) and PHPUnit
```

PHPUnit runs the WordPress test suite against core from Composer and an SQLite database in `tests/tmp/`, so it needs no MySQL or Docker. Delete `tests/tmp/` to reset it. The model call itself isn't tested; it needs a live AI connector. To try it by hand on a site with one: `wp grounded-chat ask "…"`.

## Limits

- Without an embedding model, search is keyword-only, so a question needs to share words with the content.
- Vectors are ranked in PHP, reading every stored vector per search. Fine to roughly 10–20k chunks; past that it needs a database with a vector index.
- With embeddings on, each question and each rephrasing is embedded: up to 4 embedding calls per question. Set `grounded_chat_search_queries` to fewer to cut that.
- Reasoning models are slow: each question makes two model calls. With the OpenAI-compatible servers connector, turn on its disable-thinking setting; on Qwen via vLLM that cut answers from about 3 minutes to about 12 seconds.
- The model can still add a sentence the sources don't support. Test answer quality with the model you plan to use before launch.
