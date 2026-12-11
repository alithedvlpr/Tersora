/**
 * Tersora TL;DR button.
 *
 * Clicking the button shows or hides the summary below it. It also updates
 * aria-expanded (so screen readers announce "expanded"/"collapsed") and swaps
 * the label, e.g. "TL;DR" <-> "Hide summary".
 */
( function () {
	'use strict';

	document
		.querySelectorAll( '.ali-tldr__toggle' )
		.forEach( function ( button ) {
			const summary = document.getElementById(
				button.getAttribute( 'aria-controls' )
			);
			if ( ! summary ) {
				return;
			}

			button.addEventListener( 'click', function () {
				const open = 'true' === button.getAttribute( 'aria-expanded' );
				button.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
				summary.hidden = open;
				button.textContent = button.getAttribute(
					open ? 'data-label' : 'data-label-expanded'
				);
			} );
		} );
} )();
