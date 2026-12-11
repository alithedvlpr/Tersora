/**
 * Tersora settings screen.
 *
 * 1. Tabs: shows one panel at a time (keyboard: arrow keys, Home, End).
 * 2. Color pickers: core's wp-color-picker (the only jQuery used, because
 *    that core component is a jQuery plugin).
 * 3. Live preview: copies field values into the preview's CSS variables.
 * 4. Contrast check: warns when text/background contrast is below 4.5:1.
 * 5. Reset button: asks for confirmation first.
 */
( function () {
	'use strict';

	const root = document.querySelector( '.ali-tldr-settings' );
	if ( ! root ) {
		return;
	}

	const form = root.querySelector( '.ali-tldr-form' );
	const previews = root.querySelectorAll( '.ali-tldr-preview .ali-tldr' );

	/* ---------- 1. Tabs ---------- */

	const tablist = root.querySelector( '.ali-tldr-tabs' );
	const tabs = Array.prototype.slice.call(
		tablist.querySelectorAll( '[role="tab"]' )
	);
	const panels = root.querySelectorAll( '.ali-tldr-panel' );

	function selectTab( tab, moveFocus ) {
		const slug = tab.getAttribute( 'data-ali-tldr-tab' );

		tabs.forEach( function ( t ) {
			const active = t === tab;
			t.setAttribute( 'aria-selected', active ? 'true' : 'false' );
			t.setAttribute( 'tabindex', active ? '0' : '-1' );
			t.classList.toggle( 'nav-tab-active', active );
		} );
		Array.prototype.forEach.call( panels, function ( panel ) {
			panel.hidden = panel.getAttribute( 'data-ali-tldr-panel' ) !== slug;
		} );
		if ( moveFocus ) {
			tab.focus();
		}

		// After saving, WordPress returns to the "referer" URL. Adding the tab
		// to it means the same tab is open again after the page reloads.
		const referer = form.querySelector( 'input[name="_wp_http_referer"]' );
		if ( referer ) {
			const url = new URL( referer.value, window.location.origin );
			url.searchParams.set( 'ali-tldr-tab', slug );
			url.searchParams.delete( 'settings-updated' );
			referer.value = url.pathname + url.search;
		}
	}

	tabs.forEach( function ( tab, index ) {
		tab.addEventListener( 'click', function () {
			selectTab( tab, false );
		} );
		tab.addEventListener( 'keydown', function ( event ) {
			let next = null;
			if ( 'ArrowRight' === event.key ) {
				next = tabs[ ( index + 1 ) % tabs.length ];
			} else if ( 'ArrowLeft' === event.key ) {
				next = tabs[ ( index - 1 + tabs.length ) % tabs.length ];
			} else if ( 'Home' === event.key ) {
				next = tabs[ 0 ];
			} else if ( 'End' === event.key ) {
				next = tabs[ tabs.length - 1 ];
			}
			if ( next ) {
				event.preventDefault();
				selectTab( next, true );
			}
		} );
	} );

	// Show the tabs (they stay hidden if JS fails, so all sections show stacked).
	tablist.hidden = false;
	root.classList.add( 'has-tabs' );
	selectTab(
		tablist.querySelector( '[aria-selected="true"]' ) || tabs[ 0 ],
		false
	);

	/* ---------- 3. Live preview ---------- */

	// Field key => CSS variable it controls.
	const cssVars = {
		text_color: '--ali-tldr-color',
		box_bg: '--ali-tldr-bg',
		font_style: '--ali-tldr-font-style',
		font_weight: '--ali-tldr-font-weight',
		font_size: '--ali-tldr-font-size',
		font_family: '--ali-tldr-font-family',
		btn_bg: '--ali-tldr-btn-bg',
		btn_color: '--ali-tldr-btn-color',
		btn_border: '--ali-tldr-btn-border',
		btn_bg_hover: '--ali-tldr-btn-bg-hover',
		btn_color_hover: '--ali-tldr-btn-color-hover',
		btn_border_hover: '--ali-tldr-btn-border-hover',
		btn_radius: '--ali-tldr-btn-radius',
		btn_padding: '--ali-tldr-btn-padding',
	};
	// Same values as ali_tldr_css_vars() in PHP.
	const paddings = {
		small: '0.25em 0.75em',
		medium: '0.5em 1.25em',
		large: '0.75em 1.75em',
	};
	const toggle = root.querySelector( '.ali-tldr-preview .ali-tldr__toggle' );
	const buttonBox = root.querySelector(
		'.ali-tldr-preview .ali-tldr--button'
	);

	function setVar( name, value ) {
		Array.prototype.forEach.call( previews, function ( el ) {
			el.style.setProperty( name, value );
		} );
	}

	function field( key ) {
		return form.querySelector( '[data-ali-tldr-key="' + key + '"]' );
	}

	// Applies one field's current value to the preview.
	function updatePreview( key, value ) {
		if ( cssVars[ key ] ) {
			if (
				'font_size' === key &&
				! /^\d+(\.\d+)?(px|rem|em)$/.test( value )
			) {
				return; // Ignore half-typed values like "1." or "16p".
			}
			if ( 'btn_radius' === key ) {
				value =
					Math.min( 50, Math.max( 0, parseInt( value, 10 ) || 0 ) ) +
					'px';
			} else if ( 'btn_padding' === key ) {
				value = paddings[ value ] || paddings.medium;
			} else if ( 'font_family' === key ) {
				value =
					field( key ).selectedOptions[ 0 ].getAttribute(
						'data-stack'
					);
			}
			setVar( cssVars[ key ], value );
		} else if ( 'label' === key ) {
			root.querySelector( '[data-ali-tldr-text="label"]' ).textContent =
				value;
		} else if ( 'btn_label' === key || 'btn_label_expanded' === key ) {
			toggle.setAttribute(
				'btn_label' === key ? 'data-label' : 'data-label-expanded',
				value
			);
			updateToggleText();
		} else if ( 'btn_align' === key ) {
			buttonBox.classList.remove(
				'ali-tldr--align-left',
				'ali-tldr--align-center',
				'ali-tldr--align-right'
			);
			buttonBox.classList.add( 'ali-tldr--align-' + value );
		}
		checkContrast();
	}

	// Any typed or selected change in the form updates the preview.
	form.addEventListener( 'input', onFieldChange );
	form.addEventListener( 'change', onFieldChange );
	function onFieldChange( event ) {
		const key = event.target.getAttribute( 'data-ali-tldr-key' );
		if ( key ) {
			updatePreview( key, event.target.value );
		}
	}

	// The preview's TL;DR button opens and closes the sample summary
	// (the same behaviour the front-end button will have).
	function updateToggleText() {
		const expanded = 'true' === toggle.getAttribute( 'aria-expanded' );
		toggle.textContent = toggle.getAttribute(
			expanded ? 'data-label-expanded' : 'data-label'
		);
	}
	toggle.addEventListener( 'click', function () {
		const summary = document.getElementById(
			toggle.getAttribute( 'aria-controls' )
		);
		const expanded = 'true' === toggle.getAttribute( 'aria-expanded' );
		toggle.setAttribute( 'aria-expanded', expanded ? 'false' : 'true' );
		summary.hidden = expanded;
		updateToggleText();
	} );

	/* ---------- 4. Contrast check ---------- */

	// WCAG relative luminance of a "#rrggbb" or "#rgb" color.
	function luminance( hex ) {
		hex = hex.replace( '#', '' );
		if ( 3 === hex.length ) {
			hex =
				hex[ 0 ] + hex[ 0 ] + hex[ 1 ] + hex[ 1 ] + hex[ 2 ] + hex[ 2 ];
		}
		const rgb = [ 0, 2, 4 ].map( function ( i ) {
			const c = parseInt( hex.substr( i, 2 ), 16 ) / 255;
			return c <= 0.03928
				? c / 12.92
				: Math.pow( ( c + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * rgb[ 0 ] + 0.7152 * rgb[ 1 ] + 0.0722 * rgb[ 2 ];
	}

	function isHex( value ) {
		return /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test( value );
	}

	function checkContrast() {
		root.querySelectorAll( '.ali-tldr-contrast' ).forEach(
			function ( warning ) {
				const fg = field( warning.getAttribute( 'data-fg' ) ).value;
				const bg = field( warning.getAttribute( 'data-bg' ) ).value;
				if ( ! isHex( fg ) || ! isHex( bg ) ) {
					warning.hidden = true;
					return;
				}
				const l1 = luminance( fg );
				const l2 = luminance( bg );
				const ratio =
					( Math.max( l1, l2 ) + 0.05 ) /
					( Math.min( l1, l2 ) + 0.05 );
				warning.hidden = ratio >= 4.5;
				warning.querySelector(
					'.ali-tldr-contrast__ratio'
				).textContent = ratio.toFixed( 2 ) + ':1';
			}
		);
	}
	checkContrast();

	/* ---------- 2. Color pickers (core wp-color-picker) ---------- */

	if ( window.jQuery && window.jQuery.fn.wpColorPicker ) {
		window.jQuery( '.ali-tldr-color-field' ).wpColorPicker( {
			// Fires while dragging in the picker. The picker calls this before it
			// writes the new color into the input, so write it here first; the
			// contrast check reads the input values.
			change( event, ui ) {
				event.target.value = ui.color.toString();
				updatePreview(
					event.target.getAttribute( 'data-ali-tldr-key' ),
					event.target.value
				);
			},
			// "Clear"/"Default" button: fall back to the field's default color.
			clear( event ) {
				const input = event.target
					.closest( '.wp-picker-container' )
					.querySelector( '.ali-tldr-color-field' );
				updatePreview(
					input.getAttribute( 'data-ali-tldr-key' ),
					input.value || input.getAttribute( 'data-default-color' )
				);
			},
		} );
	}

	/* ---------- 5. Reset confirmation ---------- */

	const reset = root.querySelector( '.ali-tldr-reset' );
	reset.addEventListener( 'click', function ( event ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( reset.getAttribute( 'data-confirm' ) ) ) {
			event.preventDefault();
		}
	} );
} )();
