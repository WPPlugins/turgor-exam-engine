import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Field from './Field';
import RichField from './RichField';

let nextId = 0;

/**
 * The reading passage pinned above the editor. Its text is shared: saving it
 * changes it for every question listed under it.
 * @param {Object}                                 props
 * @param {Object}                                 props.passage
 * @param {Object}                                 props.problems
 * @param {boolean}                                props.saving
 * @param {boolean}                                props.readOnly
 * @param {boolean}                                props.questionReadOnly Whether the question itself cannot be changed.
 * @param {(id: number) => void}                   props.onOpenQuestion
 * @param {(field: string, value: string) => void} props.onChange
 * @param {() => void}                             props.onSave
 * @param {() => void}                             props.onDetach
 */
export default function PassagePanel( {
	passage,
	problems,
	saving,
	readOnly,
	questionReadOnly,
	onOpenQuestion,
	onChange,
	onSave,
	onDetach,
} ) {
	const isNew = passage.id === null;
	const [ headingId ] = useState( () => `tg-studio-passage-${ ++nextId }` );

	return (
		<section className="tg-studio__passage" aria-labelledby={ headingId }>
			<h3 id={ headingId }>
				{ isNew
					? __( 'New passage set', 'turgor-exam-engine' )
					: __( 'Reading passage', 'turgor-exam-engine' ) }
			</h3>
			{ readOnly && (
				<p className="description">
					{ __(
						'Only someone who may change every question in this passage can change it.',
						'turgor-exam-engine'
					) }
				</p>
			) }
			<Field
				label={ __( 'Passage title', 'turgor-exam-engine' ) }
				problems={ problems.title }
			>
				<input
					type="text"
					className="regular-text"
					value={ passage.title }
					disabled={ readOnly }
					onChange={ ( event ) =>
						onChange( 'title', event.target.value )
					}
				/>
			</Field>
			<Field
				label={ __( 'Passage text', 'turgor-exam-engine' ) }
				problems={ problems.text }
				rich
			>
				<RichField
					label={ __( 'Passage text', 'turgor-exam-engine' ) }
					value={ passage.text }
					readOnly={ readOnly }
					onChange={ ( html ) => onChange( 'text', html ) }
				/>
			</Field>
			{ passage.questions.length > 0 && (
				<p className="tg-studio__passage-questions">
					{ __( 'Questions in this passage:', 'turgor-exam-engine' ) }{ ' ' }
					{ passage.questions.map( ( question, index ) => (
						<span key={ question.id }>
							{ index > 0 && ', ' }
							<a
								href={ `#/q/${ question.id }` }
								onClick={ ( event ) => {
									event.preventDefault();
									onOpenQuestion( question.id );
								} }
							>
								{ `#${ question.id } ${ question.title }` }
							</a>
						</span>
					) ) }
				</p>
			) }
			<div className="tg-studio__passage-actions">
				{ ! readOnly && (
					<Button
						variant="secondary"
						isBusy={ saving }
						disabled={ saving }
						onClick={ onSave }
					>
						{ __( 'Save passage', 'turgor-exam-engine' ) }
					</Button>
				) }
				{ ! questionReadOnly && (
					<Button
						variant="link"
						disabled={ saving }
						onClick={ onDetach }
					>
						{ isNew
							? __( 'Close passage', 'turgor-exam-engine' )
							: __(
									'Take this question off the passage',
									'turgor-exam-engine'
								) }
					</Button>
				) }
			</div>
		</section>
	);
}
