( function () {
	'use strict';
	var cfg = window.SIQAIADMIN;
	if ( ! cfg ) { return; }

	function post( data ) {
		var body = new URLSearchParams( data );
		body.append( 'nonce', cfg.nonce );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) { return r.json(); } );
	}

	// Knowledge tab: delete a fact.
	var facts = document.getElementById( 'siqai-facts' );
	if ( facts ) {
		facts.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( 'button[data-index]' );
			if ( ! b || ! window.confirm( 'Delete this fact?' ) ) { return; }
			post( { action: 'siqai_delete_fact', index: b.getAttribute( 'data-index' ) } ).then( function () { window.location.reload(); } );
		} );
	}

	// Setup tab: test the connection with what is typed in the form (nothing is saved).
	var testBtn = document.getElementById( 'siqai-test' );
	if ( testBtn ) {
		var out = document.getElementById( 'siqai-test-result' );
		var val = function ( id ) { var e = document.getElementById( id ); return e ? e.value : ''; };
		testBtn.addEventListener( 'click', function () {
			testBtn.disabled = true;
			out.className = '';
			out.textContent = 'Testing…';
			post( { action: 'siqai_test', provider: val( 'siqai_provider' ), api_key: val( 'siqai_key' ), model: val( 'siqai_model' ), base_url: val( 'siqai_base' ) } ).then( function ( j ) {
				testBtn.disabled = false;
				if ( j.success ) {
					out.className = 'siqai-ok';
					out.textContent = 'Connected. The AI service answered.';
					var dl = document.getElementById( 'siqai-models' );
					if ( dl && j.data.models ) {
						dl.textContent = '';
						j.data.models.forEach( function ( m ) { var o = document.createElement( 'option' ); o.value = m; dl.appendChild( o ); } );
					}
				} else {
					out.className = 'siqai-bad';
					out.textContent = ( j.data && j.data.message ) || 'The test failed.';
				}
			} ).catch( function () { testBtn.disabled = false; out.className = 'siqai-bad'; out.textContent = 'Could not reach your site.'; } );
		} );
		var prov = document.getElementById( 'siqai_provider' );
		var note = document.getElementById( 'siqai-prov-note' );
		var notes = {
			local: 'Your own computer runs the AI, so nothing leaves your own equipment. The computer must stay on and online, and answers can be slow on an older machine.'
		};
		var base = note ? note.textContent : '';
		if ( prov && note ) {
			var upd = function () { note.textContent = notes[ prov.value ] || base; };
			prov.addEventListener( 'change', upd );
			upd();
		}
	}

	// Missed questions tab: dismiss one or all.
	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( 'button[data-missed]' );
		if ( ! b ) { return; }
		var id = b.getAttribute( 'data-missed' );
		if ( 'all' === id && ! window.confirm( 'Clear the whole list?' ) ) { return; }
		post( { action: 'siqai_dismiss_missed', id: id } ).then( function () { window.location.reload(); } );
	} );

	// Teach tab: the talk box.
	var form = document.getElementById( 'siqai-form' );
	var log = document.getElementById( 'siqai-log' );
	if ( ! form || ! log ) { return; }
	var input = document.getElementById( 'siqai-input' );
	var pre = new URLSearchParams( window.location.search ).get( 'q' );
	if ( pre ) {
		var tr = form.querySelector( 'input[name="siqai-mode"][value="teach"]' );
		if ( tr ) { tr.checked = true; }
		input.value = pre + ' Answer: ';
		input.focus();
	}

	function line( cls, text ) {
		var p = document.createElement( 'p' );
		p.className = 'siqai-line siqai-' + cls;
		p.textContent = text;
		log.appendChild( p );
		log.scrollTop = log.scrollHeight;
		return p;
	}

	function offerSave( fact ) {
		var p = line( 'bot', 'I will remember: ' + fact );
		var save = document.createElement( 'button' );
		save.type = 'button';
		save.className = 'button button-small';
		save.textContent = 'Save this fact';
		var skip = document.createElement( 'button' );
		skip.type = 'button';
		skip.className = 'button-link';
		skip.textContent = 'Skip';
		p.appendChild( document.createElement( 'br' ) );
		p.appendChild( save );
		p.appendChild( document.createTextNode( ' ' ) );
		p.appendChild( skip );
		skip.addEventListener( 'click', function () { p.remove(); } );
		save.addEventListener( 'click', function () {
			save.disabled = true;
			post( { action: 'siqai_save_fact', fact: fact } ).then( function ( j ) {
				p.remove();
				line( 'note', j.success ? 'Saved. The bot now knows this.' : ( j.data && j.data.message ) || 'Could not save.' );
			} );
		} );
	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var text = input.value.trim();
		if ( ! text ) { return; }
		var mode = form.querySelector( 'input[name="siqai-mode"]:checked' ).value;
		line( 'you', text );
		input.value = '';
		var wait = line( 'note', 'Thinking…' );
		post( { action: 'siqai_talk', text: text, mode: mode } ).then( function ( j ) {
			wait.remove();
			if ( ! j.success ) { line( 'error', ( j.data && j.data.message ) || 'Something went wrong.' ); return; }
			if ( j.data.mode === 'teach' ) { offerSave( j.data.reply ); } else { line( 'bot', j.data.reply ); }
		} ).catch( function () { wait.remove(); line( 'error', 'Could not reach your site.' ); } );
	} );
}() );
