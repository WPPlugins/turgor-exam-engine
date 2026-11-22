import { Button, Notice, Spinner } from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import * as api from './api';
import { mapProblems, problemsForSave, toPayload } from './compact';
import { loadLanguage, saveLanguage } from './language';
import { mergeProblems } from './mathCheck';
import { ConflictDialog, LeaveDialog } from './components/Dialogs';
import Editor from './components/Editor';
import PassagePanel from './components/PassagePanel';
import Preview from './components/Preview';
import QuestionList from './components/QuestionList';
import { forget, keyFor, recall, remember } from './recovery';
import { hashFor, parseHash, shouldApplySaveResult } from './route';
import { commandFor, insidePopup, isEditingTarget } from './shortcuts';
import { nextValues } from './sticky';
import { initialState, reducer } from './store';
import { ToolsProvider } from './tools';
import usePassage from './usePassage';
import { passageDirty } from './passage';
import { answerKey, blankValues, fromServer, isDirty } from './values';

/**
 * Whether the pinned passage has edits that are not saved.
 * @param {?Object} open The usePassage state's passage.
 */
function passageUnsaved( open ) {
	return Boolean( open && open.canEdit && passageDirty( open ) );
}

/**
 * Whether the author changed nothing since the save was sent. The hook sets
 * passage_id when a new passage is saved, which is not the author editing.
 * @param {Object}  sent   The values sent to the server.
 * @param {Object}  now    The values on screen now.
 * @param {?number} before The passage_id on screen when the save was sent.
 */
function unchangedSince( sent, now, before ) {
	return (
		sent === now ||
		Object.keys( now ).every(
			( key ) =>
				sent[ key ] === now[ key ] ||
				// Saving a new passage puts its id on the question, and the
				// screen may not show that yet. Any other passage change is
				// the author's.
				( key === 'passage_id' && now[ key ] === before )
		)
	);
}

