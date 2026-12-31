/**
 * Front end of the chat block: send the question to the grounded-chat/ask ability,
 * show the answer and its sources. Only text is inserted (textContent), never HTML.
 */
document.querySelectorAll( '.grounded-chat__panel' ).forEach( ( panel ) => {
	const form = panel.querySelector( 'form' );
	const log = panel.querySelector( '.grounded-chat__log' );
	const field = form.elements.question;
	const button = form.querySelector( 'button' );

	const add = ( role, text ) => {
		const msg = document.createElement( 'div' );
		msg.className = 'grounded-chat__msg is-' + role;
		const p = document.createElement( 'p' );
		p.textContent = text;
		msg.append( p );
		log.append( msg );
		log.scrollTop = log.scrollHeight;
		return msg;
	};

	// Enter sends; Shift+Enter adds a line.
	field.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Enter' && ! event.shiftKey ) {
			event.preventDefault();
			form.requestSubmit();
		}
	} );

	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		const question = field.value.trim();
		if ( question.length < 3 || button.disabled ) {
			return;
		}
		field.value = '';
		add( 'user', question );
		const reply = add( 'assistant', panel.dataset.thinking );
		reply.setAttribute( 'aria-busy', 'true' );
		button.disabled = true;
		try {
			const response = await fetch( panel.dataset.endpoint, {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': panel.dataset.nonce,
				},
				credentials: 'same-origin',
				body: JSON.stringify( {
					input: { question, source: panel.dataset.source },
				} ),
			} );
			const data = await response.json();
			if ( ! response.ok ) {
				// Our own errors (rate limit, bad question) are written for people; anything else isn't.
				throw new Error(
					String( data.code ).startsWith( 'grounded_chat_' )
						? data.message
						: panel.dataset.error
				);
			}
			reply.querySelector( 'p' ).textContent = data.answer;
			if ( data.sources.length ) {
				const list = document.createElement( 'ol' );
				list.className = 'grounded-chat__sources';
				list.setAttribute( 'aria-label', panel.dataset.sourcesLabel );
				data.sources.forEach( ( source ) => {
					const item = document.createElement( 'li' );
					item.value = source.n;
					if ( source.link ) {
						const link = document.createElement( 'a' );
						link.href = source.link;
						link.textContent = source.title;
						item.append( link );
					} else {
						// No page of its own: an empty href would reload this one and lose the chat.
						item.textContent = source.title;
					}
					list.append( item );
				} );
				reply.append( list );
			}
		} catch ( error ) {
			reply.classList.add( 'is-error' );
			reply.querySelector( 'p' ).textContent =
				error.message || panel.dataset.error;
		} finally {
			reply.removeAttribute( 'aria-busy' );
			button.disabled = false;
			field.focus();
		}
	} );
} );
