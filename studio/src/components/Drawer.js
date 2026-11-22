import { createPortal, useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import App from '../App';

const TABBABLE = [
	'a[href]',
	'button:not([disabled])',
	'input:not([disabled]):not([type="hidden"])',
	'select:not([disabled])',
	'textarea:not([disabled])',
	'[contenteditable="true"]',
	'[tabindex]:not([tabindex="-1"])',
].join( ',' );

/**
 * What Tab can reach inside the dialog, in order: shown, enabled, not
 * inside a disabled fieldset.
 *
 * @param {HTMLElement} dialog
 * @return {HTMLElement[]} Focusable elements.
 */
function tabbables( dialog ) {
	return [ ...dialog.querySelectorAll( TABBABLE ) ].filter(
		( el ) =>
			! el.closest( 'fieldset:disabled' ) &&
			! el.closest( '[hidden]' ) &&
			el.getClientRects().length > 0
	);
}

/**
 * The quiz edit screen's "Write a new question": the Studio's editor and
 * preview in a slide-over. The Studio is mounted only while it is open, so
 * its keyboard shortcuts never act on the quiz screen behind it. The dialog
 * is portalled to the body: the button sits inside WordPress's post form, and
 * the editor must neither submit that form nor add fields to it. Each save
 * is announced to the page; quiz-builder.js puts the question on the paper.
 *
 * @param {Object} props
 * @param {Object} props.settings window.turgeeStudio.
 */
export default function Drawer( { settings } ) {
	const [ open, setOpen ] = useState( false );
	const buttonRef = useRef( null );
	const dialogRef = useRef( null );
	const wasOpen = useRef( false );
	const label = __( 'Write a new question', 'turgor-exam-engine' );

	// The drawer is modal: focus goes into it when it opens and back to the
	// button when it closes.
	useEffect( () => {
		if ( open ) {
			dialogRef.current?.focus();
		} else if ( wasOpen.current ) {
			buttonRef.current?.focus();
		}
		wasOpen.current = open;
	}, [ open ] );

	// While open, the quiz screen behind neither scrolls nor takes focus:
	// Tab wraps around inside the drawer. A native listener on the dialog's
	// own element, not React's onKeyDown: the Studio's dialogs (leave, formula)
	// are React portals elsewhere in the page and keep their own focus loop,
	// and React would bubble their keys up to here.
	useEffect( () => {
		const dialog = dialogRef.current;
		if ( ! open || ! dialog ) {
			return;
		}
		const onKeyDown = ( event ) => {
			if ( event.key !== 'Tab' ) {
				return;
			}
			const items = tabbables( dialog );
			if ( items.length === 0 ) {
				event.preventDefault();
				dialog.focus();
				return;
			}
			const first = items[ 0 ];
			const last = items[ items.length - 1 ];
			const active = dialog.ownerDocument.activeElement;
			if ( event.shiftKey && ( active === first || active === dialog ) ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && active === last ) {
				event.preventDefault();
				first.focus();
			}
		};
		dialog.addEventListener( 'keydown', onKeyDown );
		document.body.classList.add( 'tg-studio-drawer-open' );
		return () => {
			dialog.removeEventListener( 'keydown', onKeyDown );
			document.body.classList.remove( 'tg-studio-drawer-open' );
		};
	}, [ open ] );

	return (
		<>
			<Button
				ref={ buttonRef }
				variant="secondary"
				onClick={ () => setOpen( true ) }
			>
				{ label }
			</Button>
			{ open &&
				createPortal(
					<>
						<div className="tg-studio-drawer__backdrop" />
						<div
							ref={ dialogRef }
							className="tg-studio-drawer"
							role="dialog"
							aria-modal="true"
							aria-label={ label }
							tabIndex={ -1 }
						>
							<App
								settings={ {
									...settings,
									embedded: true,
									onSaved: ( payload ) =>
										document.dispatchEvent(
											new window.CustomEvent(
												'turgee:question-saved',
												{ detail: { id: payload.id } }
											)
										),
									onClose: () => setOpen( false ),
								} }
							/>
						</div>
					</>,
					document.body
				) }
		</>
	);
}
