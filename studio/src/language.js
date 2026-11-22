import { hasContent } from './compact';

/** The header switch: the first language, the second, or both side by side. */
export const LANGUAGE_MODES = [ 'first', 'second', 'both' ];

const KEY = 'turgee-studio-language';

/**
 * The mode this person last chose. A convenience only: blocked or empty
 * storage starts in the first language.
 * @param {Storage} [storage]
 */
export function loadLanguage( storage ) {
	try {
		const mode = ( storage ?? window.localStorage ).getItem( KEY );
		return LANGUAGE_MODES.includes( mode ) ? mode : 'first';
	} catch {
		return 'first';
	}
}

/**
 * @param {string}  mode
 * @param {Storage} [storage]
 */
export function saveLanguage( mode, storage ) {
	try {
		( storage ?? window.localStorage ).setItem( KEY, mode );
	} catch {
		// Not remembered; the switch still works for this visit.
	}
}

export const showsFirst = ( mode ) => mode !== 'second';
export const showsSecond = ( mode ) => mode !== 'first';

const pick = ( alt, first ) => ( hasContent( alt ) ? alt : first );

/**
 * What a student who switched to the second language reads: the
 * translation, or the first language where none is written, as the exam
 * screen falls back.
 * @param {Object} values
 * @param {string} mode
 */
export function inLanguage( values, mode ) {
	if ( mode !== 'second' ) {
		return values;
	}

	return {
		...values,
		text: pick( values.text_alt, values.text ),
		explanation: pick( values.explanation_alt, values.explanation ),
		answers: ( values.answers || [] ).map( ( answer ) => ( {
			...answer,
			text: pick( answer.text_alt, answer.text ),
		} ) ),
	};
}

/**
 * Whether a problem sits on a column the mode hides, so the author could
 * not see why a save was refused: a second-language key (`text_alt`,
 * `explanation_alt`, `answers.N.text_alt`) in the first-language view, or a
 * first-language key (`text`, `explanation`, `answers.N`) in the second.
 * @param {Object} problems Lists of messages by field key.
 * @param {string} mode
 */
export function hiddenProblems( problems, mode ) {
	if ( mode === 'both' ) {
		return false;
	}
	const isAlt = ( key ) => key.endsWith( '_alt' );
	const isFirst = ( key ) =>
		key === 'text' || key === 'explanation' || /^answers\.\d+$/.test( key );

	return Object.entries( problems ).some(
		( [ key, list ] ) =>
			list.length > 0 &&
			( mode === 'first' ? isAlt( key ) : isFirst( key ) )
	);
}
