import { Button } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { listQuestions } from '../api';
import { groupRows } from '../groups';

export default function QuestionList( {
	meta,
	selectedId,
	version,
	searchRef,
	onSelect,
	onNew,
	onNewPassage,
} ) {
	const [ filters, setFilters ] = useState( {
		search: '',
		type: '',
		category: '',
		difficulty: '',
		missing_alt: '',
		markable: '',
	} );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( {
		total: 0,
		rows: [],
		per_page: 30,
	} );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let live = true;
		setLoading( true );

		const timer = setTimeout( () => {
			listQuestions( filters, page )
				.then( ( data ) => {
					if ( live ) {
						setResult( data );
						setError( '' );
					}
				} )
				.catch(
					( e ) =>
						live &&
						setError(
							e.message ||
								__(
									'Could not load questions.',
									'turgor-exam-engine'
								)
						)
				)
				.finally( () => live && setLoading( false ) );
		}, 250 );

		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ filters, page, version ] );

	const set = ( field ) => ( event ) => {
		setFilters( { ...filters, [ field ]: event.target.value } );
		setPage( 1 );
	};
	const types = meta
		? meta.types.filter( ( t ) => t.value !== 'true_false' )
		: [];
	const typeName = ( value ) =>
		( types.find( ( t ) => t.value === value ) || { label: value } ).label;
	const pages = Math.max(
		1,
		Math.ceil( result.total / ( result.per_page || 30 ) )
	);

	const rowItem = ( row ) => (
		<li key={ row.id }>
			<button
				type="button"
				className={
					'tg-studio__row' +
					( row.id === selectedId ? ' is-selected' : '' )
				}
				onClick={ () => onSelect( row.id ) }
			>
				<span className="tg-studio__row-meta">
					{ '#' + row.id + ' · ' + typeName( row.type ) }
					{ row.quizzes > 0 &&
						' · ' +
							sprintf(
								/* translators: %d: number of quizzes */
								_n(
									'in %d quiz',
									'in %d quizzes',
									row.quizzes,
									'turgor-exam-engine'
								),
								row.quizzes
							) }
					{ meta?.second_language && row.missing_alt && (
						<span className="tg-studio__no-alt">
							{ ' · ' +
								__( 'No translation', 'turgor-exam-engine' ) }
						</span>
					) }
					{ meta &&
						! meta.types?.some( ( t ) => t.value === row.type ) && (
							<span className="tg-studio__unmarkable">
								{ ' · ' +
									__(
										'Cannot be marked',
										'turgor-exam-engine'
									) }
							</span>
						) }
				</span>
				<span className="tg-studio__row-text">
					{ row.snippet || row.title }
				</span>
			</button>
		</li>
	);

	return (
		<aside className="tg-studio__list">
			<Button variant="primary" onClick={ onNew }>
				{ __( 'New question', 'turgor-exam-engine' ) }
			</Button>
			{ onNewPassage && (
				<Button variant="secondary" onClick={ onNewPassage }>
					{ __( 'New passage set', 'turgor-exam-engine' ) }
				</Button>
			) }
			<input
				ref={ searchRef }
				type="search"
				className="tg-studio__search"
				placeholder={ __(
					'Search questions ( / )',
					'turgor-exam-engine'
				) }
				aria-label={ __( 'Search questions', 'turgor-exam-engine' ) }
				value={ filters.search }
				onChange={ set( 'search' ) }
			/>
			<div className="tg-studio__filters">
				<select
					value={ filters.type }
					onChange={ set( 'type' ) }
					aria-label={ __( 'Type', 'turgor-exam-engine' ) }
				>
					<option value="">
						{ __( 'All types', 'turgor-exam-engine' ) }
					</option>
					{ types.map( ( t ) => (
						<option key={ t.value } value={ t.value }>
							{ t.label }
						</option>
					) ) }
				</select>
				<select
					value={ filters.category }
					onChange={ set( 'category' ) }
					aria-label={ __( 'Category', 'turgor-exam-engine' ) }
				>
					<option value="">
						{ __( 'All categories', 'turgor-exam-engine' ) }
					</option>
					<option value="-1">
						{ __( 'No category', 'turgor-exam-engine' ) }
					</option>
					{ ( meta ? meta.categories : [] ).map( ( c ) => (
						<option key={ c.id } value={ c.id }>
							{ c.name }
						</option>
					) ) }
				</select>
				<select
					value={ filters.difficulty }
					onChange={ set( 'difficulty' ) }
					aria-label={ __( 'Difficulty', 'turgor-exam-engine' ) }
				>
					<option value="">
						{ __( 'Any difficulty', 'turgor-exam-engine' ) }
					</option>
					<option value="none">
						{ __( 'Not set', 'turgor-exam-engine' ) }
					</option>
					{ ( meta ? meta.difficulties : [] ).map( ( d ) => (
						<option key={ d.value } value={ d.value }>
							{ d.label }
						</option>
					) ) }
				</select>
				{ meta?.second_language && (
					// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the checkbox is nested inside
					<label className="tg-studio__filter-check">
						<input
							type="checkbox"
							checked={ filters.missing_alt === '1' }
							onChange={ ( event ) => {
								setPage( 1 );
								setFilters( {
									...filters,
									missing_alt: event.target.checked
										? '1'
										: '',
								} );
							} }
						/>
						{ __( 'Missing translation', 'turgor-exam-engine' ) }
					</label>
				) }
				{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the checkbox is nested inside */ }
				<label className="tg-studio__filter-check">
					<input
						type="checkbox"
						checked={ filters.markable === 'no' }
						onChange={ ( event ) => {
							setPage( 1 );
							setFilters( {
								...filters,
								markable: event.target.checked ? 'no' : '',
							} );
						} }
					/>
					{ __( 'Cannot be marked', 'turgor-exam-engine' ) }
				</label>
			</div>
			{ error && <p className="tg-studio__error">{ error }</p> }
			<ul className="tg-studio__rows" aria-busy={ loading }>
				{ groupRows( result.rows ).map( ( group ) =>
					group.kind === 'row' ? (
						rowItem( group.row )
					) : (
						<li key={ `p${ group.id }` }>
							<details className="tg-studio__group" open>
								<summary>
									{ sprintf(
										/* translators: 1: passage title, 2: number of questions */
										_n(
											'%1$s · %2$d question',
											'%1$s · %2$d questions',
											group.rows.length,
											'turgor-exam-engine'
										),
										group.title,
										group.rows.length
									) }
								</summary>
								<ul>{ group.rows.map( rowItem ) }</ul>
							</details>
						</li>
					)
				) }
				{ ! loading && result.rows.length === 0 && (
					<li className="tg-studio__row-meta">
						{ __( 'No questions match.', 'turgor-exam-engine' ) }
					</li>
				) }
			</ul>
			<div className="tg-studio__pager">
				<Button
					variant="tertiary"
					disabled={ page <= 1 }
					onClick={ () => setPage( page - 1 ) }
				>
					{ __( 'Previous', 'turgor-exam-engine' ) }
				</Button>
				<span>
					{ sprintf(
						/* translators: 1: current page, 2: number of pages */
						__( 'Page %1$d of %2$d', 'turgor-exam-engine' ),
						page,
						pages
					) }
				</span>
				<Button
					variant="tertiary"
					disabled={ page >= pages }
					onClick={ () => setPage( page + 1 ) }
				>
					{ __( 'Next', 'turgor-exam-engine' ) }
				</Button>
			</div>
		</aside>
	);
}
