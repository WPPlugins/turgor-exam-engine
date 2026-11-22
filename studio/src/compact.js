import { __ } from '@wordpress/i18n';
import { mathProblems, mergeProblems } from './mathCheck';

const EMBEDDED = /<(img|svg|math|video|audio|iframe|object|picture|canvas)\b/i;

/**
 * The same test as QuestionWriter::hasContent(): visible text, or embedded media.
 * @param {string} html
 */
export function hasContent( html ) {
	const text = String( html || '' )
		.replace( /<[^>]*>/g, '' )
		.replace( /&nbsp;/g, ' ' )
		.trim();
	return text !== '' || EMBEDDED.test( String( html || '' ) );
}

/**
 * Drops the rows QuestionDraft would drop (no answer and no match), so the
 * server's `answers.N` problem keys count the same rows the request sent.
 * rowOf[N] is the row on screen that request row N came from.
 * @param {Array} answers
 */
export function compactAnswers( answers ) {
	const payload = [];
	const rowOf = [];

	( answers || [] ).forEach( ( answer, index ) => {
		if ( hasContent( answer.text ) || hasContent( answer.match_text ) ) {
			payload.push( answer );
			rowOf.push( index );
		}
	} );

	return { payload, rowOf };
}

export function toPayload( values ) {
	const { payload, rowOf } = compactAnswers( values.answers );
	return { question: { ...values, answers: payload }, rowOf };
}

export function mapProblems( problems, rowOf ) {
	const byField = {};

	( problems || [] ).forEach( ( { field, message } ) => {
		const match = /^answers\.(\d+)(.*)$/.exec( field );
		const key = match
			? `answers.${ rowOf[ Number( match[ 1 ] ) ] ?? match[ 1 ] }${ match[ 2 ] }`
			: field;

		( byField[ key ] = byField[ key ] || [] ).push( message );
	} );

	return byField;
}

/**
 * Problems found in the browser that stop a save before it is sent: formulas
 * KaTeX - what students see - cannot draw, and answer rows that have only a
 * translation (compactAnswers would drop them). Null when there are none.
 * @param {Object} values
 * @param {Object} katex
 */
export function problemsForSave( values, katex = window.katex ) {
	let problems = mathProblems( values, katex );

	( values.answers || [] ).forEach( ( answer, index ) => {
		if (
			hasContent( answer.text_alt ) &&
			! hasContent( answer.text ) &&
			! hasContent( answer.match_text )
		) {
			problems = mergeProblems( problems, {
				[ `answers.${ index }` ]: [
					__(
						'Write this answer in the first language too; a translation alone is not saved.',
						'turgor-exam-engine'
					),
				],
			} );
		}
	} );

	return Object.keys( problems ).length ? problems : null;
}
