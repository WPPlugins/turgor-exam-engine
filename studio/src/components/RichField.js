import {
	flushSync,
	useContext,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	defaultRender,
	formulaSpan,
	renderFormulas,
	toEditable,
	toStored,
} from '../mathHtml';
import { ToolsContext } from '../tools';

const FULL_TOOLBAR =
	'bold italic subscript superscript | bullist numlist table | tgformula tgchemistry tgimage | removeformat';
const LINE_TOOLBAR =
	'bold italic subscript superscript | tgformula tgchemistry tgimage';

// After an insert that ends in a subscript or superscript (H₂SO₄), the caret
// is at the end of it, and what is typed next would join it. TinyMCE's own
// way out of a format at the caret (the one its toolbar buttons use) puts the
// caret just after, in plain text.
function leaveScripts( editor ) {
	for ( let depth = 0; depth < 5; depth++ ) {
		const rng = editor.selection.getRng();
		let node = rng.startContainer;
		if ( node.nodeType === 1 && rng.startOffset > 0 ) {
			// The caret sits between nodes: look at the one before it.
			node = node.childNodes[ rng.startOffset - 1 ];
		}
		const script = editor.dom.getParent(
			node,
			'sub,sup',
			editor.getBody()
		);
		if ( ! script ) {
			return;
		}
		// Inserted in the middle of the author's own subscript: stay in it.
		const after = script.ownerDocument.createRange();
		after.setStart( rng.startContainer, rng.startOffset );
		after.setEnd( script, script.childNodes.length );
		if ( after.toString() !== '' ) {
			return;
		}
		editor.selection.select( script, true );
		editor.selection.collapse( false );
		editor.formatter.remove(
			script.nodeName === 'SUB' ? 'subscript' : 'superscript'
		);
	}
}

export function editorSettings( { host, singleLine, tablePlugin } ) {
	return {
		target: host,
		inline: true,
		menubar: false,
		branding: false,
		plugins: singleLine ? 'paste' : 'lists paste',
		external_plugins:
			! singleLine && tablePlugin ? { table: tablePlugin } : {},
		toolbar: singleLine ? LINE_TOOLBAR : FULL_TOOLBAR,
		forced_root_block: singleLine ? false : 'p',
		entity_encoding: 'raw',
		convert_urls: false,
		extended_valid_elements:
			'span[class|contenteditable|data-latex|data-display|data-delim]',
		paste_webkit_styles: 'none',
	};
}

