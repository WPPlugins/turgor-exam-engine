import { Button } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { showsFirst, showsSecond } from '../language';
import Problems from './Problems';
import RichField from './RichField';

export default function AnswerRows( {
	config,
	values,
	problems,
	dispatch,
	readOnly,
	language = 'first',
} ) {
	const listRef = useRef( null );
	const focusNew = useRef( false );

	useEffect( () => {
		if ( focusNew.current && listRef.current ) {
			const inputs = listRef.current.querySelectorAll(
				'[data-answer-input]'
			);
			if ( inputs.length ) {
				inputs[ inputs.length - 1 ].focus();
			}
		}
		focusNew.current = false;
	}, [ values.answers.length ] );

	const set = ( index, field ) => ( event ) =>
		dispatch( {
			type: 'changeAnswer',
			index,
			field,
			value:
				event.target.type === 'checkbox' ||
				event.target.type === 'radio'
					? event.target.checked
					: event.target.value,
		} );

	const enterAdds = ( index ) => ( event ) => {
		if (
			event.key !== 'Enter' ||
			event.ctrlKey ||
			event.metaKey ||
			event.shiftKey
		) {
			return;
		}
		event.preventDefault();
		if ( index === values.answers.length - 1 ) {
			focusNew.current = true;
			dispatch( { type: 'addAnswer' } );
		}
	};

	const enterAddsRich = ( index ) => () => {
		if ( index === values.answers.length - 1 ) {
			focusNew.current = true;
			dispatch( { type: 'addAnswer' } );
		}
	};

	return (
		<div className="tg-studio__answers">
			<h3>{ config.label }</h3>
			<p className="description">{ config.help }</p>
			<Problems messages={ problems.answers } />
			<ol ref={ listRef }>
				{ values.answers.map( ( answer, index ) => {
					const key = `answers.${ index }`;
					return (
						<li key={ index } className="tg-studio__answer">
							{ config.correct && (
								// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the checkbox or radio is nested inside
								<label
									title={ sprintf(
										/* translators: %d: option number */ __(
											'Alt+%d',
											'turgor-exam-engine'
										),
										index + 1
									) }
								>
									<input
										type={ config.correct }
										aria-label={ sprintf(
											/* translators: %d: answer number */ __(
												'Answer %d is correct',
												'turgor-exam-engine'
											),
											index + 1
										) }
										name="tg-studio-correct"
										checked={ answer.correct }
										onChange={ set( index, 'correct' ) }
									/>
									<span className="screen-reader-text">
										{ __(
											'Correct',
											'turgor-exam-engine'
										) }
									</span>
								</label>
							) }
							{ showsFirst( language ) &&
								( config.rich ? (
									<RichField
										singleLine
										label={ sprintf(
											/* translators: %d: answer number */ __(
												'Answer %d',
												'turgor-exam-engine'
											),
											index + 1
										) }
										value={ answer.text }
										readOnly={ readOnly }
										hostProps={ {
											'data-answer-input': '',
										} }
										onChange={ ( html ) =>
											dispatch( {
												type: 'changeAnswer',
												index,
												field: 'text',
												value: html,
											} )
										}
										onEnter={ enterAddsRich( index ) }
									/>
								) : (
									<input
										type="text"
										className="tg-studio__answer-text"
										data-answer-input=""
										aria-label={ sprintf(
											/* translators: %d: answer number */ __(
												'Answer %d',
												'turgor-exam-engine'
											),
											index + 1
										) }
										value={ answer.text }
										onChange={ set( index, 'text' ) }
										onKeyDown={ enterAdds( index ) }
									/>
								) ) }
							{ showsSecond( language ) &&
								( config.rich ? (
									<RichField
										singleLine
										label={ sprintf(
											/* translators: %d: answer number */ __(
												'Answer %d, second language',
												'turgor-exam-engine'
											),
											index + 1
										) }
										value={ answer.text_alt || '' }
										readOnly={ readOnly }
										hostProps={
											showsFirst( language )
												? {}
												: { 'data-answer-input': '' }
										}
										onChange={ ( html ) =>
											dispatch( {
												type: 'changeAnswer',
												index,
												field: 'text_alt',
												value: html,
											} )
										}
										onEnter={ enterAddsRich( index ) }
									/>
								) : (
									<input
										type="text"
										className="tg-studio__answer-text"
										data-answer-input={
											showsFirst( language )
												? undefined
												: ''
										}
										aria-label={ sprintf(
											/* translators: %d: answer number */ __(
												'Answer %d, second language',
												'turgor-exam-engine'
											),
											index + 1
										) }
										placeholder={ __(
											'Second language',
											'turgor-exam-engine'
										) }
										value={ answer.text_alt || '' }
										onChange={ set( index, 'text_alt' ) }
										onKeyDown={ enterAdds( index ) }
									/>
								) ) }
							{ config.match && (
								<input
									type="text"
									className="tg-studio__answer-text"
									aria-label={ sprintf(
										/* translators: %d: pair number */ __(
											'Match for pair %d',
											'turgor-exam-engine'
										),
										index + 1
									) }
									placeholder={ __(
										'Its match',
										'turgor-exam-engine'
									) }
									value={ answer.match_text }
									onChange={ set( index, 'match_text' ) }
									onKeyDown={ enterAdds( index ) }
								/>
							) }
							{ config.points && (
								<input
									type="number"
									className="small-text"
									step="any"
									min="0"
									aria-label={ sprintf(
										/* translators: %d: scale point number */ __(
											'Score for point %d',
											'turgor-exam-engine'
										),
										index + 1
									) }
									value={ answer.points }
									onChange={ set( index, 'points' ) }
								/>
							) }
							<Button
								variant="link"
								isDestructive
								label={ __(
									'Remove this row',
									'turgor-exam-engine'
								) }
								onClick={ () =>
									dispatch( { type: 'removeAnswer', index } )
								}
							>
								×
							</Button>
							<Problems
								messages={ [
									...( problems[ key ] || [] ),
									...( problems[ `${ key }.text_alt` ] ||
										[] ),
									...( problems[ `${ key }.match_text` ] ||
										[] ),
									...( problems[ `${ key }.points` ] || [] ),
								] }
							/>
						</li>
					);
				} ) }
			</ol>
			<Button
				variant="secondary"
				onClick={ () => dispatch( { type: 'addAnswer' } ) }
			>
				{ __( 'Add another answer', 'turgor-exam-engine' ) }
			</Button>
		</div>
	);
}
