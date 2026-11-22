import { Button, Notice } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { hiddenProblems } from '../language';
import Field from './Field';
import LanguagePair from './LanguagePair';
import LanguageSwitch from './LanguageSwitch';
import PassagePicker from './PassagePicker';
import RichField from './RichField';
import TypeFields from './TypeFields';

function statusText( state, dirty ) {
	if ( state.status === 'saving' ) {
		return __( 'Saving…', 'turgor-exam-engine' );
	}
	if ( state.status === 'failed' ) {
		return sprintf(
			/* translators: %s: why the save failed */
			__( 'Not saved: %s', 'turgor-exam-engine' ),
			state.message
		);
	}
	if ( dirty ) {
		return __( 'Unsaved changes', 'turgor-exam-engine' );
	}
	if ( state.status === 'saved' && state.savedAt ) {
		return sprintf(
			/* translators: %s: a time of day */
			__( 'Saved at %s', 'turgor-exam-engine' ),
			new Date( state.savedAt ).toLocaleTimeString()
		);
	}
	return '';
}

function Usage( { quizzes, answered, embedded } ) {
	if ( quizzes.length === 0 && answered === 0 ) {
		return null;
	}

	return (
		<p className="tg-studio__usage">
			{ quizzes.length > 0 &&
				sprintf(
					/* translators: %d: number of quizzes */
					_n(
						'On %d quiz:',
						'On %d quizzes:',
						quizzes.length,
						'turgor-exam-engine'
					),
					quizzes.length
				) + ' ' }
			{ quizzes.map( ( quiz, index ) => (
				<span key={ quiz.id }>
					{ index > 0 && ', ' }
					{ quiz.edit_url ? (
						<a
							href={ quiz.edit_url }
							{ ...( embedded && {
								target: '_blank',
								rel: 'noopener noreferrer',
							} ) }
						>
							{ quiz.title }
						</a>
					) : (
						quiz.title
					) }
				</span>
			) ) }
			{ answered > 0 &&
				' ' +
					sprintf(
						/* translators: %d: number of recorded answers */
						_n(
							'Answered %d time.',
							'Answered %d times.',
							answered,
							'turgor-exam-engine'
						),
						answered
					) }
		</p>
	);
}

