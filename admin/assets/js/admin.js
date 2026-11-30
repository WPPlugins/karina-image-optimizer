/**
 * Karina Image Optimizer settings screen: API key visibility toggle and connection test.
 *
 * @package Karina_Image_Optimizer
 */

/* global karinaIoAdmin */
( function () {
	'use strict';

	var config = window.karinaIoAdmin;

	if ( ! config ) {
		return;
	}

	// Show / hide the API key that is being typed.
	document.querySelectorAll( '.karina-io-key__toggle' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var input = document.getElementById( button.getAttribute( 'aria-controls' ) );
			var show = 'password' === input.type;

			input.type = show ? 'text' : 'password';
			button.textContent = show ? config.i18n.hide : config.i18n.show;
			button.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
		} );
	} );

	// Confirm destructive queue starts (WebP conversion deletes the originals).
	document.querySelectorAll( '[data-confirm]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function ( event ) {
			if ( ! window.confirm( button.getAttribute( 'data-confirm' ) ) ) {
				event.preventDefault();
			}
		} );
	} );

	// Existing images: keep the start button's label and state in step with the
	// "featured images only / all images" choice. The server sends the count
	// and label of every choice, keyed "all" or "featured:<types>".
	var startForm = document.querySelector( '[data-karina-io-targets]' );

	if ( startForm ) {
		var targets = JSON.parse( startForm.getAttribute( 'data-karina-io-targets' ) || '{}' );
		var startButton = startForm.querySelector( '[data-karina-io-start]' );
		var typeBoxes = startForm.querySelectorAll( 'input[name="post_types[]"]' );

		var syncStart = function () {
			var target = startForm.querySelector( 'input[name="target"]:checked' );
			var featured = target && 'featured' === target.value;
			var types = [];

			typeBoxes.forEach( function ( box ) {
				box.disabled = ! featured;

				if ( box.checked ) {
					types.push( box.value );
				}
			} );

			var option = featured ? targets[ 'featured:' + types.join( ',' ) ] : targets.all;

			if ( option ) {
				startButton.textContent = option.label;
			}

			startButton.disabled = startButton.hasAttribute( 'data-blocked' ) || ! option || option.count < 1;
		};

		startForm.addEventListener( 'change', syncStart );
		syncStart();
	}

	// Existing images: while the queue runs and this page is open, process one
	// image per request and show the progress. WP-Cron continues without it.
	var bulk = document.getElementById( 'karina-io-bulk' );

	if ( bulk && 'running' === bulk.getAttribute( 'data-status' ) && config.queue ) {
		var tick = function () {
			if ( document.hidden ) {
				window.setTimeout( tick, 5000 );
				return;
			}

			var body = new FormData();

			body.append( 'action', config.queue.action );
			body.append( 'nonce', config.queue.nonce );

			window.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						throw new Error( 'tick' );
					}

					var data = json.data;
					var bar = bulk.querySelector( '.karina-io-progress' );

					Object.keys( data ).forEach( function ( key ) {
						var field = bulk.querySelector( '[data-field="' + key + '"]' );

						if ( field ) {
							field.textContent = data[ key ];
						}
					} );

					if ( bar ) {
						bar.setAttribute( 'aria-valuenow', data.percent );
						bar.firstElementChild.style.width = data.percent + '%';
					}

					// Paused, finished or cancelled: re-render the card from the server.
					if ( 'running' !== data.status ) {
						window.location.reload();
						return;
					}

					// A message while running means "waiting to retry": poll slower.
					window.setTimeout( tick, data.message ? 5000 : 1000 );
				} )
				.catch( function () {
					window.setTimeout( tick, 10000 );
				} );
		};

		window.setTimeout( tick, 500 );
	}

	// Test the endpoint and key currently in the form, before saving.
	var testButton = document.getElementById( 'karina-io-test' );

	if ( ! testButton ) {
		return;
	}

	var spinner = document.getElementById( 'karina-io-test-spinner' );
	var result = document.getElementById( 'karina-io-test-result' );

	function show( message, state ) {
		result.textContent = message;
		result.className = 'karina-io-test__result' + ( state ? ' is-' + state : '' );
	}

	testButton.addEventListener( 'click', function () {
		var endpoint = document.getElementById( 'karina-io-endpoint' );
		var apiKey = document.getElementById( 'karina-io-api-key' );
		var body = new FormData();

		body.append( 'action', config.action );
		body.append( 'nonce', config.nonce );
		body.append( 'endpoint', endpoint ? endpoint.value : '' );
		body.append( 'api_key', apiKey && ! apiKey.disabled ? apiKey.value : '' );

		testButton.disabled = true;
		spinner.classList.add( 'is-active' );
		show( config.i18n.testing, '' );

		window.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				var message = json && json.data && json.data.message ? json.data.message : config.i18n.failed;

				show( message, json && json.success ? 'success' : 'error' );

				// Out of tokens: link to the pricing page (built with DOM APIs, not HTML).
				if ( json && ! json.success && json.data && json.data.buyUrl && /^https:\/\//.test( json.data.buyUrl ) ) {
					var link = document.createElement( 'a' );

					link.href = json.data.buyUrl;
					link.target = '_blank';
					link.rel = 'noopener noreferrer';
					link.textContent = json.data.buyText || json.data.buyUrl;
					result.appendChild( document.createTextNode( ' ' ) );
					result.appendChild( link );
				}
			} )
			.catch( function () {
				show( config.i18n.failed, 'error' );
			} )
			.then( function () {
				testButton.disabled = false;
				spinner.classList.remove( 'is-active' );
			} );
	} );
}() );
