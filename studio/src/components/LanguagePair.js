import { showsFirst, showsSecond } from '../language';
import Field from './Field';
import RichField from './RichField';

/**
 * One formatted field in the first language, the second, or both side by
 * side, bound to `field` and `field_alt`.
 * @param {Object}                   props
 * @param {string}                   props.mode
 * @param {string}                   props.field
 * @param {string}                   props.label
 * @param {string}                   props.altLabel
 * @param {Object}                   props.values
 * @param {Object}                   props.problems
 * @param {(action: Object) => void} props.dispatch
 * @param {boolean}                  [props.readOnly]
 */
export default function LanguagePair( {
	mode,
	field,
	label,
	altLabel,
	values,
	problems,
	dispatch,
	readOnly = false,
} ) {
	const one = ( key, text ) => (
		<Field label={ text } problems={ problems[ key ] } rich>
			<RichField
				label={ text }
				value={ values[ key ] || '' }
				readOnly={ readOnly }
				onChange={ ( html ) =>
					dispatch( { type: 'change', field: key, value: html } )
				}
			/>
		</Field>
	);

	return (
		<div
			className={
				'tg-studio__pair' + ( mode === 'both' ? ' is-both' : '' )
			}
		>
			{ showsFirst( mode ) && one( field, label ) }
			{ showsSecond( mode ) && one( `${ field }_alt`, altLabel ) }
		</div>
	);
}
