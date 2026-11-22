import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Which language the editor shows: the first, the second, or both.
 * @param {Object}                 props
 * @param {string}                 props.mode
 * @param {(mode: string) => void} props.onChange
 */
export default function LanguageSwitch( { mode, onChange } ) {
	const modes = [
		[ 'first', __( 'First language', 'turgor-exam-engine' ) ],
		[ 'second', __( 'Second language', 'turgor-exam-engine' ) ],
		[ 'both', __( 'Both', 'turgor-exam-engine' ) ],
	];

	return (
		<div
			className="tg-studio__language"
			role="group"
			aria-label={ __( 'Language', 'turgor-exam-engine' ) }
		>
			{ modes.map( ( [ value, text ] ) => (
				<Button
					key={ value }
					isPressed={ mode === value }
					onClick={ () => onChange( value ) }
				>
					{ text }
				</Button>
			) ) }
		</div>
	);
}
