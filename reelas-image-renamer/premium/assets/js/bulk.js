/**
 * Drives a Reelas Image Renamer bulk job from the open progress page.
 *
 * Batches also run in the background, so closing the page is safe. While the page is open it asks
 * the server for one batch at a time, which keeps the job moving on sites where WP-Cron is slow.
 * All wording comes from PHP (reelasImageRenamerBulk) so it is translated and matches the server's sentence.
 */
( function () {
	'use strict';

	var box = document.getElementById( 'reelas-image-renamer-progress' );
	if ( ! box || box.dataset.status !== 'running' ) {
		return;
	}

	var strings = window.reelasImageRenamerBulk || {};
	var labels = strings.labels || {};
	var bar = document.getElementById( 'reelas-image-renamer-bar' );
	var track = bar ? bar.parentElement : null;
	var summary = document.getElementById( 'reelas-image-renamer-summary' );

	function sentence( status, counts ) {
		return ( strings.summary || '' )
			.replace( '{status}', labels[ status ] || status )
			.replace( '{done}', counts.done )
			.replace( '{waiting}', counts.pending + counts.processing )
			.replace( '{failed}', counts.failed );
	}

	function showProgress( percent ) {
		bar.style.transform = 'scaleX(' + ( percent / 100 ) + ')';
		if ( track ) {
			track.setAttribute( 'aria-valuenow', String( percent ) );
		}
	}

	function tick() {
		var body = new FormData();
		body.append( 'action', 'reelas_image_renamer_bulk_run' );
		body.append( 'nonce', box.dataset.nonce );
		body.append( 'job', box.dataset.job );

		fetch( box.dataset.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					summary.textContent = ( result && result.data && result.data.message ) || strings.failed || '';
					return;
				}

				var data = result.data;
				showProgress( data.percent );

				if ( data.status === 'running' ) {
					summary.textContent = sentence( data.status, data.counts );
					setTimeout( tick, data.locked ? 3000 : 400 );
					return;
				}

				// Say what happened, give it time to be read or announced, then reload so the buttons match.
				summary.textContent = sentence( data.status, data.counts ) + ' ' + ( strings.finished || '' );
				setTimeout( function () {
					window.location.reload();
				}, 3000 );
			} )
			.catch( function () {
				summary.textContent = strings.connection || '';
			} );
	}

	tick();
}() );
