( function () {
	'use strict';

	var cfg = window.harbormasterConnect || {};

	function copy( text, button ) {
		var done = function () {
			var original = button.textContent;
			button.textContent = cfg.copied;
			setTimeout( function () {
				button.textContent = original;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done );
			return;
		}
		var area = document.createElement( 'textarea' );
		area.value = text;
		document.body.appendChild( area );
		area.select();
		document.execCommand( 'copy' );
		document.body.removeChild( area );
		done();
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		if ( button.hasAttribute( 'data-harbormaster-copy' ) ) {
			copy( button.getAttribute( 'data-harbormaster-copy' ), button );
		} else if ( button.hasAttribute( 'data-harbormaster-copy-sibling' ) ) {
			copy( button.parentNode.querySelector( 'pre' ).textContent, button );
		}
	} );

	var create = document.getElementById( 'harbormaster-create-apppass' );
	if ( ! create ) {
		return;
	}

	create.addEventListener( 'click', function () {
		var error = document.getElementById( 'harbormaster-apppass-error' );
		var picker = document.getElementById( 'harbormaster-apppass-profile' );
		var body = new URLSearchParams( { action: 'harbormaster_app_password', nonce: cfg.nonce } );
		if ( picker ) {
			body.set( 'profile', picker.value );
		}
		error.hidden = true;
		create.disabled = true;

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				create.disabled = false;
				if ( ! payload.success ) {
					error.textContent = payload.data && payload.data.message ? payload.data.message : cfg.failed;
					error.hidden = false;
					return;
				}
				var data = payload.data;
				document.getElementById( 'harbormaster-apppass-user' ).textContent = data.username;
				document.getElementById( 'harbormaster-apppass-pass' ).textContent = data.password;
				document.getElementById( 'harbormaster-apppass-header' ).textContent = 'Authorization: Basic ' + data.basic;
				document.getElementById( 'harbormaster-apppass-result' ).hidden = false;
				document.querySelectorAll( '[data-harbormaster-basic]' ).forEach( function ( pre ) {
					pre.textContent = pre.textContent.split( cfg.placeholder ).join( data.basic );
				} );
			} )
			.catch( function () {
				create.disabled = false;
				error.textContent = cfg.failed;
				error.hidden = false;
			} );
	} );
}() );
