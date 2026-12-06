/**
 * «Пользователи → Роли»: capability filter, per-area «включить/снять все», live counts,
 * unsaved-changes notice and the identifier suggested from a new role's name.
 * The page works without this script; it only speeds up long capability lists.
 */
( function () {
	'use strict';

	function each( list, fn ) {
		Array.prototype.forEach.call( list, fn );
	}

	function editor( form ) {
		var filter = document.getElementById( 'hs-roles-filter' );
		var onlyOn = document.getElementById( 'hs-roles-only-on' );
		var count = form.querySelector( '[data-hs-roles-count]' );
		var empty = form.querySelector( '[data-hs-roles-empty]' );
		var dirty = form.querySelector( '[data-hs-roles-dirty]' );
		var groups = form.querySelectorAll( '[data-hs-roles-group]' );
		var boxes = form.querySelectorAll( '.hs-roles-cap input[type=checkbox]' );
		var nameField = form.querySelector( '#hs-roles-name' );
		var initial = state();
		var submitting = false;
		var defaultOpen = [];
		each( groups, function ( group ) {
			defaultOpen.push( group.open );
		} );

		function state() {
			var parts = [ nameField ? nameField.value : '' ];
			each( boxes, function ( box ) {
				parts.push( box.checked ? '1' : '0' );
			} );
			return parts.join( '' );
		}

		function refresh() {
			var query = filter ? filter.value.trim().toLowerCase() : '';
			var only = onlyOn && onlyOn.checked;
			var filtering = '' !== query || only;
			var shown = 0;
			each( groups, function ( group, index ) {
				var visible = 0;
				var on = 0;
				var rows = group.querySelectorAll( '.hs-roles-cap' );
				each( rows, function ( row ) {
					var box = row.querySelector( 'input[type=checkbox]' );
					var match = ( '' === query || row.getAttribute( 'data-hs-roles-text' ).indexOf( query ) !== -1 ) && ( ! only || box.checked );
					row.hidden = ! match;
					visible += match ? 1 : 0;
					on += box.checked ? 1 : 0;
				} );
				group.querySelector( '[data-hs-roles-group-count]' ).textContent = on + ' из ' + rows.length;
				group.hidden = 0 === visible;
				group.open = filtering ? visible > 0 : defaultOpen[ index ];
				shown += visible;
			} );
			if ( count ) {
				count.textContent = 'Показано прав: ' + shown;
			}
			if ( empty ) {
				empty.hidden = shown > 0;
			}
			if ( dirty ) {
				dirty.hidden = state() === initial;
			}
		}

		function setVisible( group, value ) {
			each( group.querySelectorAll( '.hs-roles-cap' ), function ( row ) {
				var box = row.querySelector( 'input[type=checkbox]' );
				if ( ! row.hidden && ! box.disabled ) {
					box.checked = value;
				}
			} );
			refresh();
		}

		each( groups, function ( group ) {
			group.querySelector( '[data-hs-roles-all]' ).addEventListener( 'click', function () {
				setVisible( group, true );
			} );
			group.querySelector( '[data-hs-roles-none]' ).addEventListener( 'click', function () {
				setVisible( group, false );
			} );
		} );
		if ( filter ) {
			filter.addEventListener( 'input', refresh );
			filter.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
				}
				if ( 'Escape' === event.key && '' !== filter.value ) {
					filter.value = '';
					refresh();
				}
			} );
		}
		if ( onlyOn ) {
			onlyOn.addEventListener( 'change', refresh );
		}
		form.addEventListener( 'change', function ( event ) {
			if ( event.target !== onlyOn ) {
				refresh();
			}
		} );
		if ( nameField ) {
			nameField.addEventListener( 'input', refresh );
		}
		form.addEventListener( 'submit', function () {
			submitting = true;
		} );
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( ! submitting && state() !== initial ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	}

	var LATIN = { а: 'a', б: 'b', в: 'v', г: 'g', д: 'd', е: 'e', ё: 'e', ж: 'zh', з: 'z', и: 'i', й: 'y', к: 'k', л: 'l', м: 'm', н: 'n', о: 'o', п: 'p', р: 'r', с: 's', т: 't', у: 'u', ф: 'f', х: 'h', ц: 'c', ч: 'ch', ш: 'sh', щ: 'sch', ъ: '', ы: 'y', ь: '', э: 'e', ю: 'yu', я: 'ya' };

	function suggestSlug( name ) {
		var out = '';
		each( name.toLowerCase(), function ( letter ) {
			out += Object.prototype.hasOwnProperty.call( LATIN, letter ) ? LATIN[ letter ] : letter;
		} );
		return out.replace( /[^a-z0-9]+/g, '_' ).replace( /^[^a-z]+|_+$/g, '' ).slice( 0, 50 );
	}

	function newRole( form ) {
		var name = form.querySelector( '#hs-roles-name' );
		var slug = form.querySelector( '[data-hs-roles-slug]' );
		var touched = '' !== slug.value;
		slug.addEventListener( 'input', function () {
			touched = '' !== slug.value;
		} );
		name.addEventListener( 'input', function () {
			if ( ! touched ) {
				slug.value = suggestSlug( name.value );
			}
		} );
		if ( ! touched && '' !== name.value ) {
			slug.value = suggestSlug( name.value );
		}
	}

	var edit = document.querySelector( '[data-hs-roles-form]' );
	if ( edit ) {
		editor( edit );
	}
	var create = document.querySelector( '.hs-roles-new' );
	if ( create ) {
		newRole( create );
	}
}() );
