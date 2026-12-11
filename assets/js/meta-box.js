/**
 * Tersora "AI Summary" meta box (classic editor only; the block editor
 * uses the AI Summary panel in editor-panel.js).
 *
 * Generate button: asks the server (REST route tersora/v1/generate) to
 * create a summary with AI, then puts it in the textarea. wp.apiFetch adds
 * the REST nonce automatically, so the request is authenticated. The
 * textarea and checkbox are saved by the normal post form.
 */
( function () {
	'use strict';

	const box = document.querySelector( '.ali-tldr-meta' );
	const config = window.aliTldrMetaBox;
	if ( ! box || ! config || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}

	const textarea = box.querySelector( '#ali-tldr-summary' );
	const button = box.querySelector( '.ali-tldr-meta__generate' );
	const spinner = box.querySelector( '.spinner' );
	const status = box.querySelector( '.ali-tldr-meta__status' );
	const stale = box.querySelector( '.ali-tldr-meta__stale' );
	const error = box.querySelector( '.ali-tldr-meta__error' );

	function setBusy( busy ) {
		button.disabled = busy;
		spinner.classList.toggle( 'is-active', busy );
		box.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
	}

	function showError( message ) {
		error.querySelector( 'p' ).textContent = message;
		error.hidden = false;
	}

	button.addEventListener( 'click', function () {
		// Don't overwrite a summary (maybe edited by hand) without asking.
		if (
			'' !== textarea.value.trim() &&
			// eslint-disable-next-line no-alert -- A simple yes/no question is enough here.
			! window.confirm( config.i18n.confirm )
		) {
			return;
		}

		error.hidden = true;
		status.textContent = config.i18n.generating;
		setBusy( true );

		window.wp
			.apiFetch( {
				path: config.path,
				method: 'POST',
				data: {
					post_id: parseInt( box.getAttribute( 'data-post-id' ), 10 ),
				},
			} )
			.then( function ( response ) {
				textarea.value = response.summary;
				status.textContent = response.status;
				button.textContent = config.i18n.regenerate;
				if ( stale ) {
					stale.hidden = true;
				}
			} )
			.catch( function ( err ) {
				status.textContent = '';
				showError( ( err && err.message ) || config.i18n.genericError );
			} )
			.then( function () {
				setBusy( false );
			} );
	} );
} )();
