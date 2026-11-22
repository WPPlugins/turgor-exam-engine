export function isEditingTarget( element ) {
	if ( ! element || ! element.tagName ) {
		return false;
	}

	return (
		[ 'INPUT', 'TEXTAREA', 'SELECT' ].includes( element.tagName ) ||
		element.isContentEditable === true
	);
}

/**
 * Whether a key was pressed inside a popup, the media library or one of
 * TinyMCE's dialogs and menus, which own their keys.
 * @param {Element} target The event target.
 * @return {boolean} True inside a popup.
 */
export function insidePopup( target ) {
	return !! target?.closest?.(
		'.components-modal__screen-overlay, .media-modal, .mce-window, .mce-menu, .mce-floatpanel'
	);
}

/**
 * Alt+digit uses `code`, the key's position: on a Mac, Alt+1 types "¡".
 * @param {KeyboardEvent} event   The keydown event.
 * @param {boolean}       editing Whether focus is in a text control.
 */
export function commandFor( event, editing ) {
	const mod = event.ctrlKey || event.metaKey;

	if ( mod && event.key === 'Enter' ) {
		return event.shiftKey ? 'saveNext' : 'save';
	}

	if ( mod && ! event.shiftKey && ! event.altKey && event.code === 'KeyD' ) {
		return 'duplicate';
	}

	const digit = /^Digit([1-9])$/.exec( event.code || '' );

	if ( event.altKey && ! mod && digit ) {
		return `correct:${ Number( digit[ 1 ] ) - 1 }`;
	}

	if ( event.key === '/' && ! mod && ! event.altKey && ! editing ) {
		return 'search';
	}

	return null;
}
