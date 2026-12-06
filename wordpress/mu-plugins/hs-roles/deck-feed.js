/**
 * Deck editor for users without the feed capability: «Не публиковать в ленту колод» stays on.
 * The server stores the flag anyway; this only shows the rule instead of a control that would not work.
 */
( function () {
	'use strict';
	var box = document.getElementById( 'hide_from_feed' );
	if ( ! box || ! window.hsRolesDeckFeed ) {
		return;
	}
	box.checked = true;
	box.disabled = true;
	box.setAttribute( 'aria-describedby', 'hs-roles-feed-note' );
	var keep = document.createElement( 'input' );
	keep.type = 'hidden';
	keep.name = 'hide_from_feed';
	keep.value = '1';
	box.parentNode.insertBefore( keep, box );
	var note = document.createElement( 'p' );
	note.className = 'description';
	note.id = 'hs-roles-feed-note';
	note.textContent = window.hsRolesDeckFeed.note;
	var cell = box.closest( 'td' ) || box.parentNode;
	cell.appendChild( note );
}() );
