/**
 * Tersora "AI Summary" meta box (classic editor only; the block editor
 * uses the AI Summary panel in editor-panel.js).
 *
 * Generate button: asks the server (REST route tersora/v1/generate) to
 * create a summary with AI, then puts it in the textarea. While it waits, it
 * asks tersora/v1/progress every 1.5 seconds and shows what is happening. wp.apiFetch adds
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
	const note = box.querySelector( '.ali-tldr-meta__note' );
	const postId = parseInt( box.getAttribute( 'data-post-id' ), 10 );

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
		note.hidden = true;
		status.textContent = config.i18n.generating;
		setBusy( true );

		// Show what the server is doing, every 1.5 seconds until it answers.
		const progressTimer = setInterval( function () {
			window.wp
				.apiFetch( {
					path: config.progressPath + '?post_id=' + postId,
				} )
				.then( function ( data ) {
					if ( data && data.message ) {
						status.textContent = data.message;
					}
				} )
				.catch( function () {} );
		}, 1500 );

		window.wp
			.apiFetch( {
				path: config.path,
				method: 'POST',
				data: { post_id: postId },
			} )
			.then( function ( response ) {
				clearInterval( progressTimer );
				textarea.value = response.summary;
				if ( response.note ) {
					note.querySelector( 'p' ).textContent = response.note;
					note.hidden = false;
				}
				status.textContent = response.status;
				button.textContent = config.i18n.regenerate;
				if ( stale ) {
					stale.hidden = true;
				}
			} )
			.catch( function ( err ) {
				clearInterval( progressTimer );
				status.textContent = '';
				showError( ( err && err.message ) || config.i18n.genericError );
			} )
			.then( function () {
				setBusy( false );
			} );
	} );
} )();
