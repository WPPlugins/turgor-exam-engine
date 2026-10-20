/**
 * Editor side of the Turgor Exam Engine blocks.
 *
 * Every block is rendered on the server from its shortcode, so the editor only
 * needs a placeholder and, for blocks that take an ID, a field for it. The list
 * of blocks comes from PHP (window.turgeeBlocks); there is no build step.
 */
( function ( wp, blocks ) {
	'use strict';

	if ( ! wp || ! blocks || ! Array.isArray( blocks ) ) {
		return;
	}

	var el = wp.element.createElement;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;

	blocks.forEach( function ( block ) {
		var settings = Object.keys( block.atts || {} );

		wp.blocks.registerBlockType( block.name, {
			apiVersion: 3,
			title: block.title,
			category: 'turgee',
			icon: 'welcome-learn-more',
			attributes: settings.reduce( function ( all, key ) {
				all[ key ] = { type: 'string', default: '' };

				return all;
			}, {} ),

			edit: function ( props ) {
				var fields = settings.map( function ( key ) {
					return el( TextControl, {
						key: key,
						label: block.atts[ key ],
						value: props.attributes[ key ],
						onChange: function ( value ) {
							var next = {};

							next[ key ] = value.replace( /[^0-9]/g, '' );
							props.setAttributes( next );
						}
					} );
				} );

				return el(
					'div',
					useBlockProps( { className: 'turgee-block-placeholder' } ),
					settings.length ? el( InspectorControls, null, el( PanelBody, { title: block.title, initialOpen: true }, fields ) ) : null,
					el( 'p', null, block.title + ' - shown on the page when it is viewed.' )
				);
			},

			// Rendered on the server.
			save: function () {
				return null;
			}
		} );
	} );
}( window.wp, window.turgeeBlocks ) );
