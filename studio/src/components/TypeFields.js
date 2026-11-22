import { __ } from '@wordpress/i18n';
import AnswerRows from './AnswerRows';
import Field from './Field';
import Problems from './Problems';

function rowsConfig() {
	return {
		single: {
			label: __( 'Answers', 'turgor-exam-engine' ),
			help: __(
				'Tick every answer that is correct. Blank rows are ignored.',
				'turgor-exam-engine'
			),
			correct: 'radio',
			rich: true,
		},
		multiple: {
			label: __( 'Answers', 'turgor-exam-engine' ),
			help: __(
				'Tick every answer that is correct. Blank rows are ignored.',
				'turgor-exam-engine'
			),
			correct: 'checkbox',
			rich: true,
		},
		free_answer: {
			label: __( 'Accepted answers', 'turgor-exam-engine' ),
			help: __(
				"One accepted answer per row, ticked. A student's answer is right if it matches any ticked row, ignoring case and extra spaces. For a numerical answer, write a range as 6300..6400 and any number from 6300 to 6400 is accepted (GATE / IIT JAM style).",
				'turgor-exam-engine'
			),
			correct: 'checkbox',
		},
		sort_answer: {
			label: __( 'Items, in the right order', 'turgor-exam-engine' ),
			help: __(
				'Write the items top to bottom in their correct order. Students see them shuffled and put them back in order; only the exact order is right.',
				'turgor-exam-engine'
			),
		},
		matrix_sort_answer: {
			label: __( 'Pairs', 'turgor-exam-engine' ),
			help: __(
				'Each row is an item and its match, such as a country and its capital. Students see the matches shuffled and pick one for each item; every pair must be right.',
				'turgor-exam-engine'
			),
			match: true,
		},
		assessment_answer: {
			label: __( 'Points on the scale', 'turgor-exam-engine' ),
			help: __(
				'Each row is one point on the scale, in order (for example "Strongly disagree" to "Strongly agree"), with the score it earns. There is no wrong point; the question is worth its top score.',
				'turgor-exam-engine'
			),
			points: true,
		},
	};
}

export default function TypeFields( {
	values,
	problems,
	dispatch,
	readOnly,
	language,
} ) {
	const change = ( field ) => ( event ) =>
		dispatch( { type: 'change', field, value: event.target.value } );

	if ( values.type === 'true_false' ) {
		return (
			<fieldset className="tg-studio__field">
				<legend>
					{ __( 'Correct answer', 'turgor-exam-engine' ) }
				</legend>
				{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the control is nested inside, passed as children or an input above */ }
				<label>
					<input
						type="radio"
						name="tg-studio-tf"
						checked={ values.tf_correct !== 'false' }
						onChange={ () =>
							dispatch( { type: 'markCorrect', index: 0 } )
						}
					/>{ ' ' }
					{ __( 'True', 'turgor-exam-engine' ) }
				</label>{ ' ' }
				{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the control is nested inside, passed as children or an input above */ }
				<label>
					<input
						type="radio"
						name="tg-studio-tf"
						checked={ values.tf_correct === 'false' }
						onChange={ () =>
							dispatch( { type: 'markCorrect', index: 1 } )
						}
					/>{ ' ' }
					{ __( 'False', 'turgor-exam-engine' ) }
				</label>
				<Problems messages={ problems.answers } />
			</fieldset>
		);
	}

	if ( values.type === 'cloze_answer' ) {
		return (
			<Field
				label={ __( 'Sentence with gaps', 'turgor-exam-engine' ) }
				help={ __(
					'Mark the answers with braces, like: The powerhouse of the cell is the {mitochondrion}.',
					'turgor-exam-engine'
				) }
				problems={ [
					...( problems.template || [] ),
					...( problems.answers || [] ),
				] }
			>
				<textarea
					rows={ 3 }
					value={ values.template }
					onChange={ change( 'template' ) }
				/>
			</Field>
		);
	}

	if ( values.type === 'essay' ) {
		return (
			<p className="description">
				{ __(
					'Students write their answer in a text box. After they submit, it waits on Turgor Exam Engine -> Results for you to read and give it marks, up to the Marks above; the rest of the paper is marked straight away.',
					'turgor-exam-engine'
				) }
			</p>
		);
	}

	const config = rowsConfig()[ values.type ];

	return config ? (
		<AnswerRows
			config={ config }
			values={ values }
			problems={ problems }
			dispatch={ dispatch }
			readOnly={ readOnly }
			language={ language }
		/>
	) : null;
}
