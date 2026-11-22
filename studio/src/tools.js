import {
	createContext,
	useCallback,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ChemistryPopup from './components/ChemistryPopup';
import FormulaPopup from './components/FormulaPopup';

/**
 * What a formatted field can ask the Studio for: the formula popup, the
 * chemical-formula popup and the media library. Null outside a provider, and
 * then the toolbar buttons do nothing.
 */
export const ToolsContext = createContext( null );

export function ToolsProvider( { settings, children } ) {
	const [ open, setOpen ] = useState( null );
	const openRef = useRef( false );
	const resolveRef = useRef( null );
	// The media library, apart from the popups: one closing does not mean
	// the other has.
	const libraryRef = useRef( false );

	const ask = useCallback(
		( kind, initial = null ) =>
			new Promise( ( resolve ) => {
				// A request still waiting is cancelled, not orphaned.
				resolveRef.current?.( null );
				resolveRef.current = resolve;
				openRef.current = true;
				setOpen( { kind, initial } );
			} ),
		[]
	);

	const finish = ( result ) => {
		const resolve = resolveRef.current;
		resolveRef.current = null;
		openRef.current = false;
		setOpen( null );
		resolve?.( result );
	};

	const image = useCallback(
		() =>
			new Promise( ( resolve ) => {
				const media = window.wp?.media;
				if ( ! media ) {
					resolve( null );
					return;
				}
				if ( libraryRef.current ) {
					// Already open (a second click on the button): one is enough.
					resolve( null );
					return;
				}
				libraryRef.current = true;
				let chosen = null;
				const frame = media( {
					title: __( 'Add an image', 'turgor-exam-engine' ),
					library: { type: 'image' },
					multiple: false,
					button: {
						text: __( 'Insert image', 'turgor-exam-engine' ),
					},
				} );
				frame.on( 'select', () => {
					const picked = frame
						.state()
						.get( 'selection' )
						.first()
						.toJSON();
					chosen = {
						url: picked.url,
						alt: picked.alt || '',
						width: picked.width,
						height: picked.height,
					};
				} );
				// The library closes BEFORE it reports the selection, so the
				// answer waits one tick for 'select'.
				frame.on( 'close', () =>
					setTimeout( () => {
						libraryRef.current = false;
						resolve( chosen );
						frame.dispose?.();
					}, 0 )
				);
				frame.open();
			} ),
		[]
	);

	const value = useMemo(
		() => ( {
			settings,
			isOpen: () => openRef.current || libraryRef.current,
			formula: ( initial ) => ask( 'formula', initial ),
			chemistry: () => ask( 'chemistry' ),
			image,
		} ),
		[ settings, ask, image ]
	);

	return (
		<ToolsContext.Provider value={ value }>
			{ children }
			{ open?.kind === 'formula' && (
				<FormulaPopup
					initial={ open.initial }
					settings={ settings }
					onInsert={ ( latex, display ) =>
						// An edited formula keeps the delimiter it was written with.
						finish( { latex, display, delim: open.initial?.delim } )
					}
					onClose={ () => finish( null ) }
				/>
			) }
			{ open?.kind === 'chemistry' && (
				<ChemistryPopup
					onInsert={ ( html ) => finish( html ) }
					onClose={ () => finish( null ) }
				/>
			) }
		</ToolsContext.Provider>
	);
}
