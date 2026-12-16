/* Mello Desk: the "Support form" block. The form itself is drawn by the server, so it always matches Settings → Support form. */
( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var ToggleControl = wp.components.ToggleControl;
	var ServerSideRender = wp.serverSideRender;

	wp.blocks.registerBlockType( 'mellodesk/support-form', {
		apiVersion: 3,
		title: __( 'Support form', 'mellodesk' ),
		category: 'widgets',
		icon: 'format-chat',
		attributes: {
			title: { type: 'string', default: '' },
			conversations: { type: 'boolean', default: true }
		},
		edit: function ( props ) {
			var a = props.attributes;
			return el( 'div', useBlockProps(),
				el( InspectorControls, null,
					el( PanelBody, { title: __( 'Support form', 'mellodesk' ) },
						el( TextControl, { label: __( 'Title (empty = the one in Mello settings)', 'mellodesk' ), value: a.title, onChange: function ( v ) { props.setAttributes( { title: v } ); } } ),
						el( ToggleControl, { label: __( 'Show signed-in customers their conversations', 'mellodesk' ), checked: a.conversations, onChange: function ( v ) { props.setAttributes( { conversations: v } ); } } ),
						el( 'p', { style: { color: '#757575' } }, __( 'Topics, fields and texts are set in Mello Desk → Settings → Support form.', 'mellodesk' ) )
					)
				),
				el( ServerSideRender, { block: 'mellodesk/support-form', attributes: a } )
			);
		},
		save: function () { return null; }
	} );
} )( window.wp );
