/**
 * Formulas in field HTML. Stored, a formula is LaTeX between delimiters - the
 * format the quiz player renders. In an editor, it is one non-editable object
 * carrying its LaTeX in data-latex, so the author never sees code and one
 * Backspace deletes it. These functions convert between the two; they work
 * on the DOM, not on strings, so entities inside LaTeX survive.
 */
export const FORMULA_CLASS = 'tg-formula';

// The same list as QuizPage::MATH_DELIMITERS, which index.js passes in at
// start-up through setDelimiters(). This copy only serves the tests.
let delimiters = [
	{ left: '$$', right: '$$', display: true },
	{ left: '\\[', right: '\\]', display: true },
	{ left: '\\(', right: '\\)', display: false },
];

export function setDelimiters( list ) {
	if (
		Array.isArray( list ) &&
		list.length &&
		list.every(
			( entry ) =>
				entry &&
				typeof entry.left === 'string' &&
				entry.left &&
				typeof entry.right === 'string' &&
				entry.right
		)
	) {
		delimiters = list;
	}
}

function escapeHtml( text ) {
	return String( text )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' );
}

export function defaultRender( latex, display ) {
	const katex = typeof window !== 'undefined' ? window.katex : null;

	if ( ! katex ) {
		return escapeHtml( latex );
	}

	return katex.renderToString( latex, {
		displayMode: display,
		throwOnError: false,
		output: 'html',
	} );
}

const TAG = /<[a-z!/][^>]*>/i;

/**
 * Stage 1 saved textarea text as typed. Its line breaks meant something to
 * the author, so they become paragraphs and breaks the first time the field
 * is shown formatted. Kses already encoded any < or & in it.
 * @param {string} text
 */
export function plainToHtml( text ) {
	const value = String( text || '' );

	if ( value === '' || TAG.test( value ) || ! value.includes( '\n' ) ) {
		return value;
	}

	return value
		.split( /\n{2,}/ )
		.map(
			( paragraph ) => `<p>${ paragraph.replace( /\n/g, '<br>' ) }</p>`
		)
		.join( '' );
}

function splitText( text ) {
	const parts = [];
	let plain = '';
	let i = 0;

	while ( i < text.length ) {
		const found = delimiters.find( ( d ) => text.startsWith( d.left, i ) );

		if ( found ) {
			const end = text.indexOf( found.right, i + found.left.length );

			if ( end !== -1 ) {
				const latex = text.slice( i + found.left.length, end );

				if ( latex.trim() !== '' ) {
					if ( plain ) {
						parts.push( { text: plain } );
						plain = '';
					}
					parts.push( {
						latex,
						display: !! found.display,
						left: found.left,
					} );
					i = end + found.right.length;
					continue;
				}
			}
		}

		plain += text[ i ];
		i++;
	}

	if ( plain ) {
		parts.push( { text: plain } );
	}

	return parts;
}

function makeSpan( latex, display, left, render ) {
	const span = document.createElement( 'span' );

	span.className = display
		? `${ FORMULA_CLASS } ${ FORMULA_CLASS }--display`
		: FORMULA_CLASS;
	span.setAttribute( 'contenteditable', 'false' );
	span.setAttribute( 'data-latex', latex );
	span.setAttribute( 'data-display', display ? '1' : '0' );

	if ( left === '$$' ) {
		span.setAttribute( 'data-delim', '$$' );
	}

	if ( render ) {
		span.innerHTML = render( latex, display );
	} else {
		span.textContent = latex;
	}

	return span;
}

function parse( html ) {
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	return template;
}

export function toEditable( html, render = null ) {
	const template = parse( plainToHtml( html ) );
	const walker = document.createTreeWalker(
		template.content,
		window.NodeFilter.SHOW_TEXT
	);
	const nodes = [];

	while ( walker.nextNode() ) {
		nodes.push( walker.currentNode );
	}

	nodes.forEach( ( node ) => {
		const parent = node.parentElement;

		if (
			parent &&
			parent.closest( `.${ FORMULA_CLASS }, script, style` )
		) {
			return;
		}

		const parts = splitText( node.nodeValue );

		if ( ! parts.some( ( part ) => 'latex' in part ) ) {
			return;
		}

		const fragment = document.createDocumentFragment();

		parts.forEach( ( part ) =>
			fragment.appendChild(
				'latex' in part
					? makeSpan( part.latex, part.display, part.left, render )
					: document.createTextNode( part.text )
			)
		);
		node.parentNode.replaceChild( fragment, node );
	} );

	return template.innerHTML;
}

export function renderFormulas( root, render = defaultRender ) {
	root.querySelectorAll( `.${ FORMULA_CLASS }` ).forEach( ( span ) => {
		span.innerHTML = render(
			span.getAttribute( 'data-latex' ) || '',
			span.getAttribute( 'data-display' ) === '1'
		);
	} );
}

// `delim` is the left delimiter the formula was written with, when it is an
// edited one: a display formula written between $$ keeps them.
export function formulaSpan( latex, display, delim = null ) {
	let left = display ? '\\[' : '\\(';

	if ( display && delim === '$$' ) {
		left = '$$';
	}

	const template = document.createElement( 'template' );
	template.content.appendChild( makeSpan( latex, display, left, null ) );
	return template.innerHTML;
}

export function toStored( html ) {
	const template = parse( html );

	template.content
		.querySelectorAll( `.${ FORMULA_CLASS }` )
		.forEach( ( span ) => {
			const latex = span.getAttribute( 'data-latex' ) || '';
			const display = span.getAttribute( 'data-display' ) === '1';
			let pair = [ '\\(', '\\)' ];

			if ( span.getAttribute( 'data-delim' ) === '$$' ) {
				pair = [ '$$', '$$' ];
			} else if ( display ) {
				pair = [ '\\[', '\\]' ];
			}

			span.replaceWith(
				document.createTextNode( pair[ 0 ] + latex + pair[ 1 ] )
			);
		} );

	return template.innerHTML;
}

export function formulasIn( html ) {
	return Array.from(
		parse( toEditable( html ) ).content.querySelectorAll(
			`.${ FORMULA_CLASS }`
		)
	).map( ( span ) => ( {
		latex: span.getAttribute( 'data-latex' ),
		display: span.getAttribute( 'data-display' ) === '1',
	} ) );
}
