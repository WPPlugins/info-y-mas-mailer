/* Info y Más Mailer: settings page behaviour. */
( function () {
	'use strict';

	// Show the SMTP / Gmail sections only when they are used (main or backup connection).
	var form = document.getElementById( 'iym-settings-form' );
	if ( form ) {
		var smtp   = document.getElementById( 'iym-smtp' );
		var gmail  = document.getElementById( 'iym-gmail' );
		var backup = document.getElementById( 'iym-backup' );
		var help   = document.getElementById( 'iym-gmail-simple' );

		// Gmail (app password) preset: fills the SMTP fields, and undoes it when deselected.
		var preset   = { smtp_host: 'smtp.gmail.com', smtp_port: '587', smtp_secure: 'tls', smtp_auth: true };
		var previous = null;
		var prop     = function ( el ) {
			return 'checkbox' === el.type ? 'checked' : 'value';
		};
		var applyPreset = function ( on ) {
			var values = on ? preset : previous;
			if ( ! values || ( on && previous ) ) {
				return;
			}
			var old = {};
			Object.keys( preset ).forEach( function ( key ) {
				var el = form.querySelector( '[name$="[' + key + ']"]' );
				if ( el && ! el.disabled ) {
					old[ key ]       = el[ prop( el ) ];
					el[ prop( el ) ] = values[ key ];
				}
			} );
			previous = on ? old : null;
			// An app password typed for Gmail must not reach the previous server (empty = keep the saved one).
			var pass = form.querySelector( '[name$="[smtp_pass]"]' );
			if ( ! on && pass ) {
				pass.value = '';
			}
		};

		var toggle = function () {
			var checked = form.querySelector( '.iym-mailer-radio:checked' );
			var m       = checked ? checked.value : form.getAttribute( 'data-iym-mailer' );
			var b       = backup ? backup.value : '';
			if ( smtp ) {
				smtp.style.display = ( 'smtp' === m || 'smtp' === b ) ? '' : 'none';
			}
			if ( gmail ) {
				gmail.style.display = ( 'gmail' === m || 'gmail' === b ) ? '' : 'none';
			}
			if ( help ) {
				help.style.display = ( checked && 'gmail' === checked.getAttribute( 'data-iym-preset' ) ) ? '' : 'none';
			}
		};
		form.querySelectorAll( '.iym-mailer-radio' ).forEach( function ( el ) {
			el.addEventListener( 'change', function () {
				applyPreset( 'gmail' === el.getAttribute( 'data-iym-preset' ) );
				toggle();
			} );
		} );
		if ( backup ) {
			backup.addEventListener( 'change', toggle );
		}
		toggle();
	}

	// Select the redirect URI on click.
	document.querySelectorAll( '[data-iym-select]' ).forEach( function ( el ) {
		el.addEventListener( 'click', function () {
			el.select();
		} );
	} );

	// Copy button: "copied" is only reported when the clipboard really accepted the text.
	document.querySelectorAll( '[data-iym-copy]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var field  = document.getElementById( btn.getAttribute( 'data-iym-copy' ) );
			var status = btn.parentNode.querySelector( '[aria-live]' );
			var manual = function () {
				field.focus();
				field.select();
				status.textContent = btn.getAttribute( 'data-msg-manual' );
			};
			status.textContent = '';
			if ( ! navigator.clipboard ) {
				manual();
				return;
			}
			navigator.clipboard.writeText( field.value ).then( function () {
				status.textContent = btn.getAttribute( 'data-msg-copied' );
			}, manual );
		} );
	} );

	// Google OAuth client JSON: read in the browser only. Never log it (it holds the secret).
	var json = document.getElementById( 'iym-gmail-json' );
	if ( json && form ) {
		var output = document.getElementById( 'iym-gmail-json-msg' );
		var notice = function ( type, keys ) {
			var box = document.createElement( 'div' );
			var p   = document.createElement( 'p' );
			box.className = 'notice inline notice-' + type;
			p.textContent = keys.map( function ( key ) {
				return json.getAttribute( 'data-msg-' + key );
			} ).join( ' ' );
			box.appendChild( p );
			output.appendChild( box );
		};
		var importClient = function ( text ) {
			var data;
			try {
				data = JSON.parse( text );
			} catch ( e ) {
				data = null;
			}
			if ( data && data.installed ) {
				notice( 'error', [ 'installed' ] );
				return;
			}
			var web   = data && data.web;
			var valid = web && [ web.client_id, web.client_secret ].every( function ( v ) {
				return 'string' === typeof v && '' !== v.trim();
			} );
			if ( ! valid ) {
				notice( 'error', [ 'invalid' ] );
				return;
			}
			var done   = [];
			var locked = [];
			[ [ 'google_client_id', web.client_id, 'id' ], [ 'google_client_secret', web.client_secret, 'secret' ] ].forEach( function ( item ) {
				var el = form.querySelector( '[name$="[' + item[0] + ']"]' );
				if ( el && ! el.disabled && ! el.readOnly ) {
					el.value = item[1];
					done.push( item[2] );
				} else {
					locked.push( 'locked-' + item[2] );
				}
			} );
			if ( done.length ) {
				notice( 'success', done.concat( 'save' ) );
			}
			if ( locked.length ) {
				notice( 'warning', locked );
			}
			var uris = web.redirect_uris;
			if ( ! Array.isArray( uris ) || -1 === uris.indexOf( json.getAttribute( 'data-redirect-uri' ) ) ) {
				notice( 'warning', [ 'uri' ] );
			}
		};
		json.addEventListener( 'change', function () {
			var file = json.files && json.files[0];
			if ( ! file ) {
				return;
			}
			var reader    = new FileReader();
			reader.onload = function () {
				importClient( reader.result );
			};
			reader.onerror = function () {
				notice( 'error', [ 'invalid' ] );
			};
			output.textContent = '';
			reader.readAsText( file );
			// Lets the same file be selected again.
			json.value = '';
		} );
	}

	// "Select all" in the log.
	document.querySelectorAll( '.iym-cb-all' ).forEach( function ( all ) {
		all.addEventListener( 'change', function () {
			document.querySelectorAll( '#iym-bulk .iym-cb' ).forEach( function ( cb ) {
				cb.checked = all.checked;
			} );
		} );
	} );

	// Confirmation before destructive actions (forms or buttons with data-iym-confirm).
	document.querySelectorAll( 'form[data-iym-confirm]' ).forEach( function ( f ) {
		f.addEventListener( 'submit', function ( e ) {
			if ( ! window.confirm( f.getAttribute( 'data-iym-confirm' ) ) ) {
				e.preventDefault();
			}
		} );
	} );
	document.querySelectorAll( 'button[data-iym-confirm], input[data-iym-confirm]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function ( e ) {
			if ( ! window.confirm( btn.getAttribute( 'data-iym-confirm' ) ) ) {
				e.preventDefault();
			}
		} );
	} );
}() );
