/*
 * Bloques «Ayuda del negocio» y «Peticiones, quejas y reclamos» (0.1.32) en el editor. JS plano, sin compilar: un marcador y los
 * ajustes en la barra lateral; el servidor pinta el buscador, el botón o el enlace. En la tienda no se carga nada de esto.
 */
( function ( wp ) {
	if ( ! wp || ! wp.blocks || ! wp.element ) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var be = wp.blockEditor;
	var c = wp.components;
	var on = window.igrHelpBlocks || {};
	var button = [ 'button', __( 'Botón', 'imagina-growth' ) ];
	var link = [ 'link', __( 'Enlace', 'imagina-growth' ) ];
	var tab = { kind: 'toggle', key: 'new_tab', label: __( 'Abrir en otra pestaña', 'imagina-growth' ) };
	var blocks = {
		'imagina-growth/help': {
			title: __( 'Ayuda del negocio', 'imagina-growth' ),
			description: __( 'El buscador de tu página de ayuda, con sus temas.', 'imagina-growth' ),
			icon: 'editor-help',
			keywords: [ __( 'preguntas frecuentes', 'imagina-growth' ), __( 'soporte', 'imagina-growth' ), 'faq' ],
			style: 'search',
			fields: [
				{ kind: 'select', key: 'style', label: __( 'Cómo se ve', 'imagina-growth' ), options: [ [ 'search', __( 'Buscador', 'imagina-growth' ) ], button, link ] },
				{ kind: 'text', key: 'label', label: __( 'Texto', 'imagina-growth' ), help: __( 'Vacío: el título de tu página de ayuda.', 'imagina-growth' ) },
				{ kind: 'toggle', key: 'topics', label: __( 'Mostrar los temas debajo del buscador', 'imagina-growth' ), only: 'search' },
				tab,
			],
			ready: on.help,
			live: __( 'Aquí sale el buscador de tu ayuda.', 'imagina-growth' ),
			waiting: __( 'Todavía no se ve en la tienda. Se verá cuando publiques tu página de ayuda en el panel de Imagina Growth: Agente con IA → Conocimiento → Página de ayuda.', 'imagina-growth' ),
		},
		'imagina-growth/case-form': {
			title: __( 'Peticiones, quejas y reclamos', 'imagina-growth' ),
			description: __( 'Un botón a tu formulario. Cada una te llega como un caso.', 'imagina-growth' ),
			icon: 'format-chat',
			keywords: [ 'pqr', __( 'reclamo', 'imagina-growth' ), __( 'garantía', 'imagina-growth' ) ],
			style: 'button',
			fields: [
				{ kind: 'select', key: 'style', label: __( 'Cómo se ve', 'imagina-growth' ), options: [ button, link ] },
				{ kind: 'text', key: 'label', label: __( 'Texto', 'imagina-growth' ), help: __( 'Vacío: el nombre del formulario.', 'imagina-growth' ) },
				tab,
			],
			ready: on.form,
			live: __( 'Aquí sale el botón de tu formulario.', 'imagina-growth' ),
			waiting: __( 'Todavía no se ve en la tienda. Se verá cuando enciendas el formulario en el panel de Imagina Growth: Casos → Formulario.', 'imagina-growth' ),
		},
	};
	Object.keys( blocks ).forEach( function ( name ) {
		var b = blocks[ name ];
		if ( wp.blocks.getBlockType( name ) ) {
			return;
		}
		wp.blocks.registerBlockType( name, {
			apiVersion: 3,
			title: b.title,
			description: b.description,
			keywords: b.keywords,
			icon: b.icon,
			category: 'widgets',
			supports: { html: false },
			edit: function ( props ) {
				var a = props.attributes;
				var controls = b.fields.filter( function ( f ) {
					return ! f.only || f.only === ( a.style || b.style );
				} ).map( function ( f ) {
					var set = function ( v ) {
						var next = {};
						next[ f.key ] = v;
						props.setAttributes( next );
					};
					if ( f.kind === 'toggle' ) {
						return el( c.ToggleControl, { key: f.key, label: f.label, checked: !! a[ f.key ], onChange: set } );
					}
					if ( f.kind === 'select' ) {
						return el( c.SelectControl, { key: f.key, label: f.label, value: a[ f.key ] || b.style, onChange: set, options: f.options.map( function ( o ) {
							return { value: o[ 0 ], label: o[ 1 ] };
						} ) } );
					}
					return el( c.TextControl, { key: f.key, label: f.label, help: f.help, value: a[ f.key ] || '', onChange: set } );
				} );
				return el(
					'div',
					be.useBlockProps ? be.useBlockProps() : {},
					el( be.InspectorControls, null, el( c.PanelBody, { title: __( 'Ajustes', 'imagina-growth' ) }, controls ) ),
					el( c.Placeholder, { icon: b.icon, label: a.label || b.title, instructions: b.ready ? b.live : b.waiting } )
				);
			},
			save: function () {
				return null;
			},
		} );
	} );
} )( window.wp );
