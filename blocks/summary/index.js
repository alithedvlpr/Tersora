/**
 * Editor side of the "TL;DR Summary" block.
 *
 * The block has no settings of its own. In the editor it asks the server to
 * render the real summary (ServerSideRender), so authors see exactly what
 * visitors will see. If there is nothing to show yet, it shows a short hint.
 * Plain JavaScript using the wp.* globals, so there is no build step.
 *
 * @param {Object} wp The WordPress globals (window.wp).
 */
( function ( wp ) {
	'use strict';

	const el = wp.element.createElement;
	const __ = wp.i18n.__;
	const ServerSideRender = wp.serverSideRender;

	wp.blocks.registerBlockType( 'tersora/summary', {
		edit( props ) {
			const postId = props.context.postId;

			// Shown when the server returns nothing (no summary, or it is hidden).
			function hint() {
				return el( wp.components.Placeholder, {
					icon: 'excerpt-view',
					label: __( 'TL;DR Summary', 'tersora' ),
					instructions: postId
						? __(
								'This post has no summary to show yet. Generate or write one in the "AI Summary" box, untick "Hide summary", then save the post.',
								'tersora'
							)
						: __(
								'The AI summary of the current post will appear here.',
								'tersora'
							),
				} );
			}

			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el( ServerSideRender, {
					block: 'tersora/summary',
					attributes: props.attributes,
					// Tells the server which post to render the summary for.
					urlQueryArgs: postId ? { post_id: postId } : {},
					EmptyResponsePlaceholder: hint,
				} )
			);
		},
	} );
} )( window.wp );
