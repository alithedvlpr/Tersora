/**
 * Tersora "AI Summary (TL;DR)" panel for the block editor.
 *
 * What it does, in plain terms:
 * - Adds an "AI Summary (TL;DR)" panel to the right-hand sidebar (Post settings),
 *   with the summary, a Generate/Regenerate button and "Hide summary".
 * - The summary and "Hide" are saved with the post (they are post meta, so
 *   editing them enables the editor's Save button like any other change).
 * - Generate asks the server (REST route tersora/v1/generate) for a new AI
 *   summary. wp.apiFetch adds the login nonce automatically. While it waits,
 *   it asks tersora/v1/progress every 1.5 seconds and shows what is happening
 *   ("Asking … for a summary…", "… is busy right now. Trying …").
 * - After each save it asks the server for the summary's status. If
 *   auto-generate is working in the background, it checks every few seconds
 *   and shows the new summary when it's ready.
 *
 * Plain JavaScript using the wp.* globals, so there is no build step.
 *
 * @param {Object} wp The WordPress globals (window.wp).
 */
( function ( wp ) {
	'use strict';

	const el = wp.element.createElement;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const useRef = wp.element.useRef;
	const useSelect = wp.data.useSelect;
	const useDispatch = wp.data.useDispatch;
	const __ = wp.i18n.__;
	const components = wp.components;
	// PluginDocumentSettingPanel moved from wp.editPost to wp.editor in WordPress 6.6.
	const Panel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		wp.editPost.PluginDocumentSettingPanel;
	const config = window.aliTldrPanel || {};

	const PANEL_NAME = 'tersora-summary';
	const PANEL = 'tersora/' + PANEL_NAME; // How the editor identifies the panel: "<plugin>/<panel>".
	const POLL_MS = 4000;
	const POLL_MAX = 30; // Stop checking for a background summary after ~2 minutes.
	const PROGRESS_MS = 1500;

	function SummaryPanel() {
		const post = useSelect( function ( select ) {
			const editor = select( 'core/editor' );
			return {
				id: editor.getCurrentPostId(),
				type: editor.getCurrentPostType(),
				meta: editor.getEditedPostAttribute( 'meta' ) || {},
				saving: editor.isSavingPost() && ! editor.isAutosavingPost(),
			};
		}, [] );
		const editPost = useDispatch( 'core/editor' ).editPost;

		const infoState = useState( null ); // Status from the server.
		const info = infoState[ 0 ];
		const setInfo = infoState[ 1 ];
		const busyState = useState( false );
		const busy = busyState[ 0 ];
		const setBusy = busyState[ 1 ];
		const errorState = useState( '' );
		const error = errorState[ 0 ];
		const setError = errorState[ 1 ];
		const progressState = useState( '' ); // What the server is doing now.
		const progress = progressState[ 0 ];
		const setProgress = progressState[ 1 ];
		const noteState = useState( '' ); // E.g. why the summary is shorter.
		const note = noteState[ 0 ];
		const setNote = noteState[ 1 ];
		const wasSaving = useRef( false );
		const polls = useRef( 0 );

		const summary = post.meta._ali_tldr_summary || '';
		const hidden = !! post.meta._ali_tldr_hidden;

		function loadStatus() {
			return wp
				.apiFetch( { path: '/tersora/v1/status?post_id=' + post.id } )
				.then( function ( data ) {
					setInfo( data );
					syncSummary( data );
					return data;
				} );
		}

		// If the server has a new summary (e.g. made in the background) and the
		// author hasn't typed their own change in the box, show the new one.
		function syncSummary( data ) {
			const editor = wp.data.select( 'core/editor' );
			const saved =
				( editor.getCurrentPostAttribute( 'meta' ) || {} )
					._ali_tldr_summary || '';
			const shown =
				( editor.getEditedPostAttribute( 'meta' ) || {} )
					._ali_tldr_summary || '';
			if ( data.pending || shown !== saved || data.summary === saved ) {
				return;
			}
			showSavedSummary( data.summary );
		}

		// Put a summary that the server already saved into the editor, without
		// marking the post as changed.
		function showSavedSummary( text ) {
			wp.data
				.dispatch( 'core' )
				.invalidateResolution( 'getEntityRecord', [
					'postType',
					post.type,
					post.id,
				] );
			return wp.data
				.resolveSelect( 'core' )
				.getEntityRecord( 'postType', post.type, post.id )
				.then( function () {
					editPost( { meta: { _ali_tldr_summary: text } } );
				} );
		}

		// WordPress starts plugin panels closed. Open ours the first time each
		// user sees it; after that the editor remembers if they close it.
		useEffect( function () {
			const prefs = wp.data.select( 'core/preferences' );
			if ( prefs.get( 'tersora', 'panelShown' ) ) {
				return;
			}
			wp.data
				.dispatch( 'core/preferences' )
				.set( 'tersora', 'panelShown', true );
			if (
				! wp.data.select( 'core/editor' ).isEditorPanelOpened( PANEL )
			) {
				wp.data
					.dispatch( 'core/editor' )
					.toggleEditorPanelOpened( PANEL );
			}
		}, [] );

		// Load the status when the editor opens.
		useEffect(
			function () {
				if ( post.id ) {
					loadStatus().catch( function () {} );
				}
			},
			// eslint-disable-next-line react-hooks/exhaustive-deps -- Run only when this value changes, not on every render.
			[ post.id ]
		);

		// Check the status again after every save (auto-generate may have started).
		useEffect(
			function () {
				if ( wasSaving.current && ! post.saving ) {
					polls.current = 0;
					loadStatus().catch( function () {} );
				}
				wasSaving.current = post.saving;
			},
			// eslint-disable-next-line react-hooks/exhaustive-deps -- Run only when this value changes, not on every render.
			[ post.saving ]
		);

		// While a background summary is being made, check every few seconds.
		useEffect(
			function () {
				if ( ! info || ! info.pending || polls.current >= POLL_MAX ) {
					return undefined;
				}
				const timer = setTimeout( function () {
					polls.current++;
					loadStatus().catch( function () {} );
				}, POLL_MS );
				return function () {
					clearTimeout( timer );
				};
			},
			// eslint-disable-next-line react-hooks/exhaustive-deps -- Run only when this value changes, not on every render.
			[ info ]
		);

		function generate() {
			// Don't overwrite a summary (maybe edited by hand) without asking.
			if (
				'' !== summary.trim() &&
				// eslint-disable-next-line no-alert -- A simple yes/no question is enough here.
				! window.confirm(
					__(
						'Replace the current summary with a new AI summary?',
						'tersora'
					)
				)
			) {
				return;
			}
			setBusy( true );
			setError( '' );
			setNote( '' );
			setProgress( '' );

			// Ask what the server is doing every 1.5 seconds until it answers.
			const progressTimer = setInterval( function () {
				wp.apiFetch( {
					path: '/tersora/v1/progress?post_id=' + post.id,
				} )
					.then( function ( data ) {
						if ( data && data.message ) {
							setProgress( data.message );
						}
					} )
					.catch( function () {} );
			}, PROGRESS_MS );

			wp.apiFetch( {
				path: '/tersora/v1/generate',
				method: 'POST',
				data: { post_id: post.id },
			} )
				.then( function ( response ) {
					setNote( response.note || '' );
					return showSavedSummary( response.summary ).then(
						loadStatus
					);
				} )
				.catch( function ( err ) {
					setError(
						( err && err.message ) ||
							__(
								'Could not generate the summary. Please try again.',
								'tersora'
							)
					);
				} )
				.then( function () {
					clearInterval( progressTimer );
					setProgress( '' );
					setBusy( false );
				} );
		}

		const aiReady = info ? info.ai_ready : true;
		const children = [];

		children.push(
			el( components.TextareaControl, {
				key: 'summary',
				label: __( 'Summary', 'tersora' ),
				hideLabelFromVision: true, // Still read out by screen readers.
				help: __(
					'Lines starting with "- " become a bullet list.',
					'tersora'
				),
				value: summary,
				rows: 8,
				placeholder: __(
					'Generate a summary with AI, or write your own.',
					'tersora'
				),
				onChange( value ) {
					editPost( { meta: { _ali_tldr_summary: value } } );
				},
				__nextHasNoMarginBottom: true,
			} )
		);

		if ( info ) {
			children.push(
				el(
					'p',
					{
						key: 'status',
						className: 'ali-tldr-panel__status',
						role: 'status',
					},
					busy
						? progress || __( 'Generating summary…', 'tersora' )
						: info.status
				)
			);
		}
		if ( note && ! busy ) {
			children.push(
				el(
					components.Notice,
					{
						key: 'note',
						status: 'info',
						isDismissible: true,
						onRemove() {
							setNote( '' );
						},
					},
					note
				)
			);
		}
		if ( info && info.pending ) {
			children.push(
				el(
					components.Notice,
					{ key: 'pending', status: 'info', isDismissible: false },
					__(
						'A new summary is being generated in the background…',
						'tersora'
					)
				)
			);
		}
		if ( info && info.stale && ! info.pending ) {
			children.push(
				el(
					components.Notice,
					{ key: 'stale', status: 'warning', isDismissible: false },
					__(
						'The post has changed since this summary was generated. Regenerate it?',
						'tersora'
					)
				)
			);
		}
		if ( error ) {
			children.push(
				el(
					components.Notice,
					{ key: 'error', status: 'error', isDismissible: false },
					error
				)
			);
		} else if ( info && info.error ) {
			children.push(
				el(
					components.Notice,
					{
						key: 'auto-error',
						status: 'warning',
						isDismissible: false,
					},
					wp.i18n.sprintf(
						/* translators: %s: error message. */
						__( 'Automatic generation failed: %s', 'tersora' ),
						info.error
					)
				)
			);
		}

		children.push(
			el(
				components.Button,
				{
					key: 'generate',
					variant: 'secondary',
					isBusy: busy,
					disabled: busy || ! aiReady,
					onClick: generate,
				},
				'' === summary.trim()
					? __( 'Generate summary', 'tersora' )
					: __( 'Regenerate summary', 'tersora' )
			)
		);

		if ( ! aiReady ) {
			children.push(
				el(
					'p',
					{ key: 'no-ai', className: 'ali-tldr-panel__help' },
					__( 'No AI provider is connected.', 'tersora' ),
					config.connectorsUrl ? ' ' : null,
					config.connectorsUrl
						? el(
								'a',
								{ href: config.connectorsUrl },
								__(
									'Connect one under Settings → Connectors.',
									'tersora'
								)
							)
						: null
				)
			);
		} else {
			children.push(
				el(
					'p',
					{ key: 'help', className: 'ali-tldr-panel__help' },
					__(
						'Uses the last saved version of the post. You can edit the result before publishing.',
						'tersora'
					)
				)
			);
		}

		children.push(
			el( components.CheckboxControl, {
				key: 'hidden',
				label: __( 'Hide summary on this post', 'tersora' ),
				checked: hidden,
				onChange( value ) {
					editPost( { meta: { _ali_tldr_hidden: value } } );
				},
				__nextHasNoMarginBottom: true,
			} )
		);

		return el(
			Panel,
			{
				name: PANEL_NAME,
				title: __( 'AI Summary (TL;DR)', 'tersora' ),
				className: 'ali-tldr-panel',
			},
			children
		);
	}

	wp.plugins.registerPlugin( 'tersora', { render: SummaryPanel } );
} )( window.wp );
