( function () {
	'use strict';
	var cfg = window.SIQAI;
	if ( ! cfg ) { return; }
	var msgs = [ { role: 'bot', text: cfg.greeting } ];
	var busy = false;

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) { e.className = cls; }
		if ( text ) { e.textContent = text; }
		return e;
	}

	var wrap = el( 'div', 'siqai-wrap' );
	var panel = el( 'div', 'siqai-panel' );
	panel.hidden = true;
	var head = el( 'div', 'siqai-head', cfg.name );
	var close = el( 'button', 'siqai-close', '✕' );
	close.type = 'button';
	close.setAttribute( 'aria-label', 'Close chat' );
	head.appendChild( close );
	var list = el( 'div', 'siqai-list' );
	list.setAttribute( 'aria-live', 'polite' );
	var form = el( 'form', 'siqai-form' );
	var input = el( 'input', 'siqai-input' );
	input.type = 'text';
	input.maxLength = 400;
	input.placeholder = 'Type your question';
	input.setAttribute( 'aria-label', 'Your message' );
	var send = el( 'button', 'siqai-send', 'Send' );
	send.type = 'submit';
	form.appendChild( input );
	form.appendChild( send );
	panel.appendChild( head );
	var note = el( 'p', 'siqai-note', cfg.notice || 'Please do not type personal details.' );
	panel.appendChild( list );
	panel.appendChild( note );
	panel.appendChild( form );
	var toggle = el( 'button', 'siqai-toggle', 'Chat with us' );
	toggle.type = 'button';
	toggle.setAttribute( 'aria-expanded', 'false' );
	wrap.appendChild( panel );
	wrap.appendChild( toggle );
	document.body.appendChild( wrap );

	function render() {
		list.textContent = '';
		msgs.forEach( function ( m ) {
			list.appendChild( el( 'p', 'siqai-msg siqai-' + m.role, m.text ) );
		} );
		if ( busy ) { list.appendChild( el( 'p', 'siqai-typing', 'Typing…' ) ); }
		list.scrollTop = list.scrollHeight;
	}

	function setOpen( open ) {
		panel.hidden = ! open;
		toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		toggle.textContent = open ? 'Close' : 'Chat with us';
		if ( open ) { render(); input.focus(); }
	}
	toggle.addEventListener( 'click', function () { setOpen( panel.hidden ); } );
	close.addEventListener( 'click', function () { setOpen( false ); } );

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var text = input.value.trim();
		if ( ! text || busy ) { return; }
		// Privacy: emails and phone numbers never leave the visitor's browser.
		var scrubbed = text
			.replace( /[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+/g, '[email removed]' )
			.replace( /\+?\d[\d\s().\-]{6,}\d/g, '[number removed]' );
		var removed = scrubbed !== text;
		text = scrubbed;
		msgs.push( { role: 'user', text: text } );
		if ( removed ) {
			msgs.push( { role: 'bot', text: 'For your privacy I removed that contact detail. Please use the contact details on this site to reach the team.' } );
		}
		input.value = '';
		busy = true;
		render();
		fetch( cfg.url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { messages: msgs } )
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) { msgs.push( { role: 'bot', text: j.reply || 'Sorry, something went wrong.' } ); } )
			.catch( function () { msgs.push( { role: 'bot', text: 'Sorry, I could not connect. Please try again.' } ); } )
			.then( function () { busy = false; render(); } );
	} );
}() );
