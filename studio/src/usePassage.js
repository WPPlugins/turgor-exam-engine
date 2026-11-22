import { __ } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import * as api from './api';
import {
	blankPassage,
	fromServerPassage,
	passageDirty,
	passageProblems,
} from './passage';

/**
 * The passage pinned above the editor: the one the question on screen sits
 * under, or a new one being written for a new question.
 * @param {Object}                   props
 * @param {?number}                  props.passageId  The question's passage_id.
 * @param {?number}                  props.questionId The question on screen; null when new.
 * @param {(action: Object) => void} props.dispatch   The editor's dispatch.
 */
export default function usePassage( { passageId, questionId, dispatch } ) {
	const [ passage, setPassage ] = useState( null );
	const [ problems, setProblems ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const current = useRef( passage );
	current.current = passage;

	// Counts load requests; only the latest may land, and closing the passage
	// cancels any still on the way.
	const latest = useRef( 0 );

	const load = ( id ) => {
		latest.current += 1;
		const request = latest.current;
		return api.getPassage( id ).then(
			( found ) => {
				if ( request === latest.current ) {
					setProblems( {} );
					const fresh = fromServerPassage( found );
					// Unsaved edits to this passage stay; only what the author
					// cannot be editing here is brought up to date.
					setPassage( ( open ) =>
						open && open.id === fresh.id && passageDirty( open )
							? {
									...open,
									questions: fresh.questions,
									canEdit: fresh.canEdit,
								}
							: fresh
					);
				}
			},
			( error ) => {
				if ( request === latest.current ) {
					setPassage( null );
					setProblems( {
						load: [
							( error && error.message ) ||
								__(
									'The passage could not be loaded.',
									'turgor-exam-engine'
								),
						],
					} );
				}
			}
		);
	};

	useEffect( () => {
		const open = current.current;
		if ( passageId ) {
			if ( ! open || open.id !== passageId ) {
				setProblems( {} );
				load( passageId );
			}
			return;
		}
		// A new passage stays while its new question is on screen.
		if ( open && ! ( open.id === null && questionId === null ) ) {
			latest.current += 1;
			setPassage( null );
			setProblems( {} );
		} else if ( ! open ) {
			latest.current += 1;
			setProblems( {} );
		}
	}, [ passageId, questionId ] );

	const startNew = () => {
		latest.current += 1;
		setProblems( {} );
		setPassage( blankPassage() );
	};

	const change = ( field, value ) =>
		setPassage( ( open ) =>
			open ? { ...open, [ field ]: value } : open
		);

	const attach = ( id ) =>
		dispatch( { type: 'change', field: 'passage_id', value: id } );

	const detach = () => {
		dispatch( { type: 'change', field: 'passage_id', value: null } );
		latest.current += 1;
		setPassage( null );
		setProblems( {} );
	};

	const saveFirst = async () => {
		const open = current.current;
		if ( ! open ) {
			return { ok: true, passageId: undefined };
		}
		if ( ! passageDirty( open ) || ! open.canEdit ) {
			return { ok: true, passageId: open.id };
		}
		// A reload sent before this save must not land after it.
		latest.current += 1;
		setSaving( true );
		try {
			const body = { title: open.title, text: open.text };
			const saved = open.id
				? await api.updatePassage( open.id, body )
				: await api.createPassage( body );
			const fresh = fromServerPassage( saved );
			// What the author typed while this was saving is kept.
			setPassage( ( now ) =>
				now && now.id === open.id
					? {
							...fresh,
							title:
								now.title !== open.title
									? now.title
									: fresh.title,
							text:
								now.text !== open.text ? now.text : fresh.text,
						}
					: now
			);
			setProblems( {} );
			if ( ! open.id ) {
				dispatch( {
					type: 'change',
					field: 'passage_id',
					value: saved.id,
				} );
			}
			return { ok: true, passageId: saved.id };
		} catch ( error ) {
			setProblems(
				error && error.kind === 'invalid'
					? passageProblems( error.problems )
					: {
							text: [
								( error && error.message ) ||
									__(
										'The passage could not be saved.',
										'turgor-exam-engine'
									),
							],
						}
			);
			return { ok: false };
		} finally {
			setSaving( false );
		}
	};

	const reload = () => {
		const open = current.current;
		if ( open && open.id ) {
			load( open.id );
		}
	};

	return {
		passage,
		problems,
		saving,
		startNew,
		change,
		attach,
		detach,
		saveFirst,
		reload,
	};
}
