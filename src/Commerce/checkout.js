// Orders in the block checkout wait until the shop has saved what the buyer entered.
//
// The checkout saves a ticked box or an address a moment later in the background. An order that is
// sent meanwhile is refused by WooCommerce, because its session changes under it: the buyer reads
// that the cart changed and has to click again. The checkout gives up waiting for the save, but the
// shop still works on it. So requests that change the session go out one after another here.
( function ( apiFetch ) {
	var LONGEST_WAIT = 15000;
	var last = Promise.resolve();

	function wait( promise, time ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, time );
			promise.then( resolve, resolve );
		} );
	}

	// An answer that is not read yet has arrived as a whole only when the shop is done with it.
	function complete( answer ) {
		return answer instanceof Response && ! answer.bodyUsed ? answer.clone().arrayBuffer() : answer;
	}

	apiFetch.use( function ( options, next ) {
		if ( ! String( options.path || '' ).startsWith( '/wc/store/' ) || 'GET' === String( options.method || 'GET' ).toUpperCase() ) {
			return next( options );
		}
		var signal = options.signal;
		// Stopping the request in the browser would not stop the shop, only hide when it is done.
		var sent = wait( last, LONGEST_WAIT ).then( function () {
			if ( signal && signal.aborted ) {
				throw new DOMException( 'The request was aborted.', 'AbortError' );
			}
			return next( Object.assign( {}, options, { signal: undefined } ) );
		} );
		last = sent.then( complete, function ( problem ) {
			return complete( problem );
		} );
		if ( ! signal ) {
			return sent;
		}
		return new Promise( function ( resolve, reject ) {
			signal.addEventListener( 'abort', function () {
				reject( new DOMException( 'The request was aborted.', 'AbortError' ) );
			}, { once: true } );
			sent.then( resolve, reject );
		} );
	} );
}( window.wp.apiFetch ) );
