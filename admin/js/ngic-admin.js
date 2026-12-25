/**
 * Next-Gen Image Converter – admin scripts (vanilla JS, no jQuery).
 */
( function () {
	'use strict';

	var settings = window.ngicAdmin || {};

	/* ------------------------------------------------------------------
	 * "Copy" buttons next to code snippets.
	 * ------------------------------------------------------------------ */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.ngic-copy' );
		if ( ! button ) {
			return;
		}

		var field = document.getElementById( button.getAttribute( 'data-target' ) );
		if ( ! field ) {
			return;
		}

		var original = button.textContent;
		var done = function () {
			button.textContent = settings.copied || 'Copied!';
			setTimeout( function () {
				button.textContent = original;
			}, 2000 );
		};

		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( field.value ).then( done );
		} else {
			field.select();
			document.execCommand( 'copy' );
			done();
		}
	} );

	/* ------------------------------------------------------------------
	 * Bulk conversion.
	 * ------------------------------------------------------------------ */
	var root = document.getElementById( 'ngic-bulk' );
	if ( ! root || ! settings.bulk ) {
		return;
	}

	var bulk = settings.bulk;
	var t = bulk.i18n;
	var state = bulk.state;
	var running = false; // True only while THIS tab is sending batches.
	var errors = 0;
	var MAX_ERRORS = 5;

	var el = {
		start: document.getElementById( 'ngic-bulk-start' ),
		pause: document.getElementById( 'ngic-bulk-pause' ),
		resume: document.getElementById( 'ngic-bulk-resume' ),
		progress: document.getElementById( 'ngic-bulk-progress' ),
		bar: root.querySelector( '.ngic-progress__bar' ),
		fill: root.querySelector( '.ngic-progress__fill' ),
		count: document.getElementById( 'ngic-bulk-count' ),
		percent: document.getElementById( 'ngic-bulk-percent' ),
		saved: document.getElementById( 'ngic-bulk-saved' ),
		counts: document.getElementById( 'ngic-bulk-counts' ),
		message: document.getElementById( 'ngic-bulk-message' ),
		failed: document.getElementById( 'ngic-bulk-failed' ),
		modes: root.querySelectorAll( 'input[name="ngic_bulk_mode"]' )
	};

	/**
	 * Replaces %1$s, %2$s … and %% in a translated string.
	 */
	function format( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return text.replace( /%(\d+)\$s|%%/g, function ( match, n ) {
			return n ? String( args[ n - 1 ] ) : '%';
		} );
	}

	function setMessage( text ) {
		el.message.textContent = text || '';
	}

	function render() {
		var hasRun = state.status !== 'idle';
		var unfinished = state.status === 'running' || state.status === 'paused';

		el.progress.hidden = ! hasRun;
		el.start.hidden = running;
		el.pause.hidden = ! running;
		el.resume.hidden = running || ! unfinished;
		el.start.classList.toggle( 'button-primary', ! unfinished );

		for ( var i = 0; i < el.modes.length; i++ ) {
			el.modes[ i ].disabled = running;
		}

		if ( ! hasRun ) {
			return;
		}

		el.fill.style.width = state.percent + '%';
		el.bar.setAttribute( 'aria-valuenow', state.percent );
		el.count.textContent = format( t.progress, state.processed, state.total );
		el.percent.textContent = '(' + state.percent + '%)';
		el.saved.textContent = format( t.saved, state.saved, state.saved_percent );
		el.counts.textContent = format( t.counts, state.converted, state.skipped, state.failed );

		renderFailed();
	}

	function renderFailed() {
		var list = state.failed_list || [];
		el.failed.innerHTML = '';
		if ( ! list.length ) {
			el.failed.hidden = true;
			return;
		}

		var heading = document.createElement( 'h3' );
		heading.textContent = t.failedTitle + ' (' + list.length + ')';
		el.failed.appendChild( heading );

		var table = document.createElement( 'table' );
		table.className = 'widefat striped';
		var body = document.createElement( 'tbody' );

		list.forEach( function ( item ) {
			var row = document.createElement( 'tr' );
			var name = document.createElement( 'td' );
			var msg = document.createElement( 'td' );

			if ( item.link ) {
				var a = document.createElement( 'a' );
				a.href = item.link;
				a.textContent = item.title || ( '#' + item.id );
				name.appendChild( a );
			} else {
				name.textContent = item.title || ( '#' + item.id );
			}
			msg.textContent = item.message;

			row.appendChild( name );
			row.appendChild( msg );
			body.appendChild( row );
		} );

		table.appendChild( body );
		el.failed.appendChild( table );
		el.failed.hidden = false;
	}

	function request( action, extra ) {
		var data = new FormData();
		data.append( 'action', action );
		data.append( 'nonce', bulk.nonce );
		Object.keys( extra || {} ).forEach( function ( key ) {
			data.append( key, extra[ key ] );
		} );

		return fetch( bulk.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: data
		} ).then( function ( response ) {
			return response.json().catch( function () {
				throw new Error( 'HTTP ' + response.status );
			} );
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				var message = json && json.data && json.data.message ? json.data.message : 'Error';
				var error = new Error( message );
				error.fatal = true; // Permission or nonce problem: retrying will not help.
				throw error;
			}
			return json.data;
		} );
	}

	function loop() {
		if ( ! running ) {
			return;
		}

		request( 'ngic_bulk_process' ).then( function ( data ) {
			errors = 0;
			state = data;

			if ( ! running ) {
				render();
				return;
			}

			if ( data.busy ) {
				setMessage( t.busy );
				render();
				setTimeout( loop, 3000 );
				return;
			}

			if ( data.status === 'done' ) {
				running = false;
				setMessage( data.total === 0 ? t.nothing : t.done );
				render();
				return;
			}

			setMessage( t.running );
			render();
			setTimeout( loop, 250 );
		} ).catch( function ( error ) {
			errors++;
			if ( error.fatal || errors >= MAX_ERRORS ) {
				running = false;
				state.status = 'paused';
				setMessage( error.fatal ? error.message : t.stopped );
				render();
				return;
			}
			// Server hiccup or timeout: wait longer each time, then try again.
			setMessage( t.retrying );
			setTimeout( loop, 2000 * errors );
		} );
	}

	function selectedMode() {
		for ( var i = 0; i < el.modes.length; i++ ) {
			if ( el.modes[ i ].checked ) {
				return el.modes[ i ].value;
			}
		}
		return 'unconverted';
	}

	el.start.addEventListener( 'click', function () {
		if ( ( state.status === 'running' || state.status === 'paused' ) && ! window.confirm( t.confirmStart ) ) {
			return;
		}

		el.start.disabled = true;
		request( 'ngic_bulk_start', { mode: selectedMode() } ).then( function ( data ) {
			state = data;
			errors = 0;
			running = true;
			setMessage( t.running );
			render();
			loop();
		} ).catch( function ( error ) {
			setMessage( error.message );
		} ).then( function () {
			el.start.disabled = false;
		} );
	} );

	el.pause.addEventListener( 'click', function () {
		running = false;
		state.status = 'paused';
		setMessage( t.paused );
		render();
		request( 'ngic_bulk_pause' ).then( function ( data ) {
			state = data;
			render();
		} ).catch( function () {} );
	} );

	el.resume.addEventListener( 'click', function () {
		running = true;
		errors = 0;
		setMessage( t.running );
		render();
		loop();
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( running ) {
			event.preventDefault();
			event.returnValue = t.leave;
			return t.leave;
		}
	} );

	// First paint: an unfinished run from earlier shows as paused, ready to resume.
	if ( state.status === 'running' ) {
		state.status = 'paused';
	}
	if ( state.status === 'paused' ) {
		// Show the mode the unfinished run actually uses.
		for ( var m = 0; m < el.modes.length; m++ ) {
			el.modes[ m ].checked = el.modes[ m ].value === state.mode;
		}
		setMessage( t.paused );
	} else if ( state.status === 'done' ) {
		setMessage( t.done );
	}
	render();
}() );
