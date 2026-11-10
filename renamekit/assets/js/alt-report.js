/**
 * Inline editing for the RenameKit alt-text report.
 * Loaded only on Media > RenameKit > Alt text.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-renamekit-action]' );
		if ( ! button ) {
			return;
		}

		var row = button.closest( 'tr' );
		var table = button.closest( 'table' );
		var input = row.querySelector( 'input[type="text"]' );
		var status = row.querySelector( '.renamekit-status' );

		var body = new FormData();
		body.append( 'action', 'renamekit_save_alt' );
		body.append( 'nonce', table.dataset.nonce );
		body.append( 'id', row.dataset.id );
		body.append( 'mode', button.dataset.renamekitAction );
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
						row.remove();
					}, 800 );
				} else {
					button.disabled = false;
				}
			} )
			.catch( function () {
				status.textContent = 'Network error. Please try again.';
				button.disabled = false;
			} );
	} );
}() );
