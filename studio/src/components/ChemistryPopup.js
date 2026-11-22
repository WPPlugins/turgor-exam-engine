import { Button, Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { formatChemistry } from '../chemistry';

export default function ChemistryPopup( { onInsert, onClose } ) {
	const [ text, setText ] = useState( '' );
	const html = formatChemistry( text );
	const insert = () => {
		if ( text.trim() ) {
			onInsert( html );
		}
	};

	return (
		<Modal
			title={ __( 'Chemical formula', 'turgor-exam-engine' ) }
			onRequestClose={ onClose }
			className="tg-studio__chemistry"
		>
			<label htmlFor="tg-studio-chemistry-input">
				{ __( 'Type it plainly', 'turgor-exam-engine' ) }
				<input
					id="tg-studio-chemistry-input"
					type="text"
					className="regular-text"
					// eslint-disable-next-line jsx-a11y/no-autofocus -- the popup exists to type into this box
					autoFocus
					value={ text }
					onChange={ ( event ) => setText( event.target.value ) }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' ) {
							event.preventDefault();
							insert();
						}
					} }
				/>
			</label>
			<p className="description">
				{ __(
					'For example H2SO4, Ca2+, NH4+, 2H2 + O2 -> 2H2O, N2 + 3H2 <=> 2NH3. For an ion of more than one atom, put the charge after ^, like SO4^2-.',
					'turgor-exam-engine'
				) }
			</p>
			<div
				className="tg-studio__chemistry-preview"
				aria-live="polite"
				// formatChemistry escapes everything it does not format.
				dangerouslySetInnerHTML={ { __html: html } }
			/>
			<div className="tg-studio__popup-actions">
				<Button
					variant="primary"
					disabled={ ! text.trim() }
					onClick={ insert }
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