export default function Editor( {
	state,
	meta,
	dispatch,
	dirty,
	readOnly,
	onSave,
	onSaveNext,
	onDuplicate,
	onDelete,
	embedded = false,
	language = 'first',
	onLanguage = () => {},
	onAttachPassage = null,
} ) {
	const { values, problems } = state;
	const change = ( field ) => ( event ) =>
		dispatch( {
			type: 'change',
			field,
			value:
				event.target.type === 'checkbox'
					? event.target.checked
					: event.target.value,
		} );
	const count = Object.values( problems ).reduce(
		( n, list ) => n + list.length,
		0
	);
	const knownType = meta.types.some( ( t ) => t.value === values.type );
	const busy = state.status === 'saving';

	// A <div>, not a <form>: in a form, Enter in any one-line box (Marks,
	// Topic, Title) would submit and save. Saving is the button or Ctrl+Enter.
	return (
		<div className="tg-studio__editor">
			<h2>
				{ state.id
					? /* translators: %d: question id */ sprintf(
							__( 'Question #%d', 'turgor-exam-engine' ),
							state.id
						)
					: __( 'New question', 'turgor-exam-engine' ) }
			</h2>
			<LanguageSwitch mode={ language } onChange={ onLanguage } />
			{ hiddenProblems( problems, language ) && (
				<Notice status="warning" isDismissible={ false }>
					{ language === 'second'
						? __(
								'A problem is in the first language.',
								'turgor-exam-engine'
							)
						: __(
								'A problem is in the second language.',
								'turgor-exam-engine'
							) }{ ' ' }
					<Button
						variant="link"
						onClick={ () => onLanguage( 'both' ) }
					>
						{ __( 'Show both languages', 'turgor-exam-engine' ) }
					</Button>
				</Notice>
			) }
			{ readOnly && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'You can only change questions you wrote. Ask an editor or administrator to change this one.',
						'turgor-exam-engine'
					) }
				</Notice>
			) }
			{ ! state.editable && ! readOnly && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: the type as stored */
						__(
							'This question is stored with a type the engine cannot mark (%s), so no quiz with it can open. Choose its type, check its answers and save.',
							'turgor-exam-engine'
						),
						state.saved.type
					) }
				</Notice>
			) }
			{ state.fromLearnDash && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This question came from LearnDash. Running the question import again copies LearnDash’s version over it and undoes edits made here.',
						'turgor-exam-engine'
					) }
				</Notice>
			) }
			{ onAttachPassage && ! readOnly && ! values.passage_id && (
				<PassagePicker onPick={ onAttachPassage } />
			) }
			<Usage
				quizzes={ state.quizzes }
				answered={ state.answered }
				embedded={ embedded }
			/>
			<fieldset disabled={ readOnly }>
				<div className="tg-studio__grid">
					<Field
						label={ __( 'Type', 'turgor-exam-engine' ) }
						problems={ problems.type }
					>
						<select
							value={ values.type }
							onChange={ change( 'type' ) }
						>
							{ ! knownType && (
								<option value={ values.type }>
									{ sprintf(
										/* translators: %s: the type as stored */
										__(
											'%s (cannot be marked)',
											'turgor-exam-engine'
										),
										values.type
									) }
								</option>
							) }
							{ meta.types.map( ( t ) => (
								<option
									key={ t.value }
									value={ t.value }
									title={ t.description }
								>
									{ t.label }
								</option>
							) ) }
						</select>
					</Field>
					<Field
						label={ __( 'Marks', 'turgor-exam-engine' ) }
						problems={ problems.points }
					>
						<input
							type="number"
							min="0.0001"
							step="any"
							className="small-text"
							value={ values.points }
							onChange={ change( 'points' ) }
						/>
					</Field>
					<Field
						label={ __( 'Negative marks', 'turgor-exam-engine' ) }
					>
						<input
							type="number"
							min="0"
							step="any"
							className="small-text"
							placeholder={ __(
								'quiz default',
								'turgor-exam-engine'
							) }
							value={ values.negative_points }
							onChange={ change( 'negative_points' ) }
						/>
					</Field>
					{ meta.pro_active && values.type === 'multiple' && (
						<Field
							label={ __(
								'Partial marks',
								'turgor-exam-engine'
							) }
						>
							<input
								type="checkbox"
								checked={ values.partial_marking }
								onChange={ change( 'partial_marking' ) }
							/>
						</Field>
					) }
				</div>
				<LanguagePair
					mode={ language }
					field="text"
					label={ __( 'Question', 'turgor-exam-engine' ) }
					altLabel={ __(
						'Question, second language',
						'turgor-exam-engine'
					) }
					values={ values }
					problems={ problems }
					dispatch={ dispatch }
					readOnly={ readOnly }
				/>
				<TypeFields
					language={ language }
					values={ values }
					problems={ problems }
					dispatch={ dispatch }
					readOnly={ readOnly }
				/>
				<LanguagePair
					mode={ language }
					field="explanation"
					label={ __( 'Explanation', 'turgor-exam-engine' ) }
					altLabel={ __(
						'Explanation, second language',
						'turgor-exam-engine'
					) }
					values={ values }
					problems={ problems }
					dispatch={ dispatch }
					readOnly={ readOnly }
				/>
				<Field
					label={ __( 'Hint', 'turgor-exam-engine' ) }
					problems={ problems.hint }
					rich
				>
					<RichField
						label={ __( 'Hint', 'turgor-exam-engine' ) }
						value={ values.hint }
						readOnly={ readOnly }
						onChange={ ( html ) =>
							dispatch( {
								type: 'change',
								field: 'hint',
								value: html,
							} )
						}
					/>
				</Field>
				<div className="tg-studio__grid">
					<Field label={ __( 'Category', 'turgor-exam-engine' ) }>
						<input
							type="text"
							list="tg-studio-categories"
							value={ values.category }
							onChange={ change( 'category' ) }
						/>
						<datalist id="tg-studio-categories">
							{ meta.categories.map( ( c ) => (
								<option key={ c.id } value={ c.name } />
							) ) }
						</datalist>
					</Field>
					<Field
						label={ __( 'Difficulty', 'turgor-exam-engine' ) }
						problems={ problems.difficulty }
					>
						<select
							value={ values.difficulty }
							onChange={ change( 'difficulty' ) }
						>
							<option value="">
								{ __( 'Not set', 'turgor-exam-engine' ) }
							</option>
							{ meta.difficulties.map( ( d ) => (
								<option key={ d.value } value={ d.value }>
									{ d.label }
								</option>
							) ) }
						</select>
					</Field>
					<Field label={ __( 'Topic', 'turgor-exam-engine' ) }>
						<input
							type="text"
							list="tg-studio-topics"
							value={ values.topic }
							onChange={ change( 'topic' ) }
						/>
						<datalist id="tg-studio-topics">
							{ meta.topics.map( ( t ) => (
								<option key={ t } value={ t } />
							) ) }
						</datalist>
					</Field>
					<Field label={ __( 'Subtopic', 'turgor-exam-engine' ) }>
						<input
							type="text"
							list="tg-studio-subtopics"
							value={ values.subtopic }
							onChange={ change( 'subtopic' ) }
						/>
						<datalist id="tg-studio-subtopics">
							{ meta.subtopics.map( ( t ) => (
								<option key={ t } value={ t } />
							) ) }
						</datalist>
					</Field>
				</div>
				<Field
					label={ __( 'Title (optional)', 'turgor-exam-engine' ) }
					help={ __(
						'Shown in lists. Left blank, the start of the question is used.',
						'turgor-exam-engine'
					) }
				>
					<input
						type="text"
						value={ values.title }
						onChange={ change( 'title' ) }
					/>
				</Field>
			</fieldset>
			<footer className="tg-studio__footer">
				<span className="tg-studio__status" aria-live="polite">
					{ statusText( state, dirty ) }
				</span>
				{ count > 0 && (
					<span className="tg-studio__count">
						{
							/* translators: %d: number of problems */ sprintf(
								_n(
									'%d problem',
									'%d problems',
									count,
									'turgor-exam-engine'
								),
								count
							)
						}
					</span>
				) }
				<Button
					variant="primary"
					disabled={ readOnly || busy }
					onClick={ onSave }
					label={ __( 'Save', 'turgor-exam-engine' ) }
					shortcut={ {
						display: 'Ctrl+Enter',
						ariaLabel: 'Control+Enter',
					} }
					aria-keyshortcuts="Control+Enter"
				>
					{ __( 'Save', 'turgor-exam-engine' ) }
				</Button>
				<Button
					variant="secondary"
					disabled={ readOnly || busy }
					onClick={ onSaveNext }
					label={ __( 'Save and next', 'turgor-exam-engine' ) }
					shortcut={ {
						display: 'Ctrl+Shift+Enter',
						ariaLabel: 'Control+Shift+Enter',
					} }
					aria-keyshortcuts="Control+Shift+Enter"
				>
					{ __( 'Save and next', 'turgor-exam-engine' ) }
				</Button>
				{ ! embedded && state.id > 0 && state.canEdit && (
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ onDuplicate }
						label={ __( 'Duplicate', 'turgor-exam-engine' ) }
						shortcut={ {
							display: 'Ctrl+D',
							ariaLabel: 'Control+D',
						} }
						aria-keyshortcuts="Control+D"
					>
						{ __( 'Duplicate', 'turgor-exam-engine' ) }
					</Button>
				) }
				{ ! embedded && state.id > 0 && state.canEdit && (
					<Button
						variant="link"
						isDestructive
						disabled={ busy }
						onClick={ onDelete }
					>
						{ __( 'Delete', 'turgor-exam-engine' ) }
					</Button>
				) }
			</footer>
		</div>
	);
}
