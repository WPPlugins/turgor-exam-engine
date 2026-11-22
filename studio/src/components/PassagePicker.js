import { Button } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { listPassages } from '../api';

/**
 * Puts the question under an existing passage.
 * @param {Object}               props
 * @param {(id: number) => void} props.onPick
 */
export default function PassagePicker( { onPick } ) {
	const [ open, setOpen ] = useState( false );
	const [ search, setSearch ] = useState( '' );
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );

	const close = () => {
		setOpen( false );
		setSearch( '' );
		setRows( null );
		setError( '' );
	};

	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		let live = true;
		const timer = setTimeout( () => {
			listPassages( search ).then(
				( result ) => {
					if ( live ) {
						setError( '' );
						setRows( result.rows || [] );
					}
				},
				( failure ) => {
					if ( live ) {
						setRows( null );
						setError(
							failure?.message ||
								__(
									'The passages could not be loaded.',
									'turgor-exam-engine'
								)
						);
					}
				}
			);
		}, 250 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ open, search ] );

	if ( ! open ) {
		return (
			<Button variant="link" onClick={ () => setOpen( true ) }>
				{ __(
					'Put this question under a passage',
					'turgor-exam-engine'
				) }
			</Button>
		);
	}

	return (
		<div className="tg-studio__passage-picker">
			<input
				type="search"
				aria-label={ __( 'Find a passage', 'turgor-exam-engine' ) }
				placeholder={ __( 'Passage title', 'turgor-exam-engine' ) }
				value={ search }
				onChange={ ( event ) => setSearch( event.target.value ) }
			/>
			{ error && <p role="alert">{ error }</p> }
			{ rows && rows.length === 0 && (
				<p>{ __( 'No passages found.', 'turgor-exam-engine' ) }</p>
			) }
			<ul>
				{ ( rows || [] ).map( ( row ) => (
					<li key={ row.id }>
						<Button
							variant="link"
							onClick={ () => {
								close();
								onPick( row.id );
							} }
						>
							{ row.title }
						</Button>
					</li>
				) ) }
			</ul>
			<Button variant="tertiary" onClick={ close }>
				{ __( 'Cancel', 'turgor-exam-engine' ) }
			</Button>
		</div>
	);
}
