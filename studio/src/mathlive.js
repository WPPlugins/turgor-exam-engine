/**
 * MathLive is about a megabyte, so it is fetched the first time the formula
 * popup opens - authors who never write a formula never load it.
 */
let loading = null;

export function loadMathLive( { script, fonts } ) {
	if ( loading ) {
		return loading;
	}

	loading = new Promise( ( resolve, reject ) => {
		const fail = () => {
			loading = null;
			tag.remove();
			reject( new Error( 'MathLive did not load.' ) );
		};
		const tag = document.createElement( 'script' );

		tag.src = script;
		// A page with an AMD loader makes the UMD skip window.MathLive; the popup then falls back to code.
		tag.onload = () => {
			const MathLive = window.MathLive;
			if ( ! MathLive ) {
				fail();
				return;
			}
			MathLive.MathfieldElement.fontsDirectory = fonts;
			MathLive.MathfieldElement.soundsDirectory = null;
			resolve( MathLive );
		};
		tag.onerror = fail;
		document.head.appendChild( tag );
	} );

	return loading;
}

export function resetMathLive() {
	loading = null;
}
