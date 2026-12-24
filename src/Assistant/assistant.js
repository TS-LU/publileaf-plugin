// Makes the book assistant nicer to use. Every step also works without this file.
( function () {
	function fill( template, first, second ) {
		return template.replace( '%1$d', first ).replace( '%2$d', second );
	}

	// The file step sends the file as soon as it is chosen or dropped.
	function upload( form ) {
		var input = form.querySelector( 'input[type="file"]' );
		var drop = form.querySelector( '.pla-drop' );
		if ( ! input || ! drop ) {
			return;
		}
		var busy = form.querySelector( '.pla-busy' );
		var warning = form.querySelector( '.pla-warning' );
		function send() {
			var file = input.files && input.files[ 0 ];
			if ( ! file ) {
				return;
			}
			warning.hidden = true;
			if ( file.size > Number( form.dataset.maxBytes ) ) {
				warning.textContent = form.dataset.tooLarge;
				warning.hidden = false;
				// A file that was on its way is no longer sent.
				busy.hidden = true;
				input.value = '';
				return;
			}
			busy.hidden = false;
			// Choosing a file is a new wish to send, also after a cancelled upload.
			delete form.dataset.sent;
			form.requestSubmit();
		}
		input.addEventListener( 'change', send );
		[ 'dragenter', 'dragover' ].forEach( function ( type ) {
			drop.addEventListener( type, function ( event ) {
				event.preventDefault();
				drop.classList.add( 'is-over' );
			} );
		} );
		drop.addEventListener( 'dragleave', function () {
			drop.classList.remove( 'is-over' );
		} );
		drop.addEventListener( 'drop', function ( event ) {
			event.preventDefault();
			drop.classList.remove( 'is-over' );
			if ( event.dataTransfer.files.length ) {
				input.files = event.dataTransfer.files;
				send();
			}
		} );
	}

	// Writes percentages as the language of the page does. A page can name a language that browsers
	// refuse; the upload then uses the language of the browser.
	function percentFormat() {
		try {
			return new Intl.NumberFormat( document.documentElement.lang || undefined, { style: 'percent' } );
		} catch ( error ) {
			return new Intl.NumberFormat( undefined, { style: 'percent' } );
		}
	}

	// Sends the file step in the background, so that the page can show how far it is. The answer
	// names the next page. Returns a function that stops the transfer.
	function transfer( form, ended ) {
		var busy = form.querySelector( '.pla-busy' );
		var text = busy.querySelector( '.pla-busy-text' );
		var line = busy.querySelector( '.pla-progress' );
		var bar = line.querySelector( 'progress' );
		var cancel = line.querySelector( 'button' );
		var warning = form.querySelector( '.pla-warning' );
		var percent = percentFormat();
		var uploading = text.dataset.uploading;
		var request = new XMLHttpRequest();
		var data = new FormData( form );

		function show( part ) {
			bar.value = part;
			line.querySelector( 'span' ).textContent = percent.format( part );
		}
		function stop( problem ) {
			var focused = document.activeElement === cancel;
			busy.hidden = true;
			line.hidden = true;
			text.textContent = uploading;
			// What the PDF script said about preparing the file is over, too.
			var prepared = form.querySelector( '[data-publileaf-pdf-status]' );
			if ( prepared ) {
				prepared.textContent = '';
			}
			// The same file has to count as a new choice.
			form.querySelector( 'input[type="file"][name="epub"]' ).value = '';
			warning.textContent = problem;
			warning.hidden = ! problem;
			if ( focused ) {
				form.querySelector( 'input[type="file"][name="epub"]' ).focus();
			}
			ended();
		}
		request.upload.addEventListener( 'progress', function ( event ) {
			if ( event.lengthComputable && event.total ) {
				// Rounded down: the end is only said when it is reached.
				show( Math.floor( 100 * event.loaded / event.total ) / 100 );
			}
		} );
		request.upload.addEventListener( 'load', function () {
			show( 1 );
			// From here on the website works on the file, and stopping would not take it back.
			text.textContent = text.dataset.checking;
			line.hidden = true;
		} );
		request.addEventListener( 'load', function () {
			var next = null;
			var page = false;
			try {
				next = new URL( JSON.parse( request.responseText ).url, window.location.href );
			} catch ( error ) {
				next = null;
				// A whole page instead of an address, such as the one for signing in.
				page = 200 === request.status;
			}
			if ( 200 === request.status && next && next.origin === window.location.origin ) {
				ended( true );
				window.location.assign( next.href );
				return;
			}
			if ( 413 === request.status ) {
				stop( form.dataset.tooLarge );
				return;
			}
			stop( page || 403 === request.status ? form.dataset.expired : form.dataset.failed );
		} );
		request.addEventListener( 'error', function () {
			stop( form.dataset.failed );
		} );
		cancel.onclick = function () {
			request.abort();
			stop( '' );
		};
		show( 0 );
		text.textContent = uploading;
		warning.hidden = true;
		busy.hidden = false;
		line.hidden = false;
		request.open( 'POST', form.getAttribute( 'action' ) || window.location.href );
		request.setRequestHeader( 'X-PubliLeaf-Upload', '1' );
		request.send( data );
		return function () {
			request.abort();
		};
	}

	function count( area, output ) {
		area.addEventListener( 'input', function () {
			output.textContent = fill( area.dataset.count, Array.from( area.value ).length, area.maxLength );
		} );
	}

	// Sample cards: keep the tally current and stop at the limit.
	function sample( root, list ) {
		var boxes = Array.from( list.querySelectorAll( 'input[type="checkbox"]' ) );
		var limit = Number( list.dataset.limit );
		var tally = root.querySelector( '.pla-tally-text' );
		var meter = root.querySelector( 'progress' );
		var warning = root.querySelector( '.pla-limit' );
		var hint = root.querySelector( '.pla-share-hint' );
		// Only a text book has a limit for how much text the sample holds.
		var budget = Number( list.dataset.budget || 0 );
		function chosen() {
			return boxes.filter( function ( box ) {
				return box.checked;
			} ).length;
		}
		function used() {
			return boxes.reduce( function ( bytes, box ) {
				return box.checked ? bytes + Number( box.dataset.size || 0 ) : bytes;
			}, 0 );
		}
		function update() {
			var percent = budget ? Math.ceil( 100 * used() / budget ) : 0;
			tally.textContent = fill( tally.dataset.template, chosen(), budget ? percent : limit );
			meter.value = budget ? Math.min( 100, percent ) : chosen();
			if ( hint ) {
				var more = chosen() > Number( hint.dataset.half ) ? hint.dataset.message : '';
				// Only a change is read out.
				if ( hint.textContent !== more ) {
					hint.textContent = more;
				}
			}
		}
		list.addEventListener( 'change', function ( event ) {
			warning.textContent = '';
			var over = chosen() > limit ? warning.dataset.message : '';
			if ( ! over && budget && used() > budget ) {
				over = warning.dataset.tooLong;
			}
			// Removing a tick is always allowed.
			if ( over && event.target.checked ) {
				event.target.checked = false;
				warning.textContent = over;
			}
			update();
		} );
		var suggestion = root.querySelector( '[data-suggest]' );
		if ( suggestion ) {
			suggestion.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				boxes.forEach( function ( box ) {
					box.checked = box.hasAttribute( 'data-suggested' );
				} );
				warning.textContent = '';
				update();
			} );
		}
	}

	// The large preview over the page. Looking never ticks anything; only the box in it does.
	function previews( root, list ) {
		var template = root.querySelector( '.pla-lightbox-template' );
		if ( ! template || ! window.HTMLDialogElement ) {
			return;
		}
		var box = document.importNode( template.content, true ).firstElementChild;
		root.appendChild( box );
		var title = box.querySelector( '.pla-lightbox-title' );
		var stage = box.querySelector( '.pla-lightbox-stage' );
		var status = box.querySelector( '.pla-lightbox-status' );
		var warning = box.querySelector( '.pla-lightbox-warning' );
		var tick = box.querySelector( '.pla-lightbox-tick' );
		var previous = box.querySelector( '.pla-lightbox-previous' );
		var next = box.querySelector( '.pla-lightbox-next' );
		var peeks = Array.from( list.querySelectorAll( '[data-peek]' ) );
		var at = 0;
		var shown = 0;
		var waiting;

		function checkbox() {
			return peeks[ at ].closest( 'li' ).querySelector( 'input[type="checkbox"]' );
		}
		function say( text ) {
			status.textContent = text;
		}
		function show( index ) {
			at = index;
			var peek = peeks[ at ];
			var call = ++shown;
			title.textContent = peek.dataset.name;
			tick.checked = checkbox().checked;
			warning.textContent = '';
			// A button that stops working would drop the focus out of the box.
			previous.setAttribute( 'aria-disabled', String( 0 === at ) );
			next.setAttribute( 'aria-disabled', String( at === peeks.length - 1 ) );
			stage.textContent = '';
			// The name is read out with it: the focus stays where it is.
			say( peek.dataset.name + '. ' + stage.dataset.loading );
			// Paging quickly must not queue the work for every page on the way.
			clearTimeout( waiting );
			waiting = setTimeout( function () {
				if ( call === shown ) {
					load( peek, call );
				}
			}, 150 );
		}
		function load( peek, call ) {
			var done = function () {
				if ( call === shown ) {
					say( '' );
				}
			};
			var failed = function () {
				if ( call === shown ) {
					stage.textContent = '';
					say( stage.dataset.failed );
				}
			};
			if ( 'canvas' === peek.dataset.peek ) {
				var form = peek.closest( 'form' );
				if ( ! form.publileafPage ) {
					failed();
					return;
				}
				form.publileafPage( Number( peek.dataset.page ) ).then( function ( canvas ) {
					if ( call === shown ) {
						canvas.setAttribute( 'role', 'img' );
						canvas.setAttribute( 'aria-label', peek.dataset.name );
						stage.appendChild( canvas );
						done();
					}
				}, failed );
				return;
			}
			var view = document.createElement( 'frame' === peek.dataset.peek ? 'iframe' : 'img' );
			view.addEventListener( 'load', function () {
				// A frame also "loads" an error page.
				if ( 'frame' === peek.dataset.peek && ! ( view.contentDocument && view.contentDocument.querySelector( '[data-publileaf-preview]' ) ) ) {
					failed();
					return;
				}
				if ( 'frame' === peek.dataset.peek ) {
					// Keys pressed in the frame do not reach the box.
					view.contentDocument.addEventListener( 'keydown', function ( event ) {
						if ( 'Escape' === event.key ) {
							event.preventDefault();
							box.close();
						}
					} );
				}
				done();
			} );
			view.addEventListener( 'error', failed );
			if ( 'frame' === peek.dataset.peek ) {
				view.title = peek.dataset.name;
				// No script runs in it.
				view.setAttribute( 'sandbox', 'allow-same-origin' );
			} else {
				view.alt = peek.dataset.name;
			}
			view.src = peek.href;
			stage.appendChild( view );
		}
		function step( by ) {
			if ( peeks[ at + by ] ) {
				show( at + by );
			}
		}

		list.addEventListener( 'click', function ( event ) {
			var peek = event.target.closest( '[data-peek]' );
			// A new tab or window stays the browser's business.
			if ( ! peek || event.ctrlKey || event.metaKey || event.shiftKey ) {
				return;
			}
			event.preventDefault();
			show( peeks.indexOf( peek ) );
			box.showModal();
		} );
		previous.addEventListener( 'click', function () {
			step( -1 );
		} );
		next.addEventListener( 'click', function () {
			step( 1 );
		} );
		box.addEventListener( 'keydown', function ( event ) {
			if ( 'ArrowLeft' === event.key || 'ArrowRight' === event.key ) {
				event.preventDefault();
				step( 'ArrowLeft' === event.key ? -1 : 1 );
			}
		} );
		box.querySelector( '.pla-lightbox-close' ).addEventListener( 'click', function () {
			box.close();
		} );
		// A click beside the box lands on the dialog itself.
		box.addEventListener( 'click', function ( event ) {
			var area = box.getBoundingClientRect();
			if ( event.target === box && ( event.clientX < area.left || event.clientX > area.right || event.clientY < area.top || event.clientY > area.bottom ) ) {
				box.close();
			}
		} );
		box.addEventListener( 'close', function () {
			shown++;
			stage.textContent = '';
			peeks[ at ].focus();
		} );
		// The box on the card decides, with its limits.
		tick.addEventListener( 'change', function () {
			var original = checkbox();
			original.checked = tick.checked;
			original.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			tick.checked = original.checked;
			warning.textContent = root.querySelector( '.pla-limit' ).textContent;
		} );
	}

	// Signing in again changes the key of the form. WordPress's heartbeat brings the new one, so
	// that nothing has to be typed twice.
	function keepKey( root, form ) {
		var key = form.querySelector( 'input[name="publileaf_nonce"]' );
		if ( ! key || ! window.jQuery ) {
			return;
		}
		var asked = { step: root.dataset.step, book: form.querySelector( 'input[name="publileaf_book"]' ).value };
		window.jQuery( document )
			.on( 'heartbeat-send', function ( event, data ) {
				data.publileaf_assistant = asked;
			} )
			.on( 'heartbeat-tick', function ( event, data ) {
				if ( data.publileaf_assistant ) {
					key.value = data.publileaf_assistant;
				}
			} );
	}

	// A send can take several seconds. The pressed button says so until the page changes.
	function waiting( form ) {
		var spoken = document.createElement( 'span' );
		spoken.className = 'pla-hidden-text';
		spoken.setAttribute( 'role', 'status' );
		form.appendChild( spoken );
		var button = null;
		var label = '';
		return {
			start: function ( submitter ) {
				// Enter in a field presses the hidden button; the visible one shows it. A script that
				// sends by itself, such as after choosing a file, says so in its own words.
				var pressed = submitter && submitter.classList.contains( 'pla-default' ) ? form.querySelector( 'button.pla-button.is-primary' ) : submitter;
				if ( button || ! pressed || ! form.dataset.busy ) {
					return;
				}
				button = pressed;
				label = button.textContent;
				button.textContent = spoken.textContent = form.dataset.busy;
				button.classList.add( 'is-busy' );
				button.setAttribute( 'aria-disabled', 'true' );
			},
			stop: function () {
				if ( button ) {
					button.textContent = label;
					spoken.textContent = '';
					button.classList.remove( 'is-busy' );
					button.removeAttribute( 'aria-disabled' );
					button = null;
				}
			},
		};
	}

	document.querySelectorAll( '.publileaf-assistant' ).forEach( function ( root ) {
		root.classList.add( 'is-enhanced' );
		// The message about the last action, for a browser that did not focus it itself.
		var message = root.querySelector( '[autofocus]' );
		if ( message ) {
			message.focus();
		}
		// The form of the step. A notice above it can have a small form of its own.
		var form = root.querySelector( '#publileaf-step' );
		var entered = function () {
			// Not the hidden keys, and not files: a chosen file is sent at once.
			return Array.from( form.elements )
				.filter( function ( field ) {
					return 'hidden' !== field.type && 'file' !== field.type;
				} )
				.map( function ( field ) {
					return 'checkbox' === field.type || 'radio' === field.type ? field.checked : field.value;
				} )
				.join( '\n' );
		};
		var saved = form ? entered() : '';
		var releases = [];
		root.querySelectorAll( 'form' ).forEach( function ( sending ) {
			var feedback = waiting( sending );
			var timer = 0;
			// Stops the file that is on its way in the background.
			var abort = null;
			var ready = function () {
				if ( abort ) {
					abort();
					abort = null;
				}
				window.clearTimeout( timer );
				delete sending.dataset.sent;
				feedback.stop();
			};
			// Files take much longer to send than anything else.
			var uploading = function () {
				return Array.prototype.some.call( sending.querySelectorAll( 'input[type="file"]' ), function ( input ) {
					return input.files.length > 0;
				} );
			};
			// Choosing a file is a new wish to send. Heard before the script that sends it.
			sending.addEventListener( 'change', function ( event ) {
				if ( 'file' === event.target.type ) {
					ready();
				}
			}, true );
			releases.push( ready );
			// A second tap while the page is loading must not send the form again. Only a send that
			// really leaves counts: another script may hold the form back, prepare files and send it.
			sending.addEventListener( 'submit', function ( event ) {
				if ( sending.dataset.sent ) {
					event.preventDefault();
				}
			} );
			window.addEventListener( 'submit', function ( event ) {
				if ( event.target === sending && ! event.defaultPrevented ) {
					sending.dataset.sent = '1';
					feedback.start( event.submitter );
					// A send that the reader stops is not reported. After a while the form is free
					// again: after a minute, or after ten when files are on their way.
					window.clearTimeout( timer );
					if ( sending.dataset.failed && uploading() ) {
						event.preventDefault();
						if ( abort ) {
							abort();
						}
						abort = transfer( sending, function ( arrived ) {
							abort = null;
							// The next page is loading: nothing may be sent meanwhile.
							if ( ! arrived ) {
								ready();
							}
						} );
						return;
					}
					timer = window.setTimeout( ready, uploading() ? 600000 : 60000 );
				}
			} );
			window.addEventListener( 'beforeunload', function ( event ) {
				if ( abort ) {
					event.preventDefault();
					event.returnValue = '';
				}
			} );
			window.addEventListener( 'pageshow', function ( event ) {
				// Back to a page the browser kept: what it holds was sent.
				if ( sending === form && event.persisted && sending.dataset.sent ) {
					saved = entered();
				}
				ready();
			} );
		} );
		// Leaving with something changed and not sent would lose it, also on the way to the other view.
		if ( form ) {
			window.addEventListener( 'beforeunload', function ( event ) {
				if ( ! form.dataset.sent && entered() !== saved ) {
					event.preventDefault();
					event.returnValue = '';
					// Whoever stays can press the button of a notice again. Runs once the question is answered.
					releases.forEach( function ( release ) {
						window.setTimeout( release, 0 );
					} );
				}
			} );
		}
		// The PDF script reports here, possibly below what is on screen.
		var status = form && form.querySelector( '[data-publileaf-pdf-status]' );
		if ( status ) {
			new MutationObserver( function () {
				if ( status.textContent ) {
					status.scrollIntoView( { block: 'nearest' } );
				}
			} ).observe( status, { childList: true } );
		}
		var alt = root.querySelector( 'input[name="publileaf_alt"]' );
		if ( alt ) {
			// Enter in this one optional field must not publish the book.
			alt.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
				}
			} );
		}
		if ( form ) {
			keepKey( root, form );
		}
		if ( form && form.hasAttribute( 'data-upload' ) ) {
			upload( form );
		}
		var area = root.querySelector( 'textarea[data-count]' );
		if ( area ) {
			count( area, root.querySelector( '.pla-count' ) );
		}
		var list = root.querySelector( '.pla-sections' );
		if ( list ) {
			sample( root, list );
			previews( root, list );
		}
	} );
}() );