export default function App( { settings } ) {
	const [ state, dispatch ] = useReducer( reducer, initialState );
	const [ meta, setMeta ] = useState( null );
	const embedded = Boolean( settings.embedded );
	const [ route, setRoute ] = useState( () =>
		embedded ? { view: 'new' } : parseHash( window.location.hash )
	);
	const [ listVersion, setListVersion ] = useState( 0 );
	const [ offer, setOffer ] = useState( null );
	const [ pending, setPending ] = useState( null );
	const [ pane, setPane ] = useState( 'editor' );
	const [ language, setLanguageState ] = useState( loadLanguage );
	const setLanguage = ( mode ) => {
		setLanguageState( mode );
		saveLanguage( mode );
	};
	const passage = usePassage( {
		passageId: state.values.passage_id || null,
		questionId: state.id || null,
		dispatch,
	} );
	const passageRef = useRef( passage );
	passageRef.current = passage;
	const [ notice, setNotice ] = useState( '' );
	const [ loadError, setLoadError ] = useState( '' );

	const searchRef = useRef( null );
	const nextRef = useRef( null );
	const routeRef = useRef( route );
	const stateRef = useRef( state );
	// The server's last word on the question's problems; the browser adds
	// its own formula check to it as the author types.
	const serverProblems = useRef( {} );
	stateRef.current = state;
	const settingsRef = useRef( settings );
	settingsRef.current = settings;
	const pendingRef = useRef( pending );
	pendingRef.current = pending;
	const conflictAndNextRef = useRef( false );

	const userId = settings.userId || 0;
	const questionDirty = isDirty( state.values, state.saved );
	const dirty = questionDirty || passageUnsaved( passage.passage );
	const readOnly = ! state.canEdit;
	const recoveryKey = keyFor( userId, state.id );

	const go = useCallback(
		( next ) => {
			routeRef.current = next;
			if ( ! embedded && window.location.hash !== hashFor( next ) ) {
				window.history.pushState( null, '', hashFor( next ) );
			}
			setRoute( { ...next } );
		},
		[ embedded ]
	);

	// Back, forward, or a typed address. The route change resets the values
	// and cancels the pending safety-copy timer, so unsaved edits are written
	// to the recovery copy first; it is offered again on return.
	useEffect( () => {
		if ( embedded ) {
			return undefined;
		}
		const onHash = () => {
			const next = parseHash( window.location.hash );
			if ( hashFor( next ) !== hashFor( routeRef.current ) ) {
				// A typed address or a link cannot be stopped, so put the
				// address back and ask first, as for any other way out.
				if ( passageUnsaved( passageRef.current.passage ) ) {
					window.history.replaceState(
						null,
						'',
						hashFor( routeRef.current )
					);
					setPending( {
						run: () => {
							routeRef.current = next;
							window.history.pushState(
								null,
								'',
								hashFor( next )
							);
							setRoute( next );
						},
					} );
					return;
				}
				const current = stateRef.current;
				if (
					isDirty( current.values, current.saved ) &&
					current.canEdit
				) {
					remember(
						keyFor( userId, current.id ),
						current.values,
						current.updatedAt
					);
				}
				routeRef.current = next;
				setRoute( next );
			}
		};
		window.addEventListener( 'hashchange', onHash );
		return () => window.removeEventListener( 'hashchange', onHash );
	}, [ userId, embedded ] );

	useEffect( () => {
		api.getMeta()
			.then( setMeta )
			.catch( ( e ) =>
				setLoadError(
					e.message ||
						__(
							'Question Studio could not load.',
							'turgor-exam-engine'
						)
				)
			);
	}, [] );

	const offerRecovery = useCallback( ( key, values ) => {
		const record = recall( key );
		if (
			record &&
			JSON.stringify( record.values ) !== JSON.stringify( values )
		) {
			setOffer( { key, record } );
		}
	}, [] );

	useEffect( () => {
		let live = true;
		setOffer( null );
		setLoadError( '' );

		if ( route.view === 'question' ) {
			if ( stateRef.current.id === route.id ) {
				return undefined;
			}
			setNotice( '' );
			api.getQuestion( route.id )
				.then( ( payload ) => {
					if ( live ) {
						dispatch( { type: 'open', payload } );
						offerRecovery(
							keyFor( userId, payload.id ),
							fromServer( payload.question )
						);
					}
				} )
				.catch(
					( e ) =>
						live &&
						setLoadError(
							e.message ||
								__(
									'That question could not be loaded.',
									'turgor-exam-engine'
								)
						)
				);
		} else {
			const values = nextRef.current || blankValues();
			nextRef.current = null;
			dispatch( { type: 'new', values } );
			offerRecovery( keyFor( userId, 0 ), values );
		}

		return () => {
			live = false;
		};
	}, [ route, userId, offerRecovery ] );

	const save = useCallback(
		async ( { andNext = false, updatedAt } = {} ) => {
			const current = stateRef.current;

			if ( ! current.canEdit || current.status === 'saving' ) {
				return false;
			}

			const local = problemsForSave( current.values );
			if ( local ) {
				serverProblems.current = {};
				dispatch( { type: 'invalid', problems: local } );
				return false;
			}

			if (
				current.id &&
				current.answered > 0 &&
				answerKey( current.values ) !== answerKey( current.saved ) &&
				// eslint-disable-next-line no-alert -- a native confirm is the lightest way to ask before changing graded answers
				! window.confirm(
					sprintf(
						/* translators: %d: number of recorded answers */
						__(
							'Students have already answered this question (%d answers recorded). Change its answers anyway?',
							'turgor-exam-engine'
						),
						current.answered
					)
				)
			) {
				return false;
			}

			// The passage on screen now; a detach during the saves is the
			// author's change, not the hook's.
			const passageBefore = current.values.passage_id;
			const first = await passageRef.current.saveFirst();
			if ( ! first.ok ) {
				return false;
			}

			// Read again: saving a new passage put its id on the question, and
			// the author may have typed while that was saving.
			const after = stateRef.current.values;
			const sent =
				first.passageId === undefined ||
				first.passageId === after.passage_id
					? after
					: { ...after, passage_id: first.passageId };
			const { question, rowOf } = toPayload( sent );

			const startRoute = routeRef.current;

			conflictAndNextRef.current = andNext;
			dispatch( { type: 'saving' } );

			try {
				const version =
					updatedAt === undefined ? current.updatedAt : updatedAt;
				const payload = current.id
					? await api.updateQuestion( current.id, question, version )
					: await api.createQuestion( question );

				forget( keyFor( userId, current.id ) );
				// The host's callback is not part of the save: if it throws,
				// the question is still saved and a retry must not duplicate it.
				try {
					settingsRef.current.onSaved?.( payload );
				} catch ( hostError ) {
					// eslint-disable-next-line no-console -- the host's error has nowhere else to go
					console.error( hostError );
				}
				setListVersion( ( v ) => v + 1 );

				// The author left while this was saving: it is saved, but
				// what is on screen is another question now. Returning false
				// also stops a leave dialog from running its action late.
				if ( ! shouldApplySaveResult( startRoute, routeRef.current ) ) {
					return false;
				}

				// Still the passage the author is on: refresh its list of
				// questions, never one they have since left.
				passageRef.current.reload();

				const unchanged = unchangedSince(
					sent,
					stateRef.current.values,
					passageBefore
				);
				if ( andNext && unchanged ) {
					nextRef.current = nextValues( sent );
					go( { view: 'new' } );
				} else {
					// Unchanged since sending: show the server's copy as saved
					// (the store keeps values that are not the very ones sent).
					dispatch( {
						type: 'saved',
						payload,
						sent: unchanged ? undefined : sent,
					} );
					go( { view: 'question', id: payload.id } );
				}

				return true;
			} catch ( error ) {
				if ( ! shouldApplySaveResult( startRoute, routeRef.current ) ) {
					return false;
				}

				if ( error.kind === 'invalid' ) {
					serverProblems.current = mapProblems(
						error.problems,
						rowOf
					);
					dispatch( {
						type: 'invalid',
						problems: serverProblems.current,
					} );
				} else if ( error.kind === 'conflict' ) {
					dispatch( { type: 'conflict', current: error.current } );
				} else {
					dispatch( {
						type: 'failed',
						message:
							error.kind === 'network'
								? __(
										'Could not reach the site. Your work is kept in this browser; try again.',
										'turgor-exam-engine'
									)
								: error.message,
					} );
				}
				return false;
			}
		},
		[ userId, go ]
	);

	const guard = useCallback( ( action ) => {
		const current = stateRef.current;
		if (
			( isDirty( current.values, current.saved ) && current.canEdit ) ||
			passageUnsaved( passageRef.current.passage )
		) {
			setPending( { run: action } );
		} else {
			action();
		}
	}, [] );

	const duplicate = useCallback( () => {
		const sourceId = stateRef.current.id;
		const current = stateRef.current;
		if (
			embedded ||
			! sourceId ||
			current.status === 'saving' ||
			! current.canEdit
		) {
			return;
		}
		guard( async () => {
			try {
				const payload = await api.duplicateQuestion( sourceId );
				setListVersion( ( v ) => v + 1 );
				dispatch( { type: 'open', payload } );
				go( { view: 'question', id: payload.id } );
				setNotice(
					sprintf(
						/* translators: %d: id of the question that was copied */
						__(
							'This is a new copy of question #%d.',
							'turgor-exam-engine'
						),
						sourceId
					)
				);
			} catch ( e ) {
				dispatch( { type: 'failed', message: e.message } );
			}
		} );
	}, [ guard, go, embedded ] );

	const remove = useCallback( async () => {
		if (
			// eslint-disable-next-line no-alert -- a native confirm is the lightest way to ask before deleting
			! window.confirm(
				__(
					'Delete this question for good? It is taken off every quiz it is on.',
					'turgor-exam-engine'
				)
			)
		) {
			return;
		}
		try {
			await api.deleteQuestion( stateRef.current.id );
			forget( keyFor( userId, stateRef.current.id ) );
			setListVersion( ( v ) => v + 1 );
			go( { view: 'new' } );
		} catch ( e ) {
			dispatch( { type: 'failed', message: e.message } );
		}
	}, [ userId, go ] );

	useEffect( () => {
		const onKey = ( event ) => {
			if ( insidePopup( event.target ) ) {
				return;
			}
			if ( pendingRef.current || stateRef.current.conflict ) {
				return;
			}
			const command = commandFor(
				event,
				isEditingTarget( event.target )
			);
			if ( ! command ) {
				return;
			}
			event.preventDefault();
			if ( command === 'save' ) {
				save();
			} else if ( command === 'saveNext' ) {
				save( { andNext: true } );
			} else if ( command === 'duplicate' ) {
				duplicate();
			} else if ( command === 'search' && searchRef.current ) {
				searchRef.current.focus();
			} else if (
				command.startsWith( 'correct:' ) &&
				stateRef.current.canEdit
			) {
				dispatch( {
					type: 'markCorrect',
					index: Number( command.slice( 8 ) ),
				} );
			}
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ save, duplicate ] );

	// The safety copy, written once typing pauses.
	useEffect( () => {
		if ( ! questionDirty || readOnly ) {
			return undefined;
		}
		const timer = setTimeout(
			() => remember( recoveryKey, state.values, state.updatedAt ),
			500
		);
		return () => clearTimeout( timer );
	}, [
		state.values,
		state.updatedAt,
		questionDirty,
		readOnly,
		recoveryKey,
	] );

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const onLeave = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onLeave );
		return () => window.removeEventListener( 'beforeunload', onLeave );
	}, [ dirty ] );

	// After a failed save, problems follow the author's fixes: the browser's
	// own checks at once, the server's once it has looked again.
	useEffect( () => {
		if ( state.status !== 'invalid' ) {
			return undefined;
		}
		const show = () =>
			dispatch( {
				type: 'problems',
				problems: mergeProblems(
					serverProblems.current,
					problemsForSave( state.values ) || {}
				),
			} );
		show();
		let live = true;
		const timer = setTimeout( () => {
			const { question, rowOf } = toPayload( state.values );
			api.validateQuestion( question )
				.then( ( result ) => {
					if ( live ) {
						serverProblems.current = mapProblems(
							result.problems,
							rowOf
						);
						show();
					}
				} )
				// The server could not be asked: its last word stands.
				.catch( () => {} );
		}, 800 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ state.values, state.status ] );

	return (
		<ToolsProvider settings={ settings }>
			<div
				className={
					'tg-studio' + ( embedded ? ' tg-studio--embedded' : '' )
				}
				data-pane={ pane }
			>
				{ ! embedded && (
					<QuestionList
						meta={ meta }
						selectedId={ state.id }
						version={ listVersion }
						searchRef={ searchRef }
						onSelect={ ( id ) => {
							if ( id === stateRef.current.id ) {
								return;
							}
							guard( () => go( { view: 'question', id } ) );
						} }
						onNew={ () => guard( () => go( { view: 'new' } ) ) }
						onNewPassage={ () =>
							guard( () => {
								go( { view: 'new' } );
								passage.startNew();
							} )
						}
					/>
				) }
				<div
					className="tg-studio__pane-tabs"
					role="group"
					aria-label={ __( 'Show', 'turgor-exam-engine' ) }
				>
					<Button
						isPressed={ pane === 'editor' }
						onClick={ () => setPane( 'editor' ) }
					>
						{ __( 'Editor', 'turgor-exam-engine' ) }
					</Button>
					<Button
						isPressed={ pane === 'preview' }
						onClick={ () => setPane( 'preview' ) }
					>
						{ __( 'Preview', 'turgor-exam-engine' ) }
					</Button>
				</div>
				<main className="tg-studio__main">
					{ settings.onClose && (
						<div className="tg-studio__embedded-bar">
							<Button
								variant="secondary"
								onClick={ () =>
									guard( () => settings.onClose() )
								}
							>
								{ __( 'Close', 'turgor-exam-engine' ) }
							</Button>
						</div>
					) }
					{ loadError && (
						<Notice status="error" isDismissible={ false }>
							{ loadError }
						</Notice>
					) }
					{ notice && (
						<Notice
							status="info"
							onRemove={ () => setNotice( '' ) }
						>
							{ notice }
						</Notice>
					) }
					{ offer && (
						<Notice
							status="warning"
							isDismissible={ false }
							actions={ [
								{
									label: __(
										'Restore',
										'turgor-exam-engine'
									),
									variant: 'primary',
									onClick: () => {
										dispatch( {
											type: 'restore',
											values: offer.record.values,
											updatedAt: offer.record.updatedAt,
										} );
										setOffer( null );
									},
								},
								{
									label: __(
										'Discard',
										'turgor-exam-engine'
									),
									onClick: () => {
										forget( offer.key );
										setOffer( null );
									},
								},
							] }
						>
							{ sprintf(
								/* translators: %s: date and time */
								__(
									'You have unsaved changes to this question from %s.',
									'turgor-exam-engine'
								),
								new Date( offer.record.at ).toLocaleString()
							) }
						</Notice>
					) }
					{ ! passage.passage && passage.problems.load && (
						<p className="tg-studio__notice" role="alert">
							{ passage.problems.load[ 0 ] }
						</p>
					) }
					{ passage.passage && (
						<PassagePanel
							passage={ passage.passage }
							problems={ passage.problems }
							saving={ passage.saving }
							readOnly={ readOnly || ! passage.passage.canEdit }
							questionReadOnly={ readOnly }
							onOpenQuestion={ ( id ) =>
								guard( () => go( { view: 'question', id } ) )
							}
							onChange={ passage.change }
							onSave={ () => passage.saveFirst() }
							onDetach={ passage.detach }
						/>
					) }
					{ meta ? (
						<Editor
							state={ state }
							meta={ meta }
							dispatch={ dispatch }
							dirty={ dirty }
							readOnly={ readOnly }
							onSave={ () => save() }
							onSaveNext={ () => save( { andNext: true } ) }
							embedded={ embedded }
							onDuplicate={ duplicate }
							onDelete={ remove }
							language={ language }
							onLanguage={ setLanguage }
							onAttachPassage={ passage.attach }
						/>
					) : (
						! loadError && <Spinner />
					) }
				</main>
				{ meta && (
					<Preview
						values={ state.values }
						language={ language }
						passage={ passage.passage }
					/>
				) }
				{ state.conflict && (
					<ConflictDialog
						onKeepMine={ () =>
							save( {
								updatedAt: state.conflict.updated_at,
								andNext: conflictAndNextRef.current,
							} )
						}
						onLoadTheirs={ () => {
							forget( recoveryKey );
							dispatch( {
								type: 'open',
								payload: state.conflict,
							} );
						} }
					/>
				) }
				{ pending && (
					<LeaveDialog
						onSave={ async () => {
							const run = pending.run;
							setPending( null );
							if ( await save() ) {
								run();
							}
						} }
						onDiscard={ () => {
							const run = pending.run;
							forget( recoveryKey );
							setPending( null );
							run();
						} }
						onStay={ () => setPending( null ) }
					/>
				) }
			</div>
		</ToolsProvider>
	);
}
