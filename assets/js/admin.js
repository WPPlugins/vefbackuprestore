/**
 * admin.js: behavior of the VEFbackupRestore screens (no library).
 *
 * - runs a backup, or a restore of the database, step by step (one request at a time, waiting the pause the server asks for);
 * - opens the small window of the quick connection to Google Drive / Dropbox and refreshes the page when it is done; keeps the message of the WebDAV and SFTP cards next to them; shows the fields of the chosen SFTP sign-in;
 * - lets the webmaster browse Google Drive to pick the destination folder;
 * - small conveniences: journal, confirmations, copy, schedule fields;
 * - tooltips: one bubble shared by every question mark, kept inside the content area of the admin.
 */
( function () {
	'use strict';

	var cfg = window.vefbrAdmin || {};
	var t = cfg.i18n || {};

	function $( selector, root ) {
		return ( root || document ).querySelector( selector );
	}

	function $$( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	}

	function post( action, data ) {
		var body = new URLSearchParams();
		body.set( 'action', 'vefbr_' + action );
		body.set( 'nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( key ) {
			if ( Array.isArray( data[ key ] ) ) {
				data[ key ].forEach( function ( value ) {
					body.append( key + '[]', value );
				} );
			} else {
				body.set( key, data[ key ] );
			}
		} );

		return fetch( cfg.ajax, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	function wait( seconds ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, Math.max( 0, seconds ) * 1000 );
		} );
	}

	/* --- Backup runner --------------------------------------------------------------------- */
	var panel = $( '#vefbr-run' );
	var running = false;
	var mode = 'backup';

	function setMode( value ) {
		mode = value;
		var title = $( '#vefbr-run-title' );

		if ( title ) {
			title.textContent = title.getAttribute( 'data-' + value ) || title.textContent;
		}
	}

	function show( summary ) {
		if ( ! panel ) {
			return;
		}

		var percent = Math.max( 0, Math.min( 100, parseInt( summary.percent || 0, 10 ) ) );
		panel.hidden = false;
		$( '#vefbr-bar-fill' ).style.width = percent + '%';
		$( '.vefbr-bar', panel ).setAttribute( 'aria-valuenow', String( percent ) );
		$( '#vefbr-percent' ).textContent = percent + ' %';
		$( '#vefbr-message' ).textContent = summary.message || '';
	}

	function setButtons( disabled ) {
		$$( '[data-vefbr-start], [data-vefbr-restore]' ).forEach( function ( button ) {
			button.disabled = disabled;
		} );
	}

	function finish( summary ) {
		running = false;
		// "idle": another request (the WP-Cron resume) completed the backup while this page was waiting; the table below tells the result.
		var text;

		if ( 'restore' === mode ) {
			text = ( 'done' === summary.status || 'idle' === summary.status ) ? ( t[ 'done_' + summary.mode ] || t.restoreDone ) : ( 'cancelled' === summary.status ? ( summary.error || t.restoreCancel ) : t.restoreFailed + ( summary.error ? ' ' + summary.error : '' ) );
		} else {
			text = ( 'done' === summary.status || 'idle' === summary.status ) ? t.done : ( 'cancelled' === summary.status ? t.cancelled : t.failed + ( summary.error ? ' ' + summary.error : '' ) );
		}

		$( '#vefbr-message' ).textContent = text;
		$( '#vefbr-bar-fill' ).style.width = '100%';

		// A finished backup that is still on the server: stay on the card and offer the download. The list is one click away.
		if ( 'restore' !== mode && 'done' === summary.status && summary.download && $( '#vefbr-run-done' ) ) {
			$( '#vefbr-run-download' ).href = summary.download;
			$( '#vefbr-run-download-size' ).textContent = summary.download_size ? '(' + summary.download_size + ')' : '';
			$( '#vefbr-run-done' ).hidden = false;

			var title = $( '#vefbr-run-title' );

			if ( title && title.getAttribute( 'data-done' ) ) {
				title.textContent = title.getAttribute( 'data-done' );
			}

			if ( $( '#vefbr-run-note' ) ) {
				$( '#vefbr-run-note' ).hidden = true;
			}

			if ( $( '#vefbr-cancel' ) ) {
				$( '#vefbr-cancel' ).parentNode.hidden = true;
			}

			return;
		}

		window.setTimeout( function () {
			window.location.reload();
		}, summary.mode && 'restore' !== summary.mode && 'done' === summary.status ? 6000 : 2500 );
	}

	function loop() {
		if ( running ) {
			return;
		}

		running = true;
		setButtons( true );
		var failures = 0;

		function next() {
			post( 'restore' === mode ? 'restore_step' : 'step' ).then( function ( response ) {
				failures = 0;

				if ( ! response || ! response.success ) {
					throw new Error( response && response.data && response.data.message ? response.data.message : t.error );
				}

				var summary = response.data;

				if ( 'running' !== summary.status ) {
					show( summary );
					finish( summary );
					return;
				}

				if ( summary.busy ) {
					// Another request is working on it (this page in another tab, or the scheduler).
					$( '#vefbr-message' ).textContent = summary.message || '';
					wait( 4 ).then( next );
					return;
				}

				show( summary );

				if ( summary.delay >= 20 && ! summary.message ) {
					$( '#vefbr-message' ).textContent = t.waiting;
				}

				wait( Math.max( 0.15, parseFloat( summary.delay || 0 ) ) ).then( next );
			} ).catch( function ( error ) {
				failures += 1;
				$( '#vefbr-message' ).textContent = failures > 2 ? ( 'restore' === mode ? t.restoreLost : t.lost ) : ( error && error.message ? error.message : t.error );
				// The server keeps going by itself: retry, slower and slower, never give up on the page.
				wait( Math.min( 60, 3 * failures * failures ) ).then( next );
			} );
		}

		next();
	}

	$$( '[data-vefbr-start]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var send = $( '#vefbr-send' );
			var keep = $( '#vefbr-keep' );
			var long = $( '#vefbr-long' );
			setButtons( true );
			panel.hidden = false;
			$( '#vefbr-message' ).textContent = t.starting;
			post( 'start', { scope: button.getAttribute( 'data-vefbr-start' ), send: send && ! send.checked ? '0' : '1', keep: keep && keep.checked ? '1' : '0', tier: long && long.checked ? 'long' : 'frequent' } ).then( function ( response ) {
				if ( ! response || ! response.success ) {
					setButtons( false );
					panel.hidden = true;
					window.alert( response && response.data && response.data.message ? response.data.message : t.error );
					return;
				}

				show( response.data );
				loop();
			} ).catch( function () {
				setButtons( false );
				window.alert( t.error );
			} );
		} );
	} );

	if ( $( '#vefbr-run-reload' ) ) {
		$( '#vefbr-run-reload' ).addEventListener( 'click', function () {
			window.location.reload();
		} );
	}

	if ( $( '#vefbr-cancel' ) ) {
		$( '#vefbr-cancel' ).addEventListener( 'click', function () {
			if ( window.confirm( 'restore' === mode ? t.confirmStop : t.confirmCancel ) ) {
				post( 'restore' === mode ? 'restore_cancel' : 'cancel' ).then( function () {
					window.location.reload();
				} );
			}
		} );
	}

	if ( cfg.running && 'running' === cfg.running.status && panel ) {
		show( cfg.running );
		loop();
	} else if ( cfg.restore && 'running' === cfg.restore.status && panel ) {
		setMode( 'restore' );
		setButtons( true );
		show( cfg.restore );
		loop();
	}

	/* --- Restore of the database and of the files ------------------------------------------ */
	var dialog = $( '#vefbr-restore-dialog' );

	if ( dialog && 'function' === typeof dialog.showModal ) {
		var chosen = '';
		var ok = $( '#vefbr-restore-ok' );
		var go = $( '#vefbr-restore-go' );
		var parts = $$( '[data-vefbr-part]', dialog );

		// Another plugin can take part in the window through events fired on it (vefbr:restore-open, vefbr:restore-refresh, vefbr:restore-start) and one it listens to (vefbr:restore-changed).
		var fire = function ( name, detail ) {
			dialog.dispatchEvent( new window.CustomEvent( 'vefbr:' + name, { detail: detail } ) );

			return detail;
		};

		var picked = function () {
			return parts.filter( function ( box ) {
				return ! box.closest( '[data-vefbr-line]' ).hidden && box.checked;
			} );
		};

		var refresh = function () {
			var list = picked();
			var db = list.some( function ( box ) {
				return 'db' === box.getAttribute( 'data-vefbr-part' );
			} );
			var files = list.some( function ( box ) {
				return 'db' !== box.getAttribute( 'data-vefbr-part' );
			} );
			var core = list.some( function ( box ) {
				return 'core' === box.getAttribute( 'data-vefbr-part' );
			} );
			// Another plugin may hide the notes of this window (hideNotes) and keep the button off (block).
			var extra = fire( 'restore-refresh', { db: db, files: files, core: core, hideNotes: false, block: false } );

			$$( '[data-vefbr-note]', dialog ).forEach( function ( item ) {
				var kind = item.getAttribute( 'data-vefbr-note' );
				item.hidden = ! ( ( 'db' === kind && db && ! extra.hideNotes ) || ( 'files' === kind && files && ! extra.hideNotes ) || ( 'core' === kind && core ) || ( 'nodb' === kind && ! db ) );
			} );

			go.disabled = ! ok.checked || 0 === list.length || extra.block;
		};

		$$( '[data-vefbr-restore]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var has = ( button.getAttribute( 'data-vefbr-has' ) || '' ).split( ',' );

				chosen = button.getAttribute( 'data-vefbr-restore' );
				var same = '0' !== button.getAttribute( 'data-vefbr-same' );
				$( '#vefbr-restore-when' ).textContent = button.getAttribute( 'data-vefbr-when' );

				parts.forEach( function ( box ) {
					var part = box.getAttribute( 'data-vefbr-part' );
					var line = box.closest( '[data-vefbr-line]' );

					line.hidden = -1 === has.indexOf( part );
					box.checked = ( ! same && '1' !== button.getAttribute( 'data-vefbr-filesonly' ) ) || 'core' !== part;
				} );

				ok.checked = false;
				fire( 'restore-open', { same: same, from: button.getAttribute( 'data-vefbr-from' ) || '' } );
				refresh();
				dialog.showModal();
			} );
		} );

		dialog.addEventListener( 'vefbr:restore-changed', refresh );

		parts.forEach( function ( box ) {
			box.addEventListener( 'change', refresh );
		} );

		ok.addEventListener( 'change', refresh );

		$( '#vefbr-restore-no' ).addEventListener( 'click', function () {
			dialog.close();
		} );

		go.addEventListener( 'click', function () {
			dialog.close();
			setMode( 'restore' );
			setButtons( true );
			panel.hidden = false;
			$( '#vefbr-message' ).textContent = t.starting;
			var list = picked().map( function ( box ) {
				return box.getAttribute( 'data-vefbr-part' );
			} );
			var withDb = -1 !== list.indexOf( 'db' );
			var groups = list.filter( function ( part ) {
				return 'db' !== part;
			} );

			var params = fire( 'restore-start', { id: chosen, understood: '1', scope: withDb ? ( groups.length ? 'full' : 'db' ) : 'files', groups: groups } );

			post( 'restore_start', params ).then( function ( response ) {
				if ( ! response || ! response.success ) {
					setButtons( false );
					panel.hidden = true;
					setMode( 'backup' );
					window.alert( response && response.data && response.data.message ? response.data.message : t.error );
					return;
				}

				show( response.data );
				loop();
			} ).catch( function () {
				setButtons( false );
				setMode( 'backup' );
				window.alert( t.error );
			} );
		} );
	}

	/* --- Journal and "send again" ---------------------------------------------------------- */
	$$( '[data-vefbr-log]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var pre = document.getElementById( 'vefbr-log-' + button.getAttribute( 'data-vefbr-log' ) );

			if ( ! pre.hidden ) {
				pre.hidden = true;
				return;
			}

			pre.textContent = t.loading;
			pre.hidden = false;
			post( 'log', { id: button.getAttribute( 'data-vefbr-log' ) } ).then( function ( response ) {
				pre.textContent = response && response.success ? response.data.lines.join( '\n' ) : t.error;
			} );
		} );
	} );

	$$( '[data-vefbr-resend]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			setButtons( true );
			post( 'resend', { id: button.getAttribute( 'data-vefbr-resend' ) } ).then( function ( response ) {
				if ( ! response || ! response.success ) {
					setButtons( false );
					window.alert( response && response.data && response.data.message ? response.data.message : t.error );
					return;
				}

				show( response.data );
				loop();
			} );
		} );
	} );

	/* --- Tooltips: one bubble shared by all the small question marks ------------------------- */
	var bubble = null;
	var bubbleTip = null;
	var bubbleTimer = 0;

	function tipOf( node ) {
		return node && node.closest ? node.closest( '.vefbr-tip, [data-vefbr-hint]' ) : null;
	}

	function hideTip() {
		window.clearTimeout( bubbleTimer );
		bubbleTip = null;

		if ( bubble ) {
			bubble.hidden = true;
		}
	}

	function hideTipSoon() {
		window.clearTimeout( bubbleTimer );
		bubbleTimer = window.setTimeout( hideTip, 150 );
	}

	// Puts the bubble above the question mark (below when there is no room), inside the content area of the admin:
	// never under the admin menu on the left, never under the admin bar, never outside the window.
	function placeTip( tip ) {
		var margin = 8;
		var gap = 8;
		var rem = parseFloat( window.getComputedStyle( document.documentElement ).fontSize ) || 16;
		var area = ( $( '#wpcontent' ) || document.body ).getBoundingClientRect();
		var bar = $( '#wpadminbar' );
		var top0 = bar && 'fixed' === window.getComputedStyle( bar ).position ? bar.getBoundingClientRect().bottom : 0;
		var icon = tip.getBoundingClientRect();
		var min = Math.max( area.left, 0 ) + margin;
		var max = Math.min( area.right, window.innerWidth ) - margin;

		bubble.hidden = false;
		bubble.style.maxWidth = Math.max( 10 * rem, Math.min( 22 * rem, max - min ) ) + 'px';
		bubble.style.left = '0px';
		bubble.style.top = '0px';

		var box = bubble.getBoundingClientRect();
		var left = Math.min( Math.max( icon.left + icon.width / 2 - box.width / 2, min ), Math.max( min, max - box.width ) );
		var above = icon.top - top0;
		var below = window.innerHeight - icon.bottom;
		var top = box.height + gap + margin <= above || above >= below ? icon.top - gap - box.height : icon.bottom + gap;

		bubble.style.left = Math.round( left ) + 'px';
		bubble.style.top = Math.round( Math.max( top, top0 + margin ) ) + 'px';
	}

	function showTip( tip ) {
		var host = tip.closest( 'dialog' ) || tip.closest( '.vefbr-admin' );
		var text = tip.getAttribute( 'data-tip' ) || tip.getAttribute( 'data-vefbr-hint' );

		if ( ! host || ! text ) {
			return;
		}

		window.clearTimeout( bubbleTimer );

		if ( ! bubble ) {
			bubble = document.createElement( 'div' );
			bubble.className = 'vefbr-tip-bubble';
			bubble.hidden = true;
			// The question mark already carries the text for screen readers.
			bubble.setAttribute( 'aria-hidden', 'true' );
			// The bubble stays while the pointer is on it, so that the text can be selected and read.
			bubble.addEventListener( 'mouseenter', function () {
				window.clearTimeout( bubbleTimer );
			} );
			bubble.addEventListener( 'mouseleave', hideTipSoon );
		}

		if ( bubble.parentNode !== host ) {
			host.appendChild( bubble );
		}

		bubbleTip = tip;
		bubble.textContent = text;
		placeTip( tip );
	}

	document.addEventListener( 'mouseover', function ( event ) {
		var tip = tipOf( event.target );

		if ( tip ) {
			showTip( tip );
		}
	} );

	document.addEventListener( 'mouseout', function ( event ) {
		if ( tipOf( event.target ) ) {
			hideTipSoon();
		}
	} );

	document.addEventListener( 'focusin', function ( event ) {
		var tip = tipOf( event.target );

		if ( tip ) {
			showTip( tip );
		}
	} );

	document.addEventListener( 'focusout', function ( event ) {
		if ( tipOf( event.target ) ) {
			hideTip();
		}
	} );

	// A tap on a touch screen opens the bubble; a tap anywhere else closes it.
	document.addEventListener( 'click', function ( event ) {
		var tip = tipOf( event.target );

		// A tap on a question mark opens its bubble; a click on a button or a link that carries a hint just acts.
		if ( tip && tip.classList.contains( 'vefbr-tip' ) ) {
			showTip( tip );
		} else if ( ! ( bubble && bubble.contains( event.target ) ) ) {
			hideTip();
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && bubbleTip ) {
			hideTip();
		}
	} );

	[ 'scroll', 'resize' ].forEach( function ( name ) {
		window.addEventListener( name, function () {
			if ( bubbleTip ) {
				placeTip( bubbleTip );
			}
		}, true );
	} );

	/* --- Confirmations, copy, select ------------------------------------------------------- */
	$$( 'form[data-vefbr-confirm]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			var key = form.getAttribute( 'data-vefbr-confirm' );
			var message = { 'delete': t.confirmDel, reset: t.confirmReset, forget: t.confirmForget, forgetWebdav: t.confirmForgetWebdav, forgetSftp: t.confirmForgetSftp, unpinSftp: t.confirmUnpinSftp, undo: t.confirmUndo, discard: t.confirmDiscard }[ key ];

			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		} );
	} );

	$$( '[data-vefbr-copy]' ).forEach( function ( node ) {
		node.addEventListener( 'click', function () {
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( node.textContent.trim() ).then( function () {
					node.setAttribute( 'title', t.copied );
				} );
			}

			var range = document.createRange();
			range.selectNodeContents( node );
			window.getSelection().removeAllRanges();
			window.getSelection().addRange( range );
		} );
	} );

	$$( '[data-vefbr-select]' ).forEach( function ( node ) {
		node.addEventListener( 'focus', function () {
			node.select();
		} );
	} );

	/* --- Schedule fields shown only when they matter ---------------------------------------- */
	$$( '[data-vefbr-freq-of]' ).forEach( function ( row ) {
		var key = row.getAttribute( 'data-vefbr-freq-of' );
		var select = $( 'select', row );

		function update() {
			$$( '[data-vefbr-when="' + key + '"]' ).forEach( function ( other ) {
				other.hidden = -1 === other.getAttribute( 'data-vefbr-for' ).split( ' ' ).indexOf( select.value );
			} );
		}

		select.addEventListener( 'change', update );
		update();
	} );

	/* --- Privacy test of the backup folder -------------------------------------------------- */
	var webTest = $( '#vefbr-web-test' );

	if ( webTest ) {
		webTest.addEventListener( 'click', function () {
			var out = $( '#vefbr-web-result' );
			out.textContent = t.loading;
			out.className = '';
			post( 'web_test' ).then( function ( response ) {
				var ok = response && response.success;
				out.textContent = ok ? response.data.message : ( response && response.data ? response.data.message : t.error );
				out.className = 'vefbr-gd__msg ' + ( ok && 'ok' === response.data.level ? 'is-ok' : 'is-error' );
			} );
		} );
	}

	/* --- Quick connection (small window) ---------------------------------------------------- */
	var channel = null;

	try {
		channel = 'BroadcastChannel' in window ? new BroadcastChannel( 'vefbr-relay' ) : null;
	} catch ( e ) {
		channel = null;
	}

	// Google's sign-in page cuts the link between the small window and this page, so the window cannot call
	// us directly: it announces the end of the connection on a channel of this site, and we reload.
	var reloading = false;

	function reloadOnce() {
		if ( ! reloading ) {
			reloading = true;
			window.location.reload();
		}
	}

	if ( channel ) {
		channel.addEventListener( 'message', function ( event ) {
			if ( event && 'done' === event.data ) {
				reloadOnce();
			}
		} );
	}

	window.addEventListener( 'storage', function ( event ) {
		if ( event && 'vefbr_relay_done' === event.key && event.newValue ) {
			reloadOnce();
		}
	} );

	if ( $( '[data-vefbr-popup-done]' ) ) {
		try {
			window.localStorage.setItem( 'vefbr_relay_done', String( Date.now() ) );
		} catch ( e ) {
			// Storage can be blocked: the channel below is enough in most browsers.
		}

		if ( channel ) {
			channel.postMessage( 'done' );
		}

		window.setTimeout( function () {
			window.close();
		}, 700 );
	}

	$$( '[data-vefbr-relay]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function ( event ) {
			// Opened right now, from the click, so the browser does not take it for an unwanted pop-up.
			var popup = window.open( '', 'vefbr_relay', 'width=540,height=720,menubar=no,toolbar=no' );

			if ( ! popup ) {
				return; // Blocked: the form goes on and uses this window instead.
			}

			event.preventDefault();

			var wait = $( '.vefbr-relay-wait', button.parentNode );
			button.disabled = true;

			if ( wait ) {
				wait.hidden = false;
			}

			post( 'relay_begin', { provider: button.getAttribute( 'data-vefbr-relay' ) } ).then( function ( response ) {
				if ( response && response.success && response.data && response.data.url ) {
					popup.location.href = response.data.url;
					return;
				}

				popup.close();
				button.disabled = false;

				if ( wait ) {
					wait.textContent = response && response.data && response.data.message ? response.data.message : t.error;
					wait.hidden = false;
				}
			} ).catch( function () {
				popup.close();
				button.disabled = false;

				if ( wait ) {
					wait.textContent = t.error;
					wait.hidden = false;
				}
			} );
		} );
	} );

	/* --- Connection cards: bring the message of an action next to the card it is about ----------- */
	( function () {
		var card = /^#vefbr-[a-z]+$/.test( window.location.hash ) ? $( window.location.hash ) : null;
		var notice = card ? $( '.vefbr-admin > .notice' ) : null;

		if ( ! card ) {
			return;
		}

		if ( notice ) {
			var copy = notice.cloneNode( true );

			// "inline" keeps WordPress from moving the copy back under the title of the page.
			copy.classList.remove( 'is-dismissible' );
			copy.classList.add( 'inline' );
			card.insertBefore( copy, card.children[ 1 ] || null );
		}

		card.scrollIntoView( { block: 'start' } );
	}() );

	/* --- SFTP: show only the fields of the chosen way to sign in ----------------------------------- */
	( function () {
		var radios = $$( 'input[name="sftp_auth"]' );

		if ( ! radios.length ) {
			return;
		}

		var apply = function () {
			var chosen = 'password';

			radios.forEach( function ( radio ) {
				if ( radio.checked ) {
					chosen = radio.value;
				}
			} );
			$$( '[data-vefbr-auth-row]' ).forEach( function ( row ) {
				row.hidden = row.getAttribute( 'data-vefbr-auth-row' ) !== chosen;
			} );
		};

		radios.forEach( function ( radio ) {
			radio.addEventListener( 'change', apply );
		} );
		apply();
	}() );

	/* --- "Test the connection" buttons that have no folder browser ------------------------- */
	$$( '[data-vefbr-test]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var out = document.getElementById( button.getAttribute( 'data-vefbr-target' ) );

			if ( ! out ) {
				return;
			}

			out.textContent = t.loading;
			out.className = 'vefbr-gd__msg';
			post( button.getAttribute( 'data-vefbr-test' ) ).then( function ( response ) {
				var ok = response && response.success;

				out.textContent = response && response.data && response.data.message ? response.data.message : t.error;
				out.className = 'vefbr-gd__msg ' + ( ok ? 'is-ok' : 'is-error' );
			} ).catch( function () {
				out.textContent = t.error;
				out.className = 'vefbr-gd__msg is-error';
			} );
		} );
	} );

	/* --- WebDAV test: one request per step, so that the screen says where it stops ----------- */
	$$( '[data-vefbr-steps]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var out = document.getElementById( button.getAttribute( 'data-vefbr-target' ) );
			var steps = [ 'connect', 'folder', 'write', 'read', 'clean' ];
			var lines = [];
			var folder = '';

			if ( ! out ) {
				return;
			}

			out.style.whiteSpace = 'pre-line';
			out.className = 'vefbr-gd__msg';
			button.disabled = true;

			function show( extra ) {
				out.textContent = lines.concat( extra || [] ).join( '\n' );
			}

			function run( index ) {
				var started = Date.now();
				var label = t.webdavSteps[ index ];

				if ( index >= steps.length ) {
					lines.push( t.webdavOk );
					show();
					out.className = 'vefbr-gd__msg is-ok';
					button.disabled = false;
					return;
				}

				show( [ label ] );
				post( button.getAttribute( 'data-vefbr-steps' ), { step: steps[ index ], folder: folder } ).then( function ( response ) {
					var seconds = ( ( Date.now() - started ) / 1000 ).toFixed( 1 );

					if ( response && response.success ) {
						folder = response.data && response.data.folder ? response.data.folder : folder;
						lines.push( '✓ ' + label + ' ' + seconds + ' s' );
						run( index + 1 );
						return;
					}

					lines.push( '✗ ' + label + ' ' + seconds + ' s' );
					lines.push( response && response.data && response.data.message ? response.data.message : t.webdavBad );
					show();
					out.className = 'vefbr-gd__msg is-error';
					button.disabled = false;
				} ).catch( function () {
					lines.push( '✗ ' + label + ' ' + ( ( Date.now() - started ) / 1000 ).toFixed( 1 ) + ' s' );
					lines.push( t.webdavBad );
					show();
					out.className = 'vefbr-gd__msg is-error';
					button.disabled = false;
				} );
			}

			run( 0 );
		} );
	} );

	/* --- Google Drive folder browser -------------------------------------------------------- */
	var gd = $( '#vefbr-gd' );

	if ( gd ) {
		var limited = '1' === gd.getAttribute( 'data-vefbr-limited' );
		var crumbs = [ { id: 'root', name: t.myDrive, add: true } ];
		var list = $( '#vefbr-gd-list' );
		var msg = $( '#vefbr-gd-msg' );

		var say = function ( text, kind ) {
			msg.textContent = text || '';
			msg.className = 'vefbr-gd__msg' + ( kind ? ' is-' + kind : '' );
		};

		var current = function () {
			return crumbs[ crumbs.length - 1 ];
		};

		var renderCrumbs = function () {
			var nav = $( '#vefbr-gd-crumbs' );
			nav.textContent = '';
			[ { id: 'root', name: t.myDrive, add: true }, { id: 'shared', name: t.shared, add: false }, { id: 'drives', name: t.drives, add: false } ].forEach( function ( root, i ) {
				// With the quick connection the plugin only sees what it created: no shared folders to browse.
				if ( 0 === i || ( ! limited && ( 'shared' === root.id || 'drives' === root.id ) ) ) {
					var b = document.createElement( 'button' );
					b.type = 'button';
					b.className = 'vefbr-gd__root';
					b.textContent = root.name;
					b.addEventListener( 'click', function () {
						crumbs = [ root ];
						load();
					} );
					nav.appendChild( b );
					nav.appendChild( document.createTextNode( ' | ' ) );
				}
			} );
			crumbs.forEach( function ( crumb, index ) {
				if ( 0 === index ) {
					return;
				}

				var b = document.createElement( 'button' );
				b.type = 'button';
				b.textContent = crumb.name;
				b.addEventListener( 'click', function () {
					crumbs = crumbs.slice( 0, index + 1 );
					load();
				} );
				nav.appendChild( document.createTextNode( ' / ' ) );
				nav.appendChild( b );
			} );
			var here = document.createElement( 'strong' );
			here.textContent = ' → ' + crumbs.map( function ( c ) { return c.name; } ).join( ' / ' );
			nav.appendChild( here );
			$( '#vefbr-gd-choose' ).disabled = [ 'shared', 'drives' ].indexOf( current().id ) > -1 || ! current().add;
			$( '#vefbr-gd-new' ).disabled = $( '#vefbr-gd-choose' ).disabled;
		};

		var addRows = function ( folders ) {
			folders.forEach( function ( folder ) {
				var li = document.createElement( 'li' );
				var open = document.createElement( 'button' );
				open.type = 'button';
				open.className = 'vefbr-gd__open';
				var icon = document.createElement( 'span' );
				icon.className = 'dashicons dashicons-category';
				icon.setAttribute( 'aria-hidden', 'true' );
				open.appendChild( icon );
				open.appendChild( document.createTextNode( ' ' + folder.name + ( folder.add ? '' : ' (' + t.readOnly + ')' ) ) );
				open.addEventListener( 'click', function () {
					crumbs.push( { id: folder.id, name: folder.name, add: folder.add } );
					load();
				} );
				li.appendChild( open );
				list.appendChild( li );
			} );
		};

		var load = function ( page ) {
			renderCrumbs();
			say( '' );

			if ( ! page ) {
				list.textContent = '';
				var loading = document.createElement( 'li' );
				loading.className = 'vefbr-gd__empty';
				loading.textContent = t.loading;
				list.appendChild( loading );
			}

			post( 'gd_list', { parent: current().id, page: page || '' } ).then( function ( response ) {
				if ( ! page ) {
					list.textContent = '';
				} else {
					var more = $( '.vefbr-gd__more', list );
					if ( more ) {
						more.parentNode.removeChild( more );
					}
				}

				if ( ! response || ! response.success ) {
					say( response && response.data && response.data.message ? response.data.message : t.error, 'error' );
					return;
				}

				if ( 0 === response.data.folders.length && ! page ) {
					var empty = document.createElement( 'li' );
					empty.className = 'vefbr-gd__empty';
					empty.textContent = t.empty;
					list.appendChild( empty );
				}

				addRows( response.data.folders );

				if ( response.data.next ) {
					var li = document.createElement( 'li' );
					li.className = 'vefbr-gd__more';
					var b = document.createElement( 'button' );
					b.type = 'button';
					b.className = 'button';
					b.textContent = t.more;
					b.addEventListener( 'click', function () {
						load( response.data.next );
					} );
					li.appendChild( b );
					list.appendChild( li );
				}
			} ).catch( function () {
				list.textContent = '';
				say( t.error, 'error' );
			} );
		};

		$( '#vefbr-gd-choose' ).addEventListener( 'click', function () {
			say( t.loading );
			post( 'gd_select', {
				id: current().id,
				path: crumbs.map( function ( c ) { return c.name; } ).join( ' / ' ),
			} ).then( function ( response ) {
				if ( response && response.success ) {
					$( '#vefbr-gd-current' ).textContent = response.data.path;
					say( t.chosen + ' ' + response.data.path, 'ok' );
				} else {
					say( response && response.data && response.data.message ? response.data.message : t.error, 'error' );
				}
			} );
		} );

		$( '#vefbr-gd-test' ).addEventListener( 'click', function () {
			say( t.loading );
			post( 'gd_test' ).then( function ( response ) {
				say( response && response.data ? response.data.message : t.error, response && response.success ? 'ok' : 'error' );
			} );
		} );

		$( '#vefbr-gd-new' ).addEventListener( 'click', function () {
			if ( $( '.vefbr-gd__new', gd ) ) {
				return;
			}

			var row = document.createElement( 'p' );
			row.className = 'vefbr-gd__new';
			var input = document.createElement( 'input' );
			input.type = 'text';
			input.className = 'regular-text';
			input.setAttribute( 'aria-label', t.folderName );
			input.placeholder = t.folderName;
			var go = document.createElement( 'button' );
			go.type = 'button';
			go.className = 'button button-primary';
			go.textContent = t.create;
			row.appendChild( input );
			row.appendChild( go );
			list.parentNode.insertBefore( row, list );
			input.focus();

			go.addEventListener( 'click', function () {
				post( 'gd_create', { name: input.value, parent: current().id } ).then( function ( response ) {
					if ( response && response.success ) {
						row.parentNode.removeChild( row );
						crumbs.push( { id: response.data.id, name: response.data.name, add: true } );
						load();
					} else {
						say( response && response.data && response.data.message ? response.data.message : t.error, 'error' );
					}
				} );
			} );
		} );

		load();
	}
}() );
