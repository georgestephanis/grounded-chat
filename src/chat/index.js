/**
 * Editor side of the chat block: settings in the sidebar, a placeholder in the canvas.
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	PanelBody,
	Placeholder,
	RadioControl,
	SelectControl,
	TextareaControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';
import './style.scss';

const config = window.groundedChat || { name: 'Assistant', sources: [] };

function Edit( { attributes, setAttributes } ) {
	const popover = attributes.display === 'popover';
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Chat settings', 'grounded-chat' ) }>
					<SelectControl
						label={ __( 'Data source', 'grounded-chat' ) }
						help={ __(
							'Where answers come from. The default is set in Settings → Grounded Chat.',
							'grounded-chat'
						) }
						value={ attributes.source }
						options={ [
							{
								value: '',
								label: __( 'Site default', 'grounded-chat' ),
							},
							...config.sources,
						] }
						onChange={ ( source ) => setAttributes( { source } ) }
						__nextHasNoMarginBottom
					/>
					<RadioControl
						label={ __( 'Display', 'grounded-chat' ) }
						selected={ attributes.display }
						options={ [
							{
								value: 'inline',
								label: __( 'Inline chat box', 'grounded-chat' ),
							},
							{
								value: 'popover',
								label: __(
									'Floating button (use in a template)',
									'grounded-chat'
								),
							},
						] }
						onChange={ ( display ) => setAttributes( { display } ) }
					/>
					<TextareaControl
						label={ __( 'Opening message', 'grounded-chat' ) }
						help={ __(
							'Leave empty for the default greeting.',
							'grounded-chat'
						) }
						value={ attributes.intro }
						onChange={ ( intro ) => setAttributes( { intro } ) }
						__nextHasNoMarginBottom
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<Placeholder
					icon="format-chat"
					label={ config.name }
					instructions={
						popover
							? __(
									'A floating button in the bottom corner opens the chat. Logged-in visitors only.',
									'grounded-chat'
								)
							: __(
									'A chat box appears here. Logged-out visitors see a link to log in.',
									'grounded-chat'
								)
					}
				/>
			</div>
		</>
	);
}

registerBlockType( metadata.name, { edit: Edit, save: () => null } );
