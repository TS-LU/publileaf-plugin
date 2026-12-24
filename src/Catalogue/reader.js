/**
 * Reading settings for the standalone sample reader. Everything stays in this browser.
 */
( function () {
	// Over a page, the sample is readable and Escape closes it also while its pictures still load.
	if ( window.frameElement ) {
		const tell = ( name ) => window.frameElement.dispatchEvent( new window.parent.Event( name ) );
		tell( 'publileaf-ready' );
		document.addEventListener( 'keydown', ( event ) => {
			if ( 'Escape' === event.key && 'SELECT' !== event.target.tagName ) {
				tell( 'publileaf-close' );
			}
		} );
		// The frame may not lead the page anywhere; the page around it does that.
		document.getElementById( 'publileaf-to-book' )?.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			tell( 'publileaf-to-book' );
		} );
	}
	const panel = document.getElementById( 'publileaf-settings' );
	if ( ! panel ) {
		return;
	}
	const root = document.documentElement;
	const settingsKey = 'publileaf-reader';
	// Sites on one domain share the storage, and their book numbers repeat.
	const placeKey = 'publileaf-place-' + panel.dataset.site + panel.dataset.book;
	const scales = [ 0.85, 1, 1.15, 1.35, 1.6, 2 ];
	const schemes = [ 'auto', 'light', 'sepia', 'dark' ];
	const sections = Array.from( document.querySelectorAll( 'section[data-position]' ) );

	// Storage can be blocked or full; reading must keep working without it.
	const read = ( key ) => {
		try {
			return window.localStorage.getItem( key );
		} catch ( error ) {
			return null;
		}
	};
	const write = ( key, value ) => {
		try {
			if ( null === value ) {
				window.localStorage.removeItem( key );
			} else {
				window.localStorage.setItem( key, value );
			}
		} catch ( error ) {}
	};

	let settings = {};
	try {
		settings = JSON.parse( read( settingsKey ) ) || {};
	} catch ( error ) {}
	let step = scales.includes( settings.scale ) ? scales.indexOf( settings.scale ) : 1;

	const scheme = panel.querySelector( 'select' );
	scheme.value = schemes.includes( settings.scheme ) ? settings.scheme : 'auto';
	const buttons = panel.querySelectorAll( 'button[data-step]' );
	const output = panel.querySelector( 'output' );

	const apply = () => {
		root.style.setProperty( '--publileaf-scale', scales[ step ] );
		root.classList.toggle( 'publileaf-scaled', 1 !== scales[ step ] );
		root.dataset.scheme = scheme.value;
		output.value = Math.round( scales[ step ] * 100 ) + ' %';
		buttons.forEach( ( button ) => {
			const move = Number( button.dataset.step );
			// Not the disabled attribute: a focused button would lose the keyboard focus.
			button.ariaDisabled = move < 0 ? 0 === step : move > 0 ? scales.length - 1 === step : 1 === step;
		} );
		// A zoomed page scrolls sideways, which keyboard users can only do with focus on it.
		sections.forEach( ( section ) => {
			if ( ! section.querySelector( 'img' ) ) {
				return;
			}
			if ( 1 < scales[ step ] ) {
				section.tabIndex = 0;
				const heading = section.querySelector( 'h2' );
				section.ariaLabel = heading.textContent;
				if ( heading.lang ) {
					section.lang = heading.lang;
				}
			} else {
				section.removeAttribute( 'tabindex' );
				section.removeAttribute( 'lang' );
				section.ariaLabel = null;
			}
		} );
	};
	const save = () => write( settingsKey, JSON.stringify( { scale: scales[ step ], scheme: scheme.value } ) );

	buttons.forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			const move = Number( button.dataset.step );
			step = 0 === move ? 1 : Math.min( scales.length - 1, Math.max( 0, step + move ) );
			apply();
			save();
		} );
	} );
	scheme.addEventListener( 'change', () => {
		apply();
		save();
	} );

	// The place is the last section that starts in the upper third of the window.
	const current = () => {
		if ( window.innerHeight + window.scrollY >= root.scrollHeight - 2 ) {
			return sections[ sections.length - 1 ];
		}
		return sections.reduce(
			( found, section ) => ( section.getBoundingClientRect().top <= window.innerHeight / 3 ? section : found ),
			sections[ 0 ]
		);
	};

	const remember = panel.querySelector( 'input[type="checkbox"]' );
	const resume = document.getElementById( 'publileaf-continue' );
	const stored = read( placeKey );
	remember.checked = null !== stored;
	const target = sections.find( ( section ) => section.dataset.position === stored );
	if ( target && target !== sections[ 0 ] ) {
		resume.href = '#' + target.id;
		resume.textContent = resume.dataset.label.replace( '%d', stored );
		resume.hidden = false;
	}

	// An earlier place further down stays until the reader reaches it or goes there.
	let holding = ! resume.hidden;
	// Where the continue link landed; a short section must not count as read on.
	let landed = null;
	const keepPlace = () => {
		if ( null !== landed && Math.abs( window.scrollY - landed ) < window.innerHeight / 4 ) {
			return;
		}
		landed = null;
		const section = current();
		if ( holding && sections.indexOf( section ) < sections.indexOf( target ) ) {
			return;
		}
		holding = false;
		write( placeKey, section.dataset.position );
	};
	resume.addEventListener( 'click', ( event ) => {
		// Opening the place in another tab leaves this one where it is.
		if ( event.ctrlKey || event.metaKey || event.shiftKey ) {
			return;
		}
		// Over a page, a new history entry would make Back stay in the reader instead of closing it.
		if ( window.parent !== window && target ) {
			event.preventDefault();
			target.scrollIntoView();
			if ( ! target.hasAttribute( 'tabindex' ) ) {
				target.setAttribute( 'tabindex', '-1' );
			}
			target.focus( { preventScroll: true } );
		}
		holding = false;
		window.setTimeout( () => {
			landed = window.scrollY;
		}, 0 );
	} );
	// Unticking in another tab counts here too.
	window.addEventListener( 'storage', ( event ) => {
		if ( ( placeKey === event.key && null === event.newValue ) || null === event.key ) {
			remember.checked = false;
			resume.hidden = true;
		}
	} );

	// A page image can be gone after the sample was renewed, or the network failed.
	const broken = () => {
		document.getElementById( 'publileaf-error' ).hidden = false;
	};
	document.querySelectorAll( 'section img' ).forEach( ( page ) => {
		page.addEventListener( 'error', broken );
		if ( page.complete && 0 === page.naturalWidth ) {
			broken();
		}
	} );
	let waiting = false;
	window.addEventListener(
		'scroll',
		() => {
			if ( ! remember.checked || waiting ) {
				return;
			}
			waiting = true;
			window.setTimeout( () => {
				waiting = false;
				if ( remember.checked ) {
					keepPlace();
				}
			}, 200 );
		},
		{ passive: true }
	);
	remember.addEventListener( 'change', () => {
		holding = false;
		landed = null;
		if ( remember.checked ) {
			keepPlace();
			// Blocked storage must not look like a remembered place.
			remember.checked = null !== read( placeKey );
		} else {
			write( placeKey, null );
			resume.hidden = true;
		}
	} );

	// Zoom starts from the size a page has when it fits, also for pages smaller than the window.
	document.querySelectorAll( 'section img[width]' ).forEach( ( page ) => {
		page.style.setProperty( '--publileaf-page', page.getAttribute( 'width' ) + 'px' );
	} );

	panel.hidden = false;
	apply();

	// Over a page, reloading must stay in the framed view and add nothing to the history.
	document.querySelector( '#publileaf-error a' )?.addEventListener( 'click', ( event ) => {
		if ( window.parent !== window ) {
			event.preventDefault();
			window.location.reload();
		}
	} );
}() );
