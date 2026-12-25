/**
 * Next-Gen Image Converter – "Optimize images" tab (vanilla JS).
 * Three modes share one runner, a few images per request:
 *   scan    – dry run, nothing is changed;
 *   apply   – back up, shrink, rebuild sizes and WebP;
 *   restore – put the backups back.
 */
( function () {
	'use strict';

	var cfg = window.ngicOptimize;
	var root = document.getElementById( 'ngic-optimize' );
	if ( ! cfg || ! root ) {
		return;
	}

	var t = cfg.i18n;
	var el = {
		start: document.getElementById( 'ngic-opt-start' ),
		apply: document.getElementById( 'ngic-opt-apply' ),
		restore: document.getElementById( 'ngic-opt-restore' ),
		backups: document.getElementById( 'ngic-opt-backups' ),
		stop: document.getElementById( 'ngic-opt-stop' ),
		progress: document.getElementById( 'ngic-opt-progress' ),
		bar: root.querySelector( '.ngic-progress__bar' ),
		fill: root.querySelector( '.ngic-progress__fill' ),
		count: document.getElementById( 'ngic-opt-count' ),
		summary: document.getElementById( 'ngic-opt-summary' ),
		message: document.getElementById( 'ngic-opt-message' ),
		purge: document.getElementById( 'ngic-opt-purge' ),
		table: document.getElementById( 'ngic-opt-results' ),
		body: document.querySelector( '#ngic-opt-results tbody' ),
		colBefore: document.getElementById( 'ngic-opt-col-before' ),
		colAfter: document.getElementById( 'ngic-opt-col-after' ),
		colWhat: document.getElementById( 'ngic-opt-col-what' )
	};

	var running = false;
	var errors = 0;
	var run = {};
	var backupCount = parseInt( el.backups ? el.backups.textContent.replace( /\D/g, '' ) : '0', 10 ) || 0;

	function format( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return text.replace( /%(\d+)\$s|%%/g, function ( match, n ) {
			return n ? String( args[ n - 1 ] ) : '%';
		} );
	}

	function size( bytes ) {
		if ( bytes >= 1048576 ) {
			return ( bytes / 1048576 ).toFixed( 1 ) + ' MB';
		}
		return Math.round( bytes / 1024 ) + ' KB';
	}

	function cell( row, text, strong ) {
		var td = document.createElement( 'td' );
		if ( strong ) {
			var s = document.createElement( 'strong' );
			s.textContent = text;
			td.appendChild( s );
		} else {
			td.textContent = text;
		}
		row.appendChild( td );
	}

	function dims( human, wh ) {
		return human + ( wh && wh !== '0×0' ? ' · ' + wh : '' );
	}

	function describe( item ) {
		var what = item.resized ? t.resize : t.compress;
		if ( item.quality ) {
			what += ', ' + format( t.quality, item.quality );
		}
		if ( ! item.under_target ) {
			what += ' – ' + ( item.quality ? t.overJpeg : t.overPng );
		}
		return what;
	}

	function addRow( item ) {
		var row = document.createElement( 'tr' );
		var name = document.createElement( 'td' );
		if ( item.link ) {
			var a = document.createElement( 'a' );
			a.href = item.link;
			a.textContent = item.file;
			name.appendChild( a );
		} else {
			name.textContent = item.file;
		}
		row.appendChild( name );

		if ( item.status === 'failed' ) {
			cell( row, item.old_bytes ? dims( item.old_human, item.old_size ) : '—' );
			cell( row, '—' );
			cell( row, t.failed + ' ' + item.error );
		} else if ( item.status === 'no_saving' ) {
			cell( row, dims( item.old_human, item.old_size ) );
			cell( row, '—' );
			cell( row, t.noSaving );
		} else if ( item.status === 'restored' ) {
			cell( row, dims( item.old_human, item.old_size ) );
			cell( row, dims( item.new_human, item.new_size ), true );
			cell( row, t.restored );
		} else {
			cell( row, dims( item.old_human, item.old_size ) );
			cell( row, dims( item.new_human, item.new_size ), true );
			cell( row, ( run.mode === 'apply' ? t.optimized + ': ' : '' ) + describe( item ) + ( item.error ? ' – ' + t.failed + ' ' + item.error : '' ) );
		}
		el.body.appendChild( row );
		el.table.hidden = false;
	}

	function render() {
		var percent = run.total ? Math.min( 100, Math.round( run.checked * 100 / run.total ) ) : 100;
		el.fill.style.width = percent + '%';
		el.bar.setAttribute( 'aria-valuenow', percent );
		el.count.textContent = format( t[ 'progress_' + run.mode ], run.checked, run.total );

		var summary = '';
		if ( run.mode === 'restore' ) {
			summary = run.changes ? format( t.summary_restore, run.changes ) : '';
		} else if ( run.changes ) {
			summary = format( t[ 'summary_' + run.mode ], run.changes, size( run.before ), size( run.afterBytes ) );
		}
		el.summary.textContent = summary;

		el.start.hidden = running;
		el.apply.hidden = running;
		el.restore.hidden = running;
		el.stop.hidden = ! running;
		if ( el.backups ) {
			el.backups.textContent = String( backupCount );
		}
		el.restore.disabled = backupCount < 1;
	}

	function request( after ) {
		var data = new FormData();
		data.append( 'action', run.mode === 'scan' ? 'ngic_optimize_scan' : 'ngic_optimize_run' );
		data.append( 'nonce', cfg.nonce );
		data.append( 'after', after );
		data.append( 'mode', run.mode );

		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				return response.json().catch( function () {
					throw new Error( 'HTTP ' + response.status );
				} );
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					var error = new Error( json && json.data && json.data.message ? json.data.message : t.error );
					error.fatal = true;
					throw error;
				}
				return json.data;
			} );
	}

	function finish( message ) {
		running = false;
		el.message.textContent = message;
		if ( run.mode !== 'scan' && run.changes ) {
			el.purge.hidden = false;
		}
		render();
	}

	function loop() {
		if ( ! running ) {
			return;
		}
		request( run.cursor ).then( function ( data ) {
			errors = 0;
			if ( data.busy ) {
				if ( running ) {
					el.message.textContent = t.busy;
					setTimeout( loop, 3000 );
				}
				return;
			}
			if ( running ) {
				el.message.textContent = t[ 'running_' + run.mode ];
			}
			if ( data.total !== null && data.total !== undefined ) {
				run.total = data.total;
			}
			data.rows.forEach( function ( item ) {
				run.checked++;
				if ( item.status === 'fine' || item.status === 'done' ) {
					return;
				}
				if ( item.status === 'optimized' ) {
					run.changes++;
					run.before += item.old_bytes;
					run.afterBytes += item.new_bytes;
					if ( run.mode === 'apply' ) {
						backupCount++;
					}
				} else if ( item.status === 'restored' ) {
					run.changes++;
					backupCount = Math.max( 0, backupCount - 1 );
				}
				addRow( item );
			} );
			run.cursor = data.after;

			if ( ! running ) {
				// Stopped while this batch was being processed: it still finished, so show it.
				if ( run.mode !== 'scan' && run.changes ) {
					el.purge.hidden = false;
				}
				render();
				return;
			}
			if ( data.done ) {
				run.checked = run.total;
				finish( run.changes || el.body.children.length ? t[ 'done_' + run.mode ] : t[ 'nothing_' + run.mode ] );
				return;
			}
			render();
			setTimeout( loop, 200 );
		} ).catch( function ( error ) {
			errors++;
			if ( error.fatal || errors >= 5 ) {
				finish( error.fatal ? error.message : t.error );
				return;
			}
			el.message.textContent = t.retrying;
			setTimeout( loop, 2000 * errors );
		} );
	}

	function begin( mode ) {
		run = { mode: mode, cursor: 0, total: 0, checked: 0, changes: 0, before: 0, afterBytes: 0 };
		el.body.innerHTML = '';
		el.table.hidden = true;
		el.purge.hidden = true;
		el.progress.hidden = false;
		el.colBefore.textContent = mode === 'restore' ? t.colOptimized : ( mode === 'apply' ? t.colBefore : t.colNow );
		el.colAfter.textContent = mode === 'restore' ? t.colRestored : ( mode === 'apply' ? t.colAfter : t.colExpected );
		el.colWhat.textContent = mode === 'scan' ? t.colWhat : t.colResult;
		el.message.textContent = t[ 'running_' + mode ];
		running = true;
		errors = 0;
		render();
		loop();
	}

	el.start.addEventListener( 'click', function () {
		begin( 'scan' );
	} );

	el.apply.addEventListener( 'click', function () {
		if ( window.confirm( t.confirmApply ) ) {
			begin( 'apply' );
		}
	} );

	el.restore.addEventListener( 'click', function () {
		if ( window.confirm( t.confirmRestore ) ) {
			begin( 'restore' );
		}
	} );

	el.stop.addEventListener( 'click', function () {
		finish( t.stopped );
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( running ) {
			event.preventDefault();
			event.returnValue = t.leave;
			return t.leave;
		}
	} );
}() );
