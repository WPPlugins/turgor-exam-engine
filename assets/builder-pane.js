/**
 * Opens the block editor's meta box pane on course and quiz screens.
 *
 * The course and quiz builders are meta boxes, and the block editor starts
 * that pane collapsed, so a new course or quiz looks like a title and a
 * paragraph. This opens it once, only while the person has never opened
 * or closed it themselves - after that their own choice stands.
 */
( function () {
	'use strict';

	if ( ! window.wp || ! wp.data || ! wp.domReady ) {
		return;
	}

	wp.domReady( function () {
		var preferences = wp.data.select( 'core/preferences' );

		if ( ! preferences || preferences.get( 'core/edit-post', 'metaBoxesMainIsOpen' ) !== undefined ) {
			return;
		}

		wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'metaBoxesMainIsOpen', true );
	} );
}() );