// One formatted field. Shown rendered; edited by an inline TinyMCE (the copy
// WordPress bundles) only while focused, so a question with a dozen fields
// still costs one editor.
export default function RichField( {
	label,
	value,
	onChange,
	singleLine = false,
	onEnter,
	readOnly = false,
	hostProps = {},
} ) {
	const tools = useContext( ToolsContext );
	const hostRef = useRef( null );
	const editorRef = useRef( null );
	const starting = useRef( false );
	// The editor has finished loading (init_instance_callback ran).
	const ready = useRef( false );
	// Focus left the field while the editor was still loading.
	const leftEarly = useRef( false );
	// A mouse press on the field not yet released: stops listening for it.
	const pressed = useRef( null );
	// While the field's content is being replaced from outside: no emits.
	const quiet = useRef( false );
	// The stored form of the content as the editor first showed it.
	const pristine = useRef( null );
	const sent = useRef( value );
	const [ active, setActive ] = useState( false );
	// TinyMCE is not on the page: the stored HTML is edited in a plain box.
	const [ plain, setPlain ] = useState( false );
	const latest = useRef( {} );
	latest.current = { onChange, onEnter, tools, value };

	useEffect( () => {
		if ( ! active && ! plain && hostRef.current ) {
			hostRef.current.innerHTML = toEditable( value, defaultRender );
		}
	}, [ value, active, plain ] );

	useEffect( () => {
		// The question changed under a live editor (Save & next, opening
		// another question): show the new one rather than the old.
		const editor = editorRef.current;
		if ( active && editor && ready.current && value !== sent.current ) {
			replaceContent( editor, value );
		}
	} );

	useEffect(
		() => () => {
			// Going away: drop the editor without reporting anything.
			pressed.current?.();
			const editor = editorRef.current;
			editorRef.current = null;
			editor?.remove();
		},
		[]
	);

	const emit = ( editor, sync = false ) => {
		if ( quiet.current ) {
			return;
		}
		const html = toStored( editor.getContent() );
		if ( html !== sent.current ) {
			sent.current = html;
			if ( sync ) {
				flushSync( () => latest.current.onChange( html ) );
			} else {
				latest.current.onChange( html );
			}
		}
	};

	const replaceContent = ( editor, html ) => {
		quiet.current = true;
		try {
			sent.current = html;
			editor.setContent( toEditable( html, defaultRender ) );
			editor.undoManager.clear?.();
			editor.setDirty( false );
			pristine.current = toStored( editor.getContent() );
		} finally {
			quiet.current = false;
		}
	};

	const deactivate = () => {
		const editor = editorRef.current;
		if ( ! editor ) {
			return;
		}
		if ( editor.isDirty() ) {
			emit( editor );
		}
		editorRef.current = null;
		starting.current = false;
		ready.current = false;
		editor.remove();
		setActive( false );
	};

	// Removing the editor inside its own blur handler breaks TinyMCE: its own
	// blur handling (the undo manager) runs after ours and reads the removed
	// body. So the editor goes once the blur has been handled.
	const deactivateLater = ( editor ) =>
		setTimeout( () => {
			if (
				editorRef.current !== editor ||
				latest.current.tools?.isOpen?.() ||
				hostRef.current?.contains(
					hostRef.current.ownerDocument.activeElement
				)
			) {
				return;
			}
			deactivate();
		} );

	const failed = () => {
		if ( starting.current && ! editorRef.current ) {
			starting.current = false;
			setActive( false );
		}
	};

	const activate = () => {
		const host = hostRef.current;
		const tinymce = window.tinymce;

		if (
			readOnly ||
			starting.current ||
			! host ||
			host.closest( 'fieldset:disabled' )
		) {
			return;
		}

		if ( ! tinymce ) {
			// WordPress did not print TinyMCE (or it failed to load): the
			// field is still editable, as HTML.
			setPlain( true );
			return;
		}

		starting.current = true;
		ready.current = false;
		leftEarly.current = false;
		sent.current = latest.current.value;

		const base = window.wp?.editor?.getDefaultSettings?.()?.tinymce || {};
		if ( base.baseURL ) {
			tinymce.baseURL = base.baseURL;
			tinymce.suffix = base.suffix || '.min';
		}
		// The site's language and direction, as WordPress set them for its
		// own editors (its translations are printed with TinyMCE).
		const locale = {};
		[ 'language', 'directionality', 'cache_suffix' ].forEach( ( key ) => {
			if ( base[ key ] ) {
				locale[ key ] = base[ key ];
			}
		} );

		setActive( true );

		let started;
		try {
			started = tinymce.init( {
				...editorSettings( {
					host,
					singleLine,
					tablePlugin: latest.current.tools?.settings?.tablePlugin,
				} ),
				...locale,
				setup,
				init_instance_callback: onReady,
			} );
		} catch {
			failed();
			return;
		}
		// A failed start (or one that never reached setup) must not leave
		// the field stuck as starting.
		Promise.resolve( started ).then( failed, failed );
	};

	const setup = ( editor ) => {
		editorRef.current = editor;

		const afterInsert = () => {
			editor.undoManager.add();
			editor.setDirty( true );
			emit( editor );
		};

		const ask = ( request, insert ) => {
			const toolsNow = latest.current.tools;
			if ( ! toolsNow || ! toolsNow[ request.kind ] ) {
				return;
			}
			const bookmark = editor.selection.getBookmark( 2, true );
			const done = ( result ) => {
				if ( editorRef.current !== editor ) {
					return;
				}
				editor.focus();
				editor.selection.moveToBookmark( bookmark );
				if ( request.target ) {
					editor.selection.select( request.target );
				}
				if ( result ) {
					insert( result );
					afterInsert();
				}
			};
			// A popup that fails counts as cancelled.
			toolsNow[ request.kind ]( request.initial ).then( done, () =>
				done( null )
			);
		};

		const formula = ( initial = null, target = null ) =>
			ask( { kind: 'formula', initial, target }, ( result ) => {
				editor.insertContent(
					formulaSpan( result.latex, result.display, result.delim )
				);
				renderFormulas( editor.getBody(), defaultRender );
			} );
		const chemistry = () =>
			ask( { kind: 'chemistry' }, ( html ) => {
				editor.insertContent( html );
				leaveScripts( editor );
			} );
		const image = () =>
			ask( { kind: 'image' }, ( picked ) => {
				editor.insertContent(
					editor.dom.createHTML( 'img', {
						src: picked.url,
						alt: picked.alt,
						width: picked.width,
						height: picked.height,
					} )
				);
				leaveScripts( editor );
			} );

		editor.addButton( 'tgformula', {
			text: '∑',
			tooltip: __( 'Formula (Ctrl+M)', 'turgor-exam-engine' ),
			onclick: () => formula(),
		} );
		editor.addButton( 'tgchemistry', {
			text: 'H₂O',
			tooltip: __(
				'Chemical formula (Ctrl+Shift+M)',
				'turgor-exam-engine'
			),
			onclick: chemistry,
		} );
		editor.addButton( 'tgimage', {
			icon: 'image',
			tooltip: __( 'Image from the media library', 'turgor-exam-engine' ),
			onclick: image,
		} );
		editor.addShortcut(
			'meta+m',
			__( 'Formula', 'turgor-exam-engine' ),
			() => formula()
		);
		editor.addShortcut(
			'meta+shift+m',
			__( 'Chemical formula', 'turgor-exam-engine' ),
			chemistry
		);

		editor.on( 'click', ( event ) => {
			const span = event.target?.closest?.( '.tg-formula' );
			if ( span ) {
				event.preventDefault();
				formula(
					{
						latex: span.getAttribute( 'data-latex' ),
						display: span.getAttribute( 'data-display' ) === '1',
						delim: span.getAttribute( 'data-delim' ),
					},
					span
				);
			}
		} );
		// TinyMCE parses content through its schema, which drops
		// KaTeX's markup; the LaTeX in data-latex survives, so the
		// drawing is put back after every load.
		editor.on( 'SetContent', () =>
			renderFormulas( editor.getBody(), defaultRender )
		);
		// TinyMCE marks the editor dirty only after 'input' (on keyup)
		// and after our 'ExecCommand' handler; 'change' comes once it
		// has, so it is the one that catches the first edit.
		editor.on( 'input undo redo ExecCommand change', () => {
			if ( editor.isDirty() ) {
				emit( editor );
			}
		} );
		editor.on( 'keydown', ( event ) => {
			if (
				event.key !== 'Enter' ||
				event.isComposing ||
				event.keyCode === 229
			) {
				return;
			}
			if ( event.ctrlKey || event.metaKey ) {
				// The Studio's save shortcuts: report the latest text
				// now, so the save sees it, and keep TinyMCE from
				// adding a line. The event still reaches the window.
				flush( editor );
				event.preventDefault();
				return;
			}
			if ( singleLine ) {
				// A one-line field takes no line break, with Shift or not.
				event.preventDefault();
				if ( ! event.shiftKey && ! event.altKey ) {
					latest.current.onEnter?.();
				}
			}
		} );
		editor.on( 'blur', () => deactivateLater( editor ) );
	};

	const flush = ( editor ) => {
		if (
			editor.isDirty() ||
			toStored( editor.getContent() ) !== pristine.current
		) {
			emit( editor, true );
		}
	};

	const onReady = ( editor ) => {
		ready.current = true;
		pristine.current = toStored( editor.getContent() );
		if ( latest.current.value !== sent.current ) {
			replaceContent( editor, latest.current.value );
		}
		if ( leftEarly.current ) {
			// Focus moved on while the editor loaded: do not pull it back.
			deactivateLater( editor );
			return;
		}
		if (
			editor.hasFocus?.() &&
			editor.editorManager?.focusedEditor !== editor
		) {
			// The field took focus before the editor was there, so TinyMCE
			// never saw it arrive, and focusing a focused field sends no
			// event. Its focus manager listens for focusin; the 'focus' it
			// fires in turn is what draws the inline toolbar.
			editor.fire( 'focusin' );
			return;
		}
		editor.focus();
	};

	// The editor starts once a press is over. Started on mousedown, it
	// would be loading when the mouseup comes, and TinyMCE's page mouseup
	// handler then reads the body it has not set yet. Released anywhere
	// (a drag may end outside the field, with no click), the field starts
	// if it still has focus.
	const onMouseDown = () => {
		const host = hostRef.current;
		if ( pressed.current || ! host ) {
			return;
		}
		const doc = host.ownerDocument;
		const release = () => {
			pressed.current?.();
			// After the click that follows this mouseup, too.
			setTimeout( () => {
				if ( host.contains( doc.activeElement ) ) {
					activate();
				}
			} );
		};
		// An HTML5 drag (of an image or a selection) ends in dragend, with
		// no mouseup.
		doc.addEventListener( 'mouseup', release, true );
		doc.addEventListener( 'dragend', release, true );
		pressed.current = () => {
			doc.removeEventListener( 'mouseup', release, true );
			doc.removeEventListener( 'dragend', release, true );
			pressed.current = null;
		};
	};

	// Focus from the keyboard starts the editor; focus from a press waits
	// for the release.
	const onHostFocus = () => {
		if ( ! pressed.current ) {
			activate();
		}
	};

	const onHostBlur = () => {
		// A press whose release never came does not hold the field.
		pressed.current?.();
		if ( starting.current && ! ready.current ) {
			leftEarly.current = true;
		}
	};

	if ( plain ) {
		return (
			<div className="tg-studio__rich tg-studio__rich--plain">
				<textarea
					{ ...hostProps }
					className="tg-studio__rich-plain"
					aria-label={ label }
					rows={ singleLine ? 1 : 4 }
					value={ value }
					// Opened by focusing the field: focus follows into the box.
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus
					onChange={ ( event ) => onChange( event.target.value ) }
					onKeyDown={ ( event ) => {
						if (
							singleLine &&
							event.key === 'Enter' &&
							! event.ctrlKey &&
							! event.metaKey &&
							! event.nativeEvent.isComposing
						) {
							event.preventDefault();
							if ( ! event.shiftKey && ! event.altKey ) {
								onEnter?.();
							}
						}
					} }
					onBlur={ () => setPlain( false ) }
				/>
				<p className="description">
					{ __(
						'The formatting tools did not load, so this field shows its HTML.',
						'turgor-exam-engine'
					) }
				</p>
			</div>
		);
	}

	return (
		<div
			className={ [
				'tg-studio__rich',
				singleLine ? 'tg-studio__rich--line' : '',
				active ? 'is-active' : '',
			].join( ' ' ) }
		>
			<div
				{ ...hostProps }
				ref={ hostRef }
				className="tg-studio__rich-host"
				role="textbox"
				aria-label={ label }
				aria-multiline={ ! singleLine }
				aria-readonly={ readOnly }
				tabIndex={ readOnly ? -1 : 0 }
				onFocus={ onHostFocus }
				onMouseDown={ onMouseDown }
				onBlur={ onHostBlur }
			/>
		</div>
	);
}
