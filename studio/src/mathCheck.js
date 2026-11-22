import { __, sprintf } from '@wordpress/i18n';
import { formulasIn } from './mathHtml';

const FIELDS = [ 'text', 'explanation', 'hint', 'text_alt', 'explanation_alt' ];

// Answer rows edited as formatted fields; other types' rows are compared or
// shown as plain text, so a delimiter in them is not a formula.
const RICH_ANSWER_TYPES = [ 'single', 'multiple' ];

/**
 * Null when KaTeX - what students see - can draw the formula, else why not.
 * Without KaTeX on the page nothing can be checked, and nothing is refused.
 * @param {string}  latex
 * @param {boolean} display
 * @param {Object}  katex
 */
export function formulaProblem( latex, display, katex = window.katex ) {
	if ( ! katex ) {
		return null;
	}

	try {
		katex.renderToString( latex, {
			displayMode: display,
			throwOnError: true,
		} );
		return null;
	} catch ( error ) {
		return sprintf(
			/* translators: %s: KaTeX's description of the part it cannot draw */
			__(
				'A formula cannot be shown to students: %s',
				'turgor-exam-engine'
			),
			String( error.message || error )
				.replace( /^KaTeX parse error: /, '' )
				// KaTeX underlines the bad part with combining characters.
				.replace( /\u0332/g, '' )
		);
	}
}

export function mathProblems( values, katex = window.katex ) {
	const problems = {};
	const check = ( key, html ) =>
		formulasIn( html || '' ).forEach( ( { latex, display } ) => {
			const message = formulaProblem( latex, display, katex );
			if ( message ) {
				( problems[ key ] = problems[ key ] || [] ).push( message );
			}
		} );

	FIELDS.forEach( ( field ) => check( field, values[ field ] ) );
	( RICH_ANSWER_TYPES.includes( values.type )
		? values.answers || []
		: []
	).forEach( ( answer, index ) => {
		check( `answers.${ index }`, answer.text );
		check( `answers.${ index }.text_alt`, answer.text_alt );
	} );

	return problems;
}

export function mergeProblems( a, b ) {
	const merged = { ...a };

	Object.entries( b ).forEach( ( [ key, list ] ) => {
		merged[ key ] = [ ...( merged[ key ] || [] ), ...list ];
	} );

	return merged;
}
