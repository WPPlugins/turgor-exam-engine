export function parseHash( hash ) {
	const match = /^#\/q\/(\d+)$/.exec( hash || '' );
	return match
		? { view: 'question', id: Number( match[ 1 ] ) }
		: { view: 'new' };
}

export function hashFor( route ) {
	return route.view === 'question' ? `#/q/${ route.id }` : '#/new';
}

/**
 * Whether a save that has just answered still belongs to what is on screen.
 *
 * A save is sent from one route. If the author has since gone elsewhere (Back,
 * or Discard in the leave dialog), the answer, success or error, is about a
 * question that is no longer open and must not touch the screen. Routes are
 * compared by identity: every navigation makes a new route object.
 *
 * @param {Object} startRoute   The route the save was sent from.
 * @param {Object} currentRoute The route on screen now.
 */
export function shouldApplySaveResult( startRoute, currentRoute ) {
	return startRoute === currentRoute;
}
