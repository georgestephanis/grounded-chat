// Front-end chat: sends the question, shows the answer and sources as text only.

/**
 * Render a panel, load the script, and submit a question.
 *
 * @param {Object} response What fetch resolves to.
 */
const setup = ( response ) => {
	document.body.innerHTML = `
		<div class="grounded-chat__panel" data-endpoint="/run" data-nonce="n" data-source="posts"
			data-thinking="Thinking" data-error="Generic error" data-sources-label="Sources">
			<div class="grounded-chat__log"></div>
			<form><textarea name="question"></textarea><button type="submit">Ask</button></form>
		</div>`;
	global.fetch = jest.fn().mockResolvedValue( response );
	jest.isolateModules( () => require( '../view' ) );
	const form = document.querySelector( 'form' );
	form.elements.question.value = 'Does frost hurt tomatoes?';
	form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
	// Let the awaited fetch and json() settle.
	return new Promise( ( resolve ) => setTimeout( resolve ) );
};
const reply = () => document.querySelectorAll( '.grounded-chat__msg' )[ 1 ];

test( 'posts the question and shows the answer and sources as text', async () => {
	await setup( {
		ok: true,
		json: async () => ( {
			answer: '<b>Yes</b> [1]',
			sources: [
				{ n: 1, title: 'Frost', link: 'https://example.org/1' },
			],
		} ),
	} );
	const [ url, options ] = fetch.mock.calls[ 0 ];
	expect( url ).toBe( '/run' );
	expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'n' );
	expect( JSON.parse( options.body ) ).toEqual( {
		input: { question: 'Does frost hurt tomatoes?', source: 'posts' },
	} );
	expect( reply().querySelector( 'p' ).textContent ).toBe( '<b>Yes</b> [1]' );
	expect( reply().querySelector( 'b' ) ).toBeNull();
	expect( reply().querySelector( 'a' ).href ).toBe( 'https://example.org/1' );
	expect( reply().hasAttribute( 'aria-busy' ) ).toBe( false );
} );

test( 'shows our own error messages', async () => {
	await setup( {
		ok: false,
		json: async () => ( {
			code: 'grounded_chat_rate_limited',
			message: 'Slow down',
		} ),
	} );
	expect( reply().classList.contains( 'is-error' ) ).toBe( true );
	expect( reply().textContent ).toBe( 'Slow down' );
} );

test( 'hides other errors behind the generic message', async () => {
	await setup( {
		ok: false,
		json: async () => ( {
			code: 'rest_forbidden',
			message: 'Internal detail',
		} ),
	} );
	expect( reply().textContent ).toBe( 'Generic error' );
} );

test( 'a source without a link is plain text, not a link to this page', async () => {
	await setup( {
		ok: true,
		json: async () => ( {
			answer: 'Yes [1]',
			sources: [ { n: 1, title: 'No page', link: '' } ],
		} ),
	} );
	expect( reply().querySelector( 'li' ).textContent ).toBe( 'No page' );
	expect( reply().querySelector( 'a' ) ).toBeNull();
} );
