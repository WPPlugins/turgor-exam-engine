import Problems from './Problems';

// A formatted field (RichField) is not a form control a label can hold:
// inside one it is invalid markup, and Firefox misplaces the caret. It names
// itself (aria-label), so `rich` shows the label as text above it.
export default function Field( {
	label,
	help,
	problems,
	rich = false,
	children,
} ) {
	return (
		<div className="tg-studio__field">
			{ rich ? (
				<>
					<div className="tg-studio__field-label">{ label }</div>
					{ children }
				</>
			) : (
				/* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the control is nested inside, passed as children or an input above */
				<label>
					{ label }
					{ children }
				</label>
			) }
			{ help && <p className="description">{ help }</p> }
			<Problems messages={ problems } />
		</div>
	);
}
