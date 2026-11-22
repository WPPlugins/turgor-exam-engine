const LIMIT = 10;

export function recentKey( userId ) {
	return `turgee-studio:${ userId }:formulas`;
}

export function recallRecent( userId ) {
	try {
		const list = JSON.parse(
			window.localStorage.getItem( recentKey( userId ) ) || '[]'
		);
		return Array.isArray( list )
			? list
					.filter( ( item ) => typeof item === 'string' )
					.slice( 0, LIMIT )
			: [];
	} catch {
		return [];
	}
}

export function rememberRecent( userId, latex ) {
	const list = [
		latex,
		...recallRecent( userId ).filter( ( item ) => item !== latex ),
	].slice( 0, LIMIT );

	try {
		window.localStorage.setItem(
			recentKey( userId ),
			JSON.stringify( list )
		);
	} catch {
		// Private mode or a full store: the list is a convenience.
	}

	return list;
}
