import { Button, Modal } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export function LeaveDialog( { onSave, onDiscard, onStay } ) {
	return (
		<Modal
			title={ __( 'Save your changes?', 'turgor-exam-engine' ) }
			onRequestClose={ onStay }
		>
			<p>
				{ __(
					'This question has changes that are not saved.',
					'turgor-exam-engine'
				) }
			</p>
			<div className="tg-studio__dialog-actions">
				<Button variant="primary" onClick={ onSave }>
					{ __( 'Save', 'turgor-exam-engine' ) }
				</Button>
				<Button variant="secondary" onClick={ onDiscard }>
					{ __( 'Discard changes', 'turgor-exam-engine' ) }
				</Button>
				<Button variant="tertiary" onClick={ onStay }>
					{ __( 'Stay', 'turgor-exam-engine' ) }
				</Button>
			</div>
		</Modal>
	);
}

export function ConflictDialog( { onKeepMine, onLoadTheirs } ) {
	return (
		<Modal
			title={ __(
				'Someone else saved this question',
				'turgor-exam-engine'
			) }
			isDismissible={ false }
			onRequestClose={ () => {} }
		>
			<p>
				{ __(
					'It was saved by someone else after you opened it. Keep your version and replace theirs, or load theirs and lose your changes.',
					'turgor-exam-engine'
				) }
			</p>
			<div className="tg-studio__dialog-actions">
				<Button variant="primary" onClick={ onKeepMine }>
					{ __( 'Keep mine', 'turgor-exam-engine' ) }
				</Button>
				<Button variant="secondary" onClick={ onLoadTheirs }>
					{ __( 'Load theirs', 'turgor-exam-engine' ) }
				</Button>
			</div>
		</Modal>
	);
}
