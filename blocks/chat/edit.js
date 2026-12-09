/**
 * Editor side of the chat block: settings in the sidebar, a placeholder in the canvas.
 * Plain JS with wp.* globals, so there's no build step.
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	const el = element.createElement;
	const __ = i18n.__;
	const config = window.groundedChat || { name: 'Assistant', sources: [] };

	blocks.registerBlockType( 'grounded-chat/chat', {
		edit( { attributes, setAttributes } ) {
			const popover = attributes.display === 'popover';
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Chat settings', 'grounded-chat' ) },
						el( components.SelectControl, {
							label: __( 'Data source', 'grounded-chat' ),
							help: __( 'Where answers come from. The default is set in Settings → Grounded Chat.', 'grounded-chat' ),
							value: attributes.source,
							options: [ { value: '', label: __( 'Site default', 'grounded-chat' ) } ].concat( config.sources ),
							onChange: ( source ) => setAttributes( { source } ),
							__nextHasNoMarginBottom: true,
						} ),
						el( components.RadioControl, {
							label: __( 'Display', 'grounded-chat' ),
							selected: attributes.display,
							options: [
								{ value: 'inline', label: __( 'Inline chat box', 'grounded-chat' ) },
								{ value: 'popover', label: __( 'Floating button (use in a template)', 'grounded-chat' ) },
							],
							onChange: ( display ) => setAttributes( { display } ),
						} ),
						el( components.TextareaControl, {
							label: __( 'Opening message', 'grounded-chat' ),
							help: __( 'Leave empty for the default greeting.', 'grounded-chat' ),
							value: attributes.intro,
							onChange: ( intro ) => setAttributes( { intro } ),
							__nextHasNoMarginBottom: true,
						} )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps(),
					el( components.Placeholder, {
						icon: 'format-chat',
						label: config.name,
						instructions: popover
							? __( 'A floating button in the bottom corner opens the chat. Logged-in visitors only.', 'grounded-chat' )
							: __( 'A chat box appears here. Logged-out visitors see a link to log in.', 'grounded-chat' ),
					} )
				)
			);
		},
		save: () => null,
	} );
} )( wp.blocks, wp.element, wp.blockEditor, wp.components, wp.i18n );
