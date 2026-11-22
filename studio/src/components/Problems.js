export default function Problems( { messages } ) {
	if ( ! messages || messages.length === 0 ) {
		return null;
	}

	return (
		<ul className="tg-studio__problems" role="alert">
			{ messages.map( ( message, index ) => (
				<li key={ index }>{ message }</li>
			) ) }
		</ul>
	);
}
