/**
 * «Показать ещё» on category pages: appends the next page of the same rubric under the list.
 * Without JavaScript the button stays hidden and the page numbers work as usual.
 */
( function () {
	'use strict';

	var button = document.querySelector( '.hs-cat-more__btn' );
	var list = document.querySelector( '[data-hs-cat-list]' );
	if ( ! button || ! list || ! window.fetch || ! window.DOMParser ) {
		return;
	}
	var status = document.querySelector( '.hs-cat-more__status' );
	var label = button.textContent;

	function plural( n ) {
		var m10 = n % 10, m100 = n % 100;
		if ( 1 === m10 && 11 !== m100 ) {
			return 'материал';
		}
		return m10 >= 2 && m10 <= 4 && ( m100 < 10 || m100 >= 20 ) ? 'материала' : 'материалов';
	}

	function lastMonth() {
		var months = list.querySelectorAll( '.hs-cat-month' );
		return months.length ? months[ months.length - 1 ].getAttribute( 'data-month' ) : '';
	}

	function append( doc ) {
		var source = doc.querySelector( '[data-hs-cat-list]' );
		if ( ! source ) {
			throw new Error( 'list' );
		}
		var month = lastMonth();
		var first = null;
		var added = 0;
		Array.prototype.forEach.call( source.children, function ( node ) {
			if ( ! node.classList.contains( 'hs-cat-row' ) && ! node.classList.contains( 'hs-cat-month' ) ) {
				return;
			}
			if ( node.classList.contains( 'hs-cat-month' ) && node.getAttribute( 'data-month' ) === month ) {
				return;
			}
			var copy = document.importNode( node, true );
			list.appendChild( copy );
			if ( copy.classList.contains( 'hs-cat-row' ) ) {
				added++;
				first = first || copy;
			}
		} );
		return { added: added, first: first };
	}

	button.hidden = false;
	button.addEventListener( 'click', function () {
		var url = button.getAttribute( 'data-next' );
		if ( ! url || button.disabled ) {
			return;
		}
		button.disabled = true;
		button.textContent = 'Загружаю…';
		window.fetch( url, { credentials: 'same-origin', headers: { Accept: 'text/html' } } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( String( response.status ) );
				}
				return response.text();
			} )
			.then( function ( html ) {
				var doc = new window.DOMParser().parseFromString( html, 'text/html' );
				var result = append( doc );
				var pages = document.querySelector( '.hs-cat-pages' );
				var nextPages = doc.querySelector( '.hs-cat-pages' );
				if ( pages && nextPages ) {
					pages.replaceWith( document.importNode( nextPages, true ) );
				}
				var nextButton = doc.querySelector( '.hs-cat-more__btn' );
				if ( nextButton && nextButton.getAttribute( 'data-next' ) ) {
					button.setAttribute( 'data-next', nextButton.getAttribute( 'data-next' ) );
					button.disabled = false;
					button.textContent = label;
				} else {
					button.remove();
				}
				if ( status ) {
					status.textContent = 'Добавлено ' + result.added + ' ' + plural( result.added ) + '.';
				}
				var link = result.first && result.first.querySelector( '.hs-cat-row__title a' );
				if ( link ) {
					link.focus( { preventScroll: true } );
				}
			} )
			.catch( function () {
				button.disabled = false;
				button.textContent = label;
				if ( status ) {
					status.textContent = 'Не получилось загрузить. Откройте следующую страницу по номеру ниже.';
				}
			} );
	} );
}() );
