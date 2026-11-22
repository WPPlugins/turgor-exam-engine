import { Button, Modal, Notice, TabPanel } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { PALETTE, previewLatex } from '../formulas';
import { formulaProblem } from '../mathCheck';
import { defaultRender } from '../mathHtml';
import { loadMathLive } from '../mathlive';
import { recallRecent, rememberRecent } from '../recentFormulas';

function Drawn( { latex } ) {
	return (
		<span
			aria-hidden="true"
			// KaTeX output for our own palette strings and the author's recent formulas from local storage.
			dangerouslySetInnerHTML={ {
				__html: defaultRender( previewLatex( latex ), false ),
			} }
		/>
	);
}

export default function FormulaPopup( {
	initial,
	settings,
	onInsert,
	onClose,
} ) {
	const hostRef = useRef( null );
	const fieldRef = useRef( null );
	const [ latex, setLatex ] = useState( initial?.latex || '' );
	const [ display, setDisplay ] = useState( !! initial?.display );
	const [ showCode, setShowCode ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const [ recent, setRecent ] = useState( () =>
		recallRecent( settings.userId )
	);

	useEffect( () => {
		let live = true;

		loadMathLive( settings.mathlive )
			.then( () => {
				if ( ! live || ! hostRef.current ) {
					return;
				}
				const field = document.createElement( 'math-field' );
				field.value = initial?.latex || '';
				field.setAttribute(
					'aria-label',
					__( 'Formula', 'turgor-exam-engine' )
				);
				field.addEventListener( 'input', () => {
					setLatex( field.value );
					setProblem( null );
				} );
				// MathLive uses Escape itself (to leave a mode or close its
				// menus), so in the field it must not reach the Modal, which
				// closes on an Escape nobody has handled.
				field.addEventListener( 'keydown', ( event ) => {
					if ( event.key === 'Escape' ) {
						event.preventDefault();
					}
				} );
				hostRef.current.appendChild( field );
				fieldRef.current = field;
				field.focus();
			} )
			.catch( () => {
				if ( live ) {
					setFailed( true );
					setShowCode( true );
				}
			} );

		return () => {
			live = false;
			fieldRef.current?.remove();
			fieldRef.current = null;
		};
		// Built once per opening; `initial` and `settings` do not change while open.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const setValue = ( value ) => {
		setLatex( value );
		setProblem( null );
		if ( fieldRef.current ) {
			fieldRef.current.value = value;
			fieldRef.current.focus();
		}
	};

	// Typing in the code box must not move focus or be re-serialised by the field.
	const typeCode = ( value ) => {
		setLatex( value );
		setProblem( null );
		if ( fieldRef.current ) {
			fieldRef.current.value = value;
		}
	};

	const insertSnippet = ( snippet ) => {
		const field = fieldRef.current;
		if ( ! field ) {
			setValue( latex + snippet.replace( /#\?/g, '' ) );
			return;
		}
		field.executeCommand( [
			'insert',
			snippet,
			{ selectionMode: 'placeholder' },
		] );
		field.focus();
		setLatex( field.value );
	};

	const submit = () => {
		// `latex` follows every edit (the field's input event, the palette,
		// the code box), and is the formula as written until one: the
		// field's own value is MathLive's re-serialisation of it.
		const value = latex.trim();
		if ( ! value ) {
			return;
		}
		// MathLive writes an empty box as \placeholder{}, which KaTeX
		// does not know.
		if ( value.includes( '\\placeholder' ) ) {
			setProblem(
				__( 'Fill in the empty boxes first.', 'turgor-exam-engine' )
			);
			return;
		}
		const message = formulaProblem( value, display );
		if ( message ) {
			setProblem( message );
			return;
		}
		setRecent( rememberRecent( settings.userId, value ) );
		onInsert( value, display );
	};

	return (
		<Modal
			title={ __( 'Formula', 'turgor-exam-engine' ) }
			onRequestClose={ onClose }
			shouldCloseOnClickOutside={ false }
			className="tg-studio__formula"
			size="large"
		>
			{ failed && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The visual editor could not load. You can still write the formula as LaTeX below.',
						'turgor-exam-engine'
					) }
				</Notice>
			) }
			<div ref={ hostRef } className="tg-studio__formula-field" />
			<TabPanel
				className="tg-studio__palette"
				tabs={ PALETTE.map( ( tab ) => ( {
					name: tab.name,
					title: tab.label,
				} ) ) }
			>
				{ ( tab ) => {
					const group = PALETTE.find(
						( item ) => item.name === tab.name
					);
					return (
						<div>
							<div className="tg-studio__palette-items">
								{ group.items.map( ( item ) => (
									<Button
										key={ item.latex }
										label={ item.name }
										onClick={ () =>
											insertSnippet( item.latex )
										}
									>
										<Drawn latex={ item.latex } />
									</Button>
								) ) }
							</div>
							{ group.ready.length > 0 && (
								<div className="tg-studio__palette-ready">
									<h3>
										{ __(
											'Ready-made',
											'turgor-exam-engine'
										) }
									</h3>
									{ group.ready.map( ( item ) => (
										<Button
											key={ item.latex }
											variant="secondary"
											onClick={ () =>
												setValue( item.latex )
											}
										>
											{ item.name }
										</Button>
									) ) }
								</div>
							) }
						</div>
					);
				} }
			</TabPanel>
			{ recent.length > 0 && (
				<div className="tg-studio__palette-recent">
					<h3>{ __( 'Recently used', 'turgor-exam-engine' ) }</h3>
					{ recent.map( ( item ) => (
						<Button
							key={ item }
							label={ item }
							onClick={ () => setValue( item ) }
						>
							<Drawn latex={ item } />
						</Button>
					) ) }
				</div>
			) }
			<fieldset className="tg-studio__formula-mode">
				<legend>{ __( 'Place it', 'turgor-exam-engine' ) }</legend>
				{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the radio is nested inside */ }
				<label>
					<input
						type="radio"
						checked={ ! display }
						onChange={ () => setDisplay( false ) }
					/>
					{ __( 'Inline', 'turgor-exam-engine' ) }
				</label>
				{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the radio is nested inside */ }
				<label>
					<input
						type="radio"
						checked={ display }
						onChange={ () => setDisplay( true ) }
					/>
					{ __( 'On its own line', 'turgor-exam-engine' ) }
				</label>
			</fieldset>
			<Button
				variant="link"
				onClick={ () => setShowCode( ! showCode ) }
				disabled={ failed }
			>
				{ showCode
					? __( 'Hide code', 'turgor-exam-engine' )
					: __( 'Code', 'turgor-exam-engine' ) }
			</Button>
			{ showCode && (
				<textarea
					className="tg-studio__formula-code"
					aria-label={ __(
						'Formula as LaTeX',
						'turgor-exam-engine'
					) }
					rows={ 3 }
					value={ latex }
					onChange={ ( event ) => typeCode( event.target.value ) }
				/>
			) }
			{ problem && (
				<Notice status="error" isDismissible={ false }>
					{ problem }
				</Notice>
			) }
			<div className="tg-studio__popup-actions">
				<Button
					variant="primary"
					onClick={ submit }
					disabled={ ! latex.trim() }
				>
					{ __( 'Insert', 'turgor-exam-engine' ) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'turgor-exam-engine' ) }
				</Button>
			</div>
		</Modal>
	);
}
