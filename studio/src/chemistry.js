/**
 * Plain chemical typing to HTML: H2SO4 -> H<sub>2</sub>SO<sub>4</sub>.
 * The result is ordinary sub/superscript HTML, not a formula, so it shows
 * everywhere with no maths library - the app and email included.
 */
const ARROWS = {
	'<=>': '⇌',
	'<->': '↔',
	'->': '→',
	'<-': '←',
};
const ELEMENT = /^[A-Z][a-z]?$/;

function escapeHtml( text ) {
	return text
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );
}

function subscripts( body ) {
	return escapeHtml( body ).replace(
		/([A-Za-z)\]])(\d+)/g,
		'$1<sub>$2</sub>'
	);
}

function species( token ) {
	let rest = token;
	let state = '';
	const stateMatch = /\((s|l|g|aq)\)$/.exec( rest );

	if ( stateMatch ) {
		state = stateMatch[ 0 ];
		rest = rest.slice( 0, -state.length );
	}

	const coefficient = /^\d+(?=[A-Z([])/.exec( rest );
	const lead = coefficient ? coefficient[ 0 ] : '';
	let body = rest.slice( lead.length );
	let charge = '';
	const explicit = /\^(\d*[+-])$/.exec( body );

	if ( explicit ) {
		charge = explicit[ 1 ];
		body = body.slice( 0, -explicit[ 0 ].length );
	} else {
		const implicit = /(\d*)([+-])$/.exec( body );

		if ( implicit && body.length > implicit[ 0 ].length ) {
			const before = body.slice( 0, -implicit[ 0 ].length );

			if ( implicit[ 1 ] === '' || ELEMENT.test( before ) ) {
				charge = implicit[ 1 ] + implicit[ 2 ];
				body = before;
			} else {
				charge = implicit[ 2 ];
				body = body.slice( 0, -1 );
			}
		}
	}

	return (
		escapeHtml( lead ) +
		subscripts( body ) +
		( charge ? `<sup>${ charge.replace( /-/g, '−' ) }</sup>` : '' ) +
		escapeHtml( state )
	);
}

export function formatChemistry( input ) {
	return String( input || '' )
		.split( /(\s+|<=>|<->|->|<-)/ )
		.map( ( part ) => {
			if ( part === '' ) {
				return '';
			}
			if ( ARROWS[ part ] ) {
				return ARROWS[ part ];
			}
			if ( /^\s+$/.test( part ) || part === '+' ) {
				return escapeHtml( part );
			}
			return species( part );
		} )
		.join( '' );
}
