import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { hasContent } from '../compact';
import { inLanguage } from '../language';
import { defaultRender, toEditable } from '../mathHtml';

// The author's own field HTML (kses-cleaned when saved), drawn as the player
// draws it: formulas through KaTeX.
const shown = ( html ) => ( {
	__html: toEditable( html || '', defaultRender ),
} );

function Options( { rows } ) {
	return (
		<ul className="tg-quiz__options tg-quiz__options--review">
			{ rows.map( ( row, index ) => (
				<li
					key={ index }
					className={ `tg-quiz__option${ row.key ? ' tg-quiz__option--key' : '' }` }
				>
					<span
						className="tg-quiz__option-text"
						dangerouslySetInnerHTML={ shown( row.html ) }
					/>
					{ row.points !== undefined && (
						<span className="tg-quiz__tag">{ row.points }</span>
					) }
					{ row.key && (
						<span className="tg-quiz__tag">
							{ __( 'The answer', 'turgor-exam-engine' ) }
						</span>
					) }
				</li>
			) ) }
		</ul>
	);
}

function Cloze( { template } ) {
	const parts = String( template || '' ).split( /(\{[^}]*\})/ );
	return (
		<p className="tg-quiz__cloze">
			{ parts.map( ( part, index ) =>
				/^\{[^}]*\}$/.test( part ) ? (
					<mark key={ index } className="tg-studio__preview-gap">
						{ part.slice( 1, -1 ) }
					</mark>
				) : (
					part
				)
			) }
		</p>
	);
}

function Body( { values } ) {
	const rows = ( values.answers || [] ).filter(
		( answer ) =>
			hasContent( answer.text ) || hasContent( answer.match_text )
	);

	switch ( values.type ) {
		case 'single':
		case 'multiple':
			return (
				<Options
					rows={ rows.map( ( a ) => ( {
						html: a.text,
						key: a.correct,
					} ) ) }
				/>
			);
		case 'true_false':
			return (
				<Options
					rows={ [
						{
							html: __( 'True', 'turgor-exam-engine' ),
							key: values.tf_correct === 'true',
						},
						{
							html: __( 'False', 'turgor-exam-engine' ),
							key: values.tf_correct === 'false',
						},
					] }
				/>
			);
		case 'free_answer':
			return (
				<p className="tg-quiz__tag tg-studio__preview-accepted">
					{ __( 'Accepted:', 'turgor-exam-engine' ) }{ ' ' }
					{ rows
						.filter( ( a ) => a.correct )
						.map( ( a ) => a.text )
						.join( ' · ' ) }
				</p>
			);
		case 'sort_answer':
			return (
				<ol className="tg-quiz__options tg-quiz__options--review">
					{ rows.map( ( a, index ) => (
						<li key={ index } className="tg-quiz__option">
							<span
								className="tg-quiz__option-text"
								dangerouslySetInnerHTML={ shown( a.text ) }
							/>
						</li>
					) ) }
				</ol>
			);
		case 'matrix_sort_answer':
			return (
				<ul className="tg-quiz__match-review">
					{ rows.map( ( a, index ) => (
						<li
							key={ index }
							className="tg-quiz__match-pair is-correct"
						>
							<span
								className="tg-quiz__match-item"
								dangerouslySetInnerHTML={ shown( a.text ) }
							/>
							<span className="tg-quiz__match-given">{ ` → ${ a.match_text }` }</span>
						</li>
					) ) }
				</ul>
			);
		case 'cloze_answer':
			return <Cloze template={ values.template } />;
		case 'assessment_answer':
			return (
				<Options
					rows={ rows.map( ( a ) => ( {
						html: a.text,
						points: String( a.points || 0 ),
						key: false,
					} ) ) }
				/>
			);
		case 'essay':
			return (
				<p className="description">
					{ __(
						'Students answer in a text box.',
						'turgor-exam-engine'
					) }
				</p>
			);
		default:
			return null;
	}
}

export default function Preview( {
	values: written,
	language = 'first',
	passage = null,
} ) {
	const [ width, setWidth ] = useState( 'desktop' );
	const values = inLanguage( written, language );

	return (
		<aside
			className="tg-studio__preview"
			aria-label={ __( 'Preview', 'turgor-exam-engine' ) }
		>
			<div
				className="tg-studio__preview-bar"
				role="group"
				aria-label={ __( 'Preview width', 'turgor-exam-engine' ) }
			>
				<Button
					isPressed={ width === 'desktop' }
					onClick={ () => setWidth( 'desktop' ) }
				>
					{ __( 'Desktop', 'turgor-exam-engine' ) }
				</Button>
				<Button
					isPressed={ width === 'phone' }
					onClick={ () => setWidth( 'phone' ) }
				>
					{ __( 'Phone', 'turgor-exam-engine' ) }
				</Button>
			</div>
			<div
				className={ `tg-studio__preview-frame tg-studio__preview-frame--${ width }` }
			>
				<div className="tg-quiz">
					<ol className="tg-quiz__questions tg-quiz__questions--review">
						<li className="tg-quiz__question">
							{ passage && hasContent( passage.text ) && (
								<details className="tg-quiz__passage" open>
									<summary className="tg-quiz__passage-title">
										{ passage.title ||
											__(
												'Reading passage',
												'turgor-exam-engine'
											) }
									</summary>
									<div
										className="tg-quiz__passage-text"
										dangerouslySetInnerHTML={ shown(
											passage.text
										) }
									/>
								</details>
							) }
							{ values.title && (
								<h3 className="tg-quiz__question-title">
									{ values.title }
								</h3>
							) }
							<div
								className="tg-quiz__question-text"
								dangerouslySetInnerHTML={ shown( values.text ) }
							/>
							<Body values={ values } />
							{ hasContent( values.hint ) && (
								<details className="tg-quiz__hint">
									<summary>
										{ __( 'Hint', 'turgor-exam-engine' ) }
									</summary>
									<div
										className="tg-quiz__hint-body"
										dangerouslySetInnerHTML={ shown(
											values.hint
										) }
									/>
								</details>
							) }
							{ hasContent( values.explanation ) && (
								<div className="tg-quiz__explanation">
									<h4>
										{ __(
											'Explanation',
											'turgor-exam-engine'
										) }
									</h4>
									<div
										dangerouslySetInnerHTML={ shown(
											values.explanation
										) }
									/>
								</div>
							) }
						</li>
					</ol>
				</div>
			</div>
		</aside>
	);
}
