import apiFetch from '@wordpress/api-fetch';

const BASE = '/turgee/v1';

export function normalizeError( error ) {
	const status = error && error.data ? error.data.status : undefined;
	const message = ( error && error.message ) || '';

	if ( status === 422 ) {
		return {
			kind: 'invalid',
			problems: error.data.problems || [],
			message,
		};
	}

	if ( status === 409 && error.data.current ) {
		return { kind: 'conflict', current: error.data.current, message };
	}

	if ( ( error && error.code === 'fetch_error' ) || status === undefined ) {
		return { kind: 'network', message };
	}

	return { kind: 'refused', message };
}

function call( options ) {
	return apiFetch( options ).catch( ( error ) => {
		throw normalizeError( error );
	} );
}

function query( params ) {
	const set = Object.entries( params ).filter(
		( [ , value ] ) => value !== '' && value !== null && value !== undefined
	);
	return set.length ? '?' + new URLSearchParams( set ).toString() : '';
}

export const listQuestions = ( filters, page ) =>
	call( { path: `${ BASE }/questions${ query( { ...filters, page } ) }` } );
export const getQuestion = ( id ) =>
	call( { path: `${ BASE }/questions/${ id }` } );
export const getMeta = () => call( { path: `${ BASE }/question-meta` } );
export const createQuestion = ( question ) =>
	call( { path: `${ BASE }/questions`, method: 'POST', data: { question } } );
export const updateQuestion = ( id, question, updatedAt ) =>
	call( {
		path: `${ BASE }/questions/${ id }`,
		method: 'PUT',
		data: { question, updated_at: updatedAt },
	} );
export const validateQuestion = ( question ) =>
	call( {
		path: `${ BASE }/questions/validate`,
		method: 'POST',
		data: { question },
	} );
export const duplicateQuestion = ( id ) =>
	call( { path: `${ BASE }/questions/${ id }/duplicate`, method: 'POST' } );
export const deleteQuestion = ( id ) =>
	call( { path: `${ BASE }/questions/${ id }`, method: 'DELETE' } );
export const listPassages = ( search ) =>
	call( { path: `${ BASE }/passages${ query( { search } ) }` } );
export const getPassage = ( id ) =>
	call( { path: `${ BASE }/passages/${ id }` } );
export const createPassage = ( passage ) =>
	call( { path: `${ BASE }/passages`, method: 'POST', data: { passage } } );
export const updatePassage = ( id, passage ) =>
	call( {
		path: `${ BASE }/passages/${ id }`,
		method: 'PUT',
		data: { passage },
	} );
