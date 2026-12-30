/**
 * Inline editing for the Reelas Image Renamer alt-text report.
 * Loaded only on Media > Reelas Image Renamer > Alt text. Messages come from PHP (reelasImageRenamerAlt) so they are translated.
 */
( function () {
	'use strict';

	var strings = window.reelasImageRenamerAlt || {};

	// Keyboard and screen-reader users must not lose their place when a saved row leaves the list.
	function moveFocusAway( row ) {
		var neighbour = row.nextElementSibling || row.previousElementSibling;
		var target = neighbour ? neighbour.querySelector( 'input[type="text"]:not([disabled]), button' ) : null;

		if ( ! target ) {
			target = document.getElementById( 'reelas-image-renamer-count' );
		}
		if ( target ) {
			target.focus();
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-reelas-image-renamer-action]' );
		if ( ! button ) {
			return;
		}

		var row = button.closest( 'tr' );
		var table = button.closest( 'table' );
		var input = row.querySelector( 'input[type="text"]' );
		var status = row.querySelector( '.reelas-image-renamer-status' );

		var body = new FormData();
		body.append( 'action', 'reelas_image_renamer_save_alt' );
		body.append( 'nonce', table.dataset.nonce );
		body.append( 'id', row.dataset.id );
		body.append( 'mode', button.dataset.reelasImageRenamerAction );
		body.append( 'alt', input ? input.value : '' );

		button.disabled = true;
		status.textContent = '…';

		fetch( table.dataset.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				var message = result && result.data && result.data.message ? result.data.message : '';
				status.textContent = message;
				if ( result && result.success && result.data.remove ) {
					row.style.opacity = '0.4';
					setTimeout( function () {
						moveFocusAway( row );
						row.remove();
					}, 800 );
				} else {
					button.disabled = false;
				}
			} )
			.catch( function () {
				status.textContent = strings.networkError || '';
				button.disabled = false;
			} );
	} );
}() );
