import { blankAnswer, blankValues, fromServer, withRows } from './values';

export const initialState = {
	id: 0,
	values: blankValues(),
	saved: blankValues(),
	updatedAt: null,
	canEdit: true,
	editable: true,
	fromLearnDash: false,
	answered: 0,
	quizzes: [],
	problems: {},
	status: 'idle',
	message: '',
	conflict: null,
	savedAt: null,
};

function opened( payload, status ) {
	const values = fromServer( payload.question );

	return {
		...initialState,
		id: payload.id,
		values,
		saved: values,
		updatedAt: payload.updated_at,
		canEdit: payload.can_edit,
		editable: payload.editable,
		fromLearnDash: Boolean( payload.from_learndash ),
		answered: payload.answered,
		quizzes: payload.quizzes,
		status,
		savedAt: status === 'saved' ? Date.now() : null,
	};
}

function setAnswer( values, index, patch ) {
	return {
		...values,
		answers: values.answers.map( ( answer, i ) =>
			i === index ? { ...answer, ...patch } : answer
		),
	};
}

function markCorrect( values, index ) {
	if ( values.type === 'true_false' ) {
		return index > 1
			? values
			: { ...values, tf_correct: index === 0 ? 'true' : 'false' };
	}

	if ( index >= values.answers.length ) {
		return values;
	}

	if ( values.type === 'single' ) {
		return {
			...values,
			answers: values.answers.map( ( answer, i ) => ( {
				...answer,
				correct: i === index,
			} ) ),
		};
	}

	if ( values.type === 'multiple' || values.type === 'free_answer' ) {
		return setAnswer( values, index, {
			correct: ! values.answers[ index ].correct,
		} );
	}

	return values;
}

export function reducer( state, action ) {
	switch ( action.type ) {
		case 'open':
			return opened( action.payload, 'idle' );
		case 'saved': {
			const next = opened( action.payload, 'saved' );
			// Typing made while the save was in flight is kept; the screen
			// then shows as dirty against the server copy.
			if ( action.sent && state.values !== action.sent ) {
				return { ...next, values: state.values };
			}
			return next;
		}
		case 'new': {
			const values = action.values || blankValues();
			return { ...initialState, values, saved: values };
		}
		case 'restore':
			return {
				...state,
				values: action.values,
				updatedAt:
					'updatedAt' in action ? action.updatedAt : state.updatedAt,
			};
		case 'change': {
			const values = { ...state.values, [ action.field ]: action.value };
			return {
				...state,
				values: action.field === 'type' ? withRows( values ) : values,
			};
		}
		case 'changeAnswer':
			if (
				action.field === 'correct' &&
				action.value &&
				state.values.type === 'single'
			) {
				return {
					...state,
					values: markCorrect( state.values, action.index ),
				};
			}
			return {
				...state,
				values: setAnswer( state.values, action.index, {
					[ action.field ]: action.value,
				} ),
			};
		case 'addAnswer':
			return {
				...state,
				values: {
					...state.values,
					answers: [ ...state.values.answers, blankAnswer() ],
				},
			};
		case 'removeAnswer':
			return {
				...state,
				values: {
					...state.values,
					answers: state.values.answers.filter(
						( a, i ) => i !== action.index
					),
				},
			};
		case 'markCorrect':
			return {
				...state,
				values: markCorrect( state.values, action.index ),
			};
		case 'saving':
			return { ...state, status: 'saving', message: '', conflict: null };
		case 'invalid':
			return { ...state, status: 'invalid', problems: action.problems };
		case 'problems':
			return { ...state, problems: action.problems };
		case 'conflict':
			return { ...state, status: 'conflict', conflict: action.current };
		case 'failed':
			return { ...state, status: 'failed', message: action.message };
		default:
			return state;
	}
}
