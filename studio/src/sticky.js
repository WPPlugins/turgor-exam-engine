import { blankValues, withRows } from './values';

/** What "Save and next" carries over: how the question is classified, not what it asks. */
export const STICKY = [
	'type',
	'points',
	'negative_points',
	'partial_marking',
	'category',
	'difficulty',
	'topic',
	'subtopic',
	'passage_id',
];

export function nextValues( values ) {
	const next = blankValues();

	STICKY.forEach( ( field ) => {
		next[ field ] = values[ field ];
	} );

	return withRows( next );
}
