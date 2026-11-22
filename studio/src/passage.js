/** A passage being written: nothing saved yet. */
export function blankPassage() {
	return {
		id: null,
		title: '',
		text: '',
		questions: [],
		canEdit: true,
		saved: { title: '', text: '' },
	};
}

/**
 * A passage as GET /passages/{id} answers it.
 * @param {Object} passage
 */
export function fromServerPassage( passage ) {
	return {
		id: passage.id,
		title: passage.title,
		text: passage.text,
		questions: passage.questions || [],
		canEdit: Boolean( passage.can_edit ),
		saved: { title: passage.title, text: passage.text },
	};
}

/**
 * Whether there is something to save.
 * @param {Object} passage
 */
export function passageDirty( passage ) {
	return (
		passage.title !== passage.saved.title ||
		passage.text !== passage.saved.text
	);
}

/**
 * The server's problems, by field.
 * @param {Array} problems
 */
export function passageProblems( problems ) {
	const byField = {};
	( problems || [] ).forEach( ( { field, message } ) => {
		( byField[ field ] = byField[ field ] || [] ).push( message );
	} );
	return byField;
}
