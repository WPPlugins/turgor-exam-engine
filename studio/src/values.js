import { compactAnswers } from './compact';

/** Types whose answers are a list of rows on screen. */
export const ROW_TYPES = [
	'single',
	'multiple',
	'free_answer',
	'sort_answer',
	'matrix_sort_answer',
	'assessment_answer',
];

export const MIN_ROWS = 4;

export function blankAnswer() {
	return {
		text: '',
		text_alt: '',
		correct: false,
		points: '',
		match_text: '',
	};
}

export function withRows( values ) {
	if (
		! ROW_TYPES.includes( values.type ) ||
		values.answers.length >= MIN_ROWS
	) {
		return values;
	}

	const answers = values.answers.slice();

	while ( answers.length < MIN_ROWS ) {
		answers.push( blankAnswer() );
	}

	return { ...values, answers };
}

export function blankValues() {
	return withRows( {
		type: 'single',
		points: '1',
		partial_marking: false,
		negative_points: '',
		category: '',
		difficulty: '',
		topic: '',
		subtopic: '',
		passage_id: null,
		text: '',
		template: '',
		title: '',
		hint: '',
		explanation: '',
		text_alt: '',
		explanation_alt: '',
		tf_correct: 'true',
		answers: [],
	} );
}

/**
 * A question from the API, with every field present and rows padded.
 * @param {Object} question
 */
export function fromServer( question ) {
	const answers = ( question.answers || [] ).map( ( answer ) => ( {
		...blankAnswer(),
		...answer,
	} ) );
	return withRows( { ...blankValues(), ...question, answers } );
}

export function isDirty( values, saved ) {
	return JSON.stringify( values ) !== JSON.stringify( saved );
}

/**
 * What marks a student: changes here need a second thought on an answered question.
 * @param {Object} values
 */
export function answerKey( values ) {
	const rows = compactAnswers( values.answers ).payload.map( ( a ) => [
		a.text,
		a.match_text,
		Boolean( a.correct ),
		String( a.points ),
	] );

	return JSON.stringify( [
		values.type,
		values.tf_correct,
		values.template,
		rows,
	] );
}
