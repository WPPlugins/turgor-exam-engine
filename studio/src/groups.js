/**
 * The list's rows with each passage's questions gathered under it, where
 * the first of them appears on this page.
 * @param {Array} rows
 */
export function groupRows( rows ) {
	const groups = [];
	const byPassage = new Map();

	( rows || [] ).forEach( ( row ) => {
		if ( ! row.passage_id ) {
			groups.push( { kind: 'row', row } );
			return;
		}
		let group = byPassage.get( row.passage_id );
		if ( ! group ) {
			group = {
				kind: 'passage',
				id: row.passage_id,
				title: row.passage_title || '',
				rows: [],
			};
			byPassage.set( row.passage_id, group );
			groups.push( group );
		}
		group.rows.push( row );
	} );

	return groups;
}
