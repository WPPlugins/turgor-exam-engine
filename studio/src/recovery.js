const PREFIX = 'turgee-studio:';

export function keyFor( userId, questionId ) {
	return `${ PREFIX }${ userId }:${ questionId || 'new' }`;
}

// Storage can throw (private windows, full quota): losing the safety copy
// must never stop the editor working.

export function remember( key, values, updatedAt ) {
	try {
		window.localStorage.setItem(
			key,
			JSON.stringify( { at: Date.now(), values, updatedAt } )
		);
	} catch {}
}

export function recall( key ) {
	try {
		const raw = window.localStorage.getItem( key );
		const record = raw ? JSON.parse( raw ) : null;
		return record && record.values ? record : null;
	} catch {
		return null;
	}
}

export function forget( key ) {
	try {
		window.localStorage.removeItem( key );
	} catch {}
}
