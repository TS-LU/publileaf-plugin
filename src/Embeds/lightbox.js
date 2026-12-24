/**
 * Opens a reading sample over the page. Without this script the link leads to the reader.
 */
( function () {
	if ( ! window.HTMLDialogElement ) {
		return;
	}
	let dialog = null;
	// A reload keeps the mark in the history entry, but the sample is gone with the old page.
	if ( window.history.state?.publileafSample ) {
		const { publileafSample, ...kept } = window.history.state;
		window.history.replaceState( kept, '' );
	}

	const open = ( link, fromHistory = false ) => {
		const asked = new URL( link.href, window.location.href );
		const book = asked.searchParams.get( 'publileaf_sample' );
		// Only the sample reader of this website belongs in the frame.
		if ( asked.origin !== window.location.origin || asked.pathname !== window.publileafReaderPath
			|| ! /^[1-9]\d*$/.test( book ) ) {
			return false;
		}
		const address = new URL( window.publileafReaderPath, window.location.origin );
		address.search = new URLSearchParams( { publileaf_sample: book, view: 'overlay' } );

		const box = document.createElement( 'dialog' );
		box.className = 'publileaf-lightbox';
		box.setAttribute( 'aria-label', link.dataset.publileafSample );
		const close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'publileaf-lightbox-close';
		close.textContent = link.dataset.publileafClose;
		if ( link.lang ) {
			close.lang = link.lang;
		}
		close.addEventListener( 'click', () => box.close() );
		const frame = document.createElement( 'iframe' );
		frame.title = link.dataset.publileafSample;
		frame.setAttribute( 'sandbox', 'allow-same-origin allow-scripts' );
		frame.src = address.href;
		// The ring goes as soon as the reader runs; its pictures may still be on their way.
		const loaded = () => box.classList.remove( 'publileaf-lightbox-loading' );
		box.classList.add( 'publileaf-lightbox-loading' );
		frame.addEventListener( 'publileaf-ready', loaded );
		// Escape pressed while reading stays inside the frame. The reader passes it on, and a page
		// without the reader script (an unavailable sample) is listened to once it has loaded.
		frame.addEventListener( 'publileaf-close', () => box.close() );
		// The end of the sample leads to the book: on its own page that is right behind the sample.
		frame.addEventListener( 'publileaf-to-book', () => {
			const target = new URL( frame.contentDocument.getElementById( 'publileaf-to-book' ).href );
			if ( target.origin !== window.location.origin || ( target.pathname === window.location.pathname
				&& target.searchParams.get( 'publileaf_book_page' ) === new URLSearchParams( window.location.search ).get( 'publileaf_book_page' ) ) ) {
				box.close();
				return;
			}
			window.location.assign( target.href );
		} );
		frame.addEventListener( 'load', () => {
			loaded();
			frame.contentDocument?.addEventListener( 'keydown', ( event ) => {
				if ( 'Escape' === event.key && 'SELECT' !== event.target.tagName ) {
					box.close();
				}
			} );
		} );
		// A click beside the box lands on the dialog itself, and so does one on its own empty parts.
		box.addEventListener( 'click', ( event ) => {
			const area = box.getBoundingClientRect();
			const beside = event.clientX < area.left || event.clientX > area.right || event.clientY < area.top || event.clientY > area.bottom;
			if ( event.target === box && beside ) {
				box.close();
			}
		} );
		box.addEventListener( 'close', () => {
			dialog = null;
			box.remove();
			document.documentElement.classList.remove( 'publileaf-lightbox-open' );
			// Closed here and not by Back: take the added history entry away again.
			if ( window.history.state?.publileafSample ) {
				window.history.back();
			}
			link.focus();
		} );
		box.append( close, frame );
		// Inside the theme's wrapper, so that it takes over the theme's fonts and colors.
		( link.closest( 'main' ) || document.body ).append( box );
		dialog = box;
		document.documentElement.classList.add( 'publileaf-lightbox-open' );
		box.showModal();
		if ( ! fromHistory ) {
			// What the page keeps in its entry stays: WordPress reloads it on an entry without its own mark.
			window.history.pushState( { ...window.history.state, publileafSample: link.href }, '' );
		}
		return true;
	};

	document.addEventListener( 'click', ( event ) => {
		const link = event.target.closest?.( 'a[data-publileaf-sample]' );
		// Another tab or window stays a normal link.
		if ( ! link || dialog || event.defaultPrevented || 0 !== event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) {
			return;
		}
		if ( open( link ) ) {
			event.preventDefault();
		}
	} );
	window.addEventListener( 'popstate', ( event ) => {
		const address = event.state?.publileafSample;
		if ( ! address ) {
			dialog?.close();
			return;
		}
		// Forward, after Back had closed it: show the sample of this history entry again.
		const link = Array.from( document.querySelectorAll( 'a[data-publileaf-sample]' ) ).find( ( found ) => found.href === address );
		if ( link && ! dialog ) {
			open( link, true );
		}
	} );
}() );
